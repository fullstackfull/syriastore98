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
    ];

    /**
     * MERCHANT FIGURE GROUP => WHAT BLOCKS ITS CROSS-TENANT COUNTERPART.
     *
     * Verbatim from `P05-14`'s `Gap`, which measured the split as 4 buildable / 3 owner-decision /
     * 1 data-gated and shipped all four buildable ones.
     */
    private const BLOCKED = [
        'conversion' => 'D-N32',
        'channels' => 'D-N41',
        'campaigns' => 'D-N42',
        'redemptions' => 'data gate',
    ];

    /**
     * KEYS OF `forStore()` THAT ARE NOT FIGURE GROUPS.
     *
     * `coverage` is the ledger's own statement about what it can vouch for (the operator array
     * carries its own), and `period` and `comparisons` are the control's state rather than figures.
     * Declared rather than filtered by shape, so a real figure group cannot hide among them.
     */
    private const NOT_A_FIGURE_GROUP = ['coverage', 'period', 'comparisons'];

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
        $this->assertArrayHasKey('conversion', $merchant, 'premise: a blocked key is reached');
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
     * THE OTHER DIRECTION, which is what stops the declaration becoming an excuse that outlives
     * its reason. A blocked figure that has quietly gained a counterpart fails here, so the row
     * carrying "every one is blocked" gets re-read instead of ageing.
     */
    public function test_a_blocked_figure_that_gains_a_counterpart_fails_rather_than_staying_declared(): void
    {
        $platform = $this->platformFigures();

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
         * `redemptions` IS THE DATA-GATED ONE, and the gate is a missing column rather than a
         * sentence: a cross-tenant redemption figure has to attribute each redemption to a store,
         * and `order_coupon_details` carries no `store_id`. Asserted against the live schema so the
         * day the column arrives this test says the gate is gone.
         */
        $this->assertTrue(Schema::hasTable('order_coupon_details'),
            'premise: the redemption table exists, so its columns are worth asking about');

        $this->assertFalse(Schema::hasColumn('order_coupon_details', 'store_id'),
            '`order_coupon_details` now carries a `store_id`, so `redemptions` is no longer blocked '
            .'by the data gate `P05-14` names. Re-read that row before leaving it declared.');
    }
}
