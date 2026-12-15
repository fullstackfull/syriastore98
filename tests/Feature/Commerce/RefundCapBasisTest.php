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

/**
 * J39 / `RET-005` — WHAT A REFUND IS CAPPED **AGAINST**.
 * =================================================================================================
 *
 * OWNER DECISION, 2026-11-29, verbatim: **"Goods plus shipping."** Cap at the value of the returned
 * lines, plus the shipping actually charged **when the whole order comes back**. A PARTIAL return
 * therefore gets goods only, because the ruling scopes shipping to the whole order coming back.
 *
 * WHAT SHIPPED BEFORE THIS FILE, measured: `cappedRefundAmount($request->refund_amount,
 * $order->final_price)` capped at the ORDER'S OWN TOTAL, so a one-unit return worth 100.00 on a
 * 540.00 order admitted a **540.00** refund and was **not even reported as capped** — 540.00 is
 * exactly the old ceiling, so `capped` came back `false`. Both halves of that are what this file
 * closes: the figure AND the report.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * HOW "THE WHOLE ORDER CAME BACK" IS DETERMINED, stated rather than left implicit
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * From the order's OWN lines, never from request input: **every line of `product_json` has nothing
 * left on it** (its remaining `qty` is 0) **and at least one unit is recorded as returned** (some
 * line carries a positive `refunded_qty`). Both halves are asserted below, in both directions —
 * `test_a_partial_return_is_capped_at_the_goods_alone` is the first half failing, and
 * `test_an_order_with_no_refund_counters_at_all_still_caps_at_the_order_total` the second.
 *
 * A line whose `qty` cannot be read as a number counts as NOT empty, so an unreadable shape
 * withholds shipping rather than granting it. That is the conservative direction for a money cap.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT THE BASIS IS COMPUTED FROM, and why it is not the figure the shopper posted
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `order_refunds.product_refund_price` is the SHOPPER'S own `product_sub_total` string, posted to
 * the storefront door and stored after nothing but a 32-character truncation. CLAUDE.md: *a
 * predicate built from caller-supplied input is not a check.* The authoritative figure is the
 * per-line `refunded_value` counter, which `AccountProfileController::order_refund_request()`
 * computes server-side as `priceBefore - final_price` for each line it reduces — the same counter
 * `RET-007`'s reconstruction already rests on.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE TAX RESIDUAL — **CLOSED BY THE OWNER'S RULING OF 2026-11-30, AND THE PINS ARE INVERTED**
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * THIS SAID: *"The owner said goods plus shipping. `orders.tax_price` is a THIRD, order-level
 * column and is neither — the fixture below is 500.00 of goods + 20.00 delivery + 20.00 tax =
 * 540.00 — so a FULL return now caps at 520.00 and the 20.00 of tax the customer paid is outside
 * the ceiling. … Adding a tax arm would be inventing a money rule the ruling does not state."*
 *
 * The owner has now stated it: *"A full refund must include the applicable tax actually paid by the
 * customer, in addition to the refundable goods and shipping amounts."* So THREE cases below are
 * inverted, with the same figures, the same fixture and the same door, and each carries a note
 * saying which reading it now measures: two that pinned **520.00** now read **540.00**, and the
 * engine-difference case, whose 2,000 one-cent lines pinned **40.00**, now reads **60.00**. (Said
 * as "the three cases that pinned 520.00" in a first draft — one of them never pinned 520.00, and
 * a count stated loosely is the thing this file exists to stop.) The basis is
 * `returned_goods_shipping_and_tax`.
 *
 * WHAT STAYS HERE AND WHAT MOVED. This file still owns the J39 basis itself — the whole-order
 * predicate, the shipping arm, the null-permissive fallback and the engine bound. The TAX arm's own
 * source, its six `TAX_*` outcomes (one for the recorded figure and five distinct reasons for a
 * withheld one), the never-more-than-paid bound and the inclusive-pricing and coupon cases are
 * `tests/Feature/Commerce/RefundTaxEntitlementTest`; what is kept here is only
 * the figure a reader of THIS file would otherwise still believe.
 *
 * @see \App\Services\RefundIntegrityService::refundEntitlementLimit()
 * @see \App\Http\Controllers\OrderRefundController::RefundAmonut()
 * @see \Tests\Feature\Commerce\RefundTaxEntitlementTest
 */
class RefundCapBasisTest extends SecurityTestCase
{
    use RefreshDatabase;

    /*
    |--------------------------------------------------------------------------
    | THE SEAM, driven directly — the basis, before any controller is involved
    |--------------------------------------------------------------------------
    */

    public function test_the_limit_for_a_partial_return_is_the_returned_goods_only(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $order = $this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 2, 'final_price' => 200.0, 'refunded_qty' => 1, 'refunded_value' => 100.0],
            ['product_id' => 502, 'qty' => 2, 'final_price' => 200.0],
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(100.0, $limit['limit'], 'one unit worth 100.00 came back off a 540.00 order');
        $this->assertSame('returned_goods', $limit['basis']);
        $this->assertFalse($limit['whole_order_returned']);
        $this->assertSame(0.0, $limit['shipping'], 'a partial return carries no shipping');
    }

    public function test_the_limit_for_a_whole_order_return_adds_the_shipping_charged(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $order = $this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        /*
         * INVERTED ON THE OWNER'S TAX RULING OF 2026-11-30, NOT DELETED. This asserted **520.00**
         * and `returned_goods_and_shipping`, with these same figures, and the `order_total`
         * assertion's own message said the 20.00 of tax "is outside the owner ruling". It is
         * inside it now.
         */
        $this->assertSame(540.0, $limit['limit'],
            '500.00 of goods, plus the 20.00 of shipping charged, plus the 20.00 of tax the '
            . 'customer paid');
        $this->assertSame('returned_goods_shipping_and_tax', $limit['basis']);
        $this->assertTrue($limit['whole_order_returned']);
        $this->assertSame(500.0, $limit['goods']);
        $this->assertSame(20.0, $limit['shipping']);
        $this->assertSame(20.0, $limit['tax']);
        $this->assertSame(
            540.0,
            $limit['order_total'],
            'and the order total is still reported beside it -- which is now also the bound the '
            . 'ceiling may not exceed, and here it is met exactly rather than exceeded'
        );
        $this->assertFalse($limit['paid_ceiling_applied']);
    }

    public function test_one_line_with_units_left_withholds_the_shipping(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $order = $this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 1, 'final_price' => 100.0, 'refunded_qty' => 1, 'refunded_value' => 100.0],
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(400.0, $limit['limit'], 'every LINE but not every UNIT: goods only');
        $this->assertFalse($limit['whole_order_returned'],
            '"the whole order came back" is every line AND every unit, so one unit left withholds '
            . 'the shipping');
    }

    public function test_an_unreadable_quantity_withholds_the_shipping_rather_than_granting_it(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $order = $this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 'all of them', 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(300.0, $limit['limit']);
        $this->assertFalse($limit['whole_order_returned'],
            'a line whose qty is not a number must not be read as empty: the conservative '
            . 'direction for a money ceiling is to withhold the shipping');
    }

    public function test_a_counter_recording_no_returned_units_is_not_a_whole_order_return(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $order = $this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 0, 'refunded_value' => 0.0],
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertFalse(
            $limit['whole_order_returned'],
            'THE SECOND HALF OF THE WHOLE-ORDER TEST, and it needs its own case because the first '
            . 'half hides it: every line IS empty here, so "every line empty" alone would read '
            . 'this as a whole-order return and hand over the 20.00 of shipping for an order on '
            . 'which NO unit is recorded as returned. Caught only by a mutation -- dropping '
            . '`$returnedUnits > 0` left every other case green.'
        );
        $this->assertSame(0.0, $limit['shipping']);
        $this->assertSame(0.0, $limit['limit']);
        $this->assertSame('returned_goods', $limit['basis'],
            'and the basis is still the entitlement one, not the order-total fallback: a counter '
            . 'IS present, it simply records nothing');
    }

    public function test_an_order_with_no_refund_counters_at_all_still_caps_at_the_order_total(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $order = $this->orderWithCounters($store, [
            ['product_id' => 501, 'qty' => 3, 'final_price' => 300.0],
            ['product_id' => 502, 'qty' => 2, 'final_price' => 200.0],
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(540.0, $limit['limit'],
            'NULL-PERMISSIVE, deliberately and by the same reasoning as the restock clamp: a '
            . 'legacy order, or one whose refund row was written by hand, carries no per-line '
            . 'counter, and capping such a refund at 0.00 would make every pre-existing refund '
            . 'unpayable. The order total is the pre-ruling ceiling and stays the fallback.');
        $this->assertSame('order_total', $limit['basis']);
    }

    public function test_the_engine_difference_this_suite_cannot_measure_is_named_here(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();

        /* Roughly 120KB of lines: past MySQL TEXT's 65,535 bytes, and nothing to SQLite. */
        $lines = [];
        for ($i = 1; $i <= 2000; $i++) {
            $lines[] = ['product_id' => 500 + $i, 'qty' => 0, 'final_price' => 0.0,
                        'refunded_qty' => 1, 'refunded_value' => 0.01];
        }

        $order = $this->orderWithCounters($store, $lines);
        $stored = (string) DB::table('orders')->where('id', $order->id)->value('product_json');

        $this->assertGreaterThan(65535, strlen($stored),
            'PREMISE: this engine stored the whole thing. `orders.product_json` is '
            . '`$table->text()`, i.e. MySQL TEXT -- 65,535 bytes -- and under production\'s '
            . '`strict => false` an over-long write is silently TRUNCATED there. SQLite has no '
            . 'column length limit, so what this case proves is only that THIS engine keeps the '
            . 'lines. Measured on real MariaDB 10.11.14 by '
            . 'tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php §F, where the '
            . 'truncation makes the json undecodable and the ceiling falls back to the order '
            . 'total. The bound is stated there; this case is what stops the claim being made '
            . 'about an engine nobody drove.');

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        /* INVERTED WITH THE TAX RULING OF 2026-11-30: this read 40.00 and
           `returned_goods_and_shipping`. The 20.00 of recorded tax is now in the ceiling too. */
        $this->assertSame(60.0, round($limit['limit'], 2),
            'on SQLite the lines survive, so the ceiling is the 20.00 of goods plus the 20.00 of '
            . 'shipping plus the 20.00 of tax -- 60.00. On MySQL the same fixture answers 540.00, '
            . 'the order total.');
        $this->assertSame('returned_goods_shipping_and_tax', $limit['basis']);

        /*
         * AND THE RESIDUAL OF SUMMING 2,000 ONE-CENT VALUES, measured rather than rounded away:
         * 40.00000000000033 before the tax arm, i.e. 3.3e-13 over exact, and unchanged in
         * magnitude by adding two exact doubles to it. This is the ONLY case in this file that is
         * not exact to the cent, it is the same magnitude and the same cause as `J24`'s measured
         * 0.0000111 over 10,000 accumulated rows, and it is a THIRD of a MILLIONTH of a cent. No
         * rounding is introduced here: rounding a ceiling moves a money figure, and `J24`'s own
         * disposition is that this magnitude does not warrant a caveat, let alone an arithmetic
         * change. It is asserted so a change of magnitude would say so.
         */
        $this->assertLessThan(0.000001, abs($limit['limit'] - 60.0),
            'the accumulation residual grew past a millionth of a cent, which would be a new fact '
            . 'about this arithmetic rather than the J24 one');
    }

    public function test_an_unparseable_product_json_falls_back_to_the_order_total(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $order = $this->makeOrder($store, [
            'delivered_status' => 1, 'payment_type' => 'cod', 'payment_status' => 'Paid',
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => 'not json at all',
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(540.0, $limit['limit']);
        $this->assertSame('order_total', $limit['basis']);
        $this->assertSame(0.0, $limit['tax']);
        $this->assertSame(
            RefundIntegrityService::TAX_WITHHELD_ORDER_TOTAL_FALLBACK,
            $limit['tax_source'],
            'THE SIXTH `tax_source` OUTCOME, which had no assertion anywhere until it was counted. '
            . 'It is a DISTINCT fact from the four withholdings `RefundTaxEntitlementTest` drives: '
            . 'the fallback ceiling IS the order\'s recorded total, which already contains whatever '
            . 'tax was charged, so there is nothing for the tax arm to ADD rather than something it '
            . 'declined to add. A caller that could not tell those apart would report "no tax '
            . 'recorded" about a taxed order.'
        );
        $this->assertFalse($limit['paid_ceiling_applied'],
            'and the fallback is not a clamp: the limit EQUALS order_total here, it was not reduced to it');
    }

    /*
    |--------------------------------------------------------------------------
    | THROUGH THE REAL DOOR — the 540-for-100 case, and the report
    |--------------------------------------------------------------------------
    */

    public function test_a_partial_return_can_no_longer_be_refunded_at_the_whole_order_total(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        /* ONE unit of Alpha comes back: the goods returned are worth 100.00 of a 540.00 order. */
        $this->requestRefund($shopper, $store, $order, [501], [1, 0])->assertStatus(302);

        $paid = json_decode($this->settle($order, $this->refundId(), '540')->getContent(), true);

        $this->assertSame('Refunded', $paid['status'], 'the premise: an offline payment settles');
        $this->assertSame(
            100.0,
            (float) $paid['amount'],
            'J39: the ceiling is the value of the returned goods — 100.00 — not the 540.00 order '
            . 'total. This case was pinned the other way as RET-005 and is INVERTED here.'
        );
        $this->assertTrue(
            (bool) $paid['capped'],
            'and the cap REPORTS when it bites, which it did not before: 540.00 was exactly the '
            . 'old ceiling, so `capped` came back false on the oversized refund'
        );
        $this->assertStringContainsString(
            'value of the returned goods',
            (string) $paid['message'],
            'and the merchant is told WHAT it was reduced to. "the order total" would now be a '
            . 'false sentence.'
        );
        $this->assertSame(
            100.0,
            (float) DB::table('order_refunds')->where('id', $this->refundId())->value('refund_amount'),
            'and the stored figure is the capped one, not the requested one'
        );
    }

    public function test_a_partial_return_refunded_within_the_goods_is_not_capped(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        $this->requestRefund($shopper, $store, $order, [501], [1, 0])->assertStatus(302);

        $paid = json_decode($this->settle($order, $this->refundId(), '100')->getContent(), true);

        $this->assertSame(100.0, (float) $paid['amount'], 'exactly the goods returned is admitted');
        $this->assertFalse((bool) $paid['capped'], 'and is not reported as capped');
        $this->assertStringNotContainsString('reduced', (string) $paid['message']);
    }

    public function test_a_partial_return_is_capped_at_the_goods_alone_with_no_shipping(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        $this->requestRefund($shopper, $store, $order, [501], [1, 0])->assertStatus(302);

        $paid = json_decode($this->settle($order, $this->refundId(), '120')->getContent(), true);

        $this->assertSame(
            100.0,
            (float) $paid['amount'],
            'the owner ruling scopes shipping to "when the whole order comes back", so a PARTIAL '
            . 'return gets goods only: 100.00, not 100.00 + the 20.00 delivery charge'
        );
        $this->assertTrue((bool) $paid['capped']);
    }

    public function test_a_full_order_return_caps_at_the_goods_the_shipping_and_the_tax(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        /* EVERY line, EVERY unit. */
        $this->requestRefund($shopper, $store, $order, [501, 502], [3, 2])->assertStatus(302);

        $paid = json_decode($this->settle($order, $this->refundId(), '560')->getContent(), true);

        /*
         * INVERTED ON THE OWNER'S TAX RULING OF 2026-11-30, NOT DELETED, and the METHOD was
         * renamed because its old name is now a false statement about what it measures.
         *
         * WHAT IT PINNED, with this same fixture and this same door: **520.00** — *"THE 20.00 OF
         * TAX IS OUTSIDE THE CEILING — the owner ruling says goods plus shipping and names no tax
         * arm, and inventing one would be a money rule engineering must not write."* The owner has
         * now written the money rule, so the 20.00 is inside it: **540.00**.
         *
         * THE REQUEST MOVED FROM 540 TO 560 FOR A REASON, and it is the point of the case rather
         * than fixture tidying: 540 is now exactly the ceiling, so it is admitted whole and
         * `capped` comes back FALSE — which would make the cap-reports-itself assertion below pass
         * for the wrong reason, the very failure this file was created to close. 560 is above the
         * new ceiling, so the cap still bites and still reports.
         * `RefundTaxEntitlementTest::test_a_full_order_refund_can_now_recover_the_tax_the_customer_paid`
         * drives the 540-exactly case and asserts the opposite flag.
         */
        $this->assertSame(
            540.0,
            (float) $paid['amount'],
            'J39 as extended 2026-11-30: 500.00 of goods, plus the 20.00 of shipping actually '
            . 'charged, plus the 20.00 of tax the customer actually paid.'
        );
        $this->assertTrue((bool) $paid['capped']);
        $this->assertStringContainsString(
            'tax',
            (string) $paid['message'],
            'and the sentence names the basis that actually applied -- "the returned goods plus '
            . 'the shipping charged" is now a FALSE sentence for this refund'
        );
    }

    public function test_a_legitimate_full_order_refund_including_shipping_still_completes(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        $this->requestRefund($shopper, $store, $order, [501, 502], [3, 2])->assertStatus(302);

        $paid = json_decode($this->settle($order, $this->refundId(), '520')->getContent(), true);

        $this->assertSame('Refunded', $paid['status'],
            'THE CONTROL FOR THE WHOLE DECISION: a merchant refunding everything that came back, '
            . 'shipping included, must still be able to. A cap that refused this would be the '
            . 'regression and not the fix.');

        /*
         * INVERTED BY THE OWNER'S `J39`-a OF 2026-11-30 (batch five), NOT DELETED.
         *
         * WHAT THIS PINNED: `amount` **520.00** for a posted 520.00, with the note *"The figures
         * are UNCHANGED by the tax ruling of 2026-11-30 -- 520.00 was under the old ceiling and is
         * under the new one -- so this case is also the evidence that the ruling did not disturb a
         * refund it does not reach."*
         *
         * THAT SENTENCE IS THE FINDING. 520.00 is exactly what the refund screen posts on this
         * fixture with the shipping box ticked, so "the ruling did not disturb it" was another way
         * of saying the ruling did not reach any refund a client can actually request -- the
         * ceiling moved and the figure did not. The owner's answer was *"Complete it: the figure
         * must carry the tax"*, server-side, so the posted 520.00 now settles at **540.00** and
         * the 20.00 of tax goes back to the customer.
         *
         * THE CONTROL SURVIVES IN A STRONGER FORM: the merchant's figure is not refused, not
         * reduced, and not reported as capped -- it is COMPLETED, and the end-to-end case that
         * drives the screen's own posted shape rather than a hand-written figure is
         * `RefundSettlementCarriesTheTaxTest::test_the_figure_the_screen_posts_comes_back_with_the_tax_included`.
         */
        $this->assertSame(540.0, (float) $paid['amount'],
            'J39-a: the server completes a whole-order refund with the recorded tax. This was '
            . '520.00, which is what the screen posts and what the customer did NOT get back.');
        $this->assertFalse((bool) $paid['capped'],
            'and it is not reported as capped, because nothing was reduced');
        $this->assertStringContainsString('tax', (string) $paid['message'],
            'and the merchant is told why the payout is larger than the figure they pressed');
    }

    public function test_a_refund_on_an_order_with_no_counters_still_caps_at_the_order_total(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        /* A refund row with NO per-line counters: the shape a legacy order carries. */
        $this->requestRefund($shopper, $store, $order, [501], [1, 0])->assertStatus(302);
        $refundId = $this->refundId();

        $raw = Order::withoutGlobalScopes()->findOrFail($order->id);
        $raw->product_json = json_encode([
            ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
            ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
        ]);
        $raw->final_price = 540;
        $raw->save();

        $paid = json_decode($this->settle($order, $refundId, '540')->getContent(), true);

        $this->assertSame(540.0, (float) $paid['amount'],
            'the null-permissive fallback: with no counter to read, the ceiling is the order '
            . 'total exactly as before this change, so no existing refund becomes unpayable');
        $this->assertFalse((bool) $paid['capped']);
    }

    public function test_a_refund_whose_returned_goods_are_worth_nothing_is_refused_by_its_own_sentence(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        $this->requestRefund($shopper, $store, $order, [501], [1, 0])->assertStatus(302);
        $refundId = $this->refundId();

        /*
         * A counter that records no VALUE, on a PARTIAL return. The order total is still a healthy
         * 540.00, and the second line is what keeps this partial -- a WHOLE-order return of
         * worthless goods would still carry the 20.00 of shipping and so would not reach this
         * branch, which is a consequence of the ruling rather than a hole and is why the fixture
         * is shaped this way.
         */
        $raw = Order::withoutGlobalScopes()->findOrFail($order->id);
        $raw->product_json = json_encode([
            ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 0,
             'final_price' => 0, 'refunded_qty' => 1, 'refunded_value' => 0],
            ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
        ]);
        $raw->final_price = 540;
        $raw->save();

        $response = $this->settle($order, $refundId, '100');
        $body = json_decode($response->getContent(), true);

        $this->assertSame(422, $response->status());
        $this->assertStringContainsString(
            'records no returned goods with any value',
            (string) $body['message'],
            'GAP-316\'s rule, carried forward: the sentence must name the REAL cause. The order '
            . 'total here is 540.00, so telling this merchant "this order\'s total is not a '
            . 'positive amount" would be the same confidently wrong answer GAP-316 removed.'
        );
        $this->assertSame(
            0,
            (int) DB::table('order_refunds')->where('id', $refundId)->where('refund_status', 'Refunded')->count(),
            'and nothing was paid out'
        );
    }

    public function test_an_amount_above_the_entitlement_is_reduced_and_never_raised(): void
    {
        [, $store] = $this->tenantOfferingShippingRefunds();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);

        $this->requestRefund($shopper, $store, $order, [501], [1, 0])->assertStatus(302);

        $paid = json_decode($this->settle($order, $this->refundId(), '5000')->getContent(), true);

        $this->assertSame(100.0, (float) $paid['amount'], 'the entitlement is a real ceiling');
        $this->assertTrue((bool) $paid['capped']);
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    /**
     * RECORDED AS PAID since the owner's `J39`-b of 2026-11-30, which made
     * `store_order_financials.paid_amount` the bound: `SecurityTestCase::makeOrder()` defaults to
     * `payment_status = 'Unpaid'`, and an order with nothing collected on it now has NOTHING
     * refundable -- the measured gap that ruling closes. The unpaid shape is driven deliberately
     * in `RefundSettlementCarriesTheTaxTest` §B rather than by accident here.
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
            'delivered_status' => 1, 'payment_type' => 'cod', 'payment_status' => 'Paid',
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode($lines),
        ]);
    }

    private function shopper(Store $store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-credential'), 'store_id' => $store->id, 'status' => 1,
            'billable_id' => $store->created_by, 'billable_type' => \App\Models\User::class,
        ]);
    }

    /** The same 540.00 shape `ReturnEntitlementAndRecordRetentionTest` uses, for the same reasons. */
    private function order(Store $store, Customer $owner): Order
    {
        return $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'customer_id' => $owner->id,
            'is_guest' => 0,
            'delivered_status' => 1,
            'payment_type' => 'cod',
            /* PAID -- see orderWithCounters() for why this is now a premise and not a detail. */
            'payment_status' => 'Paid',
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ]);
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
