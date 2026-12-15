<?php

namespace Tests\Feature\Analytics;

use App\Support\Metrics\MerchantAnalyticsFigures;
use App\Support\Metrics\PlatformAnalyticsFigures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-14` — "THE SUPER-ADMIN VIEW OF THE SAME METRICS ACROSS TENANTS", ASSERTED RATHER THAN READ.
 * =================================================================================================
 *
 * This is the one requirement in the matrix whose own `Gap` records the SAME omission happening
 * **four times**: a figure group shipped to the merchant screen and never to the operator's. Each
 * instance was found by a person re-counting the two arrays — `retention` (2026-11-22), then
 * `devices`, `profit`, `visits` and `sources` (2026-11-24), then `loyalty` (2026-12-01), which had
 * arrived under `P05-11` *after* the blocked/buildable split was measured and so could not have
 * been in either class. Nothing has ever compared the two key sets, so the fifth instance would be
 * just as silent as the first four.
 *
 * `FigureExportTest` IS NOT THIS TEST AND THE DIFFERENCE IS THE WHOLE POINT. That file asserts
 * screen-against-FILE in each direction — the merchant export carries every figure the merchant
 * screen shows, and the platform export carries every figure the platform screen shows. Both can
 * hold while a figure exists on one SCREEN and not the other, which is exactly what happened four
 * times. This file asserts merchant-screen against operator-screen.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A DECLARED BLOCKED SET AND NOT A SIMPLE SUBSET ASSERTION
 * -------------------------------------------------------------------------------------------------
 *
 * Four merchant figure groups have no cross-tenant counterpart and `P05-14`'s `Gap` establishes
 * that **every one of them is blocked**, three by an owner decision and one by the schema. A plain
 * "merchant ⊆ platform" assertion would be red today and would have to be weakened or skipped,
 * which is the opposite of a ratchet. So the four are declared WITH what blocks each, and the
 * declaration is asserted in BOTH directions:
 *
 *   - a merchant figure group in neither list fails, naming the key — that is instance five;
 *   - a blocked figure that GAINS a counterpart also fails, because the excuse is then stale and
 *     the row that records it should be re-read rather than left describing work that is done;
 *   - the owner decision each blocked entry names must EXIST in the Phase 05 register, so the
 *     excuse cannot be a plausible-looking id nobody registered;
 *   - `redemptions`' data gate is asserted against the SCHEMA, so if `order_coupon_details` ever
 *     gains a `store_id` the gate is gone and this test says so.
 *
 * NO FIGURE IS DEFINED, REDEFINED OR BUILT HERE. Which figures the operator should see is the
 * requirement's; what each one MEANS across tenants is, for the three named, the owner's.
 */
class MerchantAndPlatformFigureParityTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * MERCHANT FIGURE GROUP => ITS OPERATOR COUNTERPART.
     *
     * Only one pair is spelled differently, and it is the one a subset assertion would have got
     * wrong: the merchant screen's `customers` block is the operator's `buyers`.
     */
    private const COUNTERPART = [
        'payments' => 'payments',
        'profit' => 'profit',
        'orders' => 'orders',
        'visits' => 'visits',
        'customers' => 'buyers',
        'retention' => 'retention',
        'devices' => 'devices',
        'sources' => 'sources',
        'loyalty' => 'loyalty',
        /*
         * THE LAST FIVE, ADDED 2026-12-06, WHICH EMPTIES `BLOCKED`. Three were held by
         * `D-N41`/`D-N42` and are released by the session decision recorded above
         * `PlatformAnalyticsFigures::MAX_REFERER_ROWS` and on `campaigns()`; one was held by
         * `D-N32`, which is not answered -- the basis the merchant tile already ships is reused,
         * invents no definition and is withdrawn with its twin; and `redemptions` was held by a
         * DATA GATE THAT WAS THE WRONG FACT (see the schema premise below).
         */
        'conversion' => 'conversion',
        'channels' => 'channels',
        'deviceChannels' => 'deviceChannels',
        'campaigns' => 'campaigns',
        'redemptions' => 'redemptions',
        /*
         * `P05-10` / `P5-5`, ADDED 2026-12-13 WITH BOTH HALVES IN ONE CHANGE. The per-coupon
         * breakdown under the `redemptions` total, which was held on the owner's `P4-F134`/`P4-F135`
         * review and released by the owner's 2026-12-13 ruling naming `applied_discount_amount` as
         * the authoritative monetary value. Declared here in the SAME commit that builds it,
         * because the omission this list exists to prevent has happened four times and every one of
         * them was a figure that reached the merchant screen first.
         */
        'couponPerformance' => 'couponPerformance',

        /*
         * `D-N35`, 2026-12-13 — THE FIVE METRICS THAT REACHED NO SURFACE, DELIVERED ON BOTH SIDES
         * IN THE SAME CHANGE, which is the whole lesson of this file's own history.
         *
         * `P05-14`'s Gap *"records this omission happening four times"*: a figure shipped to the
         * merchant screen and only later to the operator's. These five were released by `D-N35`
         * (option (a), under the owner's standing delegation of routine product decisions) and the
         * counterpart was built with the tile rather than after it, so the omission does not
         * happen a fifth time. The keys are spelled identically on both sides deliberately —
         * `customers`/`buyers` is the one historical mismatch and is not a precedent worth
         * extending.
         */
        'unpaidOrders' => 'unpaidOrders',
        'cancellations' => 'cancellations',
        'refundsPaid' => 'refundsPaid',
        'netReceipts' => 'netReceipts',
        'shippingAndTax' => 'shippingAndTax',
    ];

    /**
     * MERCHANT FIGURE GROUP => WHAT BLOCKS ITS CROSS-TENANT COUNTERPART.
     *
     * **EMPTY AS OF 2026-12-06, AND THE EMPTINESS IS THE CLAIM RATHER THAN AN ABSENCE OF ONE.**
     * Every one of the five entries this list carried now has a counterpart on the operator
     * screen, so `P05-14`'s *"the SAME metrics across tenants"* is met for all thirteen merchant
     * figure groups. What each entry said, and what happened to it:
     *
     *   - `conversion` => `D-N32`. **Not answered, and not needed.** That decision is open on
     *     whether a rate divided by PAGE VIEWS is acceptable at all, with withdrawal one of its
     *     three registered options -- a product judgement, and `PHASE-05-METRIC-DEFINITIONS.md`
     *     §13 is where the basis lives. The counterpart reuses the basis the merchant screen has
     *     shipped since P5-4b rather than inventing one, so a withdrawal under `D-N32`(c) removes
     *     both tiles together. What engineering had to solve was the half `D-N32` says nothing
     *     about: a store that never logged a page view contributes no denominator, so its orders
     *     are excluded from the numerator and counted in the disclosure.
     *   - `channels` and `deviceChannels` => `D-N41`, `campaigns` => `D-N42`. **DECIDED under this
     *     session's authority to settle a product default rather than leave an approved
     *     requirement unbuilt**, and recorded where the code is: a GLOBAL ranking with the
     *     remainder carried in an *All other* row, so the column still adds up to the page-view
     *     total and a crowded-out store is counted rather than silently absent; and campaign
     *     traffic AGGREGATED by label with the number of stores behind each label printed beside
     *     it, so `D-N42`'s own hazard -- one label merging unrelated campaigns across tenants --
     *     is visible instead of hidden.
     *   - `redemptions` => a data gate. **REFUTED.** The gate was *"`order_coupon_details` carries
     *     no `store_id`"*, which is true and is not a gate: `CouponRedemption::for()` has never
     *     queried that table directly -- it joins from `orders` and takes its tenant predicate
     *     from the order, which its own docblock states, and `windowIsFullyRecorded()` already
     *     decided coverage per store and ANDed the answers for exactly this case. The column is
     *     still asserted below, now as the premise of that join rather than as an excuse.
     *
     * **AN EMPTY SET IS NOT A LICENCE TO PARK THE NEXT ONE HERE.** A figure group may return to
     * this list only with a blocker that `test_each_blocker_names_a_registered_owner_decision_or_a_measurable_data_gate`
     * can verify, and `test_no_merchant_figure_group_is_declared_blocked` records the emptiness
     * itself so a new entry is a deliberate, reviewed edit rather than a quiet one.
     *
     * @var array<string, string>
     */
    private const BLOCKED = [];

    /**
     * KEYS OF `forStore()` THAT ARE NOT FIGURE GROUPS.
     *
     * `coverage` is the ledger's own statement about what it can vouch for (the operator array
     * carries its own), `visitCoverage` is the page-view log's own statement of the same kind
     * (`ANA-004`(f)), and `period` and `comparisons` are the control's state rather than figures.
     * Declared rather than filtered by shape, so a real figure group cannot hide among them.
     *
     * AND "CANNOT HIDE" IS NOW MEASURED RATHER THAN PROMISED. This list is the one way out of the
     * assertion above, so a figure group added to it would be undeclared parity wearing an
     * exemption. `test_nothing_on_this_list_has_the_shape_of_a_figure` reads each one's SHAPE: a
     * tile is an array carrying `value` and a breakdown is an array carrying `rows`, which is how
     * `FigureCsv` tells them apart, and nothing on this list may be either.
     */
    private const NOT_A_FIGURE_GROUP = [
        'coverage',
        'visitCoverage',
        'period',
        'comparisons',
        /*
         * ANA-008(d). A MAP OF PROVENANCE SENTENCES, ONE PER COUNT ON THE SCREEN — a statement
         * about WHERE each figure was read from, not a figure. It carries neither `value` nor
         * `rows`, which is how `FigureCsv` tells a tile from a breakdown, so it is neither.
         *
         * IT IS NOT `BLOCKED` AND IT IS NOT A MISSING COUNTERPART. The operator's own source
         * statements already exist on `/platform/revenue` (`SaasRevenueFigures::forPlatform()`,
         * §20/§21, `PlatformRevenueFiguresStateTheirSourceTest`), which is where `ANA-008`(d)'s
         * operator half was already discharged; `PlatformAnalyticsFigures` is a different screen
         * and declaring a twin here would assert a parity obligation `P05-14` does not make.
         */
        'figureSources',
    ];

    /** OPERATOR FIGURES WITH NO MERCHANT TWIN, by design: a merchant is one store. */
    private const PLATFORM_ONLY = ['stores', 'coverage'];

    /** @return array<string, mixed> */
    private function merchantFigures(): array
    {
        [, $store] = $this->makeTenant();

        return MerchantAnalyticsFigures::forStore((int) $store->id, 'USD');
    }

    /** @return array<string, mixed> */
    private function platformFigures(): array
    {
        $this->makeTenant();

        return PlatformAnalyticsFigures::forPlatform();
    }

    /**
     * THE PREMISE, so none of the iterations below can be vacuous: both arrays are non-empty, and
     * the merchant array really does hold at least one key from each declared class.
     */
    public function test_both_screens_produce_figures_and_the_declarations_are_reached(): void
    {
        $merchant = $this->merchantFigures();
        $platform = $this->platformFigures();

        $this->assertNotEmpty($merchant, 'premise: the merchant screen produced no figures at all');
        $this->assertNotEmpty($platform, 'premise: the operator screen produced no figures at all');

        $this->assertArrayHasKey('orders', $merchant, 'premise: a counterpart key is reached');
        /*
         * `conversion` STOOD HERE AS "a blocked key is reached" UNTIL 2026-12-06 and it is now a
         * counterpart, so the premise it served has nothing left to reach -- `BLOCKED` is empty.
         * It is kept as a counterpart premise rather than deleted, because it is the figure whose
         * absence was the longest-standing of the five and the one a reader is most likely to
         * expect to find missing.
         */
        $this->assertArrayHasKey('conversion', $merchant, 'premise: the last counterpart added is reached');
        $this->assertArrayHasKey('coverage', $merchant, 'premise: a non-figure key is reached');
        $this->assertArrayHasKey('stores', $platform, 'premise: a platform-only key is reached');
    }

    /**
     * INSTANCE FIVE FAILS HERE. A merchant figure group is either delivered across tenants or
     * declared blocked with what blocks it; a new one is in neither list and this names it.
     */
    public function test_every_merchant_figure_group_has_an_operator_counterpart_or_a_named_blocker(): void
    {
        $merchant = $this->merchantFigures();
        $platform = $this->platformFigures();

        foreach (array_keys($merchant) as $key) {
            if (in_array($key, self::NOT_A_FIGURE_GROUP, true)) {
                continue;
            }

            if (array_key_exists($key, self::BLOCKED)) {
                continue;
            }

            $this->assertArrayHasKey($key, self::COUNTERPART,
                "`{$key}` is a merchant figure group with no declared operator counterpart and no "
                .'declared blocker. `P05-14` is "the SAME metrics across tenants" and its own Gap '
                .'records this omission happening four times. Either build the counterpart, or '
                .'declare what blocks it here and on the row.');

            $this->assertArrayHasKey(self::COUNTERPART[$key], $platform,
                "`{$key}` is declared to have the operator counterpart `"
                .self::COUNTERPART[$key].'`, and the operator screen does not produce it.');
        }
    }

    /**
     * THE EXEMPTION LIST IS NOT A HIDING PLACE, asserted on the SHAPE of what it names.
     *
     * Every key the parity assertion skips is skipped because this list names it, so the cheapest
     * way to ship an undeclared figure group is to add its key here. `FigureCsv` already knows
     * what a figure looks like -- `rows()` reads `value`, `breakdownRows()` reads `rows` -- and
     * that is the test applied: an exempt key may be an object (`coverage`, `visitCoverage`) or a
     * plain array of control state (`period`, `comparisons`), and may not be either figure shape.
     *
     * BOTH DIRECTIONS, because a list naming keys the array does not have would also pass. Each
     * one must really be in `forStore()`'s output, so a renamed figure cannot leave a stale
     * exemption behind that silently covers the next key of the same name.
     */
    public function test_nothing_on_this_list_has_the_shape_of_a_figure(): void
    {
        $merchant = $this->merchantFigures();

        foreach (self::NOT_A_FIGURE_GROUP as $key) {
            $this->assertArrayHasKey($key, $merchant,
                "`{$key}` is declared not to be a figure group and the merchant screen does not "
                .'produce it at all. A stale exemption covers the next key that takes the name.');

            if (! is_array($merchant[$key])) {
                continue;
            }

            $this->assertArrayNotHasKey('value', $merchant[$key],
                "`{$key}` is declared not to be a figure group and carries a `value`, which is "
                .'what `FigureCsv::rows()` reads a tile from. Declare its operator counterpart or '
                .'what blocks it; the exemption list is for coverage objects and control state.');

            $this->assertArrayNotHasKey('rows', $merchant[$key],
                "`{$key}` is declared not to be a figure group and carries `rows`, which is what "
                .'`FigureCsv::breakdownRows()` reads a breakdown from. Declare its operator '
                .'counterpart or what blocks it.');
        }
    }

    /**
     * THE EMPTINESS IS ASSERTED AS A FACT, so the two loops below cannot become vacuous in silence.
     *
     * Every assertion keyed on `BLOCKED` iterates a list that is now empty, and an empty loop
     * passes whatever the code does -- which is exactly the shape this project calls a test that
     * passes for the wrong reason. So the state itself is the assertion: `P05-14` has no merchant
     * figure group without a cross-tenant counterpart, and an edit that puts one back here fails
     * this method and has to say why in the same breath as the blocker it adds.
     *
     * IT IS NOT A LICENCE TO PARK A RED FIGURE HERE. The entry would also have to satisfy
     * `test_each_blocker_names_a_registered_owner_decision_or_a_measurable_data_gate`, which
     * refuses a blocker that is not a registered decision or a measurable fact about the schema.
     */
    public function test_no_merchant_figure_group_is_declared_blocked(): void
    {
        $this->assertSame([], self::BLOCKED,
            'a merchant figure group is declared to have no cross-tenant counterpart. That was '
            .'true of five groups until 2026-12-06 and is now true of none: three were released '
            .'by a recorded product decision, one reuses the basis its merchant twin already '
            .'ships, and one was blocked by a measurement that turned out to be the wrong fact. '
            .'If a new group genuinely cannot cross tenants, say so on `P05-14` as well as here.');

        $merchant = $this->merchantFigures();

        foreach (array_keys($merchant) as $key) {
            if (in_array($key, self::NOT_A_FIGURE_GROUP, true)) {
                continue;
            }

            $this->assertArrayHasKey($key, self::COUNTERPART,
                "`{$key}` has no operator counterpart and nothing declares why. With `BLOCKED` "
                .'empty, every merchant figure group must be delivered across tenants.');
        }
    }

    /**
     * THE OTHER DIRECTION, which is what stops the declaration becoming an excuse that outlives
     * its reason. A blocked figure that has quietly gained a counterpart fails here, so the row
     * carrying "every one is blocked" gets re-read instead of ageing.
     *
     * IT IS A LOOP OVER AN EMPTY LIST TODAY -- see
     * `test_no_merchant_figure_group_is_declared_blocked`, which asserts that emptiness so this
     * method's silence is a measured state rather than an unnoticed one. It is kept because the
     * next entry added to `BLOCKED` needs it on the day it is added, and a reviewer re-deriving it
     * then would have to rediscover why both directions are needed.
     */
    public function test_a_blocked_figure_that_gains_a_counterpart_fails_rather_than_staying_declared(): void
    {
        $platform = $this->platformFigures();

        /*
         * THE PREMISE IS ALSO WHAT KEEPS THIS METHOD FROM BEING *RISKY* RATHER THAN MERELY
         * VACUOUS. With `BLOCKED` empty the loop makes no assertion at all, and PHPUnit reports a
         * method with none as risky -- a warning in every run of the Feature suite, which trains a
         * reader to ignore warnings. So the operator screen's own non-emptiness is asserted here:
         * it is the fact the loop would stand on, it is cheap, and it fails if `forPlatform()`
         * stops producing figures, which is the one way this method could be lying.
         */
        $this->assertNotEmpty($platform,
            'premise: the operator screen produced no figures at all, so a "blocked figure has no '
            .'counterpart" check would pass for every key whatever the code does.');

        foreach (array_keys(self::BLOCKED) as $key) {
            $this->assertArrayNotHasKey($key, $platform,
                "`{$key}` is declared blocked and the operator screen now produces it. That is good "
                .'news and a stale declaration: remove it from BLOCKED, add it to COUNTERPART, and '
                .'correct `P05-14`, which says every blocked one is still blocked.');
        }
    }

    /** A typo or a renamed operator key is not a platform-only figure, and this tells them apart. */
    public function test_every_operator_figure_is_a_counterpart_or_a_declared_platform_only_figure(): void
    {
        $platform = $this->platformFigures();

        $counterparts = array_values(self::COUNTERPART);

        foreach (array_keys($platform) as $key) {
            if (in_array($key, self::PLATFORM_ONLY, true)) {
                continue;
            }

            $this->assertContains($key, $counterparts,
                "the operator screen produces `{$key}`, which is neither a declared merchant "
                .'counterpart nor a declared platform-only figure. A renamed or misspelled key '
                .'looks exactly like this.');
        }
    }

    /**
     * EACH EXCUSE IS TIED TO SOMETHING THAT EXISTS. An owner decision must be a row in the Phase 05
     * register; the data gate must be a fact about the schema.
     */
    public function test_each_blocker_names_a_registered_owner_decision_or_a_measurable_data_gate(): void
    {
        $register = file_get_contents(base_path('docs/development/phase-5/PHASE-05-OWNER-DECISION-REGISTER.md'));

        $this->assertNotFalse($register, 'premise: the Phase 05 owner decision register is readable');

        foreach (self::BLOCKED as $key => $blocker) {
            if ($blocker === 'data gate') {
                continue;
            }

            $this->assertStringContainsString('| **'.$blocker.'** |', $register,
                "`{$key}` is declared blocked by `{$blocker}`, which is not a row in the Phase 05 "
                .'owner decision register. An unregistered id is an opinion, not a decision.');
        }

        /*
         * THE SCHEMA FACT THAT USED TO BE `redemptions`' BLOCKER, KEPT AND RE-AIMED.
         *
         * `P05-14` declared the cross-tenant redemption figure blocked because a redemption has to
         * be attributed to a store and `order_coupon_details` carries no `store_id`. The column
         * really is absent -- that half was measured correctly -- and it was never the gate:
         * `CouponRedemption::for()` joins from `orders` and takes its tenant predicate from the
         * order. So the measurement is retained as the PREMISE OF THAT JOIN. If the column ever
         * arrives, the join is no longer the only way to attribute a redemption and this says so,
         * which is the same service the assertion gave in its old role.
         */
        $this->assertTrue(Schema::hasTable('order_coupon_details'),
            'premise: the redemption table exists, so its columns are worth asking about');

        $this->assertFalse(Schema::hasColumn('order_coupon_details', 'store_id'),
            '`order_coupon_details` now carries a `store_id`. `CouponRedemption::for()` attributes '
            .'a redemption by joining from `orders` BECAUSE that column does not exist; re-read '
            .'that metric and `P05-14` now that it does.');
    }
}
