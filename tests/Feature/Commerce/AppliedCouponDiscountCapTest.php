<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\OrderCouponDetail;
use App\Models\Product;
use App\Support\Commerce\AppliedCouponDiscount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * `GAP-1401` / `PRICE-007` -- A REFUND NO LONGER DEDUCTS A DISCOUNT THE SHOPPER NEVER RECEIVED.
 * =================================================================================================
 *
 * OWNER AUTHORISATION, 2026-12-04: *"Financial records and payable-total reconciliation must use
 * the actual applied monetary discount, not the coupon's configured value (a 20%-off coupon on a
 * 50-unit order is a 10-unit discount, and a fixed-amount coupon larger than the subtotal is
 * capped). Preserve historical rows and backward-compatible API semantics -- do not silently
 * rewrite historical order values."*
 *
 * Both halves of that instruction are asserted here, and the second is asserted FIRST, because it
 * is the one a fix of this shape breaks by accident: `test_a_historical_row_...` drives the exact
 * fixture the suite already carries -- `applied_discount_amount` NULL -- and pins the figure the
 * shipped code produces. If the cap ever stops being conditional, that case fails and says so.
 *
 * THE FIXTURE IS ONE 100.00 LINE, FULLY RETURNED, UNDER A FLAT COUPON CONFIGURED AT 7.00:
 *
 *     applied_discount_amount   deduction   reconstruction   who this is
 *     ------------------------  ----------  ---------------  -------------------------------------
 *     NULL (historical)          7.00         93.00          every order written before the column
 *     0.00 (server applied none) 0.00        100.00          `GAP-1401`'s measured order-save case
 *     20.00 (configured 50.00)  20.00         80.00          a flat coupon capped at the subtotal
 *
 * THE DIRECTION WAS ONCE ALWAYS THE SAME, AND SINCE 2026-12-14 IT IS NOT -- which is a change of
 * contract and not a loosening, so it is recorded here rather than only at the case. While the
 * recorded figure was a CAP the deduction could only shrink and the reconstruction only grow. The
 * owner decision of 2026-12-14 (*"prorate actual applied discounts fairly across returned items"*,
 * `GAP-261`) makes it the BASIS, because `GAP-261`'s measured order records a configured 0.00
 * beside an applied 100.00 and a figure that may only lower the deduction cannot fix that. So
 * where the recorded figure is at or below today's deduction the one-directional guarantee still
 * holds and is still asserted; above it, the recorded figure wins.
 * `test_the_recorded_applied_figure_is_the_deduction_and_is_bounded` drives both branches as a
 * property over the whole grid rather than trusting the three rows above, and names what is given
 * up.
 *
 * @see \App\Support\Commerce\AppliedCouponDiscount
 * @see \App\Support\Commerce\ProratedReturnDiscount  the proration the applied figure now feeds
 * @see \Tests\Feature\Commerce\ReturnedTotalCouponResidualTest  the residual, CLOSED 2026-12-14
 * @see \Tests\Feature\Commerce\ProratedReturnDiscountTest  where that closure is measured
 */
final class AppliedCouponDiscountCapTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = 4101;

    private const PRODUCT = 41001;

    private const LINE = 100.00;

    private const TAX = 0.00;

    /*
    |--------------------------------------------------------------------------
    | PREMISES
    |--------------------------------------------------------------------------
    */

    /** The column this suite reasons about is one the migrations ship, not one the test invents. */
    public function test_premise_the_applied_discount_column_is_in_the_migrated_schema(): void
    {
        $this->assertTrue(
            Schema::hasColumn('order_coupon_details', 'applied_discount_amount'),
            'order_coupon_details.applied_discount_amount is missing, so every case below is '
            . 'measuring a column that does not exist and the cap can never engage in production.'
        );
    }

    /**
     * AND IT IS NOT MASS-ASSIGNABLE, which is what keeps a caller off a money ceiling.
     *
     * `GAP-413`: `PaymentService` still writes `coupon_discount_amount` from the request on one
     * branch. The cap must not be reachable the same way, so the column is absent from `$fillable`
     * and the writers set it explicitly. A future `create($request->all())` would then drop it
     * rather than honour it.
     */
    public function test_premise_the_applied_discount_column_is_not_mass_assignable(): void
    {
        $this->assertNotContains(
            'applied_discount_amount',
            (new OrderCouponDetail())->getFillable(),
            'applied_discount_amount became mass-assignable. It caps a refund entitlement, so a '
            . 'caller who can write it can raise their own ceiling -- the hazard GAP-413 records '
            . 'for coupon_discount_amount one column along.'
        );
    }

    /**
     * AND A ROLLBACK DESTROYS NOTHING. `down()` IS A DOCUMENTED NO-OP, ASSERTED RATHER THAN READ.
     *
     * The migration's `down()` dropped the column BECAUSE it existed. `CLAUDE.md` §1 records that
     * exact shape: two GATE F drafts did it and a rollback against a copy of production destroyed
     * all 45 `products.cost_price` values and both `delivery_boys` commission columns. The whole
     * point of this column is that a server-derived figure, written once at checkout, caps a
     * refund -- nothing reconstructs it from the other three columns, which is the argument the
     * migration's own docblock makes for adding it. So a `migrate:rollback` must not be able to
     * throw it away, and `add_name_normalised_to_products_table`,
     * `add_product_name_snapshot_to_carts_table` and `add_referral_columns_to_customers_table`
     * are all no-ops for the same reason. Found by an independent review, 2026-12-05.
     *
     * `down()` is called TWICE, as `AcknowledgementMigrationRollsBackTest` does: a no-op has to be
     * idempotent, and `migrate:rollback` runs over whatever state it finds.
     */
    public function test_the_migrations_rollback_keeps_the_column_and_its_values(): void
    {
        $rowId = DB::table('order_coupon_details')->insertGetId([
            'product_order_id' => 'KEEP-90001', 'coupon_id' => 1, 'coupon_code' => 'KEEP',
            'coupon_discount_type' => 'flat', 'coupon_discount_number' => 7.00,
            'coupon_discount_amount' => 7.00, 'coupon_final_amount' => 93.00,
            'applied_discount_amount' => 3.25,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(3.25, round((float) DB::table('order_coupon_details')
            ->where('id', $rowId)->value('applied_discount_amount'), 2),
            'premise: there is a recorded figure to lose.');

        $migration = require base_path(
            'database/migrations/2026_12_04_000100_add_applied_discount_amount_to_order_coupon_details.php'
        );

        $migration->down();
        $migration->down();

        $this->assertTrue(
            Schema::hasColumn('order_coupon_details', 'applied_discount_amount'),
            'a rollback DROPPED applied_discount_amount. On a live table that destroys every '
            . 'recorded applied discount, and the refund ceiling silently reverts to deducting '
            . 'the coupon\'s configured value for every order written since the column landed.'
        );

        $this->assertSame(3.25, round((float) DB::table('order_coupon_details')
            ->where('id', $rowId)->value('applied_discount_amount'), 2),
            'a rollback altered or lost a recorded applied discount.');
    }

    /*
    |--------------------------------------------------------------------------
    | THE OWNER'S SECOND CLAUSE: HISTORICAL ROWS ARE UNTOUCHED
    |--------------------------------------------------------------------------
    */

    /**
     * A row with no recorded applied discount produces EXACTLY the figure it always has.
     *
     * 100.00 of returned goods less the 7.00 configured flat coupon = 93.00. This is the shipped
     * behaviour and it must survive the change, because it is the behaviour of every order ever
     * written.
     */
    public function test_a_historical_row_with_no_recorded_applied_discount_is_unchanged(): void
    {
        $order = $this->orderWithOneLine();
        $this->attachCoupon($order, 'flat', 7.00, applied: null);

        $this->assertSame(
            93.00,
            $this->reconstruct($order),
            'a historical row (applied_discount_amount NULL) changed its answer. The owner '
            . 'authorisation forbids rewriting historical order values, so the cap must be '
            . 'conditional on a figure a writer actually established.'
        );
    }

    /** The same, for a percentage coupon: 100.00 less 10% = 90.00, as shipped. */
    public function test_a_historical_percentage_row_is_unchanged(): void
    {
        $order = $this->orderWithOneLine();
        $this->attachCoupon($order, 'percentage', 10.00, applied: null);

        $this->assertSame(90.00, $this->reconstruct($order));
    }

    /** And an order with no coupon at all deducts nothing, before and after. */
    public function test_control_an_order_with_no_coupon_row_deducts_nothing(): void
    {
        $order = $this->orderWithOneLine();

        $this->assertSame(self::LINE, $this->reconstruct($order));
    }

    /*
    |--------------------------------------------------------------------------
    | THE DEFECT
    |--------------------------------------------------------------------------
    */

    /**
     * `GAP-1401`'s MEASURED CASE: the server subtracted nothing, so the refund deducts nothing.
     *
     * `POST api/{slug}/order-save` with a `fixed product discount` coupon configured at 7.00 wrote
     * `final_price` 100.00 -- the basket lost nothing -- beside a recorded coupon of 7.00. Before
     * this change, returning the 100.00 line reconstructed 93.00 and the shopper lost 7.00 of a
     * discount they were never given.
     */
    public function test_a_discount_the_server_never_applied_is_no_longer_deducted(): void
    {
        $order = $this->orderWithOneLine();
        $this->attachCoupon($order, 'fixed product discount', 7.00, applied: 0.00);

        $this->assertSame(
            self::LINE,
            $this->reconstruct($order),
            'the refund still deducts 7.00 for a coupon the server recorded as having applied '
            . '0.00. That is GAP-1401: a discount the shopper never received, taken off their '
            . 'refund.'
        );
    }

    /** A FLAT COUPON CAPPED AT THE SUBTOTAL: configured 50.00, really applied 20.00. */
    public function test_a_capped_flat_coupon_deducts_only_what_was_applied(): void
    {
        $order = $this->orderWithOneLine();
        $this->attachCoupon($order, 'flat', 50.00, applied: 20.00);

        $this->assertSame(
            80.00,
            $this->reconstruct($order),
            'the configured 50.00 was deducted where the order only ever lost 20.00.'
        );
    }

    /**
     * A PERCENTAGE COUPON WHOSE SCOPE EXCLUDED MOST OF THE BASKET: configured 50%, applied 10.00.
     *
     * `Coupon::$applied_product` / `$exclude_categories` / `sale_items` all narrow what a
     * percentage coupon reaches, so the configured rate over the returned subset can be far more
     * than the order lost.
     */
    public function test_a_scope_limited_percentage_coupon_deducts_only_what_was_applied(): void
    {
        $order = $this->orderWithOneLine();
        $this->attachCoupon($order, 'percentage', 50.00, applied: 10.00);

        $this->assertSame(90.00, $this->reconstruct($order));
    }

    /**
     * AND THE PERCENTAGE ARM IS UNTOUCHED WHEN THE TWO AGREE, which is the common case.
     *
     * A 10% coupon on this 100.00 basket really takes off 10.00, so the cap binds nothing and the
     * figure is the shipped 90.00. Without this control the suite could not distinguish "the cap
     * is correct" from "the cap replaced the formula".
     */
    public function test_control_a_percentage_coupon_whose_applied_figure_agrees_is_unchanged(): void
    {
        $order = $this->orderWithOneLine();
        $this->attachCoupon($order, 'percentage', 10.00, applied: 10.00);

        $this->assertSame(90.00, $this->reconstruct($order));
    }

    /*
    |--------------------------------------------------------------------------
    | THE PROPERTY, OVER THE GRID
    |--------------------------------------------------------------------------
    */

    /**
     * THE RECORDED APPLIED FIGURE IS THE DEDUCTION, FOR ANY PAIR OF FIGURES, AND IT IS BOUNDED AT
     * BOTH ENDS.
     *
     * **THIS CASE WAS `test_the_cap_can_never_raise_the_deduction` UNTIL 2026-12-14 AND ITS FIRST
     * ASSERTION WAS THE OPPOSITE OF THIS ONE.** It asserted that the reconstruction can only ever
     * grow -- *"a cap moves in one direction only"* -- which was true while `applied_discount_amount`
     * was a CAP on the configured figure. The owner's decision of 2026-12-14 makes it the BASIS:
     * *"Prorate actual applied discounts fairly across returned items"*, with `GAP-261`'s own
     * measured case being an order whose configured number is 0.00 beside an applied discount of
     * 100.00 -- so a figure that may only lower the deduction cannot fix it, and `min(configured,
     * applied)` answers 0.00 there however it is prorated. The case is rewritten rather than
     * deleted, over the same grid and the same fixture, and the properties below are what now hold.
     *
     * WHAT IS GIVEN UP, SAID PLAINLY. For the 33 grid pairs where the recorded applied figure
     * EXCEEDS today's configured deduction the reconstruction is now LOWER than the shipped one,
     * which on the entitlement ceiling is the direction the old assertion was written to forbid.
     * Three things bound that: `applied_discount_amount` is reachable by no request (absent from
     * `$fillable` and from every `forceFill()` in `app/`, written only from a server-derived
     * figure -- the premise case above asserts the first half); it cannot honestly exceed what the
     * order lost, so such a pair is a synthetic one; and `min(applied, goods)` below keeps the
     * reconstruction at or above the stored total whatever is recorded. The one-directional
     * guarantee is still asserted, for the population it is true of, by the first branch here.
     *
     * @dataProvider grid
     */
    public function test_the_recorded_applied_figure_is_the_deduction_and_is_bounded(string $type, float $configured, ?float $applied): void
    {
        $order = $this->orderWithOneLine();
        $this->attachCoupon($order, $type, $configured, applied: $applied);
        $capped = $this->reconstruct($order);

        $plain = $this->orderWithOneLine(suffix: 'B');
        $this->attachCoupon($plain, $type, $configured, applied: null);
        $shipped = $this->reconstruct($plain);

        if ($applied === null) {
            $this->assertSame(
                $shipped,
                $capped,
                sprintf(
                    'a row that establishes no applied figure must answer EXACTLY the shipped '
                    . 'figure for %s configured %.2f. That is the owner authorisation\'s '
                    . '"preserve historical records", and it is every row written before the '
                    . 'applied_discount_amount migration.',
                    $type,
                    $configured
                )
            );
        }

        if ($applied !== null && $applied <= min($configured, self::LINE)) {
            $this->assertGreaterThanOrEqual(
                $shipped,
                $capped,
                sprintf(
                    'GAP-1401\'s one-directional guarantee is broken for %s configured %.2f '
                    . 'applied %.2f. Where the recorded applied figure is at or below today\'s '
                    . 'deduction it may only shrink it, so the reconstruction may only grow -- '
                    . 'toward what the shopper actually paid.',
                    $type,
                    $configured,
                    $applied
                )
            );
        }

        $this->assertLessThanOrEqual(
            self::LINE,
            $capped,
            'the reconstruction exceeded the value of the returned line, so the ceiling is now '
            . 'above what the shopper was ever charged for it.'
        );

        $this->assertGreaterThanOrEqual(
            0.0,
            $capped,
            sprintf(
                'the reconstruction went NEGATIVE for %s configured %.2f applied %s, which would '
                . 'put the refund ceiling below the order\'s own stored total. '
                . 'ProratedReturnDiscount caps the basis at the value of the goods it came off '
                . 'precisely so that an implausibly large recorded figure cannot do this.',
                $type,
                $configured,
                $applied === null ? 'NULL' : number_format($applied, 2)
            )
        );
    }

    /** @return iterable<string, array{0: string, 1: float, 2: ?float}> */
    public static function grid(): iterable
    {
        foreach (['flat', 'percentage', 'fixed product discount'] as $type) {
            foreach ([0.00, 7.00, 10.00, 50.00, 500.00] as $configured) {
                foreach ([null, 0.00, 1.00, 10.00, 99.99, 1000.00] as $applied) {
                    yield sprintf('%s cfg %.2f applied %s', $type, $configured,
                        $applied === null ? 'NULL' : number_format($applied, 2))
                        => [$type, $configured, $applied];
                }
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | UNREADABLE AND HOSTILE VALUES
    |--------------------------------------------------------------------------
    */

    /** An unreadable stored value reads as UNKNOWN, not as a cap invented out of its digits. */
    public function test_an_unreadable_applied_figure_is_treated_as_unknown(): void
    {
        $detail = new OrderCouponDetail();
        $detail->forceFill(['applied_discount_amount' => '7abc']);

        $this->assertNull(
            AppliedCouponDiscount::capFor($detail),
            '"7abc" produced a 7.00 cap. GAP-1105 records the same bare-cast hazard on the line '
            . 'values one method along: a cast invents money out of unreadable bytes.'
        );
    }

    /** A negative stored value is floored at zero rather than inflating the reconstruction. */
    public function test_a_negative_applied_figure_is_floored_at_zero(): void
    {
        $detail = new OrderCouponDetail();
        $detail->forceFill(['applied_discount_amount' => -25.00]);

        $this->assertSame(0.0, AppliedCouponDiscount::capFor($detail));
    }

    /** No coupon row at all is the same unknown, and must not throw. */
    public function test_no_detail_row_is_unknown(): void
    {
        $this->assertNull(AppliedCouponDiscount::capFor(null));
        $this->assertSame(7.0, AppliedCouponDiscount::cappedDeduction(7.0, null));
    }

    /*
    |--------------------------------------------------------------------------
    | BOTH COPIES OF THE FORMULA
    |--------------------------------------------------------------------------
    */

    /**
     * THE LIVE SUMMATION IN `product_return()` TAKES THE SAME CAP.
     *
     * `returnedAmountOf()` reconstructs the base; `performProductReturn()` writes the money. The
     * two have drifted before -- `SecondReturnTotalTest` and `RefundReconstructionConsistencyTest`
     * both exist because of it -- so this case drives the REAL door and reads the stored columns,
     * rather than asserting that two source fragments look alike.
     *
     * One 100.00 line, no tax, no carriage, a 7.00 flat coupon the server applied 0.00 of:
     * `orders.return_price` must record the full 100.00 that came back.
     */
    public function test_the_live_return_writer_takes_the_same_cap(): void
    {
        $order = $this->orderWithOneLine();
        $this->attachCoupon($order, 'flat', 7.00, applied: 0.00);

        $result = Order::product_return([
            'order_id' => $order->id,
            'product_id' => self::PRODUCT,
            'variant_id' => 0,
        ]);

        $this->assertSame('success', $result['status'] ?? null,
            'premise: the return was accepted: ' . ($result['message'] ?? ''));

        $fresh = Order::withoutGlobalScopes()->findOrFail($order->id);

        $this->assertSame(
            self::LINE,
            round((float) $fresh->return_price, 2),
            'the live writer still records 93.00 as returned for a 100.00 line, deducting a '
            . 'discount the server applied none of. The two copies of the formula have drifted.'
        );
    }

    /** And the historical row is unchanged at the live door too: 93.00, as shipped. */
    public function test_the_live_return_writer_is_unchanged_for_a_historical_row(): void
    {
        $order = $this->orderWithOneLine();
        $this->attachCoupon($order, 'flat', 7.00, applied: null);

        Order::product_return([
            'order_id' => $order->id,
            'product_id' => self::PRODUCT,
            'variant_id' => 0,
        ]);

        $fresh = Order::withoutGlobalScopes()->findOrFail($order->id);

        $this->assertSame(93.00, round((float) $fresh->return_price, 2));
    }

    /*
    |--------------------------------------------------------------------------
    | FIXTURE
    |--------------------------------------------------------------------------
    */

    /** `returnedAmountOf()` is private and is the reconstruction the refund ceiling reads. */
    private function reconstruct(Order $order): float
    {
        $helper = new ReflectionMethod(Order::class, 'returnedAmountOf');
        $helper->setAccessible(true);

        return round((float) $helper->invoke(null, [[
            'product_id' => self::PRODUCT,
            'variant_id' => 0,
            'qty' => 1,
            'final_price' => self::LINE,
            'return' => 1,
        ]], $order->id), 2);
    }

    /**
     * `forceFill()`, not `create()` -- `OrderCouponDetail::$fillable` omits
     * `coupon_discount_number` AND `applied_discount_amount`, so `create()` would drop both and
     * every case would measure a coupon that is not there.
     */
    private function attachCoupon(Order $order, string $type, float $configured, ?float $applied): void
    {
        (new OrderCouponDetail())->forceFill([
            'order_id' => $order->id,
            'product_order_id' => $order->product_order_id,
            'coupon_id' => 1,
            'coupon_name' => 'Seven off',
            'coupon_code' => 'SEVEN',
            'coupon_discount_type' => $type,
            'coupon_discount_number' => $configured,
            'coupon_discount_amount' => $configured,
            'applied_discount_amount' => $applied,
            'coupon_final_amount' => self::LINE - $configured,
        ])->save();
    }

    private function orderWithOneLine(string $suffix = 'A'): Order
    {
        $product = new Product();
        $product->forceFill([
            'id' => self::PRODUCT + ($suffix === 'A' ? 0 : 1),
            'name' => 'Line ' . $suffix,
            'track_stock' => 0,
            'stock_order_status' => 'not_allow',
            'price' => self::LINE,
            'product_stock' => 0,
            'variant_product' => 0,
            'store_id' => self::STORE,
            'created_by' => 1,
        ])->save();

        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'SS-GAP1401-' . $suffix . '-' . uniqid(),
            'customer_id' => 1,
            'store_id' => self::STORE,
            'product_json' => json_encode([[
                'product_id' => self::PRODUCT,
                'variant_id' => 0,
                'qty' => 1,
                'final_price' => self::LINE,
                'return' => 0,
                'store_id' => self::STORE,
            ]]),
            'product_price' => self::LINE,
            'tax_price' => self::TAX,
            'delivery_price' => 0,
            'coupon_price' => 0,
            'final_price' => self::LINE + self::TAX,
            'return_price' => 0,
            'payment_type' => 'cod',
            'payment_status' => 'Unpaid',
            'delivered_status' => 1,
            'return_status' => 0,
        ])->save();

        return $order;
    }
}
