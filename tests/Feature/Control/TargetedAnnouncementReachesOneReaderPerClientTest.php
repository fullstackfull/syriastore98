<?php

namespace Tests\Feature\Control;

use App\Models\Customer;
use App\Models\PlatformMaintenanceAnnouncement;
use App\Models\PlatformPilotGroupMember;
use App\Models\Store;
use App\Models\User;
use App\Support\Control\AnnouncementAudience;
use App\Support\Help\MerchantAnnouncements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `J45`'s AUDIENCE HAS THREE READERS, NOT ONE, AND THE OTHER TWO WERE FOUND BY READING.
 * =================================================================================================
 *
 * `J45` says *"Preserve tenant boundaries"*. The targeting was built into
 * `App\Support\Control\MaintenanceAnnouncements::live()`, which is the in-panel BANNER — and
 * `platform_maintenance_announcements` has **three** merchant-facing readers, which the banner's own
 * file does not mention:
 *
 *   1. `MaintenanceAnnouncements::live()`      — the transient banner on every panel page
 *   2. `MerchantAnnouncements::feed()`         — the merchant's durable list at `/announcements`
 *   3. the same `feed()` through `GET api/admin/announcements` — **the shipped Flutter admin app**
 *
 * `MerchantAnnouncements` is a SEPARATE class in a separate namespace, delivered by `SUPPORT-002`
 * as *"the second reader of `CTRL-003`'s"* store — and it held its own `DB::table()` query with no
 * audience predicate. So adding targeting to the banner alone left a notice aimed at one store
 * reaching every merchant on the platform through two other doors, one of them a shipped client.
 *
 * **THIS IS THE DEFECT CLASS CLAUDE.md NAMES AND IT ARRIVED IN MY OWN CHANGE.** *"Before writing a
 * claim about what a change does, list EVERY call site (`grep -rn 'functionName('`) and read how
 * each uses the result."* The leak was found that way rather than by a reviewer, and the
 * containment is a SHARED predicate rather than a second copy of the rule:
 * `AnnouncementAudience::readerContext()` is the one answer both classes ask for, which is the same
 * rule CLAUDE.md states for the storefront — *"the storefront's shared predicate is
 * `ApiController::resolveStoreCustomer()` — reuse it rather than copying the check"*.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY EACH CLIENT NEEDS ITS OWN CASE RATHER THAN ONE TEST OF THE RESOLVER.
 *
 * A resolver test proves the predicate. It cannot prove that a given door CALLS the predicate, and
 * the whole defect here was a door that did not. Each of the three doors is driven as its own
 * principal — a session for two of them and a real Sanctum token for the app — and each negative
 * case is paired with a positive control through the SAME door, so "merchant B saw nothing" can
 * never be satisfied by a door that shows nobody anything.
 *
 * AND THE APP'S DOOR NEEDS A `User` TOKEN SPECIFICALLY. `custom.auth` logs a token's owner into
 * whichever guard matches the TOKENABLE CLASS, so a `Customer` token leaves `auth('web')` null and
 * takes the handler's refusal branch — which would make an audience assertion pass for a reason that
 * has nothing to do with the audience. CLAUDE.md: *"A customer-token probe cannot test the trap."*
 */
class TargetedAnnouncementReachesOneReaderPerClientTest extends SecurityTestCase
{
    use RefreshDatabase;
    use \Tests\Support\ScansDeclaredStoreReaders;

    private bool $idsBurned = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /**
     * A merchant and a store whose ids collide with nothing.
     *
     * @return array{0: User, 1: Store}
     */
    private function aTenantWhoseIds(): array
    {
        if (! $this->idsBurned) {
            $this->idsBurned = true;
            $this->makeTenant();
            $this->makeMerchant();
        }

        [$merchant, $store] = $this->makeTenant();

        /* `current_store` EXPLICITLY, because `getCurrentStore()` is what resolves the reader's
           axes and a merchant whose column is unset resolves none -- which would make every
           audience assertion here pass by the subject never reaching the rule. CLAUDE.md names
           that as the third way a test passes for the wrong reason. */
        $merchant->current_store = $store->id;
        $merchant->save();
        (new User)->flushCache();

        $this->assertGreaterThan(1, (int) $store->id, 'Premise: the store under test is not store 1.');
        $this->assertNotSame((int) $merchant->id, (int) $store->id, 'Premise: store id != owner id.');

        Cache::forget('admin_details');

        return [User::find($merchant->id), $store];
    }

    /**
     * A REAL BEARER TOKEN, not `Sanctum::actingAs()`.
     *
     * `Sanctum::actingAs()` installs a fake principal on the `sanctum` guard and never runs
     * `custom.auth` -- which is the middleware under test here, because it is what decides WHICH
     * guard the token's owner lands in. Measured: with `actingAs` the route answered **401**, so a
     * test written that way would have proved nothing about either the audience or the guard.
     */
    private function asTheApp(\Illuminate\Database\Eloquent\Model $principal): self
    {
        return $this->withHeader('Accept', 'application/json')
            ->withHeader('Authorization', 'Bearer ' . $principal->createToken('app')->plainTextToken);
    }

    private function announcement(array $attributes = []): PlatformMaintenanceAnnouncement
    {
        return PlatformMaintenanceAnnouncement::create(array_merge([
            'title_en' => 'Scheduled maintenance tonight',
            'title_ar' => 'صيانة مجدولة الليلة',
            'body_en' => 'Checkout will be unavailable for twenty minutes.',
            'severity' => PlatformMaintenanceAnnouncement::SEVERITY_NOTICE,
            'is_published' => true,
            'starts_at' => null,
            'ends_at' => null,
        ], $attributes));
    }

    // ---------------------------------------------------------------------------------------------
    // door 2: the merchant's durable list in the panel
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_durable_panel_list_shows_a_targeted_announcement_to_its_store_only(): void
    {
        [$mine, $myStore] = $this->aTenantWhoseIds();
        [$theirs] = $this->aTenantWhoseIds();

        $this->announcement([
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $myStore->id,
        ]);

        $forMe = (string) $this->actingAs($mine)->get(route('merchant.announcements'))->getContent();
        $forThem = (string) $this->actingAs($theirs)->get(route('merchant.announcements'))->getContent();

        $this->assertStringContainsString('Scheduled maintenance tonight', $forMe,
            'The durable list did not show a store-targeted announcement to the store it names, so '
            . 'the absence assertion below would be vacuous.');

        $this->assertStringNotContainsString('Scheduled maintenance tonight', $forThem,
            'The merchant\'s durable list at /announcements showed another tenant\'s targeted '
            . 'announcement. MerchantAnnouncements is a SECOND reader of CTRL-003\'s table and must '
            . 'ask the same audience question the banner asks.');
    }

    /**
     * AND THE ENDED ONES TOO, because `feed()` keeps showing those and `live()` does not.
     *
     * The durable list exists precisely so a merchant who was away during the window can still read
     * what the platform said. A predicate applied only to the live rows would leak exactly the rows
     * this surface was built for.
     */
    #[Test]
    public function test_an_ended_targeted_announcement_is_still_confined_to_its_store(): void
    {
        [$mine, $myStore] = $this->aTenantWhoseIds();
        [$theirs] = $this->aTenantWhoseIds();

        $this->announcement([
            'title_en' => 'Last night we replaced a disk',
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $myStore->id,
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDay(),
        ]);

        $forMe = (string) $this->actingAs($mine)->get(route('merchant.announcements'))->getContent();
        $forThem = (string) $this->actingAs($theirs)->get(route('merchant.announcements'))->getContent();

        $this->assertStringContainsString('Last night we replaced a disk', $forMe,
            'Premise: an ENDED announcement still reaches its own store through the durable list. '
            . 'That is the whole reason the list exists beside the banner.');

        $this->assertStringNotContainsString('Last night we replaced a disk', $forThem,
            'An ENDED targeted announcement reached another tenant. A predicate applied only to '
            . 'the live rows leaks precisely the rows this surface was built for.');
    }

    // ---------------------------------------------------------------------------------------------
    // door 3: the shipped Flutter admin app
    // ---------------------------------------------------------------------------------------------

    /**
     * THE APP'S ENDPOINT IS DRIVEN WITH A REAL `User` TOKEN, not with a session.
     *
     * `custom.auth` resolves a Sanctum token and logs its owner into the guard matching the tokenable
     * class. A `Customer` token leaves `auth('web')` null and the handler refuses, which would make
     * an audience assertion pass for the wrong reason entirely.
     */
    private function appFeed(User $merchant): array
    {
        $response = $this->asTheApp($merchant)->getJson('/api/admin/announcements');

        $response->assertOk();

        return (array) ($response->json('data.announcements') ?? []);
    }

    #[Test]
    public function test_the_flutter_endpoint_shows_a_targeted_announcement_to_its_store_only(): void
    {
        [$mine, $myStore] = $this->aTenantWhoseIds();
        [$theirs] = $this->aTenantWhoseIds();

        $this->announcement([
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $myStore->id,
        ]);

        $titles = static fn (array $feed): array => array_column($feed, 'title');

        $this->assertContains('Scheduled maintenance tonight', $titles($this->appFeed($mine)),
            'The app endpoint did not serve a store-targeted announcement to the store it names, '
            . 'so the absence below would be vacuous.');

        $this->assertNotContains('Scheduled maintenance tonight', $titles($this->appFeed($theirs)),
            'GET api/admin/announcements served another tenant\'s targeted announcement to the '
            . 'shipped Flutter admin app. That is the third reader of CTRL-003\'s table and the '
            . 'one no panel test can see.');
    }

    /**
     * `J47` ON THE APP'S DOOR: the payload carries no audience key at all.
     *
     * The panel banner was asserted clean in `MaintenanceAnnouncementAudienceTest`; a JSON payload
     * is a different sink with a different failure — a key added "for the app to filter on" would
     * put the group slug on a merchant's device. Asserted over the ENCODED response rather than over
     * the array, so a nested key cannot hide from `array_keys()`.
     */
    #[Test]
    public function test_the_flutter_payload_carries_no_audience_at_all(): void
    {
        [$mine, $myStore] = $this->aTenantWhoseIds();

        PlatformPilotGroupMember::create([
            'pilot_group' => 'zq-internal-ring-7',
            'store_id' => $myStore->id,
            'added_by' => null,
        ]);

        $this->announcement([
            'audience_type' => AnnouncementAudience::PILOT_GROUP,
            'audience_key' => 'zq-internal-ring-7',
        ]);

        $response = $this->asTheApp($mine)->getJson('/api/admin/announcements');

        $response->assertOk();

        $body = (string) $response->getContent();

        $this->assertStringContainsString('Scheduled maintenance tonight', $body,
            'Premise: the pilot-targeted announcement reached this merchant\'s app, or the '
            . 'absences below are vacuous.');

        $this->assertStringNotContainsString('zq-internal-ring-7', $body,
            'The pilot group slug was serialised into the Flutter app\'s response. J47 keeps '
            . 'internal pilot membership private, and a JSON key is a different sink from a view.');

        $this->assertStringNotContainsString('audience', $body,
            'The app payload carries an "audience" key. Nothing on a merchant\'s device needs to '
            . 'know how an announcement was targeted, and a key added "for the app to filter on" '
            . 'is how the targeting leaves the platform.');
    }

    /**
     * A SHOPPER'S TOKEN STILL CANNOT READ THE FEED, so the audience work changed no door's gate.
     *
     * The premise this whole file rests on is that `auth('web')` is what each door reads. If a
     * `Customer` token were ever admitted, the audience would be resolved for a principal with no
     * store and the feed would silently narrow to platform-wide — a change in behaviour that would
     * look like working targeting.
     */
    #[Test]
    public function test_a_shopper_token_is_still_refused_by_the_app_endpoint(): void
    {
        [, $store] = $this->aTenantWhoseIds();

        $this->announcement();

        $customer = Customer::create([
            'name' => 'A shopper',
            'email' => 'shopper-' . uniqid() . '@example.com',
            'password' => bcrypt('secret-password'),
            'store_id' => $store->id,
            'type' => 'customer',
        ]);

        $response = $this->asTheApp($customer)->getJson('/api/admin/announcements');

        /* HTTP 200 WITH `status: 0`, NOT 401, and that is deliberate rather than sloppy: CLAUDE.md
           records that the shipped Flutter app forces a logout on ANY 401, so a new 401 on a path a
           client calls is a user-visible regression. */
        $response->assertOk();

        $this->assertSame(0, $response->json('status'),
            'A shopper\'s Sanctum token was admitted to the merchant announcement feed. '
            . 'custom.auth is not an audience check -- it logs a token\'s owner into the guard '
            . 'matching the tokenable class.');
    }

    // ---------------------------------------------------------------------------------------------
    // the window the audience is filtered INSIDE, which the fix created
    // ---------------------------------------------------------------------------------------------

    /**
     * THE SQL `LIMIT` RAN BEFORE THE AUDIENCE PREDICATE, SO OTHER TENANTS' NOTICES HID THIS ONE.
     * =============================================================================================
     *
     * Both consequences this case and the next one measure are NEW WITH THE FIX ABOVE: before it
     * nothing was filtered, so a truncated window could not drop anybody's row, and a row count
     * could not depend on another tenant's notices. The containment introduced its own leak channel,
     * which is the shape CLAUDE.md records as *"a fix that moves a read ... can remove an
     * accidental safety"* — here it removed an accidental COMPLETENESS.
     *
     * `rows()` asked the database for `limit($limit)` rows ordered by `id DESC` and `resolve()` then
     * dropped the ones this reader is not the audience for. Filtering an ALREADY-TRUNCATED window
     * means the merchant's own announcement is invisible as soon as `MAX_LIMIT` newer rows aimed at
     * anybody else exist — and `MerchantAnnouncementController::index()` calls `feed($locale)` with
     * exactly that default, so the merchant's durable list is the surface that loses rows first.
     *
     * AND THE ENDED ONES ARE THE ROWS THAT GO FIRST, which is the whole reason the list exists
     * beside the banner (`MerchantAnnouncements`' own docblock): they are the OLDEST rows this
     * surface serves, so they sit at the bottom of a window measured newest-first. A merchant who
     * was away during their own outage is told nothing by the one surface built to tell them.
     *
     * THE MERCHANT IS TOLD NOTHING ABOUT IT EITHER, which is why this is a case rather than a note:
     * the list simply ends, with no marker and no count, so neither the merchant nor the operator
     * can tell a suppressed announcement from one that was never written.
     */
    #[Test]
    public function test_a_hundred_other_tenants_notices_do_not_hide_a_merchants_own(): void
    {
        [$mine, $myStore] = $this->aTenantWhoseIds();
        [, $theirStore] = $this->aTenantWhoseIds();

        /* WRITTEN FIRST, so every row below is strictly newer and this one is pushed out of a
           window ordered by `id DESC`. An ENDED window as well, for the reason the docblock
           gives: those are the rows this surface exists for and the first ones a window drops. */
        $this->announcement([
            'title_en' => 'Your store was migrated last night',
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $myStore->id,
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDay(),
        ]);

        /*
         * EXACTLY ONE PAGE OF NEWER ROWS FOR SOMEBODY ELSE, NAMED RATHER THAN WRITTEN OUT.
         *
         * It was the literal `100` under this comment, which is the duplicated-figure hazard
         * CLAUDE.md records: raise the constant and the case silently stops measuring the window it
         * says it measures, because the merchant's own row stays on the FIRST page and the scan never
         * has to continue past a page the audience emptied. One fewer than a full page and the case
         * would pass against the unfixed code and prove nothing.
         *
         * THE NUMBER THAT MATTERS IS THE PAGE SIZE, and `MAX_LIMIT` is it: `MerchantAnnouncements`'
         * private `PAGE` is `self::MAX_LIMIT`. It was also what the DOORS asked for until the page
         * size became `SCREENFUL`, so this comment used to be able to mean either; it means the page.
         */
        for ($i = 0; $i < MerchantAnnouncements::MAX_LIMIT; $i++) {
            $this->announcement([
                'title_en' => 'Not for you ' . $i,
                'audience_type' => AnnouncementAudience::STORE,
                'audience_key' => (string) $theirStore->id,
            ]);
        }

        $panel = (string) $this->actingAs($mine)->get(route('merchant.announcements'))->getContent();

        $this->assertStringNotContainsString('Not for you', $panel,
            'Premise: the other tenant\'s hundred announcements are confined to their own store, '
            . 'or this case is measuring the audience predicate rather than the window.');

        $this->assertStringContainsString('Your store was migrated last night', $panel,
            'A hundred newer announcements aimed at ANOTHER store pushed this merchant\'s own out '
            . 'of the durable list. The audience predicate runs after the SQL LIMIT, so the window '
            . 'is a hundred of the platform\'s newest rows rather than a hundred of this '
            . 'merchant\'s -- and the merchant is told nothing about the ones that were dropped.');

        $this->assertContains('Your store was migrated last night',
            array_column($this->appFeed($mine), 'title'),
            'The same suppression through the shipped Flutter app, which calls the same reader '
            . 'with the same default page size.');
    }

    /**
     * AND THE ROW COUNT WAS AN ENUMERATION CHANNEL: `N` MINUS THE ROWS SERVED COUNTED THEIRS.
     * =============================================================================================
     *
     * `limit` is caller-supplied — `Api\MerchantHelpController::limit()` parses it and `rows()`
     * clamped it to 1..100 — and it was applied in SQL BEFORE the audience filter. So for each `N`
     * the caller learnt `N - count(announcements)`: the number of the globally-newest published
     * announcements that are not theirs, and by walking `N` upwards, each one's recency POSITION.
     * Not their content, their axis or their key — but the existence, the count and the ordering of
     * other tenants' targeted notices, which is the inference `J47` is about:
     * `ReleaseNotes`' own docblock argues that a publication channel reaching some merchants and
     * not others is itself the disclosure.
     *
     * AFTER THE FIX THE ONLY NUMBER A CALLER CAN READ OFF IS THEIR OWN TOTAL: asking for `N`
     * serves `min(N, mine)`, which is monotone and saturates at a figure that is the reader's own.
     * That is asserted as the EQUALITY below rather than as "more than zero", because a count that
     * is merely non-empty is still a channel.
     *
     * DRIVEN THROUGH THE APP'S DOOR, because that is the only one of the three that takes a page
     * size at all.
     */
    #[Test]
    public function test_the_served_row_count_does_not_count_another_tenants_notices(): void
    {
        [$mine, $myStore] = $this->aTenantWhoseIds();
        [, $theirStore] = $this->aTenantWhoseIds();

        foreach (['Mine A', 'Mine B'] as $title) {
            $this->announcement([
                'title_en' => $title,
                'audience_type' => AnnouncementAudience::STORE,
                'audience_key' => (string) $myStore->id,
            ]);
        }

        /* THREE NEWER ROWS FOR SOMEBODY ELSE, so the three globally-newest published announcements
           are not this merchant's and a window of 1, 2 or 3 holds none of theirs. */
        for ($i = 0; $i < 3; $i++) {
            $this->announcement([
                'title_en' => 'Theirs ' . $i,
                'audience_type' => AnnouncementAudience::STORE,
                'audience_key' => (string) $theirStore->id,
            ]);
        }

        $token = $this->asTheApp($mine);

        foreach ([1 => 1, 2 => 2, 3 => 2, 7 => 2] as $asked => $served) {
            $response = $token->getJson('/api/admin/announcements?limit=' . $asked);

            $response->assertOk();

            $this->assertCount($served, (array) $response->json('data.announcements'),
                'Asking for ' . $asked . ' announcements served a number that depends on how many '
                . 'of the platform\'s newest notices belong to ANOTHER tenant. `N` minus the rows '
                . 'served counted them, and walking `N` upwards gave their recency positions. A '
                . 'caller may only ever read min(N, their own total) -- here ' . $served . '.');
        }
    }

    // ---------------------------------------------------------------------------------------------
    // the predicate is shared, not copied
    // ---------------------------------------------------------------------------------------------

    /**
     * BOTH READERS GO THROUGH ONE PREDICATE, asserted in the source so a third door cannot copy it.
     *
     * This is the half a behavioural test cannot cover: two classes that each compute the audience
     * correctly today will drift, and the drift shows up as one client disagreeing with another
     * about what was announced — which is exactly what `SUPPORT-002` built a single reader to
     * prevent in the first place.
     */
    #[Test]
    public function test_both_readers_call_the_shared_predicate_rather_than_their_own_copy(): void
    {
        $readers = [
            'app/Support/Control/MaintenanceAnnouncements.php',
            'app/Support/Help/MerchantAnnouncements.php',
        ];

        foreach ($readers as $reader) {
            $source = $this->sourceWithoutComments(base_path($reader));

            $this->assertStringContainsString('AnnouncementAudience::readerContext(', $source,
                $reader . ' does not call the shared reader predicate. Two copies of the audience '
                . 'rule drift, and the drift is one client disagreeing with another about what the '
                . 'platform announced.');

            $this->assertStringContainsString('AnnouncementAudience::reaches(', $source,
                $reader . ' does not call the shared audience match.');
        }
    }

    // ---------------------------------------------------------------------------------------------
    // the safe set: who may reach the store at all, and what each of them may ask it
    // ---------------------------------------------------------------------------------------------

    /**
     * EVERY FIRST-PARTY FILE THAT MAY REACH THE ANNOUNCEMENT STORE, AND WHAT EACH MAY ASK IT.
     * =============================================================================================
     *
     * **THIS REPLACES A DANGEROUS-SPELLINGS CENSUS WHOSE BLIND SPOT WAS ALREADY OCCUPIED.** The
     * previous form searched `app/` and `routes/` for the literal `platform_maintenance_announcements`
     * or `PlatformMaintenanceAnnouncement::`, so it would catch a new QUERY and not a new CALLER —
     * and the caller is the shape that leaks the audience. Three measured holes, 2026-12-02:
     *
     *   - `resources/views/` was not scanned and the BANNER READER LIVES THERE
     *     (`components/ss/maintenance-notice.blade.php` calls `MaintenanceAnnouncements::live()` in
     *     `@php`). It is one of the three doors this file's own docblock enumerates, and it was
     *     invisible to the test that claimed the list of three was complete.
     *   - a caller of `MaintenanceAnnouncements::all()` was invisible, which is the WORST case:
     *     `all()` has no gate, returns DRAFTS, and returns `audience_type`, `audience_key` and
     *     `audience_is_recognised`. One new caller is a `J45` and a `J47` breach in a single call,
     *     and the calling file need never name the table or the model.
     *   - `PlatformMaintenanceAnnouncement::class` matched while `(new PlatformMaintenanceAnnouncement)`,
     *     an injected instance and a relationship traversal did not.
     *
     * So the question is inverted, which is CLAUDE.md's rule: *"when a census hunts for something
     * dangerous, enumerate the SAFE SET instead"* — a list of dangerous spellings is always short by
     * the one nobody thought of. `Tests\Support\ScansDeclaredStoreReaders` recognises a file by ANY
     * word-boundary mention of ANY name that reaches the store, in its code with comments stripped,
     * across all three first-party trees. The map below is the safe set, measured rather than
     * guessed, and `touchesFor()`'s docblock states what it still cannot see.
     *
     * ONE SCANNER, SHARED WITH `ReleaseNotesSurfaceTest`, because a second copy of a scan is the
     * hazard CLAUDE.md records for a second copy of a brace walk — *"the second copy was wrong AND
     * passing"*.
     *
     * @var array<string, list<string>>
     */
    private const ANNOUNCEMENT_SAFE_SET = [
        /* THE MODEL IS THE STORE'S DEFINITION. It names itself and nothing else. */
        'app/Models/PlatformMaintenanceAnnouncement.php' => [
            'PlatformMaintenanceAnnouncement',
        ],

        /* READER 1 OF 2: the transient banner's resolver, and `CTRL-003`'s write path. */
        'app/Support/Control/MaintenanceAnnouncements.php' => [
            'MaintenanceAnnouncements',
            'PlatformMaintenanceAnnouncement',
            'PlatformMaintenanceAnnouncement::SEVERITIES',
            'PlatformMaintenanceAnnouncement::SEVERITY_NOTICE',
            'PlatformMaintenanceAnnouncement::SEVERITY_URGENT',
            'PlatformMaintenanceAnnouncement::create',
            'PlatformMaintenanceAnnouncement::query',
            'platform_maintenance_announcements',
        ],

        /* READER 2 OF 2: `SUPPORT-002`'s, serving the panel list AND the shipped Flutter app. */
        'app/Support/Help/MerchantAnnouncements.php' => [
            'MerchantAnnouncements',
            'platform_maintenance_announcements',
        ],

        /* THE OPERATOR'S OWN DOOR, which reads every audience BY DESIGN: they wrote the
           announcements, and `PlatformMaintenanceController`'s docblock records why it resolves no
           store at all (`getCurrentStore()` answers a hardcoded 1 for a `super admin`). */
        'app/Http/Controllers/PlatformMaintenanceController.php' => [
            'MaintenanceAnnouncements',
            'MaintenanceAnnouncements::all',
            /* `J45`'s FREEZE, 2026-12-06. Two BOOLEAN questions asked before a save: has this
               announcement ever been published, and would this save change who it reaches. They
               return no announcement text and no audience, so neither widens what this door
               already reads -- and this door is the operator's own. */
            'MaintenanceAnnouncements::audienceIsFrozen',
            'MaintenanceAnnouncements::audienceWouldChange',
            'MaintenanceAnnouncements::publish',
            'MaintenanceAnnouncements::save',
            'MaintenanceAnnouncements::withdraw',
            'PlatformMaintenanceAnnouncement',
            'PlatformMaintenanceAnnouncement::SEVERITIES',
        ],

        /* THE THREE MERCHANT DOORS. Each may ask ONE question and it is the filtered one. */
        'app/Http/Controllers/MerchantAnnouncementController.php' => [
            'MerchantAnnouncements',
            'MerchantAnnouncements::feed',
        ],
        'app/Http/Controllers/Api/MerchantHelpController.php' => [
            'MerchantAnnouncements',
            'MerchantAnnouncements::feed',
        ],
        'resources/views/components/ss/maintenance-notice.blade.php' => [
            'MaintenanceAnnouncements',
            'MaintenanceAnnouncements::live',
        ],
    ];

    /** The names by which this store can be reached. Recognition is on these, not on a call shape. */
    private const ANNOUNCEMENT_SYMBOLS = [
        'platform_maintenance_announcements',
        'PlatformMaintenanceAnnouncement',
        'MaintenanceAnnouncements',
        'MerchantAnnouncements',
    ];

    /**
     * THE ENTRY POINTS THAT APPLY THE AUDIENCE PREDICATE. Everything else is operator-only.
     *
     * `J45` and `J47` in one list. A merchant-facing file may call ONLY these, because every other
     * public way into either reader returns rows nobody filtered — `all()` returns drafts and the
     * audience columns themselves.
     *
     * @var array<int, string>
     */
    private const AUDIENCE_FILTERED = [
        'MaintenanceAnnouncements::live',
        'MerchantAnnouncements::live',
        'MerchantAnnouncements::feed',
    ];

    /** The declared files that serve a MERCHANT, as opposed to the operator or the store itself. */
    private const MERCHANT_FACING = [
        'app/Http/Controllers/MerchantAnnouncementController.php',
        'app/Http/Controllers/Api/MerchantHelpController.php',
        'resources/views/components/ss/maintenance-notice.blade.php',
    ];

    #[Test]
    public function test_only_declared_files_reach_the_announcement_store(): void
    {
        $found = $this->touchesFor(self::ANNOUNCEMENT_SYMBOLS);

        /* REACHABILITY FIRST. CLAUDE.md: a census needs an assertion that a rename cannot make pass
           vacuously -- and the specific thing this one was blind to is a Blade reader, so the
           premise names it. A scan that found `app/` and silently skipped `resources/views` would
           otherwise read exactly like a scan that looked and found nothing. */
        $this->assertArrayHasKey('resources/views/components/ss/maintenance-notice.blade.php', $found,
            'The scan did not see the banner component, which calls MaintenanceAnnouncements::live() '
            . 'inside @php. Either resources/views is no longer scanned or Blade comments are being '
            . 'stripped too eagerly, and in both cases every absence below is vacuous.');

        /* SORTED ON BOTH SIDES, so the map above can stay in the order a READER wants -- the store,
           then the two readers, then the doors -- rather than in the order a directory walk
           happens to produce. The claim is about the SET. */
        $declared = array_keys(self::ANNOUNCEMENT_SAFE_SET);
        sort($declared);
        $reached = array_keys($found);
        sort($reached);

        $this->assertSame(
            $declared,
            $reached,
            'The files that reach the announcement store are not the files declared to. BOTH '
            . 'directions are a finding: an undeclared file is a reader nobody has asked the '
            . 'audience question of -- a targeted announcement reaching the whole platform -- and a '
            . 'declared file that no longer touches the store is a licence left behind by a reader '
            . 'that moved. Declare it AND give it the predicate; never the list alone.'
        );
    }

    #[Test]
    public function test_each_declared_file_only_asks_what_it_is_declared_to_ask(): void
    {
        $found = $this->touchesFor(self::ANNOUNCEMENT_SYMBOLS);

        foreach (self::ANNOUNCEMENT_SAFE_SET as $file => $declared) {
            $this->assertSame($declared, $found[$file] ?? [],
                $file . ' names something of the announcement store that it is not declared to '
                . 'name. This is the half the old census could not see: a NEW CALLER inside an '
                . 'existing file. `MaintenanceAnnouncements::all()` returns drafts and the audience '
                . 'columns with no gate of its own, so one call added to a merchant-facing file is '
                . 'a J45 and a J47 breach at once.');
        }
    }

    /**
     * AND A MERCHANT-FACING FILE MAY ONLY ASK THE QUESTION THAT FILTERS THE AUDIENCE.
     *
     * The list-of-files assertions above would admit `MaintenanceAnnouncements::all()` in a merchant
     * controller as long as somebody wrote it into the map. This is the property, not the list: the
     * three doors a merchant reaches may call `live()` or `feed()` and nothing else.
     */
    #[Test]
    public function test_a_merchant_facing_file_only_calls_an_audience_filtered_entry_point(): void
    {
        $found = $this->touchesFor(self::ANNOUNCEMENT_SYMBOLS);

        /* AN EMPTY LIST WOULD MAKE THE LOOP BELOW PASS WITHOUT MEASURING ANYTHING, which is
           CLAUDE.md's *"an exemption so broad it excuses every case"* arriving as a `foreach` over
           nothing. Both halves: the list is not empty, and every file in it is one the safe set
           above declares -- a merchant-facing file that is not declared at all would be caught by
           the first case in this section, not here. */
        $this->assertNotSame([], self::MERCHANT_FACING, 'premise: there are merchant-facing files.');

        $this->assertSame([], array_values(array_diff(self::MERCHANT_FACING, array_keys(self::ANNOUNCEMENT_SAFE_SET))),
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

            $this->assertSame([], array_values(array_diff($calls, self::AUDIENCE_FILTERED)),
                $file . ' is merchant-facing and calls an entry point that does not apply the '
                . 'audience predicate. `all()` has no gate, returns DRAFTS and returns '
                . '`audience_type`, `audience_key` and `audience_is_recognised` -- J45 and J47 '
                . 'breached in one call. The merchant-facing answer is live() or feed().');
        }
    }

    /**
     * EVERY PUBLIC WAY INTO EITHER READER IS CLASSIFIED, so a new entry point cannot arrive unread.
     *
     * This is the axis the name-based scan deliberately does not cover (`touchesFor()`'s docblock
     * says so): inside an already-declared file it sees names, not semantics. A new PUBLIC METHOD on
     * a reader class is a new way in, and it is red here until somebody states whether it filters
     * the audience. Both directions, so a method named in `AUDIENCE_FILTERED` that no longer exists
     * is also a failure -- a safe list naming nothing is the "recognition" half of the same trap,
     * where the set comparison is satisfied by two empty arrays.
     */
    #[Test]
    public function test_every_public_entry_point_into_a_reader_is_classified(): void
    {
        /* OPERATOR-ONLY BY NAME, so the two sets together have to BE the public surface. */
        $operatorOnly = [
            'MaintenanceAnnouncements::all',
            /*
             * `J45`'s FREEZE, ADDED 2026-12-06. Neither is a reader: `audienceIsFrozen()` answers
             * "has this announcement ever been published" and `audienceWouldChange()` compares a
             * posted audience with the stored one. They return BOOLEANS and no announcement text,
             * so there is nothing for a merchant-facing caller to leak -- and both are about the
             * WRITE path, where the audience of something already sent is held.
             */
            'MaintenanceAnnouncements::audienceIsFrozen',
            'MaintenanceAnnouncements::audienceWouldChange',
            'MaintenanceAnnouncements::save',
            'MaintenanceAnnouncements::publish',
            'MaintenanceAnnouncements::withdraw',
        ];

        $public = [];

        foreach ([
            'MaintenanceAnnouncements' => \App\Support\Control\MaintenanceAnnouncements::class,
            'MerchantAnnouncements' => \App\Support\Help\MerchantAnnouncements::class,
        ] as $short => $class) {
            foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() === $class) {
                    $public[] = $short . '::' . $method->getName();
                }
            }
        }

        sort($public);
        $classified = array_merge(self::AUDIENCE_FILTERED, $operatorOnly);
        sort($classified);

        $this->assertNotSame([], $public, 'premise: reflection found no public methods at all.');

        $this->assertSame($classified, $public,
            'The public entry points into the two announcement readers are not the ones classified '
            . 'here. A NEW one is a new way into the store: say whether it applies the audience '
            . 'predicate (and then whether a merchant-facing file may call it) rather than leaving '
            . 'the question to whoever calls it first. A classified one that no longer EXISTS is '
            . 'the other direction -- a safe list naming nothing cannot refuse anything.');
    }
}
