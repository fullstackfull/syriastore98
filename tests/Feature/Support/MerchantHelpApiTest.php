<?php

namespace Tests\Feature\Support;

use App\Models\DeliveryBoy;
use App\Models\Store;
use App\Models\User;
use App\Support\Help\ContextualHelp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * PHASE 06 `SUPPORT-002` — THE FLUTTER HALF, DRIVEN THROUGH THE REAL ROUTES.
 * =================================================================================================
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `SUPPORT-002` row records that a case-insensitive
 * search of `routes/api.php` for `ticket|help|announce|faq` returned **zero** matches, and concludes
 * "the Flutter half has no surface to reach parity with". `GET api/admin/announcements` and
 * `GET api/admin/help-topics` are that surface. This file drives both.
 *
 * -------------------------------------------------------------------------------------------------
 * THE THREE TOKEN KINDS, BECAUSE A CUSTOMER-TOKEN PROBE CANNOT TEST THE TRAP.
 *
 * CLAUDE.md: `custom.auth` logs a token's owner into whichever guard matches the TOKENABLE CLASS,
 * so a `Customer`'s and a `DeliveryBoy`'s token both PASS it on an `api/admin` route while
 * `auth('web')` stays null. Thirty-one measured defects in this repository are a handler then
 * falling back to request input. A test that drove only a merchant token would prove nothing about
 * the door, and one that drove only a customer token would prove nothing either — so all three run.
 *
 * -------------------------------------------------------------------------------------------------
 * THE REFUSAL IS ASSERTED AS A 200 WITH `status: 0`, AND THAT ASSERTION IS THE POINT.
 *
 * CLAUDE.md: `ApiResponser::error()` answers HTTP **200** with `{status: 0}` by default, and the
 * shipped Flutter app **forces a logout on any 401**. So `assertStatus(200)` here is not laziness
 * about the refusal — it is the assertion that a driver's token hitting a help endpoint does not log
 * a merchant out of the app. The refusal is read off `status`, which is the contract the app's own
 * `apiRefused()` helper already implements.
 *
 * -------------------------------------------------------------------------------------------------
 * ISOLATION IS ASSERTED AS AN EQUALITY, NOT AS A FILTER.
 *
 * Announcements are the platform's and the table has no `store_id`, so the honest check is that two
 * merchants of two different stores receive BYTE-IDENTICAL payloads: where every principal gets the
 * same answer there is no per-tenant channel to confuse. CLAUDE.md's `null_tenant => 'open'` trap
 * cannot apply to a query with no tenant predicate to lose.
 */
class MerchantHelpApiTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const TABLE = 'platform_maintenance_announcements';

    protected function setUp(): void
    {
        parent::setUp();

        DB::table(self::TABLE)->insert([
            'title_en' => 'Scheduled maintenance tonight',
            'title_ar' => 'صيانة مجدولة الليلة',
            'body_en' => 'The panel will be read-only for an hour.',
            'body_ar' => 'ستكون اللوحة للقراءة فقط لمدة ساعة.',
            'severity' => 'urgent',
            'starts_at' => Carbon::now()->subMinutes(5),
            'ends_at' => Carbon::now()->addHour(),
            'is_published' => 1,
            'created_by' => null,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(string $language = 'en'): array
    {
        $merchant = $this->makeMerchant(['language' => $language]);
        $store    = $this->makeStore($merchant);

        $merchant->current_store = $store->id;
        $merchant->save();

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
            'email' => 'driver' . $this->uniqueFixtureRef() . '@example.test',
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
            'first_name' => 'Help',
            'last_name' => 'Probe',
            'email' => 'helpprobe' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
        ]);
    }

    // =============================================================================================
    // the merchant gets what the platform said
    // =============================================================================================

    public function test_a_merchant_token_is_served_the_live_announcement(): void
    {
        [$merchant] = $this->merchantWithStore();

        $response = $this->bearer($this->tokenFor($merchant))->getJson('api/admin/announcements');

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));
        $this->assertSame('en', $response->json('data.locale'));
        $this->assertSame(1, $response->json('data.live_count'));
        $this->assertSame('Scheduled maintenance tonight', $response->json('data.announcements.0.title'));
        $this->assertSame('urgent', $response->json('data.announcements.0.severity'));
        $this->assertTrue($response->json('data.announcements.0.is_live'));
    }

    /**
     * THE PANEL LANGUAGE COMES FROM THE PRINCIPAL, not from the request.
     */
    public function test_an_arabic_merchant_is_served_arabic_without_asking_for_it(): void
    {
        [$merchant] = $this->merchantWithStore('ar');

        $response = $this->bearer($this->tokenFor($merchant))->getJson('api/admin/announcements');

        $this->assertSame('ar', $response->json('data.locale'));
        $this->assertSame('صيانة مجدولة الليلة', $response->json('data.announcements.0.title'));
    }

    /**
     * AND THE APP MAY OVERRIDE IT, because the app's language is a DEVICE choice the server cannot
     * know. A merchant whose `users.language` still says `en` and whose app is set to Arabic must
     * not be served English.
     */
    public function test_the_app_may_ask_for_the_other_language(): void
    {
        [$merchant] = $this->merchantWithStore('en');
        $token      = $this->tokenFor($merchant);

        $response = $this->bearer($token)->getJson('api/admin/announcements?lang=ar');

        $this->assertSame('ar', $response->json('data.locale'));
        $this->assertSame('صيانة مجدولة الليلة', $response->json('data.announcements.0.title'));
    }

    /**
     * A REGIONAL TAG IS WHAT A DEVICE ACTUALLY SENDS. `ar-SY` must not fold to English.
     */
    public function test_a_regional_language_tag_resolves_to_its_base_language(): void
    {
        [$merchant] = $this->merchantWithStore('en');

        $response = $this->bearer($this->tokenFor($merchant))
            ->getJson('api/admin/announcements?lang=ar-SY');

        $this->assertSame('ar', $response->json('data.locale'));
    }

    public function test_an_unknown_language_falls_back_rather_than_failing(): void
    {
        [$merchant] = $this->merchantWithStore('en');

        $response = $this->bearer($this->tokenFor($merchant))
            ->getJson('api/admin/announcements?lang=../../etc/passwd');

        $response->assertStatus(200);
        $this->assertSame('en', $response->json('data.locale'));
    }

    // =============================================================================================
    // the door
    // =============================================================================================

    public function test_a_customer_token_passes_custom_auth_and_is_still_refused(): void
    {
        [, $store] = $this->merchantWithStore();
        $customer  = $this->customerIn($store);

        foreach (['api/admin/announcements', 'api/admin/help-topics'] as $path) {
            $response = $this->bearer($this->tokenFor($customer))->getJson($path);

            $response->assertStatus(200);
            $this->assertSame(
                0,
                $response->json('status'),
                $path . ' served a shopper. `custom.auth` logs a Customer token into the '
                . '`customers` guard, so it PASSES the middleware while `auth(\'web\')` stays null '
                . '-- which is the shape of thirty-one measured defects in this repository.'
            );
            $this->assertNull($response->json('data.announcements'));
            $this->assertNull($response->json('data.surfaces'));
        }
    }

    public function test_a_driver_token_passes_custom_auth_and_is_still_refused(): void
    {
        [, $store] = $this->merchantWithStore();
        $driver    = $this->driverIn($store);

        foreach (['api/admin/announcements', 'api/admin/help-topics'] as $path) {
            $response = $this->bearer($this->tokenFor($driver))->getJson($path);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $path . ' served a delivery driver.');
        }
    }

    /**
     * A 401 WOULD BE A USER-VISIBLE REGRESSION. See the class docblock.
     */
    public function test_no_refusal_on_these_paths_is_a_401(): void
    {
        [, $store] = $this->merchantWithStore();

        foreach ([$this->customerIn($store), $this->driverIn($store)] as $principal) {
            foreach (['api/admin/announcements', 'api/admin/help-topics'] as $path) {
                $this->bearer($this->tokenFor($principal))->getJson($path)->assertStatus(200);
            }
        }

        /* And a tokenless request is `custom.auth`'s own answer, which this slice does not change;
           it is asserted only so that a future change to that middleware is visible here. */
        $this->assertNotSame(401, $this->getJson('api/admin/announcements')->getStatusCode());
    }

    // =============================================================================================
    // isolation, as an equality
    // =============================================================================================

    /**
     * A PLATFORM-WIDE ANNOUNCEMENT REACHES BOTH MERCHANTS — AND AFTER `J45` THAT IS THE WHOLE CLAIM.
     * =============================================================================================
     *
     * **THE OLD REASONING, KEPT VERBATIM, BECAUSE A RULING REPEALED IT RATHER THAN A BUG:** this
     * case asserted the equality with the message *"An announcement is the PLATFORM's and the table
     * has no `store_id`, so any difference between two principals is a per-tenant channel that
     * should not exist."* That was true of the shipped behaviour and is now false as a general rule.
     * Owner ruling `J45` — *"platform-wide maintenance announcements AND authorized audience
     * targeting"* — makes a difference between two principals **the feature**, so a reader who hit
     * that message while debugging would conclude the targeting was the defect.
     *
     * WHAT THE CASE MEASURES NOW IS THE INVERSION OF THAT, AND IT IS STILL WORTH MEASURING: the
     * default audience is `everyone`, so a notice with no audience must reach every tenant
     * identically. The per-tenant half is `TargetedAnnouncementReachesOneReaderPerClientTest`'s,
     * through all three doors; this is the control that stops a targeting defect from reading as
     * working targeting, which is the failure CLAUDE.md names for a `Customer`-token probe.
     *
     * **AND THE PREMISE IS NOW ASSERTED HERE RATHER THAN LEFT IN `setUp()`.** The seeded notice was
     * always there — measured 2026-12-02, both payloads carry
     * `{locale: en, live_count: 1, announcements: [one urgent live row]}`, so the equality was never
     * the equality-about-nothing a review reported — but NOTHING AT THE CASE SAID SO. Its sibling
     * `test_staff_of_two_different_stores_receive_identical_help_payloads` had exactly this hole
     * closed on 2026-12-01 with an explicit non-empty premise (*"Two refusals are identical too, so
     * without this the equality below is an equality about nothing"*) and this one did not get the
     * same treatment: a later edit to `setUp()`, or an audience default that stopped matching, would
     * leave two empty payloads and an equality that holds for the opposite reason.
     *
     * THE PREMISE ASKS THE PREDICATE, NOT THE COLUMN. `reaches($type, $key, null)` is true only for
     * the platform-wide audiences, and it answers the same way on a database where
     * `2026_12_02_000100` has not run — which is every database the owner has authorised. A
     * `assertSame('everyone', $row->audience_type)` would fail there for a reason that has nothing
     * to do with this claim.
     */
    public function test_a_platform_wide_announcement_reaches_two_merchants_of_two_stores(): void
    {
        [$first] = $this->merchantWithStore();
        [$second] = $this->merchantWithStore();

        $seeded = DB::table(self::TABLE)->first();

        $this->assertNotNull($seeded, 'premise: setUp() seeded an announcement at all.');

        $this->assertTrue(
            \App\Support\Control\AnnouncementAudience::reaches(
                (string) ($seeded->audience_type ?? ''),
                (string) ($seeded->audience_key ?? ''),
                null
            ),
            'premise: the seeded notice is PLATFORM-WIDE. A targeted one would make the equality '
            . 'below a claim about two merchants who both fail to match, which is a different fact '
            . 'and one the targeted cases measure properly.'
        );

        $a = $this->bearer($this->tokenFor($first))->getJson('api/admin/announcements')->json('data');
        $b = $this->bearer($this->tokenFor($second))->getJson('api/admin/announcements')->json('data');

        $this->assertNotEmpty(
            $a['announcements'] ?? [],
            'premise: the first merchant was SERVED the platform-wide notice. Two refusals are '
            . 'identical too, and so are two empty feeds, so without this the equality below is an '
            . 'equality about nothing -- the hole this case\'s sibling had closed a day earlier.'
        );

        $this->assertSame(
            $a,
            $b,
            'A platform-wide announcement did not reach two merchants of two different stores '
            . 'identically. The default audience is `everyone` (J45, and `2026_12_02_000100` makes '
            . 'the back-fill the identity), so a notice with no audience is the platform speaking '
            . 'to the whole platform. A DIFFERENCE here is a targeting defect reading as working '
            . 'targeting.'
        );
    }

    /**
     * THE DECIDING PRINCIPAL `P04-P7-01`'s CENSUSES USE, WHICH NEITHER OF THESE TWO ROUTES HAD.
     * =============================================================================================
     *
     * `AdminApiCensusVerdictCoverageGateTest` measures whether every live `api/admin/` path carries
     * a THREE-PRINCIPAL verdict: an unpermissioned staff member of the owning store (the verdict —
     * `creatorId()` resolves them to their employer, so every tenant predicate in these controllers
     * admits them BY DESIGN, and a route that answers success to them is ungated IN FACT whatever
     * the source reads like), the store's own owner (the positive control, without which "nobody
     * got in" passes for a gate) and a principal of another tenant.
     *
     * This file already carried the owner (every case above) and the second-tenant observation
     * ({@see test_a_platform_wide_announcement_reaches_two_merchants_of_two_stores()}). **It carried no
     * unpermissioned-staff drive at all**, so `announcements` and `help-topics` were two of the
     * three live admin paths with no verdict from that principal — measured 2026-12-01, and the
     * reason the gate's declared residual names this file.
     *
     * THE VERDICT IS `UNGATED`, AND IT IS RECORDED RATHER THAN WANTED. These two handlers gate on
     * `instanceof User` and nothing else, deliberately: a maintenance announcement that reached
     * only merchants holding some permission would leave their staff told nothing during an outage,
     * which is the defect `SUPPORT-002` exists to close. There is also nothing per-tenant to
     * withhold — announcements have no `store_id` and the help articles are files under
     * `resources/docs/`. So this case pins PRESENT behaviour with its reason attached, the same way
     * census 1 pins its six UNGATED rows, and it is the measurement that makes the admission a
     * decision rather than an oversight.
     *
     * IF A PERMISSION IS EVER PUT ON THESE ROUTES THIS CASE GOES RED, which is deliberate: invert
     * it and say so in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `P04-P7-01` row rather than
     * deleting it.
     */
    public function test_an_unpermissioned_staff_member_of_the_store_is_admitted_to_both_help_routes(): void
    {
        [$merchant] = $this->merchantWithStore();
        $staff = $this->makeStaff($merchant);

        $this->assertFalse(
            $staff->isAbleTo('Manage Order'),
            'premise: the staff principal must hold nothing, or an UNGATED verdict below is a '
            . 'fixture artefact rather than a measurement of the door.'
        );

        $announcements = $this->bearer($this->tokenFor($staff))->getJson('api/admin/announcements');
        $topics = $this->bearer($this->tokenFor($staff))->getJson('api/admin/help-topics');

        /* Admission is read off the ENVELOPE, never the status: `ApiResponser::error()` answers
           HTTP 200 with `status: 0`, so a 200 is not evidence of admission on this surface. */
        $this->assertSame(1, $announcements->json('status'),
            'an unpermissioned staff member no longer reaches `api/admin/announcements`. If a '
            . 'permission was added deliberately, invert this case and record the new verdict on '
            . '`P04-P7-01`; a merchant\'s staff being told nothing during an outage is what '
            . 'SUPPORT-002 closed.');

        $this->assertSame(1, $topics->json('status'),
            'an unpermissioned staff member no longer reaches `api/admin/help-topics`.');

        $this->assertNotEmpty($announcements->json('data.announcements'),
            'the staff member was admitted and handed an empty feed, so the admission is not the '
            . 'fact this case claims to measure.');
    }

    /**
     * AND THE TENANCY CONTROL FOR THE STAFF PRINCIPAL, ASSERTED AS AN EQUALITY FOR THE SAME REASON
     * THE MERCHANT ONE IS.
     *
     * A refusal is the wrong assertion here and asserting one would be inventing a rule: there is
     * no tenant channel on either route, so what honesty demands is that a staff member of store B
     * sees exactly what a staff member of store A sees. A DIFFERENCE would be the finding.
     *
     * THE NON-EMPTY PREMISE IS LOAD-BEARING AND WAS ADDED AFTER A MUTATION SURVIVED. Refusing both
     * principals also makes their payloads identical, so without it this case stayed GREEN while
     * `merchant()` was mutated to refuse staff — measured 2026-12-01, the sibling case red and this
     * one green. An equality case over two refusals is an equality about nothing.
     */
    public function test_staff_of_two_different_stores_receive_identical_help_payloads(): void
    {
        [$first] = $this->merchantWithStore();
        [$second] = $this->merchantWithStore();

        $a = $this->bearer($this->tokenFor($this->makeStaff($first)))
            ->getJson('api/admin/help-topics')->json('data');
        $b = $this->bearer($this->tokenFor($this->makeStaff($second)))
            ->getJson('api/admin/help-topics')->json('data');

        $this->assertNotEmpty($a['surfaces'] ?? [],
            'premise: both staff members must actually have been SERVED a help map. Two refusals '
            . 'are identical too, so without this the equality below is an equality about nothing.');

        $this->assertSame($a, $b,
            'Staff of two different stores received different help payloads. The articles are files '
            . 'under `resources/docs/` with no tenant dimension, so any difference between two '
            . 'principals is a per-tenant channel that should not exist.');
    }

    public function test_the_payload_names_nobody(): void
    {
        [$merchant] = $this->merchantWithStore();

        $row = $this->bearer($this->tokenFor($merchant))
            ->getJson('api/admin/announcements')->json('data.announcements.0');

        foreach (['store_id', 'created_by', 'user_id', 'is_published'] as $forbidden) {
            $this->assertArrayNotHasKey(
                $forbidden,
                $row,
                'The app payload carries `' . $forbidden . '`. Who wrote an announcement, and '
                . 'whether it is a draft, are the operator\'s business.'
            );
        }
    }

    // =============================================================================================
    // contextual help
    // =============================================================================================

    public function test_the_whole_help_map_comes_back_in_one_call(): void
    {
        [$merchant] = $this->merchantWithStore('ar');

        $response = $this->bearer($this->tokenFor($merchant))->getJson('api/admin/help-topics');

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));
        $this->assertSame('ar', $response->json('data.locale'));
        $this->assertSame(['en', 'ar'], $response->json('data.locales'));

        $surfaces = $response->json('data.surfaces');

        $this->assertNotSame([], $surfaces);
        $this->assertSame('overview', $surfaces[0]['surface']);
        $this->assertNotSame([], $surfaces[0]['articles']);
        $this->assertSame('ar', $surfaces[0]['articles'][0]['locale']);
    }

    public function test_one_surface_comes_back_with_its_articles(): void
    {
        [$merchant] = $this->merchantWithStore();

        $response = $this->bearer($this->tokenFor($merchant))
            ->getJson('api/admin/help-topics?surface=products');

        $this->assertSame('products', $response->json('data.surface'));
        $this->assertTrue($response->json('data.known'));

        /*
         * THE COUNT COMES FROM THE DECLARED SURFACE, NOT FROM A LITERAL, AND THAT IS A CORRECTION
         * MADE BY THIS TEST GOING RED FOR THE WRONG REASON.
         *
         * It asserted `assertCount(4, ...)`. SUPPORT-002 then mapped
         * `troubleshooting/an-import-or-export-failed` onto the `products` surface -- an article
         * that already existed in both languages and that no screen pointed at -- and this case
         * failed, although the endpoint's shape, its locale handling and its urls were all exactly
         * as before. A literal count made an API-SHAPE test sensitive to editorial content, so
         * every future article added to any mapped surface would redden it.
         *
         * `count(ContextualHelp::SURFACES['products'])` instead, which asserts the thing this case
         * is about: the endpoint serves THAT SURFACE'S OWN articles, all of them, and does not
         * drop or duplicate any. A bare count is not enough on its own -- it is satisfied by any
         * four articles -- so the ids are compared as a set below, which is a strictly stronger
         * claim than the literal ever made and is still indifferent to how many there are.
         */
        $declared = ContextualHelp::SURFACES['products'];

        $this->assertGreaterThan(1, count($declared),
            'premise: the products surface declares almost nothing, so the comparison below is '
            . 'vacuous.');

        $this->assertCount(count($declared), $response->json('data.articles'));
        $this->assertSame(
            $declared,
            array_column((array) $response->json('data.articles'), 'id'),
            'the endpoint did not serve the products surface\'s own articles, in its own order.'
        );
        $this->assertStringContainsString('/platform/docs/', $response->json('data.articles.0.url'));
    }

    /**
     * `known` IS WHAT LETS THE APP TELL A DRIFT FROM AN EXPECTED ABSENCE.
     */
    public function test_an_unknown_surface_is_reported_as_unknown_rather_than_as_no_help(): void
    {
        [$merchant] = $this->merchantWithStore();

        $response = $this->bearer($this->tokenFor($merchant))
            ->getJson('api/admin/help-topics?surface=wallet');

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));
        $this->assertFalse($response->json('data.known'));
        $this->assertSame([], $response->json('data.articles'));
    }

    /**
     * THE HOSTILE SHAPES, through the real route rather than against the class.
     */
    public function test_a_hostile_surface_resolves_to_no_help_without_a_500(): void
    {
        [$merchant] = $this->merchantWithStore();
        $token      = $this->tokenFor($merchant);

        $hostile = [
            'surface=../../etc/passwd',
            'surface=products/../orders',
            'surface=' . urlencode('products"'),
            'surface=' . urlencode('../en/products/add-a-product'),
        ];

        foreach ($hostile as $query) {
            $response = $this->bearer($token)->getJson('api/admin/help-topics?' . $query);

            $response->assertStatus(200);
            $this->assertSame(
                1,
                $response->json('status'),
                $query . ' did not answer cleanly. A surface key is a lookup in a constant; it '
                . 'must never 500 and never reach a path.'
            );
            $this->assertFalse($response->json('data.known'), $query . ' was reported as known.');
            $this->assertSame([], $response->json('data.articles'), $query . ' resolved to help.');
        }
    }

    /**
     * AN ARRAY-VALUED `surface` IS THE SHAPE THAT WOULD HAVE BEEN A 500, and it is recorded here
     * as a BEHAVIOUR rather than folded into the case above, because the answer is a different
     * one.
     *
     * `?surface[]=products` makes `$request->query('surface')` an ARRAY. A string parameter
     * receiving it is a TypeError and an HTTP 500 — reachable by anybody holding a token — so the
     * handler casts BEFORE using it, and a non-string becomes the empty string. The empty string
     * means "no surface named", so this lands on the WHOLE-MAP branch: `data.surfaces` is present
     * and `data.surface` is absent. That is deliberate — a malformed selector is not a request for
     * a specific screen's help — and it is asserted so a future change to that branch is visible.
     *
     * THE FIRST DRAFT OF THIS SUITE ASSERTED THE SINGLE-SURFACE SHAPE HERE AND WENT RED on exactly
     * this, which is why the two cases are separate.
     */
    public function test_an_array_valued_surface_lands_on_the_whole_map_rather_than_a_500(): void
    {
        [$merchant] = $this->merchantWithStore();

        $response = $this->bearer($this->tokenFor($merchant))
            ->getJson('api/admin/help-topics?surface[]=products');

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));
        $this->assertNull($response->json('data.surface'));
        $this->assertNull($response->json('data.articles'));
        $this->assertNotSame([], $response->json('data.surfaces'));
    }

    public function test_the_limit_is_capped_rather_than_trusted(): void
    {
        [$merchant] = $this->merchantWithStore();

        $response = $this->bearer($this->tokenFor($merchant))
            ->getJson('api/admin/announcements?limit=999999');

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));
        $this->assertLessThanOrEqual(100, count($response->json('data.announcements')));
    }

    /**
     * A NON-INTEGER PAGE SIZE IS REFUSED BY THE PARSE, NOT COERCED.
     *
     * The tenancy skill's rule: `is_numeric` accepts `'5.9'` and rejects `'5abc'` while MySQL
     * coerces `'5abc'` to 5, so `FILTER_VALIDATE_INT` is the parse. `?limit[]=1` is the shape that
     * would otherwise be an array reaching a cast — and the measured one, because the whole-map
     * branch of `help-topics` reddened on exactly that in this suite.
     *
     * The page size has no row to confuse, so the property asserted is the weaker and honest one:
     * every shape answers cleanly and none of them 500s.
     */
    public function test_a_nonsense_limit_answers_cleanly(): void
    {
        [$merchant] = $this->merchantWithStore();
        $token      = $this->tokenFor($merchant);

        foreach (['limit=5.9', 'limit=5abc', 'limit=-3', 'limit=', 'limit[]=1', 'limit=' . urlencode('1 OR 1=1')] as $query) {
            $response = $this->bearer($token)->getJson('api/admin/announcements?' . $query);

            $response->assertStatus(200);
            $this->assertSame(
                1,
                $response->json('status'),
                $query . ' did not answer cleanly.'
            );
            $this->assertIsArray($response->json('data.announcements'), $query);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // what the app door COSTS
    // ---------------------------------------------------------------------------------------------

    /**
     * `$total` published announcements, every `$everyoneEvery`-th one platform-wide.
     *
     * The mix is what makes the measurement possible -- see the twin helper in
     * `MerchantAnnouncementScreenTest` for why a uniform fixture cannot tell the two page sizes
     * apart in either direction.
     */
    private function aMixedPlatformHistory(int $total, int $everyoneEvery, int $foreignStoreId): void
    {
        $now  = Carbon::now();
        $rows = [];

        for ($i = 0; $i < $total; $i++) {
            $platformWide = ($i % $everyoneEvery) === 0;

            $rows[] = [
                'title_en' => ($platformWide ? 'Platform notice ' : 'Another tenant ') . $i,
                'title_ar' => 'إعلان ' . $i,
                'body_en' => 'Body.',
                'body_ar' => 'نص.',
                'severity' => 'notice',
                'audience_type' => $platformWide ? 'everyone' : 'store',
                'audience_key' => $platformWide ? '' : (string) $foreignStoreId,
                'starts_at' => null,
                'ends_at' => null,
                'is_published' => 1,
                'created_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($rows) === 200) {
                DB::table(self::TABLE)->insert($rows);
                $rows = [];
            }
        }

        if ($rows !== []) {
            DB::table(self::TABLE)->insert($rows);
        }
    }

    /** How many times the announcement table is READ while `$run` executes. See the twin helper. */
    private function announcementTableReads(callable $run): int
    {
        $reads = 0;

        DB::listen(function ($query) use (&$reads): void {
            $sql = strtolower($query->sql);

            if (! str_contains($sql, self::TABLE)
                || str_contains($sql, 'sqlite_master')
                || str_contains($sql, 'information_schema')) {
                return;
            }

            if (str_starts_with(ltrim($sql), 'select')) {
                $reads++;
            }
        });

        $run();

        return $reads;
    }

    /**
     * THE APP DOOR'S DEFAULT PAGE SIZE IS A SCREENFUL, NOT HALF THE CAP.
     * =============================================================================================
     *
     * `DEFAULT_LIMIT` was 50. `MerchantAnnouncements::rows()` returns early only once `$wanted` rows
     * have been KEPT, so an app that sends no `limit` made the scan read pages until it had fifty of
     * this merchant's own -- several queries and most of the published history on every call, and
     * past `MAX_SCAN` rows the scan ceiling and its log line once per call.
     *
     * NOT A CONTRACT CHANGE, AND THAT IS CHECKED RATHER THAN ASSERTED IN PROSE. The response SHAPE
     * is untouched: the same `locale`, `live_count` and `announcements[]`, the same `status: 1`, and
     * no new status code -- CLAUDE.md records that the shipped Flutter app force-logs-out on any
     * 401, so this door's refusal shape is load-bearing and nothing here goes near it. Only the
     * DEFAULT moves, and `limit` is still caller-supplied up to the cap, so an app that wants more
     * asks for more. `SupportHelpEndpointContractTest` pins the keys; nothing pins the count.
     *
     * AND THE CAP IS STILL THE CAP: `test_the_limit_is_capped_rather_than_trusted` drives
     * `limit=999999` and reads at most a hundred, which is the half this case must not weaken.
     */
    public function test_the_app_door_asks_for_a_screenful_rather_than_half_the_cap(): void
    {
        [$merchant]  = $this->merchantWithStore();
        $theirStore  = $this->makeStore($this->makeMerchant());
        $token       = $this->tokenFor($merchant);

        /* FOUR PAGES OF HISTORY, a quarter of it platform-wide, so filling fifty takes two pages
           and filling twenty takes one. */
        $this->aMixedPlatformHistory(400, 4, (int) $theirStore->id);

        $atFifty = $this->announcementTableReads(
            fn () => \App\Support\Help\MerchantAnnouncements::feed('en', 50)
        );

        $this->assertGreaterThan(1, $atFifty,
            'Premise: on this fixture a reader asking for fifty really does read more than one page '
            . '(' . $atFifty . '). Without that the assertion below holds whatever the door sends.');

        /*
         * EVERY SHAPE THAT FALLS BACK, AND NOT JUST THE ABSENT ONE -- A SURVIVING MUTANT FOUND THIS.
         *
         * `limit()` has TWO fallback returns: a non-scalar `limit` never reaches the parse, and a
         * scalar one that `FILTER_VALIDATE_INT` refuses returns from the other. The first form of
         * this case drove only the absent `limit`, which takes the non-scalar branch -- so a mutant
         * that put a page size of its own back on the OTHER branch SURVIVED, and `?limit=abc` would
         * still have walked the history. CLAUDE.md states the rule for a print that is written
         * twice: a test that drives one copy leaves the other open, and the mutation tool is what
         * says which.
         *
         * `limit=0` IS NOT ONE OF THESE and is deliberately absent: it PARSES, so it reaches the
         * reader as a number and is clamped to 1 there. It is a caller asking for one row, not a
         * caller asking for nothing.
         */
        foreach ([
            '' => 'the app sent no limit at all',
            '?limit[]=1' => 'a non-scalar limit, which never reaches the parse',
            '?limit=abc' => 'a scalar limit the strict parse refuses',
            '?limit=5.9' => 'a scalar limit `is_numeric` would have accepted',
        ] as $query => $shape) {
            $atTheDoor = $this->announcementTableReads(
                fn () => $this->bearer($token)
                    ->getJson('api/admin/announcements' . $query)
                    ->assertStatus(200)
            );

            $this->assertSame(1, $atTheDoor,
                'GET api/admin/announcements with ' . $shape . ' read the announcement table '
                . $atTheDoor . ' times (a reader asking for fifty reads ' . $atFifty . '). The app '
                . 'door sent a page size of its own as the fallback, so the scan walks the '
                . 'published history on every call that does not name a number.');
        }

        /* THE ANSWER IS STILL AN ANSWER. A door that read one page because it returned nothing
           would satisfy the count above, which is CLAUDE.md's *"the endpoint 500s for everyone, so
           the row didn't change holds either way"* wearing a query count. */
        $body = $this->bearer($token)->getJson('api/admin/announcements');

        $body->assertStatus(200);
        $this->assertSame(1, $body->json('status'));
        $this->assertNotEmpty($body->json('data.announcements'),
            'The door answered with no announcements at all, so the query count above is the cost '
            . 'of a feed that found nothing rather than of one that found a screenful.');
    }
}
