<?php

namespace Tests\Feature\Metrics;

use App\Models\User;
use App\Support\Metrics\CouponRedemption;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P4-F120` — A MERCHANT'S COUPON-REDEMPTION TOTAL ADDED RATES TO MONEY. IT NOW REPORTS THE MONEY.
 * =================================================================================================
 *
 * OWNER RULING, 2026-12-13, verbatim: *"The authoritative financial meaning of an applied discount
 * is the actual monetary amount deducted, not the configured percentage rate… Use the existing
 * server-derived `applied_discount_amount` as the authoritative monetary value… Preserve historical
 * records… No production migration or backfill."*
 *
 * -------------------------------------------------------------------------------------------------
 *  THE DEFECT, AND WHY NO TEST SAW IT
 * -------------------------------------------------------------------------------------------------
 * `Support\Metrics\CouponRedemption` summed `order_coupon_details.coupon_discount_amount` as money.
 * `Tests\Unit\Commerce\CouponDiscountAmountProducerCensusTest` measures **seven** producers of that
 * figure, and on two of them — unflagged non-fixed-product, and flagged non-fixed-product where the
 * store HAS a shipping method configured — the value is `$coupon->discount_amount`, the CONFIGURED
 * RATE. So a 10% coupon that really took 22.00 off a 220.00 basket contributed **10.00** to the
 * merchant's total, a flat 25.00 coupon contributed its real 25.00, and the two were added together
 * as though they were the same kind of number.
 *
 * Every existing assertion on this metric uses a fixture that writes `coupon_discount_number` and
 * `coupon_discount_amount` to the SAME value — a flat coupon, where rate and money coincide — so the
 * figure was right in the fixture and wrong in the product, and no amount of running the suite would
 * have said so. **That is the shape this file exists to close**: the first case below is the one
 * where the two numbers differ, which is the only configuration that can tell the readings apart.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THE FIX IS, AND WHAT IT DELIBERATELY IS NOT
 * -------------------------------------------------------------------------------------------------
 * The metric now sums
 * `COALESCE(applied_discount_amount, coupon_discount_amount)`. `applied_discount_amount`
 * (`GAP-1401`) is server-derived at all seventeen gateway writers and at
 * `Services\CouponRedemptionRecorder`, from a source no request can reach, and is NULL exactly when
 * no writer established one.
 *
 * **IT IS NOT A COLUMN SWAP, AND THAT IS THE RULING'S "PRESERVE HISTORICAL RECORDS" CLAUSE DOING
 * WORK RATHER THAN BEING QUOTED.** Every row written before `GAP-1401` has NULL there. A swap would
 * silently re-report years of merchant history as 0.00; the `COALESCE` leaves each of those rows
 * answering exactly what it answers today. No migration, no backfill, no invented value — the third
 * case below is the one that pins it.
 *
 * **IT DOES NOT TOUCH `coupon_discount_amount` ITSELF.** Re-sourcing that column was built and
 * withdrawn on 2026-12-13 (`CouponDiscountAmountProducerCensusTest`'s docblock records why), and the
 * ruling says *"do not revive the rejected implementation"* and *"preserve existing legacy field
 * semantics wherever changing them would break compatibility"* — seventeen display sites build
 * `'-' . coupon_discount_amount . '%'` from the KEY, and two handlers read it as `$coupon_price`
 * itself, which `PartialPaymentsController::ManageDeposit()` subtracts from a deposit. The column
 * stays as it is; what changes is which figure the MONEY metric believes.
 *
 * **IT NARROWS NEITHER CAVEAT.** `COUPON_REDEMPTION_COVERAGE` / `_UNRELIABLE` are about which orders
 * recorded a redemption at all, not about which column the figure is read from. A window reaching
 * back before `P4-F134`/`P4-F135` is still both under- and over-counted. This makes the rows it DOES
 * have mean one thing instead of two — asserted in the fourth case, because a fix that quietly
 * dropped a caveat would look like an improvement.
 */
final class CouponRedemptionReportsTheMoneyTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = 1;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * `stores.created_by` is NOT NULL and the owner must be a type-`admin` row — a user whose
         * type is `admin` is the root of their own tenant (`User::creatorId()`), which is what makes
         * this a real tenant rather than a row.
         */
        $owner = User::factory()->create([
            'email' => 'coupon-money-owner@example.test',
            'type' => 'admin',
        ]);

        DB::table('stores')->insert([
            'id' => self::STORE, 'name' => 'Coupon money', 'slug' => 'coupon-money',
            'email' => 'coupon-money@example.test', 'theme_id' => 'stylique',
            'created_by' => $owner->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function placeOrder(float $finalPrice = 198.0): int
    {
        return DB::table('orders')->insertGetId([
            'product_order_id' => 'ORD-' . uniqid(),
            'product_json' => json_encode([]),
            'product_price' => 0.0, 'delivery_price' => 0.0, 'tax_price' => 0.0,
            'coupon_price' => 0.0, 'final_price' => $finalPrice,
            'currency_code' => 'USD',
            'payment_type' => 'cod', 'payment_status' => 'Unpaid',
            'store_id' => self::STORE,
            'order_date' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * A redemption row written the way the gateway writers write one.
     *
     * `$rate` goes to `coupon_discount_number` AND to `coupon_discount_amount`, because that is what
     * the two producers this defect lives on really store. `$money` goes to
     * `applied_discount_amount`, or NULL for a row written before `GAP-1401` added the column.
     */
    private function recordRedemption(int $orderId, float $rate, ?float $money): void
    {
        DB::table('order_coupon_details')->insert([
            'order_id' => $orderId, 'coupon_id' => 1, 'coupon_name' => 'TEN',
            'coupon_code' => 'TEN', 'coupon_discount_type' => 'percentage',
            'coupon_discount_number' => $rate,
            'coupon_discount_amount' => $rate,
            'applied_discount_amount' => $money,
            'coupon_final_amount' => 0.0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function total(): float
    {
        return (new CouponRedemption())->for(
            MetricScope::store(self::STORE),
            MetricWindow::allTime()
        )->total();
    }

    /**
     * THE CASE THAT COULD NOT PASS BEFORE: rate and money differ, and the money is reported.
     *
     * A 10% coupon on a 220.00 basket. The row stores the rate `10.00` in both legacy columns, as
     * the product really does on this branch, and the server-derived `22.00` in
     * `applied_discount_amount`. 10.00 is the figure this metric used to publish as the merchant's
     * coupon spend.
     */
    #[Test]
    public function test_a_percentage_redemption_reports_the_money_it_took_off_and_not_the_rate(): void
    {
        $this->recordRedemption($this->placeOrder(), rate: 10.0, money: 22.0);

        $this->assertEqualsWithDelta(22.0, $this->total(), 0.001,
            'the metric is reporting the configured RATE as the merchant\'s coupon spend. The owner '
            . 'ruled on 2026-12-13 that the authoritative figure is the money actually deducted, and '
            . '`applied_discount_amount` carries it, server-derived, on every row a writer '
            . 'established.');

        $this->assertNotEqualsWithDelta(10.0, $this->total(), 0.001,
            'premise: 10.00 is what the old reading answered, so a passing assertion above must not '
            . 'also be satisfiable by it');
    }

    /**
     * AND THE RATE IS STILL IN THE COLUMN THAT HOLDS THE RATE — *"represented separately and
     * unambiguously"*, the ruling's own words. The fix must not have achieved agreement by
     * overwriting one of the two numbers.
     */
    #[Test]
    public function test_the_configured_rate_is_still_recorded_separately_and_untouched(): void
    {
        $orderId = $this->placeOrder();
        $this->recordRedemption($orderId, rate: 10.0, money: 22.0);

        $row = DB::table('order_coupon_details')->where('order_id', $orderId)->first();

        $this->assertEqualsWithDelta(10.0, (float) $row->coupon_discount_number, 0.001,
            'the rate column must still hold the rate');
        $this->assertEqualsWithDelta(10.0, (float) $row->coupon_discount_amount, 0.001,
            'the legacy column must be byte-identical to what it held before: seventeen display '
            . 'sites print it with a per-cent sign and two handlers read the matching KEY as '
            . '`$coupon_price`, which ManageDeposit() subtracts from a deposit');
        $this->assertEqualsWithDelta(22.0, (float) $row->applied_discount_amount, 0.001,
            'and the money must be in its own column');
    }

    /**
     * HISTORY IS NOT RE-REPORTED. A row from before `GAP-1401` has NULL in the authoritative column,
     * and must still answer exactly what it answers today — not 0.00, which is what a column swap
     * would have published for every pre-2026-12-04 redemption a merchant has.
     */
    #[Test]
    public function test_a_row_written_before_the_authoritative_column_existed_is_unchanged(): void
    {
        $this->recordRedemption($this->placeOrder(), rate: 10.0, money: null);

        $this->assertEqualsWithDelta(10.0, $this->total(), 0.001,
            'a historical row no longer reports the figure it has always reported. The ruling says '
            . 'preserve historical records and forbids a backfill, so the legacy column must still '
            . 'answer wherever no writer established the money.');
    }

    /**
     * THE MIXED WINDOW, which is what a real merchant's history looks like: some rows established
     * the money and some predate the column. Each must contribute its own best figure, and the
     * total must be their sum rather than one rule applied to all of them.
     */
    #[Test]
    public function test_a_window_holding_both_kinds_of_row_sums_each_at_its_own_best_figure(): void
    {
        $this->recordRedemption($this->placeOrder(), rate: 10.0, money: 22.0);
        $this->recordRedemption($this->placeOrder(), rate: 10.0, money: null);

        $this->assertEqualsWithDelta(32.0, $this->total(), 0.001,
            'expected 22.00 (established) + 10.00 (historical). Getting 20.00 means the legacy '
            . 'column is still being read for both; getting 22.00 means the historical row '
            . 'contributed nothing.');
    }

    /**
     * THE CAVEATS SURVIVE. A change that improved a figure by quietly dropping its warning would
     * read as an improvement in every summary of it, which is why this is asserted rather than
     * assumed: the coverage caveats are about which orders recorded a redemption at all, and this
     * change says nothing about that.
     */
    #[Test]
    public function test_the_coverage_caveats_and_the_non_authoritative_verdict_are_untouched(): void
    {
        $this->recordRedemption($this->placeOrder(), rate: 10.0, money: 22.0);

        $result = (new CouponRedemption())->for(
            MetricScope::store(self::STORE),
            MetricWindow::allTime()
        );

        $this->assertFalse($result->isAuthoritative(),
            'an all-time window still reaches the period before the P4-F134/F135 recording fix, '
            . 'which is not backfilled. Reading a better column does not make the COVERAGE better.');

        $this->assertNotEmpty($result->caveats(),
            'the figure lost its caveats');

        $this->assertSame(['P4-F134', 'P4-F135'], $result->notes()['blocked_by'],
            'the blocking note must still name what blocks it');
    }
}
