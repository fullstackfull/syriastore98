<?php

namespace Tests\Feature\Marketing;

use App\Support\Metrics\CouponRedemptionsByCoupon;
use App\Support\Metrics\MetricCaveat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-001` (d) — HOW MANY TIMES EACH COUPON WAS ACTUALLY REDEEMED.
 * =================================================================================================
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `MKT-001` row: *"(d) PARTIALLY IMPLEMENTED —
 * marketing PERFORMANCE figures. **No per-coupon redemption count** or revenue... The per-coupon
 * redemption COUNT is buildable now (`CouponRedemption` already exists); the RATE figures need a
 * definition first and are recorded in the decision register, not built."*
 *
 * So this is the COUNT and nothing else. No rate is computed here and none may be added: a rate
 * needs a denominator — issued? eligible baskets? visitors? — and inventing one is precisely what
 * the row withholds.
 *
 * -------------------------------------------------------------------------------------------------
 * A REDEMPTION IS AN ORDER, NOT A ROW, AND THAT IS WHY THE COUNT IS DISTINCT
 * -------------------------------------------------------------------------------------------------
 *
 * `order_coupon_details` carries `product_order_id` beside `order_id`, so the table's shape permits
 * more than one row per order, and the pre-fix writers were not idempotent. Counting rows would
 * make one order look like several redemptions. `CouponRedemptionCoverage` counts
 * `COUNT(DISTINCT orders.id)` for exactly this reason and this follows it.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIGURE INHERITS `CouponRedemption`'S COVERAGE DOCTRINE RATHER THAN RE-DECIDING IT
 * -------------------------------------------------------------------------------------------------
 *
 * P4-F134 recorded nothing and P4-F135 recorded refusals; both fixes are forward-only, because
 * backfilling financial records is forbidden (owner decision D1). So an ALL-TIME per-coupon count
 * is sound only for a store whose record is complete, and these cases pin all three states:
 *
 *   * complete            -> the count covers every recorded order, and says so;
 *   * complete from a day -> the count covers orders from that day, and says which day;
 *   * nothing complete    -> NO COUNT AT ALL. `null`, rendered as "Not available".
 *
 * THE THIRD STATE IS NARROWER THAN IT LOOKS, AND THE FIRST DRAFT OF ITS CASE WAS RED AGAINST
 * CORRECT BEHAVIOUR. It is not "the store used the pre-fix route": dated unrecorded orders still
 * yield a complete period starting the day after the latest of them, which is the SECOND state. It
 * is reached only when the latest unrecorded redemption carries no usable `order_date`, so there is
 * no day to start after. The distinction is kept because a 0 in a Redemptions column is a claim —
 * *this coupon has never been used* — and it must be made only where the data supports it.
 */
final class CouponRedemptionsByCouponTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * A discounted order for `$store`, optionally carrying its coupon-detail row(s).
     *
     * @param  list<int>  $couponIds  one entry per detail row; repeat an id to fan a coupon out
     *                                across two rows of the SAME order, which is the shape the
     *                                distinct count exists to survive
     */
    private function discountedOrder($store, ?string $date, array $couponIds): int
    {
        $order = $this->makeOrder($store, [
            'coupon_price' => 10.00,
            'order_date' => $date,
        ]);

        foreach ($couponIds as $couponId) {
            DB::table('order_coupon_details')->insert([
                'order_id' => $order->id,
                'product_order_id' => $order->product_order_id,
                'coupon_id' => $couponId,
                'coupon_name' => 'SAVE10',
                'coupon_code' => 'SAVE10',
                'coupon_discount_type' => 'percentage',
                'coupon_discount_number' => 10,
                'coupon_discount_amount' => 10.00,
                'coupon_final_amount' => 90.00,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return (int) $order->id;
    }

    public function test_it_counts_the_orders_each_coupon_was_applied_to(): void
    {
        [, $store] = $this->makeTenant();

        $this->discountedOrder($store, '2026-11-01', [7]);
        $this->discountedOrder($store, '2026-11-02', [7]);
        $this->discountedOrder($store, '2026-11-03', [9]);

        $tally = CouponRedemptionsByCoupon::forStore((int) $store->id);

        $this->assertTrue($tally->isAvailable());
        $this->assertSame(2, $tally->countFor(7));
        $this->assertSame(1, $tally->countFor(9));
    }

    public function test_a_coupon_that_was_never_redeemed_counts_zero_when_the_record_is_complete(): void
    {
        [, $store] = $this->makeTenant();

        $this->discountedOrder($store, '2026-11-01', [7]);

        $tally = CouponRedemptionsByCoupon::forStore((int) $store->id);

        /*
         * ZERO IS A TRUE STATEMENT HERE and is the whole difference from the unavailable state
         * below: the store's record is complete, so "this coupon has not been used" is a fact.
         */
        $this->assertSame(0, $tally->countFor(9999));
    }

    public function test_two_detail_rows_on_one_order_are_one_redemption(): void
    {
        [, $store] = $this->makeTenant();

        $this->discountedOrder($store, '2026-11-01', [7, 7]);

        $tally = CouponRedemptionsByCoupon::forStore((int) $store->id);

        $this->assertSame(
            1,
            $tally->countFor(7),
            'a coupon fanned across two detail rows of ONE order is one redemption, not two'
        );
    }

    public function test_it_counts_only_this_store(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $this->discountedOrder($storeA, '2026-11-01', [7]);
        $this->discountedOrder($storeB, '2026-11-01', [7]);
        $this->discountedOrder($storeB, '2026-11-02', [7]);

        $this->assertSame(1, CouponRedemptionsByCoupon::forStore((int) $storeA->id)->countFor(7));
        $this->assertSame(2, CouponRedemptionsByCoupon::forStore((int) $storeB->id)->countFor(7));
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The three coverage states
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_complete_record_counts_all_time_and_carries_the_coverage_caveat(): void
    {
        [, $store] = $this->makeTenant();

        $this->discountedOrder($store, '2026-11-01', [7]);

        $tally = CouponRedemptionsByCoupon::forStore((int) $store->id);

        $this->assertSame(CouponRedemptionsByCoupon::ALL_TIME, $tally->coverage());
        $this->assertNull($tally->countedFrom());
        $this->assertSame([], $tally->caveats(), 'a complete record needs no caveat');
    }

    public function test_a_partly_recorded_store_counts_only_from_the_complete_day_and_says_which(): void
    {
        [, $store] = $this->makeTenant();

        // Unrecorded: the pre-fix period. The complete period starts the day AFTER this one.
        $this->discountedOrder($store, '2026-11-01', []);
        // Inside the pre-fix period but recorded anyway -- must NOT be counted.
        $this->discountedOrder($store, '2026-10-20', [7]);
        // After the boundary.
        $this->discountedOrder($store, '2026-11-05', [7]);

        $tally = CouponRedemptionsByCoupon::forStore((int) $store->id);

        $this->assertSame(CouponRedemptionsByCoupon::FROM, $tally->coverage());
        $this->assertNotNull($tally->countedFrom());
        $this->assertSame('2026-11-02', $tally->countedFrom()->toDateString());
        $this->assertSame(
            1,
            $tally->countFor(7),
            'only the redemption inside the complete period may be counted'
        );
        $this->assertSame([MetricCaveat::COUPON_REDEMPTION_COVERAGE], $tally->caveats());
    }

    public function test_a_store_whose_unrecorded_redemptions_are_undated_yields_no_count(): void
    {
        [, $store] = $this->makeTenant();

        /*
         * UNDATED, AND THAT IS WHAT MAKES THIS THE THIRD STATE RATHER THAN THE SECOND. The first
         * draft of this case used DATED unrecorded orders and was red against CORRECT behaviour:
         * `CouponRedemptionCoverage` can still start a complete period the day after the latest of
         * them, so such a store is "complete from a day" with nothing in it -- and a 0 there is a
         * true statement about a period the store really has records for. Only when the latest
         * unrecorded redemption carries no usable date is there no period to state at all.
         */
        $this->discountedOrder($store, null, []);
        $this->discountedOrder($store, null, []);

        $tally = CouponRedemptionsByCoupon::forStore((int) $store->id);

        $this->assertFalse($tally->isAvailable());
        $this->assertSame(CouponRedemptionsByCoupon::NONE, $tally->coverage());
        $this->assertNull(
            $tally->countFor(7),
            'a zero here would state that the coupon was never used, which is not what the data says'
        );
        $this->assertSame([MetricCaveat::COUPON_REDEMPTION_UNRELIABLE], $tally->caveats());
        $this->assertTrue(MetricCaveat::isBlocking($tally->caveats()[0]));
    }

    public function test_an_unresolvable_store_yields_no_count_rather_than_another_stores(): void
    {
        [, $store] = $this->makeTenant();

        $this->discountedOrder($store, '2026-11-01', [7]);

        /*
         * `getCurrentStore()` answers 0 for a principal with no store in scope, and this is the
         * fail-closed direction: no predicate would read EVERY tenant's coupon redemptions.
         */
        $tally = CouponRedemptionsByCoupon::forStore(0);

        $this->assertFalse($tally->isAvailable());
        $this->assertNull($tally->countFor(7));
    }
}
