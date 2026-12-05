<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Store;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * J39 TAX RESIDUAL — THE OWNER'S RULING OF 2026-11-30, which EXTENDS their J39 of 2026-11-29.
 * =================================================================================================
 *
 * VERBATIM: *"A full refund must include the applicable tax **actually paid by the customer**, in
 * addition to the refundable goods and shipping amounts. **Use the original recorded order amounts,
 * not current tax settings.** Preserve partial-refund accounting, remaining refundable balance,
 * rounding, idempotency and financial reconciliation. **Never refund more than the eligible amount
 * actually paid.**"*
 *
 * WHAT SHIPPED BEFORE THIS FILE, measured on the 500.00 goods + 20.00 delivery + 20.00 tax = 540.00
 * fixture every refund test in this tree uses: a FULL return capped at **520.00** and the 20.00 of
 * tax the customer handed over could not come back. `RefundIntegrityService`'s own docblock, the
 * controller's, `RefundCapBasisTest`'s header and §B of the MySQL harness each said so in as many
 * words, because under J39 as first ruled it was correct. All of those are INVERTED rather than
 * deleted, so the before and the after stay comparable.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHERE "THE TAX ACTUALLY PAID" COMES FROM, and why that source and not another
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `orders.tax_price`. It is the order's OWN recorded figure, written once by the order writer
 * (`PaymentService::process()`, `ApiController::place_order()` and the gateway writers all set
 * `$order->tax_price = $tax_price` from the SERVER-built cart, never from the request — the tax
 * resolver exists for exactly that), and **no return or refund path rewrites it**:
 *
 *   * `Order::product_return()` — the column was being ZEROED on every return; P1-INV-15 (C)
 *     stopped that under the owner's "preserve correct tax handling", and that method's own
 *     docblock now records "TAX IS LEFT ALONE, NOT ZEROED".
 *   * `AccountProfileController::order_refund_request()` — writes `product_json` only (owner
 *     decision D3 moved the money columns to execution).
 *   * `OrderRefundController::RefundAmonut()` — rewrites `product_price` and `final_price` on the
 *     `Refunded` transition and **reads** `tax_price` to do it; it never writes it.
 *
 * So the figure is an original recorded order amount that survives the whole return workflow,
 * which is what the ruling asks for.
 *
 * THE THREE SOURCES THAT WERE REJECTED, named so the choice is auditable:
 *
 *   * `Tax::TaxCount()` / `TaxOption` / `Tax` rows — these are the store's CURRENT tax settings.
 *     The ruling excludes them in terms, and rightly: a merchant who changed a rate or switched
 *     `price_type` after the order would have the refund computed at the new rate.
 *   * `order_tax_details.tax_final_amount` — per-TAX rows written beside the order. They are a
 *     breakdown of the same figure, not an independent one, so a missing row is indistinguishable
 *     from a zero-rated order. **COUNTED, because the first draft of this paragraph guessed "five
 *     separate writers" and was wrong** — the kind of undercount `CLAUDE.md` records a census
 *     making every time it is keyed on what somebody happened to look at. Measured with
 *     `grep -rn 'new OrderTaxDetail' --include=*.php app/ packages/`: **12 sites across 10 files**
 *     — `PaymentService`, `Api\ApiController` (x2), `PaymentController` (x2),
 *     `AuthorizeNetPaymnetController`, `PayUPaymentController`, `NMIPayController`,
 *     `KhaltiPaymnetController`, `EasebuzzController`, `PaiementProPaymentController`,
 *     `CinetPayController`. Each of those ten files assigns `$order->tax_price` exactly as many
 *     times as it inserts a detail row, so the order-level column is written wherever a detail row
 *     is and has no writer of its own to miss.
 *     `test_every_order_tax_detail_writer_also_writes_the_order_column` asserts both halves.
 *   * A PER-LINE tax figure — **there is none, and both carts were read rather than assumed to
 *     agree.** The `product_list` that becomes `orders.product_json` is built by
 *     `Api\ApiController::cart_list()` for a signed-in shopper and by `Cart::cart_list_cookie()`
 *     for a guest. Key by key, both carry `cart_id`, `cart_created`, `product_id`, `image`,
 *     `name`, `orignal_price`, `total_orignal_price`, `final_price`, `qty`, `variant_id`,
 *     `variant_name`, `return` and `shipping_price` (the signed-in one adds
 *     `per_product_discount_price` and `discount_price`) — and **no tax key in either.** The tax
 *     is accumulated into one basket-wide figure after the line loop (`$coupon_lines` carries a
 *     `tax_id` and is never stored). So tax CANNOT be apportioned to the returned lines from the
 *     order's own record, which is the second reason the arm is scoped to the whole order coming
 *     back and not prorated across a partial.
 *     `test_the_order_record_carries_no_per_line_tax_figure` asserts that premise.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * "NEVER MORE THAN ACTUALLY PAID" — THE CEILING IS BOUNDED BY THE ORDER'S OWN RECORDED TOTAL
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The tax arm alone is not enough, because `goods + shipping + tax` is a sum of three columns and
 * nothing made it agree with the fourth. Two reachable shapes make it exceed what the customer was
 * charged, and BOTH are closed here by one bound:
 *
 *   1. **INCLUSIVE PRICING — GUEST ORDERS ONLY, measured on both carts.**
 *      `Cart::cart_list_cookie()` computes
 *      `$final_total = … + ($is_inclusive_tax ? 0 : $tax_price)`, so for a store on
 *      `price_type = inclusive` / `shop_price = including` a GUEST order RECORDS the tax in
 *      `orders.tax_price` and does **not** add it to the charge; it is already inside the line
 *      prices, so the returned goods give it back and adding it on top would refund it twice.
 *      `Api\ApiController::cart_list()` — the signed-in cart, and the one `place_order()`,
 *      `ordersave()`, `cart_check()` and `payment_list()` all read — adds `$tax_price`
 *      UNCONDITIONALLY, with no inclusive arm and no `round_tax` arm, so a signed-in order on the
 *      same store IS charged the tax on top. The first draft of this paragraph said both carts
 *      exempt it; `CLAUDE.md`'s skill records that exact correction being needed once already for
 *      these same two methods, which is why both were read line by line this time. The order's own
 *      recorded total is what says which kind an order is, and the bound is what acts on it.
 *      `test_an_inclusive_tax_order_cannot_have_its_tax_refunded_twice` drives it.
 *   2. **A COUPON.** `refunded_value` is a difference of two stored LINE prices and the lines are
 *      stored PRE-coupon, while `orders.final_price` is post-coupon, so on a couponed order
 *      `goods + shipping + tax` exceeds the charge by the coupon.
 *      `test_a_couponed_order_is_bounded_by_what_the_customer_was_actually_charged` drives it.
 *
 * AND THE CASE THE OWNER'S CONDITION NAMES EXPLICITLY: an order whose `final_price` a PRIOR RETURN
 * has already written down (`Order::product_return()` writes
 * `$Order->final_price = SetNumber($final_price)`) is bounded by that written-down figure —
 * `test_a_total_a_prior_return_wrote_down_is_the_bound`.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * TWO BOUNDS RECORDED RATHER THAN FIXED, because each is a money decision or needs production data
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   * **AN ORDER WITH NO RECORDED TOTAL GETS NO TAX.** `GAP-294` measured that orders really do
 *     carry a NULL `final_price`. There is then nothing to bound the tax by, so it is WITHHELD and
 *     the goods-and-shipping ceiling is left exactly as it was before this change — the
 *     null-permissive direction the restock clamp and the entitlement fallback already take, for
 *     the same reason (capping at 0.00 makes existing refunds unpayable).
 *     `test_an_order_with_no_recorded_total_withholds_the_tax_and_leaves_the_goods_ceiling_alone`.
 *   * **AN ALREADY-INFLATED `final_price` MAKES THE BOUND LOOSER THAN THE TRUTH.** `GAP-261` /
 *     `P4-F082` record that `Order::product_return()` could drive `orders.final_price` UP by a flat
 *     coupon's amount, and that repairing rows already written needs a production read and is an
 *     owner item. For such a row the clamp admits that inflation.
 *     `store_order_financials.customer_total` is an IMMUTABLE snapshot of the original total
 *     (`OrderFinancialService::createForOrder()` writes it from `$order->final_price` and the
 *     service's own docblock records that it "is not in this write list and never was"), so
 *     `min(final_price, customer_total)` would close it. It is deliberately NOT read here: that is
 *     a second table, a GATE F one that the reversal tests already skip when absent, it would put
 *     a new query on a money path, and `product_price + delivery + tax − coupon` — the other
 *     query-free candidate — was measured to clamp a legitimate 2,500,000.56 ceiling down to
 *     520.07 on the MySQL harness's own §C fixture, i.e. it refuses real refunds when
 *     `product_price` is stale. Refusing a legitimate refund is the one failure direction the
 *     null-permissive posture exists to avoid, so the bound is reported instead.
 *
 * @see \App\Services\RefundIntegrityService::refundEntitlementLimit()
 * @see \App\Http\Controllers\OrderRefundController::RefundAmonut()
 * @see tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php §H and §I
 */
class RefundTaxEntitlementTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /*
    |--------------------------------------------------------------------------
    | PREMISES — without these the cases below could pass for the wrong reason
    |--------------------------------------------------------------------------
    */

    /**
     * THE PREMISE FOR SCOPING THE ARM TO THE WHOLE ORDER: the order's own record cannot apportion
     * tax to a line, because it does not carry one.
     */
    public function test_the_order_record_carries_no_per_line_tax_figure(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $order = $this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
        ]);

        $lines = json_decode(
            (string) DB::table('orders')->where('id', $order->id)->value('product_json'),
            true
        );

        foreach ($lines as $line) {
            foreach (array_keys($line) as $key) {
                $this->assertStringNotContainsString(
                    'tax',
                    strtolower((string) $key),
                    'a line carrying its own tax figure would make a PRORATED partial-return tax '
                    . 'arm computable from the order\'s own record, which is the premise this '
                    . 'file\'s whole-order scoping rests on. `Cart::cart_list()` writes no such '
                    . 'key today; if one appears, the scoping has to be re-decided rather than '
                    . 'inherited.'
                );
            }
        }
    }

    /**
     * THE FIGURE IS RATCHETED, because a duplicated figure is only safe if something checks it.
     *
     * Two claims, both measured, and the second is the one that matters: every file that inserts an
     * `order_tax_details` row also writes `orders.tax_price`, so choosing the order-level column
     * over the detail rows cannot miss a writer. The first draft of the docblock above guessed
     * "five separate writers"; it is 12 sites in 10 files.
     *
     * COMMENTS ARE STRIPPED FIRST, and that is not a formality here: the service's own docblock and
     * this file's own docblock both contain the literal `new OrderTaxDetail` while EXPLAINING this
     * census, so a raw-source count would be inflated by the prose about itself — `CLAUDE.md`
     * records that exact failure eight times.
     *
     * WHAT WAS READ AND WHAT WAS NOT. The three host directories that hold order writers:
     * `app/Http/Controllers`, `app/Http/Controllers/Api` and `app/Services`. `packages/` was
     * GREPPED (2,085 PHP files, `grep -rn 'new OrderTaxDetail'`) and holds **none** today — that is
     * stated rather than asserted, because a comment-stripping census over 2,085 vendored files is
     * cost without proportionate value for a negative, and because the directory may not be
     * edited anyway. If a vendored module ever writes a detail row without the order column, this
     * census will not say so; the claim this test makes is about the HOST writers.
     */
    public function test_every_order_tax_detail_writer_also_writes_the_order_column(): void
    {
        $writers = [];

        /*
         * `array_merge`, NOT `+`, AND THE FIRST DRAFT USED `+`. PHP's union operator keeps the
         * LEFT array's value for every colliding key, and `glob()` returns a list keyed 0..n -- so
         * the second and third globs were silently truncated to whatever the first did not already
         * cover, and this census reported **8** files where there are 10. Caught by its own count
         * assertion below on the first run, which is the whole reason the count is asserted rather
         * than described: a census keyed on something that quietly drops rows reads exactly like a
         * smaller codebase.
         */
        $files = array_merge(
            glob(base_path('app/Http/Controllers/*.php')) ?: [],
            glob(base_path('app/Http/Controllers/Api/*.php')) ?: [],
            glob(base_path('app/Services/*.php')) ?: []
        );

        $this->assertGreaterThan(100, count($files),
            'PREMISE: the scan really read the three directories. A glob that matched nothing '
            . 'would make every assertion below vacuously true.');

        foreach ($files as $absolute) {
            $relative = ltrim(str_replace(base_path(), '', $absolute), '/');
            $code = $this->sourceWithoutComments($relative);

            $rows = preg_match_all('/new\s+OrderTaxDetail\s*\(/', $code);

            if ($rows === 0) {
                continue;
            }

            $writers[$relative] = [
                'detail_rows' => $rows,
                'order_column' => preg_match_all('/\$[oO]rder->tax_price\s*=/', $code),
            ];
        }

        $this->assertCount(10, $writers,
            'TEN files insert an order_tax_details row. If this moved, the docblock above has to '
            . 'move with it — and the question it answers (is the per-tax breakdown an '
            . 'independent record of the tax, or a second copy of orders.tax_price?) has to be '
            . 're-asked for whatever was added. Found: ' . implode(', ', array_keys($writers)));

        $this->assertSame(12, array_sum(array_column($writers, 'detail_rows')),
            'and TWELVE sites across them');

        foreach ($writers as $file => $counts) {
            $this->assertSame(
                $counts['detail_rows'],
                $counts['order_column'],
                $file . ': this file writes ' . $counts['detail_rows'] . ' order_tax_details '
                . 'row(s) but assigns orders.tax_price ' . $counts['order_column'] . ' time(s). '
                . 'THE WHOLE REASON THE CEILING READS orders.tax_price RATHER THAN THE DETAIL '
                . 'ROWS is that the order-level column is written wherever a detail row is. A '
                . 'writer that recorded the breakdown and not the column would be a taxed order '
                . 'whose tax the refund ceiling cannot see.'
            );
        }
    }

    /** THE PREMISE FOR THE SOURCE: no return or refund path rewrites `orders.tax_price`. */
    public function test_a_settled_full_refund_leaves_the_recorded_tax_untouched(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        $this->requestRefund($shopper, $store, $order, [501, 502], [3, 2])->assertStatus(302);
        $this->settle($order, $this->refundId(), '540');

        $this->assertSame(
            20.0,
            (float) DB::table('orders')->where('id', $order->id)->value('tax_price'),
            'P1-INV-15 (C): the tax column is the one money column the return workflow leaves '
            . 'alone, which is what makes it usable as the original recorded figure. Read RAW, '
            . 'because `Order` is `Cachable`.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | THE SEAM — the ceiling itself, before any controller is involved
    |--------------------------------------------------------------------------
    */

    public function test_a_whole_order_return_now_includes_the_tax_the_customer_paid(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $order = $this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(540.0, $limit['limit'],
            'THE WHOLE POINT: 500.00 of goods + 20.00 of shipping + the 20.00 of tax recorded on '
            . 'the order. This read 520.00 until the owner ruling of 2026-11-30.');
        $this->assertSame(RefundIntegrityService::BASIS_GOODS_SHIPPING_AND_TAX, $limit['basis']);
        $this->assertSame(500.0, $limit['goods']);
        $this->assertSame(20.0, $limit['shipping']);
        $this->assertSame(20.0, $limit['tax']);
        $this->assertSame(RefundIntegrityService::TAX_SOURCE_RECORDED, $limit['tax_source'],
            'and the ceiling says WHERE the tax came from, so a capped payout is reconstructible '
            . 'from the audit row alone');
        $this->assertFalse($limit['paid_ceiling_applied'],
            '540.00 is exactly what the customer was charged, so the never-more-than-paid bound '
            . 'does not bite here — a clamp that always bit would make every figure above '
            . 'meaningless');
    }

    public function test_a_partial_return_still_carries_neither_shipping_nor_tax(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $order = $this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 2, 'final_price' => 200.0, 'refunded_qty' => 1, 'refunded_value' => 100.0],
            ['product_id' => 502, 'qty' => 2, 'final_price' => 200.0],
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(100.0, $limit['limit'],
            'PARTIAL-REFUND ACCOUNTING PRESERVED, by figures: the owner scoped shipping, and now '
            . 'tax, to the whole order coming back, so one unit worth 100.00 off a 540.00 order is '
            . 'still 100.00 — not 100.00 + 20.00 shipping, and not 100.00 + any share of the tax.');
        $this->assertSame(RefundIntegrityService::BASIS_GOODS, $limit['basis']);
        $this->assertSame(0.0, $limit['shipping']);
        $this->assertSame(0.0, $limit['tax']);
        $this->assertSame(RefundIntegrityService::TAX_WITHHELD_PARTIAL_RETURN, $limit['tax_source']);
    }

    public function test_one_unit_left_on_the_order_withholds_both_the_shipping_and_the_tax(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $order = $this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 1, 'final_price' => 100.0, 'refunded_qty' => 1, 'refunded_value' => 100.0],
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(400.0, $limit['limit'],
            'the tax arm rides on the SAME whole-order predicate as the shipping arm, which the '
            . 'brief required rather than re-derived: every line but not every unit is goods only');
        $this->assertSame(0.0, $limit['tax']);
        $this->assertSame(RefundIntegrityService::BASIS_GOODS, $limit['basis']);
    }

    public function test_an_order_with_no_recorded_tax_caps_at_the_goods_plus_the_shipping(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $order = $this->makeOrder($store, [
            'delivered_status' => 1, 'payment_type' => 'pos', 'payment_status' => 'Paid',   // J57: see the note in order() below.
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 0,
            'coupon_price' => 0, 'final_price' => 520,
            'product_json' => json_encode([
                ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 5, 'refunded_value' => 500.0],
            ]),
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(520.0, $limit['limit'], 'a zero-rated order is unchanged by the tax arm');
        $this->assertSame(RefundIntegrityService::BASIS_GOODS_AND_SHIPPING, $limit['basis'],
            'and the basis still names what actually applied, so the merchant is not told about a '
            . 'tax that was never charged');
        $this->assertSame(0.0, $limit['tax']);
        $this->assertSame(RefundIntegrityService::TAX_WITHHELD_NOT_RECORDED, $limit['tax_source']);
    }

    /**
     * THE FINDING THE BRIEF ASKED FOR: a recorded tax that cannot be read is WITHHELD, not computed.
     *
     * DRIVEN ON THE RAW ROW, deliberately. `Order::$casts` makes `tax_price` a `float`, so the
     * Eloquent read of a stored `'twenty'` is already `0.0` and the service cannot tell an
     * unreadable figure from a zero-rated order. The raw row is what the MySQL harness passes too
     * (`Order` is `Cachable`, so a model read can serve a value from before the write), and it is
     * the only shape in which this distinction is visible at all.
     */
    public function test_an_unreadable_recorded_tax_is_withheld_rather_than_guessed(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $order = $this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 5, 'refunded_value' => 500.0],
        ]);

        DB::table('orders')->where('id', $order->id)->update(['tax_price' => 'twenty']);

        $raw = DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame('twenty', $raw->tax_price,
            'premise: this engine stored the text. On MySQL under production\'s `strict => false` '
            . 'it would coerce to 20.00 instead, which §H of the harness measures.');

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($raw);

        $this->assertSame(0.0, $limit['tax'], 'withheld, never guessed');
        $this->assertSame(520.0, $limit['limit'], 'the goods and the shipping still stand');
        $this->assertSame(RefundIntegrityService::TAX_WITHHELD_UNREADABLE, $limit['tax_source'],
            'and the reason is REPORTED, so a rising count of these is visible rather than silent');
        $this->assertSame(RefundIntegrityService::BASIS_GOODS_AND_SHIPPING, $limit['basis']);
    }

    /*
    |--------------------------------------------------------------------------
    | NEVER MORE THAN ACTUALLY PAID
    |--------------------------------------------------------------------------
    */

    public function test_an_inclusive_tax_order_cannot_have_its_tax_refunded_twice(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();

        /* The INCLUSIVE signature: the tax is recorded, and the charge does not include it. */
        $order = $this->makeOrder($store, [
            'delivered_status' => 1, 'payment_type' => 'pos', 'payment_status' => 'Paid',   // J57: see the note in order() below.
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 520,
            'product_json' => json_encode([
                ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 5, 'refunded_value' => 500.0],
            ]),
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(520.0, $limit['limit'],
            'THE TAX WAS ALREADY INSIDE THE LINE PRICES, so the 500.00 of returned goods already '
            . 'gives it back. The order\'s own recorded total — 520.00, not 540.00 — is what says '
            . 'the customer was never charged it on top, and the ceiling may not exceed it.');
        $this->assertSame(RefundIntegrityService::BASIS_AMOUNT_PAID, $limit['basis'],
            'and the basis names the bound that actually applied, not the one that was computed');
        $this->assertTrue($limit['paid_ceiling_applied']);
        $this->assertSame(20.0, $limit['tax'],
            'the components are still REPORTED as computed — the clamp is visible as a clamp '
            . 'rather than hidden by rewriting the parts');
        $this->assertSame(520.0, $limit['order_total']);
    }

    public function test_a_couponed_order_is_bounded_by_what_the_customer_was_actually_charged(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();

        $order = $this->makeOrder($store, [
            'delivered_status' => 1, 'payment_type' => 'pos', 'payment_status' => 'Paid',   // J57: see the note in order() below.
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 50, 'final_price' => 490,
            'product_json' => json_encode([
                ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 5, 'refunded_value' => 500.0],
            ]),
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(490.0, $limit['limit'],
            'goods 500.00 + shipping 20.00 + tax 20.00 is 540.00, but the customer was charged '
            . '490.00 after a 50.00 coupon. Nothing here prorates the coupon — the ruling\'s own '
            . 'bound does the work.');
        $this->assertSame(RefundIntegrityService::BASIS_AMOUNT_PAID, $limit['basis']);
        $this->assertTrue($limit['paid_ceiling_applied']);
    }

    /**
     * INVERTED BY THE OWNER'S `J39`-b OF 2026-11-30, NOT DELETED, and the method is renamed because
     * its old name is now a false statement about what it measures.
     *
     * WHAT IT PINNED: *"THE CONDITION THE OWNER NAMED EXPLICITLY. The components still add to
     * 540.00; the order's recorded total does not, and the smaller figure is the one a money
     * ceiling must take."* -- `limit` **240.00**, basis `amount_actually_paid`, clamp applied.
     *
     * WHY THAT IS NOW THE WRONG ANSWER. The bound is no longer `orders.final_price`; it is
     * `store_order_financials.paid_amount`, and the owner's sentence is *"never refund more than
     * the eligible amount actually **paid**."* This customer paid 540.00 and `product_return()`
     * has not given them a penny of it back: that method writes order columns and credits STOCK --
     * read for this change, it contains no wallet, ledger or customer credit of any kind -- so the
     * write-down records returned GOODS, not returned MONEY. The only door that moves money is
     * `RefundAmonut()`, and `order_refund_request()` refuses a second refund row, so the 540.00
     * ceiling is consumable exactly once.
     *
     * So the old bound REFUSED a legitimate refund of money the platform was holding, which is the
     * failure direction `J39`-b exists to correct, and the new one admits it up to what arrived.
     * The goods ceiling still limits what can be claimed; this is only about the bound.
     */
    public function test_a_total_a_prior_return_wrote_down_is_no_longer_the_bound(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();

        $order = $this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 5, 'refunded_value' => 500.0],
        ]);

        /* What `Order::product_return()` leaves behind: `final_price` written down, every other
           money column untouched. 540.00 -> 240.00. */
        DB::table('orders')->where('id', $order->id)->update(['final_price' => 240, 'return_price' => 300]);
        $raw = DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame(
            540.0,
            (float) DB::table('store_order_financials')->where('order_id', $order->id)->value('paid_amount'),
            'PREMISE: the ledger still records 540.00 as collected, because no refund path writes '
            . 'that column and `product_return()` cannot reach it either'
        );

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($raw);

        $this->assertSame(540.0, $limit['limit'],
            'the bound is what was PAID, and 540.00 was paid. The written-down total is what the '
            . 'order is now worth, which is a different fact.');
        $this->assertSame(RefundIntegrityService::BASIS_GOODS_SHIPPING_AND_TAX, $limit['basis'],
            'and the basis is the computed one, because nothing bound it');
        $this->assertFalse($limit['paid_ceiling_applied']);
        $this->assertSame(RefundIntegrityService::BOUND_PAID_AMOUNT, $limit['bound'],
            'and the ceiling says WHICH figure bounded it, so this disposition is readable from '
            . 'the audit row rather than only from this test');
    }

    public function test_an_order_with_no_recorded_total_withholds_the_tax_and_leaves_the_goods_ceiling_alone(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();

        $order = $this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 5, 'refunded_value' => 500.0],
        ]);

        DB::table('orders')->where('id', $order->id)->update(['final_price' => null]);
        $raw = DB::table('orders')->where('id', $order->id)->first();

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($raw);

        $this->assertSame(520.0, $limit['limit'],
            'GAP-294 PRESERVED EXACTLY: an order with no recorded total still gets its goods and '
            . 'shipping ceiling. Clamping to 0.00 here would make such a refund unpayable AND '
            . 'would hand the merchant GAP-316\'s confidently wrong sentence.');
        $this->assertSame(0.0, $limit['tax'],
            'but the tax is WITHHELD: with no recorded total there is nothing to bound it by, so '
            . '"never more than actually paid" cannot be honoured for it');
        $this->assertSame(RefundIntegrityService::TAX_WITHHELD_NO_RECORDED_TOTAL, $limit['tax_source']);
        $this->assertSame(RefundIntegrityService::BASIS_GOODS_AND_SHIPPING, $limit['basis']);
        $this->assertFalse($limit['paid_ceiling_applied'],
            'and no clamp is claimed to have been applied when there was nothing to clamp to');
    }

    public function test_the_ceiling_never_exceeds_the_recorded_total_whatever_the_lines_say(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();

        /* Lines claiming far more came back than the order was ever for. */
        $order = $this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 1, 'refunded_value' => 9000.0],
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(540.0, $limit['limit'],
            'the bound is a real bound and not only a tax-arm detail: goods of 9,000.00 on a '
            . '540.00 order cannot buy a 9,040.00 ceiling');
        $this->assertSame(RefundIntegrityService::BASIS_AMOUNT_PAID, $limit['basis']);
    }

    /*
    |--------------------------------------------------------------------------
    | THROUGH THE REAL DOOR
    |--------------------------------------------------------------------------
    */

    public function test_a_full_order_refund_can_now_recover_the_tax_the_customer_paid(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        $this->requestRefund($shopper, $store, $order, [501, 502], [3, 2])->assertStatus(302);
        $refundId = $this->refundId();

        $paid = json_decode($this->settle($order, $refundId, '540')->getContent(), true);

        $this->assertSame('Refunded', $paid['status'], 'the premise: an offline payment settles');
        $this->assertSame(540.0, (float) $paid['amount'],
            'THE DEFECT THIS CLOSES: this was 520.00 and the 20.00 of tax could not come back.');
        $this->assertFalse((bool) $paid['capped'],
            'and the full entitlement is not reported as capped, because it is not');
        $this->assertSame(
            540.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'and the STORED figure is the tax-inclusive one'
        );
    }

    public function test_a_request_above_the_tax_inclusive_ceiling_is_capped_and_names_the_tax(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        $this->requestRefund($shopper, $store, $order, [501, 502], [3, 2])->assertStatus(302);

        $paid = json_decode($this->settle($order, $this->refundId(), '600')->getContent(), true);

        $this->assertSame(540.0, (float) $paid['amount'], 'the ceiling is still a real ceiling');
        $this->assertTrue((bool) $paid['capped']);
        $this->assertStringContainsString('tax', (string) $paid['message'],
            'GAP-316\'s rule: the sentence must name the ceiling that actually applied. "the '
            . 'returned goods plus the shipping charged" is now a FALSE sentence for this refund, '
            . 'and a merchant told the wrong ceiling tries a figure that is refused again.');
    }

    public function test_a_partial_return_through_the_door_is_still_capped_at_the_goods_alone(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        $this->requestRefund($shopper, $store, $order, [501], [1, 0])->assertStatus(302);

        $paid = json_decode($this->settle($order, $this->refundId(), '120')->getContent(), true);

        $this->assertSame(100.0, (float) $paid['amount'],
            'PARTIAL-REFUND ACCOUNTING PRESERVED through the door as well as at the seam');
        $this->assertTrue((bool) $paid['capped']);
        $this->assertStringContainsString('returned goods', (string) $paid['message']);
        $this->assertStringNotContainsString('tax', (string) $paid['message'],
            'and a partial refund is never told about a tax arm it did not get');
    }

    /** REMAINING REFUNDABLE BALANCE: the only figure this platform exposes is the audit row's. */
    public function test_the_audit_row_records_the_tax_inclusive_basis_and_limit(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        $this->requestRefund($shopper, $store, $order, [501, 502], [3, 2])->assertStatus(302);
        $refundId = $this->refundId();

        $this->settle($order, $refundId, '600');

        $row = DB::table('audit_logs')
            ->where('action', 'refund.settled')
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($row, 'premise: the settlement is attributed at all');

        $values = json_decode((string) $row->new_values, true);

        $this->assertSame(
            RefundIntegrityService::BASIS_GOODS_SHIPPING_AND_TAX,
            $values['cap_basis'] ?? null,
            'J39 recorded `cap_basis` beside `cap_limit` so a capped payout is reconstructible '
            . 'from the audit row alone. `limit` without `basis` cannot be told apart from an '
            . 'order total — and now it cannot be told apart from a tax-inclusive ceiling either.'
        );
        $this->assertSame(540.0, (float) ($values['cap_limit'] ?? 0),
            'and the limit recorded is the one that actually bit');
        $this->assertSame(540.0, (float) ($values['refund_amount'] ?? 0));
    }

    /*
    |--------------------------------------------------------------------------
    | IDEMPOTENCY — the tax cannot be collected twice
    |--------------------------------------------------------------------------
    */

    public function test_a_settled_tax_inclusive_refund_cannot_be_settled_again(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        $this->requestRefund($shopper, $store, $order, [501, 502], [3, 2])->assertStatus(302);
        $refundId = $this->refundId();

        $first = json_decode($this->settle($order, $refundId, '540')->getContent(), true);
        $this->assertSame(540.0, (float) $first['amount']);

        /* A SECOND settlement, straight at the handler: `Refunded` is terminal. */
        $this->actingAs($this->makePlatformAdmin(['current_store' => $order->store_id]), 'web');
        $second = (new OrderRefundController())->RefundAmonut(
            Request::create('/', 'POST', ['refundId' => $refundId, 'refund_amount' => '540']),
            $order->id
        );

        $this->assertSame(422, $second->status());
        $this->assertStringContainsString('already Refunded', (string) $second->getContent());
        $this->assertSame(
            540.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'and the stored figure did not move, so no cumulative over-refund across settlements'
        );
    }

    public function test_the_storefront_still_refuses_a_second_refund_request_on_the_same_order(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        $this->requestRefund($shopper, $store, $order, [501, 502], [3, 2])->assertStatus(302);
        $this->settle($order, $this->refundId(), '540');

        $this->requestRefund($shopper, $store, $order, [501], [1, 0])->assertStatus(302);

        $this->assertSame(
            1,
            (int) DB::table('order_refunds')->where('order_id', $order->id)->count(),
            'CUMULATIVE OVER-REFUND ACROSS ROWS IS UNREACHABLE, and it is verified rather than '
            . 'assumed: `order_refund_request()` refuses when a refund row already exists, so a '
            . 'second row — which would carry its own ceiling and its own tax arm — cannot be '
            . 'written.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | FINANCIAL RECONCILIATION — the ledger is driven by the TRANSITION, not the amount
    |--------------------------------------------------------------------------
    */

    public function test_the_entitlement_reversal_is_unmoved_by_the_larger_ceiling(): void
    {
        foreach (['store_wallets', 'store_order_financials', 'store_wallet_transactions'] as $table) {
            if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
                $this->markTestSkipped($table . ' is absent from the test schema');
            }
        }

        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper, ['payment_status' => 'Paid']);

        $creditedBefore = (float) DB::table('store_wallet_transactions')
            ->where('reference_type', 'order')->where('reference_id', $order->id)
            ->where('type', 'order_paid')->value('amount');

        $this->assertSame(540.0, $creditedBefore,
            'premise: the order credited the merchant with the whole charge');

        $this->requestRefund($shopper, $store, $order, [501, 502], [3, 2])->assertStatus(302);
        $refundId = $this->refundId();
        $this->settle($order, $refundId, '540');

        $this->assertSame(
            540.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'PREMISE, so this case is not vacuous: the refund really was recorded at the NEW, '
            . 'tax-inclusive figure. Without this the assertions below would read the same before '
            . 'and after the ruling, because the ledger was always 540.00.'
        );

        $reversal = DB::table('store_wallet_transactions')
            ->where('reference_type', 'order')->where('reference_id', $order->id)
            ->where('type', 'order_refunded')->first();

        $this->assertNotNull($reversal, 'the settled refund still reverses the entitlement');
        $this->assertSame(540.0, (float) $reversal->amount,
            'AND IT REVERSES WHAT ENTERED THE WALLET, not the refund figure. '
            . '`OrderEntitlementReversal::amountToReverse()` reads the `order_paid` transaction and '
            . '`store_order_financials.paid_amount`; the refund amount is not an input to it, which '
            . 'is what makes a bigger ceiling unable to move the ledger.');
        $this->assertSame('refunded',
            (string) DB::table('store_order_financials')->where('order_id', $order->id)->value('payment_status'),
            'and the financial row still reaches the `refunded` state it has always carried');
        $this->assertSame(
            1,
            (int) DB::table('store_wallet_transactions')
                ->where('reference_type', 'order')->where('reference_id', $order->id)
                ->whereIn('type', ['order_cancelled', 'order_refunded'])->count(),
            'exactly one reversal'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | THE TWO FINANCIAL INVARIANTS, over every branch at once
    |--------------------------------------------------------------------------
    */

    /**
     * THE PROPERTY AN INDEPENDENT FINANCIAL REVIEW SHOULD ATTACK FIRST, asserted over every branch
     * of the ceiling in one pass rather than case by case.
     *
     * **For any order that records a positive total, the ceiling is at most that total.** Which has
     * a consequence worth stating plainly, because it is the whole safety argument for adding a
     * money arm to a refund ceiling: `orders.final_price` WAS the pre-J39 ceiling, so this change
     * can never admit a refund larger than the one that shipped before either ruling. The tax arm
     * can only ever move a ceiling UP toward a bound that already existed, never past it.
     *
     * The table is not a sample. It is one row per branch of `refundEntitlementLimit()`: the
     * order-total fallback (unreadable lines, no counters), goods only, goods and shipping, goods
     * and shipping and tax, and each of the four tax-withholding reasons -- plus the three shapes
     * in which the bound actually bites.
     */
    public function test_a_recorded_total_is_always_an_upper_bound_on_the_ceiling(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $service = app(RefundIntegrityService::class);

        $full = [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ];
        $partial = [
            ['product_id' => 501, 'qty' => 2, 'final_price' => 200.0, 'refunded_qty' => 1, 'refunded_value' => 100.0],
            ['product_id' => 502, 'qty' => 2, 'final_price' => 200.0],
        ];
        $noCounters = [
            ['product_id' => 501, 'qty' => 3, 'final_price' => 300.0],
            ['product_id' => 502, 'qty' => 2, 'final_price' => 200.0],
        ];

        /* label => [tax_price, coupon_price, final_price, lines] */
        $cases = [
            'exclusive tax, whole order' => [20, 0, 540, $full],
            'inclusive tax, whole order' => [20, 0, 520, $full],
            'coupon, whole order' => [20, 50, 490, $full],
            'total written down by a prior return' => [20, 0, 240, $full],
            'zero-rated, whole order' => [0, 0, 520, $full],
            'exclusive tax, partial' => [20, 0, 540, $partial],
            'inclusive tax, partial' => [20, 0, 520, $partial],
            'no counters at all (the fallback)' => [20, 0, 540, $noCounters],
            'unreadable lines (the fallback)' => [20, 0, 540, 'not json at all'],
            'goods claiming more than the order was for' => [20, 0, 540, [
                ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 1, 'refunded_value' => 9000.0],
            ]],
        ];

        foreach ($cases as $label => [$tax, $coupon, $total, $lines]) {
            $order = $this->makeOrder($store, [
                'delivered_status' => 1, 'payment_type' => 'pos', 'payment_status' => 'Paid',   // J57: see the note in order() below.
                'product_price' => 500, 'delivery_price' => 20, 'tax_price' => $tax,
                'coupon_price' => $coupon, 'final_price' => $total,
                'product_json' => is_string($lines) ? $lines : json_encode($lines),
            ]);

            $limit = $service->refundEntitlementLimit($order);

            $this->assertGreaterThan(
                0.0,
                $limit['order_total'],
                $label . ': PREMISE -- this row has to record a positive total for the invariant '
                . 'to have anything to say about it'
            );
            $this->assertLessThanOrEqual(
                $limit['order_total'],
                $limit['limit'],
                $label . ': the ceiling exceeded the total the order records the customer as '
                . 'having been charged. `orders.final_price` WAS the pre-J39 ceiling, so a '
                . 'failure here means this change admits a refund that neither ruling ever did.'
            );
            $this->assertGreaterThanOrEqual(
                0.0,
                $limit['limit'],
                $label . ': and a ceiling is never negative, so no branch can turn a refund into '
                . 'a charge'
            );
        }

        $this->assertCount(10, $cases, 'premise: every branch of the ceiling is in the table');
    }

    /**
     * `F1` PREMISE: EVERY ENTITLEMENT SAYS HOW THE TAX WAS CHARGED, AND SAYS IT FROM THE KNOWN SET.
     *
     * `settlementAmount()` completes the tax only when `charge_shape` is `CHARGE_TAX_ON_TOP`, and
     * an ABSENT key withholds -- which is the right default for a public method taking an array,
     * and the wrong thing to leave unasserted: a branch of `refundEntitlementLimit()` that forgot
     * the key would silently stop refunding the tax, which is the exact defect `F1` corrected,
     * reintroduced one branch along and invisible to every figure test that happens not to hit it.
     *
     * The table is the same one-row-per-branch set as the invariant above, so a new branch has to
     * be added to both.
     */
    public function test_every_entitlement_says_how_the_tax_was_charged(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $service = app(RefundIntegrityService::class);

        $full = [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ];
        $partial = [
            ['product_id' => 501, 'qty' => 2, 'final_price' => 200.0, 'refunded_qty' => 1, 'refunded_value' => 100.0],
            ['product_id' => 502, 'qty' => 2, 'final_price' => 200.0],
        ];
        $noCounters = [
            ['product_id' => 501, 'qty' => 3, 'final_price' => 300.0],
            ['product_id' => 502, 'qty' => 2, 'final_price' => 200.0],
        ];

        $known = [
            RefundIntegrityService::CHARGE_TAX_ON_TOP,
            RefundIntegrityService::CHARGE_TAX_INSIDE_THE_LINES,
            RefundIntegrityService::CHARGE_NOT_DECOMPOSABLE,
            RefundIntegrityService::CHARGE_NO_RECORDED_TOTAL,
        ];

        /* label => [tax_price, coupon_price, final_price, lines] */
        $cases = [
            'exclusive tax, whole order' => [20, 0, 540, $full],
            'inclusive tax, whole order' => [20, 0, 520, $full],
            'coupon, whole order' => [20, 50, 490, $full],
            'total written down by a prior return' => [20, 0, 240, $full],
            'zero-rated, whole order' => [0, 0, 520, $full],
            'exclusive tax, partial' => [20, 0, 540, $partial],
            'inclusive tax, partial' => [20, 0, 520, $partial],
            'no counters at all (the fallback)' => [20, 0, 540, $noCounters],
            'unreadable lines (the fallback)' => [20, 0, 540, 'not json at all'],
            'no recorded total at all' => [20, 0, null, $full],
            'goods claiming more than the order was for' => [20, 0, 540, [
                ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 1, 'refunded_value' => 9000.0],
            ]],
        ];

        $seen = [];

        foreach ($cases as $label => [$tax, $coupon, $total, $lines]) {
            $order = $this->makeOrder($store, [
                'delivered_status' => 1, 'payment_type' => 'pos', 'payment_status' => 'Paid',   // J57: see the note in order() below.
                'product_price' => 500, 'delivery_price' => 20, 'tax_price' => $tax,
                'coupon_price' => $coupon, 'final_price' => $total,
                'product_json' => is_string($lines) ? $lines : json_encode($lines),
            ]);

            $limit = $service->refundEntitlementLimit($order);

            $this->assertArrayHasKey('charge_shape', $limit,
                $label . ': the completion withholds on an absent key, so a branch that omits it '
                . 'stops refunding the tax silently');
            $this->assertContains($limit['charge_shape'], $known,
                $label . ': and the value has to be one the callers know. Got: '
                . var_export($limit['charge_shape'], true));

            $seen[$limit['charge_shape']] = true;
        }

        $this->assertCount(11, $cases, 'premise: every branch of the ceiling is in the table');
        $this->assertGreaterThanOrEqual(3, count($seen),
            'THE OTHER HALF: the assertions above are satisfied by a method that returns one '
            . 'constant, which would be `F1` with the sign reversed. Distinct shapes reached: '
            . implode(', ', array_keys($seen)));
    }

    /**
     * THE OTHER HALF, so the invariant above cannot be satisfied by a ceiling of 0.00 everywhere.
     *
     * A bound is only a bound if something is admitted under it. Without this, "limit <=
     * order_total" would be satisfied by a method that refused every refund -- which is the
     * failure direction the null-permissive fallback exists to avoid, and the one a reviewer
     * cannot see from the invariant alone.
     */
    public function test_the_bound_is_not_satisfied_by_refusing_everything(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $service = app(RefundIntegrityService::class);

        $exclusive = $service->refundEntitlementLimit($this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ]));

        $this->assertSame(540.0, $exclusive['limit'],
            'the whole 540.00 is admitted on an order that records being charged 540.00');
        $this->assertFalse($exclusive['paid_ceiling_applied'],
            'and the bound did not bite, so the figure above is the SUM and not the bound');
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    /**
     * The 540.00 shape every refund test in this tree uses: 500 goods + 20 delivery + 20 tax.
     *
     * RECORDED AS PAID since the owner's `J39`-b of 2026-11-30. `SecurityTestCase::makeOrder()`
     * defaults to `payment_status = 'Unpaid'`, which now means `store_order_financials.paid_amount`
     * is 0.00 and NOTHING is refundable -- the measured gap that ruling closes (a delivered,
     * `Unpaid`, `cod` order admitted 540.00). A refund fixture that was never paid for cannot
     * measure a refund, so the payment is recorded here and the UNPAID shape is driven
     * deliberately, by name, in `RefundSettlementCarriesTheTaxTest` §B.
     */
    /**
     * A TENANT WHOSE DISCLOSED POLICY IS THAT SHIPPING **IS** REFUNDABLE -- `GAP-1100`.
     *
     * **A PREMISE CORRECTION, NOT A WORKAROUND, AND IT IS WHY EVERY SHIPPING FIGURE IN THIS FILE
     * HELD FOR THE WRONG REASON.** Every case here used a bare `makeTenant()`, which writes no
     * `order_refund_settings` row -- and `refundEntitlementLimit()`'s shipping arm used to grant
     * `orders.delivery_price` on a whole-order return **unconditionally**, consulting the store's
     * disclosed deduct-shipping policy nowhere. So the 20.00 of shipping in these ceilings was
     * never evidence that the owner's *"Goods plus shipping"* ruling was being applied to a store
     * that offers it; it was evidence that the arm asked nobody.
     *
     * Since `J1` the arm reads `RefundPolicy::SHIPPING_DEDUCT`, which is DEFAULT-DENY for the
     * reason that class states: nothing seeds the table, and the settings screen renders an absent
     * row as an OFF switch, so *"never configured"* and *"configured off"* are the same claim to a
     * merchant. The row is therefore the premise these figures always needed, and it is written
     * explicitly so that a reader can see which population each number is about.
     *
     * **THE WITHHELD DIRECTION IS DRIVEN ELSEWHERE, not dropped**:
     * `RefundShippingEntitlementPolicyTest` measures the same order in a store that discloses a
     * deduction (ceiling 520.00, `shipping_source = store_does_not_offer_a_shipping_refund`), so
     * inserting the row here narrows what this file covers rather than hiding anything.
     *
     * @return array{0: \App\Models\User, 1: Store}
     */
    private function tenantOfferingShippingRefunds(): array
    {
        [$merchant, $store] = $this->makeTenant();

        \Illuminate\Support\Facades\DB::table('order_refund_settings')->insert([
            'name' => \App\Services\RefundPolicy::SHIPPING_DEDUCT,
            'is_active' => 1,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$merchant, $store];
    }

    private function orderWithCounters(Store $store, array $lines): Order
    {
        return $this->makeOrder($store, [
            'delivered_status' => 1, 'payment_type' => 'pos', 'payment_status' => 'Paid',   // J57: see the note in order() below.
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode($lines),
        ]);
    }

    private function shopper(Store $store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'shopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'), 'store_id' => $store->id, 'status' => 1,
            'billable_id' => $store->created_by, 'billable_type' => \App\Models\User::class,
        ]);
    }

    private function order(Store $store, Customer $owner, array $overrides = []): Order
    {
        return $this->makeOrder($store, array_merge([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'customer_id' => $owner->id,
            'is_guest' => 0,
            'delivered_status' => 1,
            /*
             * `J57` -- AN EXPLICIT PREPAID `payment_type`. THIS WAS `'cod'`, AND IT WAS `cod` ONLY
             * BECAUSE `makeOrder()` DEFAULTS TO IT.
             *
             * A cash-on-delivery order whose collection nobody has recorded now credits no wallet
             * and writes an UNPAID financial record at creation -- `CodSettlementRule::
             * refusalForCredit()`, read in `OrderFinancialService::createForOrder()`, which is the
             * owner's `J57` ruling applied to the creation door. Since `J39-b` the refund bound is
             * `store_order_financials.paid_amount`, so on a `cod` fixture every ceiling in this
             * file would read the shipping figure alone and every case would measure the COD gate
             * rather than its own subject.
             *
             * NAMING THE TYPE IS A STRENGTHENING, not an accommodation: these cases are about what
             * a PAID order may have refunded, and the fixture now says so instead of relying on a
             * default that means something else.
             *
             * `'pos'` AND NOT A GATEWAY TYPE, AND A FIRST ATTEMPT WITH `'stripe'` WAS RED -- which
             * is the measurement that chose this value. `cod` is in
             * `RefundIntegrityService::OFFLINE_PAYMENT_TYPES`, so a refund of one SETTLES with no
             * gateway call ("Refunded"), and a gateway type answers "Accept" with the money not
             * yet returned. `'pos'` is in BOTH that list and
             * `PaymentVerificationService::OFFLINE_PAYMENT_TYPES` -- a counter sale is cash handed
             * back at the counter -- so it preserves every behaviour this file measures and changes
             * only the one thing that must change: it is not cash on delivery. Its own docblock in
             * `CodAssertedPaidAtCreationTest` records it as the already-approved vocabulary for a
             * settled off-gateway sale, so nothing is invented here either.
             */
            'payment_type' => 'pos',
            /* PAID, for the reason orderWithCounters() gives: since J39-b the bound is
               `store_order_financials.paid_amount`, and an unpaid order has nothing to refund. */
            'payment_status' => 'Paid',
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ], $overrides));
    }

    private function requestRefund(Customer $as, Store $store, Order $order, array $ids, array $quantities)
    {
        return $this->actingAs($as, 'customers')
            ->post('/' . $store->slug . '/order-refund-request/' . $order->id, [
                'order_id' => $order->id, 'product_refund_id' => $ids, 'quantity' => $quantities,
                'return_price' => array_fill(0, count($quantities), 'P'),
                'product_sub_total' => 100,
                'refund_reason' => 'Other', 'custom_refund_reason' => 'x',
            ]);
    }

    private function refundId(): int
    {
        return (int) DB::table('order_refunds')->max('id');
    }

    /** See `RefundCapBasisTest::settle()`: a storefront refund is born `Processing` and must be ACCEPTED first. */
    private function settle(Order $order, int $refundId, string $amount)
    {
        $this->actingAs($this->makePlatformAdmin(['current_store' => $order->store_id]), 'web');

        $accepted = (new OrderRefundController())->updateRefundStatus(
            Request::create('/', 'POST', ['refund_id' => $refundId])
        );
        $this->assertSame(200, $accepted->status(),
            'the premise: a Processing refund must first be ACCEPTED. ' . $accepted->getContent());

        $this->actingAs($this->makePlatformAdmin(['current_store' => $order->store_id]), 'web');

        return (new OrderRefundController())->RefundAmonut(
            Request::create('/', 'POST', ['refundId' => $refundId, 'refund_amount' => $amount]),
            $order->id
        );
    }
}
