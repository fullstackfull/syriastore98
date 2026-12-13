<?php

namespace Tests\Feature\Metrics;

use App\Models\User;
use App\Support\Metrics\CouponRedemption;
use App\Support\Metrics\MetricCaveat;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P05-10` / `P5-5` — THE PER-COUPON REPORT IS THE SAME FIGURE, GROUPED. NOT A SECOND ONE.
 * =================================================================================================
 *
 * `P05-10` was held on an owner review: *"Review P4-F134 and P4-F135 before using
 * coupon-redemption records as authoritative data"*, with the row's Gap reading *"no coupon figure
 * can be made authoritative."* The owner's 2026-12-13 pricing ruling answers precisely that — *"the
 * authoritative financial meaning of an applied discount is the actual monetary amount deducted,
 * not the configured percentage rate… use the existing server-derived `applied_discount_amount` as
 * the authoritative monetary value"* — and `CouponRedemption` already sums it.
 *
 * SO THE ONE RISK LEFT IS THE ONE THIS FILE IS ABOUT. A per-coupon report is the obvious place to
 * write a SECOND query for the same money, and two answers to one money question is exactly the
 * defect `P4-F120` named: `orders.coupon_price` and
 * `order_coupon_details.coupon_discount_amount` were both read as "the discount given" and they
 * disagree. `byCoupon()` is therefore a second GROUPING of `for()`'s query, sharing its amount
 * expression, its tenant predicate, its coverage doctrine and its caveats — and the cases below
 * assert that sharing as an arithmetic identity rather than trusting the docblock that claims it.
 *
 * WHY THE IDENTITY IS THE RIGHT ASSERTION. A merchant reading a total over a table of rows adds the
 * rows. If the two disagree they conclude one is broken, and they are right. The identity cannot be
 * satisfied by a shared helper that is wrong in both places only if something also checks a known
 * value, which is what the first two cases do.
 *
 * THE RATE/MONEY DISTINCTION IS RE-ASSERTED PER COUPON and not inherited.
 * `CouponRedemptionReportsTheMoneyTest` proves the TOTAL reports the money; a grouped query is a
 * different statement, and the honest failure mode of a copy is that it reverts to the legacy
 * column for one coupon while the total is right — which the identity alone would catch only if the
 * coupons' rates and monies happened to differ in sum. Here they are measured directly.
 */
final class CouponPerformanceIsTheSameFigureGroupedTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = 1;

    private const OTHER_STORE = 2;

    protected function setUp(): void
    {
        parent::setUp();

        /* `stores.created_by` is NOT NULL and the owner must be a type-`admin` row, which is what
           makes this a real tenant rather than a row (`User::creatorId()`). */
        $owner = User::factory()->create(['email' => 'coupon-perf-owner@example.test', 'type' => 'admin']);

        foreach ([self::STORE => 'coupon-perf', self::OTHER_STORE => 'coupon-perf-other'] as $id => $slug) {
            DB::table('stores')->insert([
                'id' => $id, 'name' => $slug, 'slug' => $slug,
                'email' => $slug . '@example.test', 'theme_id' => 'stylique',
                'created_by' => $owner->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function placeOrder(int $storeId = self::STORE, string $currency = 'USD'): int
    {
        return DB::table('orders')->insertGetId([
            'product_order_id' => 'ORD-' . uniqid('', true),
            'product_json' => json_encode([]),
            'product_price' => 0.0, 'delivery_price' => 0.0, 'tax_price' => 0.0,
            'coupon_price' => 0.0, 'final_price' => 198.0,
            'currency_code' => $currency,
            'payment_type' => 'cod', 'payment_status' => 'Unpaid',
            'store_id' => $storeId,
            'order_date' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * A redemption row written the way the gateway writers write one.
     *
     * `$rate` goes to BOTH legacy columns because that is what the two producers this defect lives
     * on really store; `$money` goes to `applied_discount_amount`, or NULL for a row written before
     * `GAP-1401` added the column.
     */
    private function recordRedemption(int $orderId, string $code, float $rate, ?float $money, int $couponId = 1): void
    {
        DB::table('order_coupon_details')->insert([
            'order_id' => $orderId, 'coupon_id' => $couponId, 'coupon_name' => $code,
            'coupon_code' => $code, 'coupon_discount_type' => 'percentage',
            'coupon_discount_number' => $rate,
            'coupon_discount_amount' => $rate,
            'applied_discount_amount' => $money,
            'coupon_final_amount' => 0.0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return list<array{coupon_id: int, code: string, orders: int, result: \App\Support\Metrics\MetricResult}> */
    private function byCoupon(int $storeId = self::STORE): array
    {
        return (new CouponRedemption())->byCoupon(
            MetricScope::store($storeId),
            MetricWindow::allTime()
        );
    }

    private function total(int $storeId = self::STORE): float
    {
        return (new CouponRedemption())->for(
            MetricScope::store($storeId),
            MetricWindow::allTime()
        )->total();
    }

    /** `code => the single-currency amount`, for a case that wants to name one coupon. */
    private function amounts(int $storeId = self::STORE): array
    {
        $amounts = [];

        foreach ($this->byCoupon($storeId) as $row) {
            $amounts[$row['code']] = round(array_sum(array_values($row['result']->byCurrency())), 2);
        }

        return $amounts;
    }

    // ----------------------------------------------------------------- the identity

    /**
     * THE ROWS ADD UP TO THE TOTAL, with three coupons whose monies are all different.
     *
     * Different on purpose: equal amounts would be satisfied by a grouping that attributed every
     * order to the first coupon, which is the most likely way to get this wrong.
     */
    #[Test]
    public function test_the_rows_add_up_to_the_total_above_them(): void
    {
        $this->recordRedemption($this->placeOrder(), 'TEN', rate: 10.0, money: 22.00, couponId: 1);
        $this->recordRedemption($this->placeOrder(), 'FIVE', rate: 5.0, money: 9.50, couponId: 2);
        $this->recordRedemption($this->placeOrder(), 'FLAT', rate: 15.0, money: 15.00, couponId: 3);

        $rows = $this->byCoupon();

        $this->assertCount(3, $rows, 'one row per coupon redeemed in the window, and no more.');

        $summed = 0.0;

        foreach ($rows as $row) {
            $summed += array_sum(array_values($row['result']->byCurrency()));
        }

        $this->assertEqualsWithDelta($this->total(), round($summed, 2), 0.001,
            'the per-coupon rows do not add up to the figure printed above them. A merchant checks '
            . 'exactly this and concludes one of the two is broken -- correctly. `byCoupon()` is a '
            . 'second GROUPING of one query, never a second aggregation, and that is the whole '
            . 'argument for it being a method on this class.');

        $this->assertEqualsWithDelta(46.50, round($summed, 2), 0.001,
            'premise: the identity above is also satisfied by two figures that are both wrong, so '
            . 'the sum is checked against a known value as well.');
    }

    /**
     * AND EACH ROW REPORTS THE MONEY, NOT THE RATE.
     *
     * `CouponRedemptionReportsTheMoneyTest` proves this of the total. A grouped query is a separate
     * statement that can revert to the legacy column for one coupon while the total stays right, so
     * it is measured per coupon here. All three rates are also plausible monies, which is why the
     * amounts and the rates are chosen to be unequal.
     */
    #[Test]
    public function test_each_coupons_row_reports_the_money_it_took_off_and_not_its_rate(): void
    {
        $this->recordRedemption($this->placeOrder(), 'TEN', rate: 10.0, money: 22.00, couponId: 1);
        $this->recordRedemption($this->placeOrder(), 'FIVE', rate: 5.0, money: 9.50, couponId: 2);

        $amounts = $this->amounts();

        $this->assertEqualsWithDelta(22.00, $amounts['TEN'] ?? -1.0, 0.001,
            'the TEN row is reporting its configured RATE. The owner ruled on 2026-12-13 that the '
            . 'authoritative figure is the money actually deducted.');

        $this->assertEqualsWithDelta(9.50, $amounts['FIVE'] ?? -1.0, 0.001,
            'the FIVE row is reporting its configured rate.');

        $this->assertNotEqualsWithDelta(10.00, $amounts['TEN'] ?? -1.0, 0.001,
            'premise: 10.00 is what the legacy reading answered for TEN, so the assertion above '
            . 'must not be able to pass against it.');
    }

    /**
     * A ROW WRITTEN BEFORE `applied_discount_amount` EXISTED STILL REPORTS ITS LEGACY FIGURE.
     *
     * The ruling's *"preserve historical records"*: the COALESCE falls back rather than re-reporting
     * a pre-`GAP-1401` row as 0.00. A column swap would have emptied every historical coupon row in
     * this report, which reads as a data loss and is one.
     */
    #[Test]
    public function test_a_row_from_before_the_authoritative_column_keeps_its_legacy_figure(): void
    {
        $this->recordRedemption($this->placeOrder(), 'OLD', rate: 12.0, money: null, couponId: 7);

        $this->assertEqualsWithDelta(12.00, $this->amounts()['OLD'] ?? -1.0, 0.001,
            'a redemption recorded before the authoritative column existed now reports 0.00, so '
            . 'every historical coupon vanished from this report while staying in the total.');
    }

    // ----------------------------------------------------------------- what a row is

    /**
     * TWO DETAIL ROWS FOR ONE ORDER ARE TWO DISCOUNTS AND ONE ORDER.
     *
     * `order_coupon_details` carries `product_order_id` beside `order_id`, so its shape permits a
     * fan-out, and the pre-fix writers were not idempotent. `CouponRedemptionsByCoupon` states the
     * rule this follows: *"a fan-out must not count one order twice."* The MONEY is summed over
     * detail rows on purpose -- two rows really are two discounts and the total sums them the same
     * way -- while the ORDER COUNT is of orders, or the report would say a coupon was used twice as
     * often as it was.
     */
    #[Test]
    public function test_a_fan_out_is_two_discounts_and_one_order(): void
    {
        $order = $this->placeOrder();

        $this->recordRedemption($order, 'TWICE', rate: 10.0, money: 11.00, couponId: 4);
        $this->recordRedemption($order, 'TWICE', rate: 10.0, money: 11.00, couponId: 4);

        $rows = $this->byCoupon();

        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]['orders'],
            'the report counts one order twice, so a coupon used once reads as used twice -- and '
            . 'any rate built on it later would be wrong by the fan-out.');

        $this->assertEqualsWithDelta(22.00, round(array_sum(array_values($rows[0]['result']->byCurrency())), 2), 0.001,
            'the money must sum the detail rows, as the total does: two recorded discounts are two '
            . 'discounts, and a report that de-duplicated them would stop adding up to the total.');
    }

    /**
     * A COUPON CODE IS REPORTED AS THE ORDER RECORDED IT, not as the coupon row says today.
     *
     * The detail row preserves the code as it was used; the coupon row can be renamed or deleted
     * afterwards. Reading the current name would state something that was never true about a past
     * order, and a DELETED coupon would drop its money out of the report while leaving it in the
     * total -- the disagreement this whole file is about. Asserted by giving the report a
     * redemption whose `coupons` row does not exist at all, which is also the commonest real case:
     * a seasonal coupon is deleted when the season ends and its orders are not.
     */
    #[Test]
    public function test_a_redemption_whose_coupon_row_is_gone_still_reports_under_its_code(): void
    {
        $this->recordRedemption($this->placeOrder(), 'DELETED', rate: 20.0, money: 30.00, couponId: 99);

        $this->assertSame(0, DB::table('coupons')->where('id', 99)->count(),
            'premise: this case is only about a deleted coupon if there is really no row.');

        $this->assertEqualsWithDelta(30.00, $this->amounts()['DELETED'] ?? -1.0, 0.001,
            'a redemption whose coupon row has been deleted is missing from the report while its '
            . 'money is still inside the total above it.');
    }

    /**
     * Largest first, so a performance report reads as one, and the code breaks a tie.
     *
     * THE TIED PAIR IS INSERTED IN REVERSE, AND THAT IS WHAT MAKES THIS CASE MEAN ANYTHING. PHP's
     * `usort` has been STABLE since 8.0, so two equal elements keep the order the database handed
     * back -- and a fixture that inserted SMALL before ZEBRA would pass with the tie-break deleted,
     * because the natural order already agrees with the expected one. Measured: that mutation
     * SURVIVED the first draft of this case. Inserting ZEBRA first makes the engine's order
     * disagree with the asserted one, so only the `strcmp` can produce it.
     */
    #[Test]
    public function test_the_rows_are_ordered_by_money_and_tie_broken_by_code(): void
    {
        $this->recordRedemption($this->placeOrder(), 'ZEBRA', rate: 1.0, money: 1.00, couponId: 3);
        $this->recordRedemption($this->placeOrder(), 'BIG', rate: 1.0, money: 90.00, couponId: 2);
        $this->recordRedemption($this->placeOrder(), 'SMALL', rate: 1.0, money: 1.00, couponId: 1);

        $this->assertSame(['BIG', 'SMALL', 'ZEBRA'], array_column($this->byCoupon(), 'code'),
            'the rows are not ordered largest-first with the code as the tie-break, so a download '
            . 'taken twice can differ in row order and read as a data change.');
    }

    // ----------------------------------------------------------------- tenancy and caveats

    /**
     * ANOTHER STORE'S COUPONS ARE NOT IN THIS STORE'S REPORT.
     *
     * `order_coupon_details` HAS NO `store_id` — measured, and stated in this metric's own
     * docblock. Its tenant predicate can only come from the order it belongs to, so a grouped query
     * written against the detail table directly would read every tenant's coupons and would not
     * even fail to compile. Two stores use the SAME code here, which is the case a predicate built
     * on the code rather than the order would pass.
     */
    #[Test]
    public function test_another_stores_redemptions_of_the_same_code_are_not_in_this_report(): void
    {
        $this->recordRedemption($this->placeOrder(self::STORE), 'SHARED', rate: 10.0, money: 5.00, couponId: 1);
        $this->recordRedemption($this->placeOrder(self::OTHER_STORE), 'SHARED', rate: 10.0, money: 7777.00, couponId: 1);

        $this->assertEqualsWithDelta(5.00, $this->amounts(self::STORE)['SHARED'] ?? -1.0, 0.001,
            "another store's redemptions of the same coupon code are inside this store's report");

        $this->assertEqualsWithDelta(7777.00, $this->amounts(self::OTHER_STORE)['SHARED'] ?? -1.0, 0.001,
            'premise: the other store really recorded the redemption, so the assertion above is '
            . 'not passing against an empty table');
    }

    /**
     * EVERY ROW CARRIES THE COVERAGE CAVEAT THE TOTAL CARRIES.
     *
     * The caveats are about which orders recorded a redemption AT ALL, not about which column the
     * figure is read from, so they are the same question about the same records for one coupon as
     * for all of them. A row that dropped them would read as an authoritative per-coupon figure
     * sitting under a total that says it is not — and a figure that dropped its caveat reads as an
     * improvement and is a regression.
     */
    #[Test]
    public function test_every_row_carries_the_same_coverage_caveats_as_the_total(): void
    {
        $this->recordRedemption($this->placeOrder(), 'TEN', rate: 10.0, money: 22.00, couponId: 1);

        $total = (new CouponRedemption())->for(MetricScope::store(self::STORE), MetricWindow::allTime());

        foreach ($this->byCoupon() as $row) {
            $this->assertSame(
                $total->caveats(),
                $row['result']->caveats(),
                "the row for {$row['code']} does not carry the same caveats as the total it is part "
                . 'of, so one of the two tells the merchant something the other denies.'
            );
        }

        $this->assertContains(MetricCaveat::FLOAT_PRECISION, $total->caveats(),
            'premise: the comparison above is vacuous if the total carries no caveats at all.');
    }
}
