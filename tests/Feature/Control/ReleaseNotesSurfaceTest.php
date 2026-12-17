<?php

namespace Tests\Feature\Control;

use App\Models\PlatformControlChange;
use App\Models\User;
use App\Support\Control\PlatformChangeLog;
use App\Support\Control\ReleaseNotes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * OWNER RULING `J46`, FIRST SENTENCE — TWO SURFACES, AND THE TEST'S JOB IS TO KEEP THEM TWO.
 * =================================================================================================
 *
 * > `J46` — Preserve an operator audit-oriented change record **and** provide a separate
 * > merchant-readable release-notes surface where required by the original plan.
 *
 * `CTRL-003`'s third limb is *"سجل تغييرات"*, a change log, with two defensible readings. The
 * engineering recommendation was to keep only the first — *"Keep the operator's-record reading …
 * and do not add merchant-readable release notes"*, on the ground that *"it is a different product
 * rather than an extension of this one"*. **The owner ruled for both**, which turns that argument
 * into the design: two stores, two screens, one arrow between them.
 *
 *     platform_control_changes   the OPERATOR's record. Append-only at the model boundary. NO
 *                                MERCHANT EVER READS A ROW OF IT.
 *     platform_release_notes     the MERCHANT's reading. Editorial copy, both languages, written
 *                                first and published second.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WOULD MAKE THIS DELIVERY FALSE, which is what each case below is for.
 *
 *   (a) **ONE SURFACE WEARING TWO HATS.** The cheap way to answer `J46` is a `merchant_visible`
 *       column on the audit table. The cases here assert the two tables are distinct, that a
 *       merchant's screen reads neither a control-change row nor a draft, and that the audit table
 *       still refuses an update — because editorial copy on an append-only table would be a
 *       contradiction, not a shortcut.
 *   (b) **AN UNREACHABLE SCREEN.** `DeliveredScreenReachabilityTest` names the owner's standard:
 *       *"Backend code, an unreachable screen, or a passing isolated test is not complete product
 *       delivery."* The gates once reported `merchant.announcements` as a delivered screen that NO
 *       FILE IN THE APPLICATION NAMED. Both new screens are asserted to be linked from outside
 *       their own feature.
 *   (c) **A SECOND READER THAT FORGETS A RULE.** `J45` taught this at cost one commit earlier: the
 *       announcement audience went into one of three readers of its table and the other two leaked.
 *       There is exactly ONE merchant reader here and the census asserts it.
 *   (d) **AN AUDIENCE ARRIVING BY HABIT.** `J47` is why these notes are platform-wide: a release
 *       note shown to some merchants and not others tells its recipients a feature exists for a
 *       subset. Two tenants are asserted to receive byte-identical lists.
 */
class ReleaseNotesSurfaceTest extends SecurityTestCase
{
    use RefreshDatabase;
    use \Tests\Support\ScansDeclaredStoreReaders;

    private const ROUTES = [
        'platform.release_notes.index' => ['GET', '/platform/release-notes'],
        'platform.release_notes.apply' => ['POST', '/platform/release-notes'],
        'merchant.release_notes' => ['GET', '/merchant-release-notes'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    private function operator(): User
    {
        $operator = $this->makePlatformAdmin(['name' => 'Platform Operator']);
        $this->makeStore($operator, ['default_language' => 'en']);

        (new User)->flushCache();
        Cache::forget('admin_details');

        return User::find($operator->id);
    }

    private function merchant(?string $language = null): User
    {
        [$merchant, $store] = $this->makeTenant();

        if ($language !== null) {
            $merchant->language = $language;
        }

        $merchant->current_store = $store->id;
        $merchant->save();
        (new User)->flushCache();
        Cache::forget('admin_details');

        return User::find($merchant->id);
    }

    private function note(array $attributes = []): int
    {
        return (int) DB::table('platform_release_notes')->insertGetId(array_merge([
            'version_label' => null,
            'title_en' => 'Bulk product import',
            'title_ar' => 'استيراد المنتجات بالجملة',
            'body_en' => 'You can now import a spreadsheet of products.',
            'body_ar' => 'يمكنك الآن استيراد جدول منتجات.',
            'released_at' => Carbon::now()->subDay(),
            'is_published' => true,
            'created_by' => null,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ], $attributes));
    }

    // ---------------------------------------------------------------------------------------------
    // premises
    // ---------------------------------------------------------------------------------------------

    /**
     * THE THREE ROUTES EXIST AT THESE URIS AND NOTHING LATER REPLACED THEM.
     *
     * CLAUDE.md: a later declaration of the same method+URI REPLACES the earlier one and silently
     * drops its middleware, and `GAP-268` found a real instance in `routes/web.php`. So the
     * declarations are asserted to be exactly one each — and `assertNotSame(404, …)` is the premise
     * every row assertion below rests on, since a row assertion is satisfied by a 404.
     */
    #[Test]
    public function test_premise_each_route_is_declared_exactly_once(): void
    {
        foreach (self::ROUTES as $name => [$method, $uri]) {
            $matching = array_values(array_filter(
                Route::getRoutes()->getRoutes(),
                static fn ($route): bool => $route->uri() === ltrim($uri, '/')
                    && in_array($method, $route->methods(), true)
            ));

            $this->assertCount(1, $matching,
                'Expected exactly one ' . $method . ' ' . $uri . ' declaration, found '
                . count($matching) . '. A second declaration of the same method+URI replaces the '
                . 'first and takes its middleware with it.');

            $this->assertSame($name, $matching[0]->getName(),
                $method . ' ' . $uri . ' is named ' . var_export($matching[0]->getName(), true)
                . ' rather than ' . $name . '.');
        }
    }

    /** THE TWO TABLES ARE DISTINCT, which is `J46`'s whole shape and the thing (a) would undo. */
    #[Test]
    public function test_premise_the_two_surfaces_are_two_tables(): void
    {
        $this->assertTrue(\Schema::hasTable('platform_release_notes'));
        $this->assertTrue(\Schema::hasTable('platform_control_changes'));

        $this->assertFalse(\Schema::hasColumn('platform_control_changes', 'merchant_visible'),
            'The operator\'s append-only audit table has grown a merchant-visibility column. That '
            . 'is the cheap answer to J46 and it is a contradiction: PlatformControlChange throws '
            . 'on `updating`, so editorial copy there could never be corrected before publishing.');

        $this->assertFalse(\Schema::hasColumn('platform_release_notes', 'audience_type'),
            'The release notes have grown an audience. Under J47 that is a decision rather than a '
            . 'default: a note shown to some merchants and not others tells its recipients that a '
            . 'feature exists for a subset. If the owner wants it, it is theirs to ask for.');
    }

    // ---------------------------------------------------------------------------------------------
    // the merchant's surface
    // ---------------------------------------------------------------------------------------------

    private function merchantScreen(User $merchant): string
    {
        $response = $this->actingAs($merchant)->get(route('merchant.release_notes'));

        $this->assertNotSame(404, $response->getStatusCode(),
            'The merchant release-notes route answered 404, so every row assertion in this file '
            . 'would be satisfied by a screen that does not exist.');

        $response->assertOk();

        return (string) $response->getContent();
    }

    #[Test]
    public function test_a_merchant_reads_a_published_note(): void
    {
        $this->note();

        $screen = $this->merchantScreen($this->merchant('en'));

        $this->assertStringContainsString('Bulk product import', $screen);
        $this->assertStringContainsString('You can now import a spreadsheet of products.', $screen);
        $this->assertStringContainsString('ss-release-note-list-end', $screen,
            'The list marker is absent, so an absence assertion elsewhere could be satisfied by a '
            . 'screen that renders no list at all.');
    }

    /** A DRAFT REACHES NOBODY — the point of writing first and publishing second. */
    #[Test]
    public function test_a_draft_reaches_no_merchant(): void
    {
        $this->note(['is_published' => false, 'title_en' => 'Half written note']);

        $screen = $this->merchantScreen($this->merchant('en'));

        $this->assertStringNotContainsString('Half written note', $screen,
            'An unpublished draft reached a merchant.');

        $this->assertStringContainsString('No release notes yet', $screen,
            'With only a draft stored the merchant should see the empty state. Seeing something '
            . 'else means the draft was filtered somewhere that also hid the empty case.');
    }

    /**
     * THE ARABIC MERCHANT READS ARABIC, AND THE FALLBACK IS DRIVEN IN BOTH DIRECTIONS.
     *
     * A resolver that always returned English would pass a test that only drove the
     * Arabic-is-missing case. CLAUDE.md records that shape as the fifth way a test passes for the
     * wrong reason.
     */
    #[Test]
    public function test_the_locale_is_preferred_and_falls_back_in_both_directions(): void
    {
        $this->note(['title_en' => 'English only note', 'title_ar' => null]);
        $this->note(['title_en' => null, 'title_ar' => 'ملاحظة بالعربية فقط']);

        $forArabic = $this->merchantScreen($this->merchant('ar'));

        $this->assertStringContainsString('ملاحظة بالعربية فقط', $forArabic,
            'The Arabic reader did not get the Arabic note.');

        $this->assertStringContainsString('English only note', $forArabic,
            'The Arabic reader saw nothing for a note written only in English. An Arabic merchant '
            . 'reading NOTHING about a release is worse than reading it in English.');

        $forEnglish = $this->merchantScreen($this->merchant('en'));

        $this->assertStringContainsString('English only note', $forEnglish);
        $this->assertStringContainsString('ملاحظة بالعربية فقط', $forEnglish,
            'The English reader saw nothing for a note written only in Arabic, so the fallback '
            . 'runs in one direction only.');
    }

    /** A NOTE WITH NO TITLE IN EITHER LANGUAGE IS SKIPPED, not rendered as an empty row. */
    #[Test]
    public function test_a_note_with_no_title_in_either_language_is_skipped(): void
    {
        $this->note(['title_en' => null, 'title_ar' => null, 'body_en' => 'A body with no title']);

        $screen = $this->merchantScreen($this->merchant('en'));

        $this->assertStringNotContainsString('A body with no title', $screen,
            'A titleless note was rendered. It is a published row that reaches nobody usefully, '
            . 'and an empty heading on a merchant screen is worse than one fewer row.');
    }

    /** `J47`: TWO TENANTS RECEIVE THE SAME LIST, asserted rather than argued. */
    #[Test]
    public function test_two_different_tenants_read_byte_identical_lists(): void
    {
        $this->note();
        $this->note(['title_en' => 'Faster order search', 'title_ar' => 'بحث أسرع في الطلبات']);

        $first = $this->merchantScreen($this->merchant('en'));
        $second = $this->merchantScreen($this->merchant('en'));

        $extract = static function (string $html): array {
            preg_match_all('/<h3 class="h6 mb-2">(.*?)<\/h3>/s', $html, $matches);

            return array_map(static fn (string $cell): string => trim(strip_tags($cell)), $matches[1]);
        };

        $this->assertNotSame([], $extract($first),
            'Premise: the extraction found at least one heading, or the comparison below is two '
            . 'empty arrays agreeing.');

        $this->assertSame($extract($first), $extract($second),
            'Two different tenants read different release notes. These notes describe the product '
            . 'and have no audience by design (J47); a difference means one crept in.');
    }

    /** A MERCHANT READS NO ROW OF THE OPERATOR'S AUDIT RECORD, which is `J46`'s dividing line. */
    #[Test]
    public function test_a_merchant_reads_no_row_of_the_operator_audit_record(): void
    {
        $this->note();

        PlatformChangeLog::record(
            PlatformChangeLog::SUBJECT_RELEASE_NOTE,
            '1',
            PlatformChangeLog::ACTION_PUBLISHED,
            ['is_published' => false],
            ['is_published' => true],
            null,
            'an operator note nobody outside the platform should read'
        );

        $screen = $this->merchantScreen($this->merchant('en'));

        $this->assertStringNotContainsString('an operator note nobody outside the platform should read', $screen,
            'A change-log note reached a merchant screen. platform_control_changes is the '
            . 'operator\'s audit record and J46 keeps the two surfaces separate.');

        $this->assertStringNotContainsString('Change history', $screen,
            'The merchant screen carries the operator\'s change-history card. Two surfaces means '
            . 'two surfaces.');
    }

    // ---------------------------------------------------------------------------------------------
    // the operator's surface
    // ---------------------------------------------------------------------------------------------

    /**
     * THE OPERATOR'S WRITE PATH WORKS AND LEAVES AN AUDIT ENTRY. That is `J46`'s one arrow.
     *
     * Driven through the real route, and the audit entry is read back from
     * `platform_control_changes` rather than inferred — the whole claim of this slice is that the
     * two surfaces are connected in exactly one direction.
     */
    #[Test]
    public function test_the_operator_writes_a_note_and_the_audit_record_says_so(): void
    {
        $operator = $this->operator();

        $this->actingAs($operator)->post('/platform/release-notes', [
            'action' => 'save',
            'title_en' => 'Bulk product import',
            'version_label' => 'December',
            'released_at' => '2026-12-01T09:00',
        ])->assertRedirect(route('platform.release_notes.index'))->assertSessionHas('success');

        $row = DB::table('platform_release_notes')->orderByDesc('id')->first();

        $this->assertNotNull($row, 'The operator\'s save stored nothing.');
        $this->assertSame('December', $row->version_label);
        $this->assertSame(0, (int) $row->is_published,
            'A new note was published by being saved. It is written first and published second, so '
            . 'a half-written note cannot reach every merchant the moment the operator tabs away.');

        $entries = PlatformChangeLog::forSubject(
            PlatformChangeLog::SUBJECT_RELEASE_NOTE,
            (string) $row->id
        );

        $this->assertNotEmpty($entries,
            'Writing a release note left no entry in the operator\'s audit record. J46 asks for '
            . 'both surfaces and the one connection between them is that every release-note write '
            . 'is audited.');

        $this->assertSame($operator->name, $entries->first()->actor_name,
            'The audit entry does not name the operator who wrote the note.');
    }

    /**
     * THE SNAPSHOT CARRIES THE STATE AND DELIBERATELY NOT THE PROSE.
     *
     * `platform_control_changes` is append-only and can never be corrected, so putting a release
     * note's full text in it — twice, in two languages — would make the audit table a second
     * uncorrectable copy of editorial copy. What an audit reader needs is "published on the 3rd,
     * Arabic still missing", and that is what is asserted here.
     */
    #[Test]
    public function test_the_audit_snapshot_records_the_state_and_not_the_wording(): void
    {
        $operator = $this->operator();

        $id = ReleaseNotes::save([
            'title_en' => 'A heading nobody should find in the audit table',
            'body_en' => 'A body nobody should find in the audit table',
        ], $operator);

        ReleaseNotes::publish((int) $id, $operator);

        $entries = PlatformChangeLog::forSubject(PlatformChangeLog::SUBJECT_RELEASE_NOTE, (string) $id);

        $this->assertGreaterThanOrEqual(2, $entries->count(),
            'Premise: both the write and the publish were recorded.');

        $encoded = $entries->map(static fn (PlatformControlChange $entry): string => json_encode([
            'before' => $entry->before,
            'after' => $entry->after,
        ], JSON_UNESCAPED_UNICODE))->implode(' ');

        $this->assertStringNotContainsString('A heading nobody should find', $encoded,
            'A release note\'s title is in the append-only audit table. It can never be corrected '
            . 'there, and the audit record is not a second copy of the editorial copy.');

        $this->assertStringNotContainsString('A body nobody should find', $encoded);

        $this->assertStringContainsString('has_english', $encoded,
            'The snapshot does not record WHICH languages a note has. "Published on the 3rd with '
            . 'the Arabic still missing" is exactly what an audit reader needs.');

        $published = $entries->first(
            static fn (PlatformControlChange $entry): bool
                => $entry->action === PlatformChangeLog::ACTION_PUBLISHED
        );

        $this->assertNotNull($published, 'The publish was not recorded as `published`.');
        $this->assertFalse($published->before['is_published']);
        $this->assertTrue($published->after['is_published']);
    }

    /** WITHDRAWING KEEPS THE ROW — `CTRL-004`'s shape, and there is no delete at all. */
    #[Test]
    public function test_withdrawing_keeps_the_note_and_there_is_no_delete_action(): void
    {
        $operator = $this->operator();
        $id = $this->note();

        $this->actingAs($operator)->post('/platform/release-notes', [
            'action' => 'withdraw',
            'id' => $id,
        ])->assertSessionHas('success');

        $row = DB::table('platform_release_notes')->where('id', $id)->first();

        $this->assertNotNull($row, 'Withdrawing deleted the note. CTRL-004: availability is not '
            . 'deletion, and what the platform told its merchants is the record asked for after.');
        $this->assertSame(0, (int) $row->is_published);
        $this->assertSame('Bulk product import', $row->title_en,
            'Withdrawing lost the wording, so the note cannot be published again.');

        $this->assertStringNotContainsString('No merchant reads it until', $this->merchantScreen($this->merchant('en')),
            'Premise: a withdrawn note is off the merchant screen.');

        /* NO DELETE ANYWHERE: the validator's own `in:` list is the enumeration, so a third action
           cannot be added without this assertion noticing. */
        $this->actingAs($operator)->post('/platform/release-notes', [
            'action' => 'destroy',
            'id' => $id,
        ])->assertSessionHasErrors('action');

        $this->assertSame(1, DB::table('platform_release_notes')->where('id', $id)->count());
    }

    /**
     * THE OPERATOR'S PROSE SURVIVES THE WRITE AND IS ESCAPED AT BOTH SINKS.
     *
     * The write route drops `xss` deliberately — `XSS` deletes `javascript` and `alert` from every
     * string it sees, so a note saying "we fixed the javascript error" would publish with a hole in
     * it. That makes Blade's `{{ }}` the control rather than a convenience, so a hostile title is
     * driven through the REAL route to BOTH real screens.
     */
    #[Test]
    public function test_a_hostile_title_survives_the_write_and_is_escaped_on_both_screens(): void
    {
        $operator = $this->operator();

        $hostile = 'We fixed the javascript alert <script>x</script> on checkout';

        $this->actingAs($operator)->post('/platform/release-notes', [
            'action' => 'save',
            'title_en' => $hostile,
        ])->assertSessionHas('success');

        $row = DB::table('platform_release_notes')->orderByDesc('id')->first();

        $this->assertSame($hostile, $row->title_en,
            'The stored title is not what the operator typed. The write route drops `xss` so that '
            . '"we fixed the javascript error" does not publish with the word deleted; if the '
            . 'stored value has changed, that exemption has been lost.');

        ReleaseNotes::publish((int) $row->id, $operator);

        foreach ([
            'the operator screen' => (string) $this->actingAs($operator)->get('/platform/release-notes')->getContent(),
            'the merchant screen' => $this->merchantScreen($this->merchant('en')),
        ] as $where => $html) {
            $this->assertStringContainsString('&lt;script&gt;', $html,
                $where . ' did not escape the operator\'s markup, so the prose exemption on the '
                . 'write route has no output encoding behind it.');

            $this->assertStringNotContainsString('<script>x</script>', $html,
                $where . ' printed raw operator markup.');
        }
    }

    // ---------------------------------------------------------------------------------------------
    // the gate -- called directly, because a middleware answers before a handler
    // ---------------------------------------------------------------------------------------------

    /**
     * THE HANDLER REFUSES A MERCHANT BY ITSELF, asserted by CALLING IT rather than over HTTP.
     *
     * CLAUDE.md: *"A HANDLER-LEVEL CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN HTTP
     * TEST. The middleware answers 403 and the handler is never reached, so the route returns 403
     * whether or not the handler checks anything"* — and a real gate was found admitting a
     * `Customer` typed `super admin` behind exactly that. So the handler is invoked directly, and
     * the refusal is keyed on its REASON (the 403 status carried by the exception) rather than on
     * the route's answer.
     */
    #[Test]
    public function test_the_handler_itself_refuses_a_merchant_and_admits_the_operator(): void
    {
        $controller = new \App\Http\Controllers\PlatformReleaseNotesController;

        $this->actingAs($this->merchant());

        try {
            $controller->index(request());
            $this->fail('PlatformReleaseNotesController::index() admitted a merchant when called '
                . 'directly. The route middleware would have refused them over HTTP, which is '
                . 'exactly why that test cannot see this.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $refusal) {
            $this->assertSame(403, $refusal->getStatusCode());
        }

        /* THE CONTROL: the operator reaches the same handler, so the refusal above is the gate and
           not the handler being broken for everybody. */
        $this->actingAs($this->operator());

        $view = $controller->index(request());

        $this->assertSame('platform.release_notes', $view->name());
    }

    /**
     * A `Customer` TYPED `super admin` IS STILL REFUSED, which is why `instanceof User` is FIRST.
     *
     * `UserPolicy::isOperator()` takes `$actor` untyped and reads `$actor->type`, and `customers`
     * HAS a `type` column with `'type'` in `Customer::$fillable`. CLAUDE.md records such a
     * principal reaching a real handler and disabling a plan.
     */
    #[Test]
    public function test_a_customer_typed_super_admin_is_refused_by_the_handler(): void
    {
        [, $store] = $this->makeTenant();

        $customer = \App\Models\Customer::create([
            'name' => 'Not an operator',
            'email' => 'nope-' . uniqid() . '@example.com',
            'password' => bcrypt('secret-password'),
            'store_id' => $store->id,
            'type' => 'super admin',
        ]);

        $this->assertSame('super admin', $customer->type,
            'Premise: the Customer really carries the operator type string, or this case proves '
            . 'nothing about the ordering of the instanceof test.');

        $this->actingAs($customer, 'customers');

        try {
            (new \App\Http\Controllers\PlatformReleaseNotesController)->index(request());
            $this->fail('A Customer typed `super admin` reached the operator release-notes screen.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $refusal) {
            $this->assertSame(403, $refusal->getStatusCode());
        }
    }

    // ---------------------------------------------------------------------------------------------
    // reachability and the single reader
    // ---------------------------------------------------------------------------------------------

    /**
     * EACH SCREEN IS LINKED FROM OUTSIDE ITS OWN FEATURE.
     *
     * The owner's standard, quoted by `DeliveredScreenReachabilityTest`: *"Backend code, an
     * unreachable screen, or a passing isolated test is not complete product delivery."* The gates
     * once reported `merchant.announcements` as a delivered screen that no file in the application
     * named — handler, view, service and tests all passing, and typing the uri the only way in.
     */
    #[Test]
    public function test_both_screens_are_linked_from_outside_their_own_feature(): void
    {
        $cases = [
            'platform.release_notes.index' => 'resources/views/superadmin/dashboard.blade.php',
            'merchant.release_notes' => 'resources/views/announcements/index.blade.php',
        ];

        foreach ($cases as $routeName => $entryPoint) {
            $source = (string) preg_replace(
                '/\{\{--.*?--\}\}/s',
                ' ',
                (string) file_get_contents(base_path($entryPoint))
            );

            $this->assertStringContainsString("route('" . $routeName . "')", $source,
                $entryPoint . ' does not link ' . $routeName . '. A screen nothing links to is a '
                . 'screen only somebody who already knows the URL can reach.');
        }
    }

    /**
     * EVERY FIRST-PARTY FILE THAT MAY REACH THE RELEASE-NOTE STORE, AND WHAT EACH MAY ASK IT.
     * =============================================================================================
     *
     * **THE SAME INVERSION `TargetedAnnouncementReachesOneReaderPerClientTest` NOW USES, AND FOR THE
     * SAME MEASURED REASON.** The previous form of this census searched `app/` ALONE for the literal
     * `platform_release_notes` or `ReleaseNotes::` — not `routes/`, not `resources/views/`, where
     * the announcement feature's third reader turned out to live. It would have caught a new QUERY
     * and not a new CALLER, and `ReleaseNotes::all()` is the caller that matters: it has no gate of
     * its own and it returns DRAFTS, so one call from a merchant-facing file publishes editorial
     * copy that was written and deliberately not published.
     *
     * CLAUDE.md's rule, which the old shape broke twice over: *"when a census hunts for something
     * dangerous, enumerate the SAFE SET instead"* — a dangerous-spellings list is always short by
     * the one nobody thought of.
     *
     * `PlatformReleaseNote` IS IN THE SYMBOL LIST ALTHOUGH NO SUCH CLASS EXISTS, and that is the
     * sharpest part of this set rather than padding. A conventional Eloquent model named
     * `PlatformReleaseNote` resolves to the table `platform_release_notes` BY CONVENTION, so it
     * would name neither the table literal nor `ReleaseNotes` — it would be a complete second
     * reader that every spelling-based census is blind to. Recognising the name a future model
     * would have is what makes the safe set safe.
     *
     * @var array<string, list<string>>
     */
    private const RELEASE_NOTE_SAFE_SET = [
        /* THE ONE READER. Its own docblock records why it is a `DB::table()` service. */
        'app/Support/Control/ReleaseNotes.php' => [
            'ReleaseNotes',
            'platform_release_notes',
        ],

        /* THE OPERATOR'S DOOR: writes, and `all()`, which returns drafts by design. */
        'app/Http/Controllers/PlatformReleaseNotesController.php' => [
            'ReleaseNotes',
            'ReleaseNotes::MAX_VERSION_LABEL',
            'ReleaseNotes::all',
            'ReleaseNotes::publish',
            'ReleaseNotes::save',
            'ReleaseNotes::withdraw',
        ],

        /* THE MERCHANT'S DOOR: `published()` and nothing else. */
        'app/Http/Controllers/MerchantReleaseNotesController.php' => [
            'ReleaseNotes',
            'ReleaseNotes::published',
        ],

        /*
         * THE MERCHANT'S SECOND DOOR, ADDED 2026-12-16 FOR `GAP-1045`: the Flutter admin app.
         *
         * `GAP-1045` recorded this surface as web-only — *"`routes/api.php`'s `admin` group is
         * untouched by that work"* — so an operator could publish what the product now does and
         * every app-only merchant would read nothing. `GET api/admin/merchant-release-notes` is the
         * door, and it is declared here with the SAME single entry point the web door has, which is
         * the whole reason this census exists: `J45` cost a commit because an audience was built
         * into one of three readers of its table and the other two leaked.
         *
         * `MERCHANT_FACING` below carries it too, so the `published()`-only property is asserted
         * for this door as well and not merely declared here.
         */
        'app/Http/Controllers/Api/MerchantReleaseNotesApiController.php' => [
            'ReleaseNotes',
            'ReleaseNotes::published',
        ],
    ];

    /** The names by which this store can be reached, including the one a future model would use. */
    private const RELEASE_NOTE_SYMBOLS = [
        'platform_release_notes',
        'PlatformReleaseNote',
        'ReleaseNotes',
    ];

    /** The only entry point a merchant-facing file may call: it excludes drafts. */
    private const MERCHANT_READABLE = ['ReleaseNotes::published'];

    /** The declared files that serve a MERCHANT — the panel screen and, since `GAP-1045`, the app. */
    private const MERCHANT_FACING = [
        'app/Http/Controllers/MerchantReleaseNotesController.php',
        'app/Http/Controllers/Api/MerchantReleaseNotesApiController.php',
    ];

    #[Test]
    public function test_only_declared_files_reach_the_release_note_store(): void
    {
        $found = $this->touchesFor(self::RELEASE_NOTE_SYMBOLS);

        /* REACHABILITY, because a scan that reads nothing reads exactly like a clean one. The
           reader itself must be in the answer or every absence below is vacuous. */
        $this->assertArrayHasKey('app/Support/Control/ReleaseNotes.php', $found,
            'The scan did not even find the reader class, so it is not reading the tree.');

        $declared = array_keys(self::RELEASE_NOTE_SAFE_SET);
        sort($declared);
        $reached = array_keys($found);
        sort($reached);

        $this->assertSame($declared, $reached,
            'The files that reach the release-note store are not the files declared to. BOTH '
            . 'directions are a finding: an undeclared file is a second reader -- which is what '
            . 'J45 cost a commit, an audience built into one of three readers of its table -- and a '
            . 'declared file that no longer touches the store is a licence left behind.');
    }

    #[Test]
    public function test_each_declared_file_only_asks_the_release_note_store_what_it_is_declared_to(): void
    {
        $found = $this->touchesFor(self::RELEASE_NOTE_SYMBOLS);

        foreach (self::RELEASE_NOTE_SAFE_SET as $file => $declared) {
            $this->assertSame($declared, $found[$file] ?? [],
                $file . ' names something of the release-note store it is not declared to name. '
                . 'This is the half a spelling census cannot see: a NEW CALLER inside an existing '
                . 'file. `ReleaseNotes::all()` returns DRAFTS and has no gate of its own.');
        }
    }

    /**
     * AND THE MERCHANT'S DOOR MAY ONLY ASK FOR THE PUBLISHED ONES.
     *
     * The file list above would admit `ReleaseNotes::all()` in the merchant controller as long as
     * somebody added it to the map. This asserts the PROPERTY instead: editorial copy that was
     * written and deliberately not published must not reach a merchant, which is the `J46` reading
     * the whole second store exists for.
     */
    #[Test]
    public function test_the_merchant_door_only_asks_for_published_notes(): void
    {
        $found = $this->touchesFor(self::RELEASE_NOTE_SYMBOLS);

        /* NOT AN EMPTY LOOP, and the list is a subset of the safe set -- see the sibling case in
           `TargetedAnnouncementReachesOneReaderPerClientTest` for the reason. */
        $this->assertNotSame([], self::MERCHANT_FACING, 'premise: there are merchant-facing files.');

        $this->assertSame([], array_values(array_diff(self::MERCHANT_FACING, array_keys(self::RELEASE_NOTE_SAFE_SET))),
            'A merchant-facing file is not in the safe set, so this case would judge a file the '
            . 'first one never saw.');

        foreach (self::MERCHANT_FACING as $file) {
            $this->assertArrayHasKey($file, $found, 'premise: ' . $file . ' still reaches the store.');

            $calls = array_values(array_filter(
                $found[$file],
                static fn (string $token): bool => str_contains($token, '::')
            ));

            $this->assertNotSame([], $calls,
                'premise: ' . $file . ' calls something, or the filter below is vacuous.');

            $this->assertSame([], array_values(array_diff($calls, self::MERCHANT_READABLE)),
                $file . ' is merchant-facing and asks the release-note store something other than '
                . '`published()`. `all()` returns drafts -- copy written and deliberately not '
                . 'published -- and carries no gate of its own.');
        }
    }

    /**
     * EVERY PUBLIC WAY INTO THE READER IS CLASSIFIED, so a new entry point cannot arrive unread.
     *
     * The name-based scan sees names and not semantics inside an already-declared file; a new PUBLIC
     * METHOD is a new way in, and it is red here until somebody says whether a merchant may call it.
     * Both directions, so a classified method that no longer exists fails too — a safe list naming
     * nothing cannot refuse anything, and two empty arrays satisfy any set comparison.
     */
    #[Test]
    public function test_every_public_entry_point_into_the_release_note_reader_is_classified(): void
    {
        $operatorOnly = [
            'ReleaseNotes::all',
            'ReleaseNotes::save',
            'ReleaseNotes::publish',
            'ReleaseNotes::withdraw',
        ];

        $public = [];

        foreach ((new \ReflectionClass(ReleaseNotes::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() === ReleaseNotes::class) {
                $public[] = 'ReleaseNotes::' . $method->getName();
            }
        }

        sort($public);
        $classified = array_merge(self::MERCHANT_READABLE, $operatorOnly);
        sort($classified);

        $this->assertNotSame([], $public, 'premise: reflection found no public methods at all.');

        $this->assertSame($classified, $public,
            'The public entry points into ReleaseNotes are not the ones classified here. A NEW one '
            . 'is a new way into the store: say whether a merchant may call it rather than leaving '
            . 'the question to whoever calls it first.');
    }

    /** AND THE AUDIT TABLE'S GUARD IS UNTOUCHED, so the operator half of `J46` still holds. */
    #[Test]
    public function test_the_operator_audit_record_still_refuses_an_update(): void
    {
        $entry = PlatformChangeLog::record(
            PlatformChangeLog::SUBJECT_RELEASE_NOTE,
            '1',
            PlatformChangeLog::ACTION_DEFINED,
            null,
            ['is_published' => false]
        );

        $this->assertNotNull($entry, 'Premise: the new subject type is writable.');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('append-only');

        $entry->note = 'rewritten';
        $entry->save();
    }
}
