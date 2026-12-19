<?php

namespace Tests\Feature\Support;

use App\Models\DeliveryBoy;
use App\Models\PlatformFeatureFlag;
use App\Models\PlatformFeatureFlagTarget;
use App\Models\Store;
use App\Models\User;
use App\Support\Control\FeatureControl;
use App\Support\Control\MerchantFeatureExplanations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-1045` — THE TWO WEB-ONLY MERCHANT SURFACES, DRIVEN THROUGH THE REAL `api/admin` ROUTES.
 * =================================================================================================
 *
 * > `GAP-1045` — *"the three new platform and merchant surfaces have no Flutter parity, so a
 * > merchant who only uses the app sees none of them."*
 *
 * `GET api/admin/merchant-release-notes` (`J46`) and `GET api/admin/my-features` (`J47`) are the two
 * that were genuinely missing. The third the row names — the audience-targeted maintenance
 * announcements of `J45` — was already closed by `GET api/admin/announcements`, and
 * `MerchantHelpApiTest` drives it; this file does not build it again.
 *
 * -------------------------------------------------------------------------------------------------
 * THE THREE TOKEN KINDS, BECAUSE A CUSTOMER-TOKEN PROBE CANNOT TEST THE TRAP.
 *
 * CLAUDE.md: `custom.auth` logs a token's owner into whichever guard matches the TOKENABLE CLASS, so
 * a `Customer`'s and a `DeliveryBoy`'s token both PASS it on an `api/admin` route while `auth('web')`
 * stays null. Thirty-one measured defects in this repository are a handler then falling back to
 * request input. A test that drove only a merchant token would prove nothing about the door, and one
 * that drove only a customer token would prove nothing either — so all three run on both paths.
 *
 * -------------------------------------------------------------------------------------------------
 * THE THREE PRINCIPALS `AdminApiCensusVerdictCoverageGateTest` ASKS FOR, AND WHY THE TWO DOORS'
 * TENANCY LEGS ARE DIFFERENT SHAPES.
 *
 *   verdict   an UNPERMISSIONED staff member of the owning store, on both paths. Both are UNGATED
 *             by decision, not by oversight: each gates on `instanceof User` alone because its web
 *             twin does, so a merchant's staff read what changed in the product and what their
 *             account has.
 *   owner     the owning merchant, served all the way through and asserted on the CONTENT, so a
 *             handler answering a constant would not pass.
 *   tenancy   release notes: an EQUALITY, because a release note has no audience and the table has
 *             no `store_id` — there is no per-tenant channel for a refusal to protect, and a
 *             DIFFERENCE between two principals would be the finding.
 *             my-features: a real DIFFERENCE, because availability IS per store. Store B does not
 *             read store A's answer, and a `?store_id=` naming store A does not move it.
 *
 * The equality legs assert a NON-EMPTY premise first. CLAUDE.md records why, measured on the sibling
 * file: two refusals are identical too, so an equality case over two refusals stayed GREEN while the
 * principal resolver was mutated to refuse staff.
 */
class Gap1045MerchantSurfaceApiTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const RELEASE_NOTES = 'api/admin/merchant-release-notes';
    private const MY_FEATURES   = 'api/admin/my-features';

    private bool $idsBurned = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        FeatureControl::forget();
    }

    // =============================================================================================
    // fixtures
    // =============================================================================================

    /**
     * A tenant whose merchant id and store id are both > 1 and differ from each other.
     *
     * `getCurrentStore()` answers the literal `1` for an operator with no `current_store`, so a
     * fixture that happened to own store 1 would make the operator case below pass for the wrong
     * reason. `MerchantFeatureExplanationTest::aTenantWhoseIds()` burns the low ids the same way and
     * for the same reason.
     *
     * @return array{0: User, 1: Store}
     */
    private function tenant(string $language = 'en'): array
    {
        if (! $this->idsBurned) {
            $this->idsBurned = true;
            $this->makeTenant();
            $this->makeMerchant();
        }

        [$merchant, $store] = $this->makeTenant();

        $merchant->language = $language;
        $merchant->current_store = $store->id;
        $merchant->save();
        (new User)->flushCache();
        Cache::forget('admin_details');

        $this->assertGreaterThan(1, (int) $store->id, 'premise: the store under test is not store 1.');

        return [User::find($merchant->id), $store];
    }

    private function bearer(string $token)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $token);
    }

    private function tokenFor(object $owner): string
    {
        return $owner->createToken('auth_token')->plainTextToken;
    }

    private function driverIn(Store $store): DeliveryBoy
    {
        return DeliveryBoy::forceCreate([
            'name' => 'Driver ' . $this->uniqueFixtureRef(),
            'email' => 'gap1045driver' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'contact' => '0100000000',
            // delivery_boys.created_by is NOT nullable.
            'created_by' => $store->created_by,
            'store_id' => $store->id,
        ]);
    }

    private function customerIn(Store $store): \App\Models\Customer
    {
        return \App\Models\Customer::forceCreate([
            'first_name' => 'Gap',
            'last_name' => 'Probe',
            'email' => 'gap1045customer' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
        ]);
    }

    private function note(array $attributes = []): int
    {
        return (int) DB::table('platform_release_notes')->insertGetId(array_merge([
            'version_label' => '2.4',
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

    /** A flag whose INTERNAL label would be a disclosure, disclosed under merchant-facing words. */
    private function disclosedFlag(string $key = 'new-checkout'): PlatformFeatureFlag
    {
        $flag = PlatformFeatureFlag::create([
            'key' => $key,
            'label' => 'early-access checkout for ring 7',
            'description' => 'internal: zq-internal-ring-7 only',
            'state' => PlatformFeatureFlag::STATE_LIMITED,
            'rollout_percentage' => 0,
            'merchant_label_en' => 'Faster checkout',
            'merchant_label_ar' => 'دفع أسرع',
            'merchant_description_en' => 'A shorter checkout for your shoppers.',
            'merchant_description_ar' => 'دفع أقصر لمشترييك.',
        ]);

        FeatureControl::forget();

        return $flag;
    }

    // =============================================================================================
    // premises
    // =============================================================================================

    /**
     * BOTH ROUTES EXIST EXACTLY ONCE AND CARRY THE PAIR EVERY SIBLING CARRIES.
     *
     * CLAUDE.md: a later declaration of the same method+URI REPLACES the earlier one and silently
     * drops its middleware with it, so "the route is gated" is a claim about the LAST declaration.
     * And every row assertion below is satisfied by a 404, so this premise is what makes them
     * measurements.
     */
    #[Test]
    public function test_premise_both_doors_are_declared_once_inside_the_admin_group(): void
    {
        foreach ([self::RELEASE_NOTES, self::MY_FEATURES] as $uri) {
            $matching = array_values(array_filter(
                \Route::getRoutes()->getRoutes(),
                static fn ($route): bool => $route->uri() === $uri && in_array('GET', $route->methods(), true)
            ));

            $this->assertCount(1, $matching,
                'Expected exactly one GET ' . $uri . ' declaration, found ' . count($matching)
                . '. A second declaration of the same method+URI replaces the first and takes its '
                . 'middleware with it.');

            $middleware = $matching[0]->gatherMiddleware();

            foreach (['custom.auth', 'AdminApiLog'] as $expected) {
                $this->assertContains($expected, $middleware,
                    'GET ' . $uri . ' no longer carries `' . $expected . '`, the pair every other '
                    . 'route in the `admin` group carries.');
            }
        }
    }

    // =============================================================================================
    // release notes -- the three principals
    // =============================================================================================

    /**
     * THE VERDICT: UNGATED, AND THAT IS THE DECISION RATHER THAN AN OVERSIGHT.
     */
    #[Test]
    public function test_an_unpermissioned_staff_member_of_the_store_is_admitted_to_both_new_doors(): void
    {
        [$merchant, $store] = $this->tenant();
        $this->note();
        $this->disclosedFlag();
        FeatureControl::allow('new-checkout', PlatformFeatureFlagTarget::TYPE_STORE, (string) $store->id);
        FeatureControl::forget();

        $staff = $this->makeStaff($merchant);

        $this->assertFalse($staff->isAbleTo('Manage Order'),
            'premise: the staff principal must hold nothing, or an UNGATED verdict below is a '
            . 'fixture artefact rather than a measurement of the door.');

        $notes = $this->bearer($this->tokenFor($staff))->getJson(self::RELEASE_NOTES);
        $features = $this->bearer($this->tokenFor($staff))->getJson(self::MY_FEATURES);

        /* Admission is read off the ENVELOPE, never the status: `ApiResponser::error()` answers
           HTTP 200 with `status: 0`, so a 200 is not evidence of admission on this surface. */
        $this->assertSame(1, $notes->json('status'),
            'an unpermissioned staff member no longer reaches `api/admin/merchant-release-notes`. '
            . 'If a permission was added deliberately, invert this case and record the new verdict '
            . 'on `P04-P7-01`; the web twin gates on `instanceof User` alone, so the two clients '
            . 'would otherwise disagree about who may read a release note.');

        $this->assertSame(1, $features->json('status'),
            'an unpermissioned staff member no longer reaches `api/admin/my-features`.');

        $this->assertNotEmpty($notes->json('data.release_notes'),
            'the staff member was admitted and handed an empty list, so the admission is not the '
            . 'fact this case claims to measure.');

        $this->assertNotEmpty($features->json('data.features'),
            'the staff member was admitted and handed no features, so the admission is not the '
            . 'fact this case claims to measure.');
    }

    /**
     * THE OWNER: the positive control, asserted on the CONTENT.
     */
    #[Test]
    public function test_the_owning_merchant_is_served_the_published_release_note(): void
    {
        [$merchant] = $this->tenant();
        $this->note();

        $rows = $this->bearer($this->tokenFor($merchant))
            ->getJson(self::RELEASE_NOTES)->json('data.release_notes');

        $this->assertCount(1, $rows);
        $this->assertSame('Bulk product import', $rows[0]['title']);
        $this->assertSame('You can now import a spreadsheet of products.', $rows[0]['body']);
        $this->assertSame('2.4', $rows[0]['version_label']);
    }

    /**
     * AND THE THREE STATES A MERCHANT MUST NEVER READ, ASSERTED AS AN ABSENCE AGAINST A PRESENCE.
     *
     * `ReleaseNotes::published()` is the only entry point this door may call — `all()` returns
     * drafts and carries no gate of its own, and `ReleaseNotesSurfaceTest` asserts the source-level
     * half of that. This is the behavioural half: a draft and a withdrawn note are in the table
     * alongside a published one, and only the published one comes back. The published row is the
     * control, so an empty answer cannot satisfy this case.
     */
    #[Test]
    public function test_a_draft_and_a_withdrawn_note_never_reach_the_app(): void
    {
        [$merchant] = $this->tenant();

        $this->note(['title_en' => 'Published feature', 'is_published' => true]);
        $this->note(['title_en' => 'Half-written draft', 'is_published' => false]);
        $this->note(['title_en' => 'Withdrawn after a mistake', 'is_published' => false]);

        $titles = array_column(
            (array) $this->bearer($this->tokenFor($merchant))
                ->getJson(self::RELEASE_NOTES)->json('data.release_notes'),
            'title'
        );

        $this->assertSame(['Published feature'], $titles,
            'An unpublished release note reached the app. Editorial copy written and deliberately '
            . 'not published must not travel: `ReleaseNotes::all()` returns drafts and has no gate '
            . 'of its own, and this door may only ask for `published()`.');
    }

    /**
     * THE TENANCY LEG: an EQUALITY, because there is no tenant channel to protect.
     */
    #[Test]
    public function test_two_merchants_of_two_stores_receive_identical_release_notes(): void
    {
        [$first] = $this->tenant();
        [$second] = $this->tenant();
        $this->note();

        $a = $this->bearer($this->tokenFor($first))->getJson(self::RELEASE_NOTES)->json('data');
        $b = $this->bearer($this->tokenFor($second))->getJson(self::RELEASE_NOTES)->json('data');

        $this->assertNotEmpty($a['release_notes'] ?? [],
            'premise: both merchants must actually have been SERVED a list. Two refusals are '
            . 'identical too, so without this the equality below is an equality about nothing.');

        $this->assertSame($a, $b,
            'Two merchants of two different stores received different release notes. A release '
            . 'note has NO audience -- that is `ReleaseNotes`\' reading of `J47`, because a note '
            . 'shown to some merchants and not others tells its recipients that a feature exists '
            . 'for a subset -- so any difference between two principals is a channel that should '
            . 'not exist. `J345` is the owner question about changing that; until it is answered '
            . 'the shipped answer is platform-wide.');
    }

    // =============================================================================================
    // my-features -- the three principals
    // =============================================================================================

    /**
     * THE OWNER: the positive control, asserted on the words and the outcome.
     */
    #[Test]
    public function test_the_owning_merchant_is_served_their_own_availability(): void
    {
        [$merchant, $store] = $this->tenant();
        $this->disclosedFlag();
        FeatureControl::allow('new-checkout', PlatformFeatureFlagTarget::TYPE_STORE, (string) $store->id);
        FeatureControl::forget();

        $rows = $this->bearer($this->tokenFor($merchant))
            ->getJson(self::MY_FEATURES)->json('data.features');

        $this->assertCount(1, $rows);
        $this->assertSame('Faster checkout', $rows[0]['name']);
        $this->assertTrue($rows[0]['available']);
        $this->assertSame(MerchantFeatureExplanations::AVAILABLE, $rows[0]['explanation']);
    }

    /**
     * THE TENANCY LEG: a real DIFFERENCE, and then the input that must not produce it.
     *
     * Availability IS per store, so unlike the release-note door the honest check here is that two
     * tenants get DIFFERENT answers — and then that the difference is driven by the PRINCIPAL and
     * not by anything a caller can send. CLAUDE.md records a tenant predicate built from caller
     * input as the cause of four separate defects, and `MerchantFeatureExplanations` records what
     * one would cost here: another tenant's availability is both a tenant breach and the targeting
     * disclosure `J47` forbids, in one request.
     */
    #[Test]
    public function test_each_tenant_reads_its_own_availability_and_cannot_ask_for_anothers(): void
    {
        [$withIt, $itsStore] = $this->tenant();
        [$withoutIt] = $this->tenant();

        $this->disclosedFlag();
        FeatureControl::allow('new-checkout', PlatformFeatureFlagTarget::TYPE_STORE, (string) $itsStore->id);
        FeatureControl::forget();

        $theirs = $this->bearer($this->tokenFor($withIt))
            ->getJson(self::MY_FEATURES)->json('data.features');
        $others = $this->bearer($this->tokenFor($withoutIt))
            ->getJson(self::MY_FEATURES)->json('data.features');

        $this->assertCount(1, $theirs, 'premise: the targeted store was served the disclosed row.');
        $this->assertCount(1, $others, 'premise: the untargeted store was served the row too -- the '
            . 'feature is DISCLOSED to both, which is what makes the two answers comparable.');

        $this->assertTrue($theirs[0]['available'],
            'The store the feature was allowed for is not told it has it.');
        $this->assertFalse($others[0]['available'],
            'A store the feature was NOT allowed for is told it has it, so availability is not '
            . 'being resolved per store at all.');

        /* AND THE SAME REQUEST WITH THE OTHER TENANT'S ID IN IT ANSWERS THE SAME WAY. Both
           spellings, because `Request::__get` reads `all()` before route parameters and a handler
           that read either would be the defect. */
        foreach (['?store_id=' . $itsStore->id, '?store=' . $itsStore->id] as $query) {
            $probed = $this->bearer($this->tokenFor($withoutIt))
                ->getJson(self::MY_FEATURES . $query)->json('data.features');

            $this->assertSame($others, $probed,
                'A caller-supplied store id changed the availability answer (' . $query . '). The '
                . 'store must come from the PRINCIPAL -- `MerchantFeatureAvailabilityController::'
                . 'availabilityStoreIdFor()` -- and from nothing else.');
        }
    }

    /**
     * AND AN UNDISCLOSED FEATURE IS INVISIBLE, which is the opt-in the whole design rests on.
     *
     * Asserted against a disclosed control in the same answer, so "the list was empty" cannot
     * satisfy it.
     */
    #[Test]
    public function test_an_undisclosed_feature_is_invisible_to_the_app(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->disclosedFlag();
        FeatureControl::allow('new-checkout', PlatformFeatureFlagTarget::TYPE_STORE, (string) $store->id);

        PlatformFeatureFlag::create([
            'key' => 'internal-only-thing',
            'label' => 'secret ring 9 experiment',
            'description' => 'internal: not for merchants',
            'state' => PlatformFeatureFlag::STATE_ON,
            'rollout_percentage' => 100,
        ]);

        FeatureControl::forget();

        $response = $this->bearer($this->tokenFor($merchant))->getJson(self::MY_FEATURES);
        $names = array_column((array) $response->json('data.features'), 'name');

        $this->assertSame(['Faster checkout'], $names,
            'A flag with no merchant-facing copy reached the app. `J47` makes disclosure OPT-IN per '
            . 'feature: an operator who has written no merchant-facing name has not "explicitly '
            . 'intended" it for disclosure, so the merchant learns neither that it exists nor '
            . 'whether they have it.');

        $this->assertStringNotContainsString('ring 9', (string) $response->getContent(),
            'The internal label of an undisclosed flag is in the app payload.');
    }

    /**
     * THE OPERATOR WITH NO STORE OF THEIR OWN READS THE EMPTY LIST, NOT STORE ONE'S.
     *
     * `getCurrentStore()` answers the literal `1` for a `super admin` with no `current_store`, and
     * the web twin walks around that in `availabilityStoreIdFor()`. This door calls that same
     * method, so the trap is reasoned about once — and asserted here, through the API, because a
     * source-level claim that the method is called is not a measurement that it works.
     */
    #[Test]
    public function test_an_operator_with_no_store_is_not_shown_store_ones_availability(): void
    {
        [$merchant, $store] = $this->tenant();
        $this->disclosedFlag();
        FeatureControl::allow('new-checkout', PlatformFeatureFlagTarget::TYPE_STORE, (string) $store->id);
        FeatureControl::forget();

        $operator = $this->makePlatformAdmin(['name' => 'Platform Operator']);
        $operator->current_store = null;
        $operator->save();
        (new User)->flushCache();
        Cache::forget('admin_details');

        $this->assertSame(1, (int) Store::withoutGlobalScopes()->orderBy('id')->first()->id,
            'premise: there IS a store 1 for the helper to fabricate an answer about, or this case '
            . 'passes for the wrong reason.');

        $response = $this->bearer($this->tokenFor(User::find($operator->id)))
            ->getJson(self::MY_FEATURES);

        $this->assertSame(1, $response->json('status'),
            'premise: the operator reached the handler, so the empty list below is the handler\'s '
            . 'answer rather than a refusal.');

        $this->assertSame([], $response->json('data.features'),
            'The platform operator with no store of their own was served an availability list. '
            . '`getCurrentStore()` answers the literal 1 for such a principal, so that list is some '
            . 'merchant\'s tenant they do not own.');
    }

    // =============================================================================================
    // the trap: a token that passes `custom.auth` and is not a merchant
    // =============================================================================================

    /**
     * A SHOPPER'S AND A DRIVER'S TOKEN BOTH PASS `custom.auth` AND MUST BOTH BE REFUSED.
     *
     * A customer-token probe alone cannot test the trap — a `Customer` takes the safe branch of
     * every handler shaped `if (! auth('customers')->user())`. The driver is the one that matters
     * and is the reason this case drives two kinds rather than one.
     */
    #[Test]
    public function test_neither_a_shoppers_nor_a_drivers_token_reads_either_surface(): void
    {
        [, $store] = $this->tenant();
        $this->note();
        $this->disclosedFlag();
        FeatureControl::allow('new-checkout', PlatformFeatureFlagTarget::TYPE_STORE, (string) $store->id);
        FeatureControl::forget();

        foreach ([
            'a shopper' => $this->customerIn($store),
            'a driver' => $this->driverIn($store),
        ] as $who => $principal) {
            foreach ([self::RELEASE_NOTES, self::MY_FEATURES] as $path) {
                $response = $this->bearer($this->tokenFor($principal))->getJson($path);

                $this->assertSame(200, $response->getStatusCode(),
                    $path . ' answered ' . $who . ' with a status other than 200. The shipped '
                    . 'Flutter app force-logs-out on any 401, so a 401 here would log a MERCHANT '
                    . 'out of the app because somebody else\'s token reached a merchant surface.');

                $this->assertSame(0, $response->json('status'),
                    $path . ' admitted ' . $who . '. `custom.auth` logs a token\'s owner into the '
                    . 'guard matching the TOKENABLE CLASS, so this principal passed the middleware '
                    . 'while `auth(\'web\')` stayed null -- the single most productive defect shape '
                    . 'in this codebase.');

                $this->assertSame([], $response->json('data'),
                    $path . ' handed ' . $who . ' a payload alongside the refusal.');
            }
        }
    }

    /**
     * AND THE REFUSAL SAYS WHAT THE APP ALREADY KNOWS HOW TO READ.
     *
     * Repo B's `network/result.dart` NAMES this string as what the backend sends when it refuses on
     * permission, and `ar.json` already carries its Arabic. A 5,201st near-duplicate key would mean
     * the app's own refusal handling and these endpoints say different words.
     */
    #[Test]
    public function test_the_refusal_message_is_one_the_application_already_ships(): void
    {
        [, $store] = $this->tenant();

        foreach ([self::RELEASE_NOTES, self::MY_FEATURES] as $path) {
            $message = $this->bearer($this->tokenFor($this->customerIn($store)))
                ->getJson($path)->json('message');

            $this->assertSame('You do not have permission to perform this action.', $message,
                $path . ' refuses with a message the application does not already ship. The app '
                . 'reads this one, and `resources/lang/ar.json` already carries its Arabic.');
        }
    }

    /**
     * NO BEARER TOKEN AT ALL IS THE MIDDLEWARE'S 401, UNCHANGED.
     *
     * Stated as a measurement rather than left implicit: `custom.auth` answers 401 for a MISSING or
     * invalid token and every route in this group behaves that way, so the app's forced logout on a
     * 401 is correct there — the token really is gone. The property these doors must not break is a
     * 401 for a principal who IS authenticated and is simply the wrong kind, which the case above
     * covers.
     */
    #[Test]
    public function test_an_anonymous_request_is_refused_by_the_middleware_as_every_sibling_is(): void
    {
        foreach ([self::RELEASE_NOTES, self::MY_FEATURES] as $path) {
            $this->getJson($path)->assertStatus(401);
        }
    }
}
