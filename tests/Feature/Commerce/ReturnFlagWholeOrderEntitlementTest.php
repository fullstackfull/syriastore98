<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Store;
use App\Models\User;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `J49`(B) — A WHOLE RETURN MADE THROUGH THE LINE-RETURN DOOR IS A WHOLE-ORDER RETURN.
 * =================================================================================================
 *
 * THE OWNER'S RULINGS THIS FILE SERVES, VERBATIM.
 *
 *   `J39` (2026-11-30): *"A full refund must include the applicable tax actually paid by the
 *   customer, in addition to the refundable goods and shipping amounts. **Use the original recorded
 *   order amounts, not current tax settings.** Preserve partial-refund accounting, remaining
 *   refundable balance, rounding, idempotency and financial reconciliation. **Never refund more
 *   than the eligible amount actually paid.**"*
 *
 *   `J1`: *"Honour the merchant's disclosed deduct-shipping refund policy where applicable.
 *   **Never deduct shipping twice.** Do not apply retrospective financial changes. Preserve
 *   statutory and customer refund rights."*
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * THE MEASUREMENT, AND IT IS FIVE TIMES THE SHORTFALL THAT WAS REPORTED
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The shortfall on record was *"short by **40.00** where a payment of 540 is recorded, and by
 * **200.00** where no payment record exists"*, taken from a **synthetic** fixture that writes the
 * `refunded_qty`/`refunded_value` counters and leaves `qty` alone. That fixture lived in a pin of
 * `RefundSettlementCarriesTheTaxTest` whose name was
 * `test_pin_a_storefront_path_whole_return_is_not_a_whole_order_return` — **REMOVED 2026-12-03**,
 * so the name is written here without the `Class::method` citation shape on purpose: it resolves to
 * nothing and `CitedTestMethodsExistTest` is right to say so. A shape no writer produces cannot pin
 * a behaviour. The fixture itself survives, relabelled, as
 * `RefundSettlementCarriesTheTaxTest::test_the_shape_gap_398_b_recorded_is_written_by_neither_return_door`.
 *
 * DRIVEN THROUGH THE REAL DOOR INSTEAD — `Order::product_return()` on both lines of the canonical
 * 500 goods / 20 shipping / 20 tax order — the door writes something else again, and the answer is
 * much worse. MEASURED AT THE PARENT COMMIT:
 *
 *     lines after the door   [{"product_id":501,"qty":3,"final_price":300,"return":1,"stock_restored":1},
 *                             {"product_id":502,"qty":2,"final_price":200,"return":1,"stock_restored":1}]
 *     orders.final_price     540.00 -> 40.00          (the door writes the total DOWN)
 *     orders.return_price      0.00 -> 500.00
 *     orders.tax_price        20.00 (untouched)   orders.delivery_price 20.00 (untouched)
 *
 *     entitlement, ledger row present   limit 40.00  goods 0.00  shipping 0.00  tax 0.00
 *                                       basis order_total   whole_order_returned FALSE
 *     entitlement, no ledger row        limit 40.00  (identical)
 *
 * So a customer who returned **every unit** of an order they paid **540.00** for could be refunded
 * **40.00**. The shortfall is **500.00**, not 40.00, and it is the same in both populations.
 *
 * TWO INDEPENDENT CAUSES, which is why the figure is so much larger than the synthetic one:
 *
 *   1. **The door writes no counter at all.** It stamps `return: 1` and leaves `qty` and
 *      `final_price` as they were, so `$anyCounter` was false and the whole method fell through to
 *      the order-total fallback — goods, shipping and tax all 0.00.
 *   2. **The stored total is the amount STILL OWED.** The door writes `final_price` down by what
 *      came back, and the ceiling was then bounded by that written-down figure.
 *
 * AFTER, measured by this file: goods 500.00, shipping 20.00, tax 20.00, `whole_order_returned`
 * TRUE, `order_total` 540.00 from `TOTAL_BEFORE_LINE_RETURNS`. **THIS PAYS OUT MORE ON LIVE
 * ORDERS.** That is the cost, it is stated rather than buried, and the owner has the `J39` sentence
 * behind it: the goods, the shipping and the tax the customer actually paid, bounded by what
 * actually arrived.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * **THE LIMIT IS 540.00 IN ONE POPULATION, NOT BOTH, AND THIS HEADER SAID BOTH** (`GAP-1111`)
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * It read *"limit **540.00** ... in BOTH populations"*, and that was a FALSE CLAIM IN MERGED CODE
 * about the headline figure the whole change is justified by — contradicted by this file's own case
 * `test_the_same_return_with_no_financial_row_is_still_bounded_by_what_arrived`, which states the
 * other population correctly and has done since it was written. MEASURED with **no
 * `store_order_financials` row**:
 *
 *     limit **40.00**   basis `amount_actually_paid`   bound `orders.final_price_no_financial_row`
 *     order_total 540.00 (the components are right; it is the BOUND that is 40.00)
 *
 * So **the 500.00 shortfall this change exists to close is UNFIXED for every order with no ledger
 * row** — the population `amountActuallyPaid()`'s no-row arm exists for.
 *
 * THAT IS NOT AN OVERSIGHT AND IT IS NOT CLOSEABLE HERE. With no ledger row the only figure
 * available is `orders.final_price`, which `product_return()` has written DOWN — and the engine
 * cannot tell a COD order collected AFTER the return (where the written-down figure IS what the
 * driver took) from a card order collected in full up front. The first form of the `J49`(B) fix
 * used the reconstruction here and
 * `RefundSettlementCarriesTheTaxTest::test_a_line_return_then_a_cod_collection_does_not_make_the_rest_unrefundable`
 * caught it admitting more than twice what was collected. Raising the bound for this population is
 * therefore an owner decision, asked as `J370`, and it wants a production count of orders with no
 * `store_order_financials` row to size it — the known causes being orders that predate the table
 * and orders whose financial insert failed (`OrderObserver` logs *"Order financial record was not
 * written; the wallet credit for this order is lost."*).
 *
 * WHAT IS NOT CHANGED, so the ruling's last sentence still holds: `boundedByWhatWasPaid()` is
 * untouched, so `store_order_financials.paid_amount` still caps every arm. A whole-order return on
 * an order with **nothing** collected is still refused, and this file drives that case.
 */
class ReturnFlagWholeOrderEntitlementTest extends SecurityTestCase
{
    use RefreshDatabase;

    /*
    |--------------------------------------------------------------------------
    | §A — the premise: what the real door actually writes
    |--------------------------------------------------------------------------
    */

    /**
     * PREMISE, AND THE REASON THE RECORDED FIGURE WAS WRONG: the door writes a FLAG, not a counter,
     * and it does not zero the returned line's quantity.
     *
     * Every other case in this file rests on this, and a change to that door would otherwise make
     * them pass for a reason that no longer exists.
     */
    public function test_premise_the_line_return_door_writes_a_flag_and_no_counter(): void
    {
        [, $store] = $this->tenantThatMayRefund();
        $order = $this->canonicalOrder($store, 'Paid');

        $this->assertSame('success', $this->returnLine($order, 501)['status']);

        $lines = (array) json_decode(
            (string) DB::table('orders')->where('id', $order->id)->value('product_json'), true
        );

        $returned = $lines[0];

        $this->assertSame(1, (int) ($returned['return'] ?? 0),
            'PREMISE: the door stamps the `return` flag. If it no longer does, the predicate this '
            . 'file fixes has a different input and every case below is vacuous.');
        $this->assertSame(3, (int) ($returned['qty'] ?? 0),
            'PREMISE: the door LEAVES the quantity alone. If it has started zeroing it, J49(B) has '
            . 'been closed from the other end -- say so rather than resyncing this.');
        $this->assertArrayNotHasKey('refunded_qty', $returned,
            'PREMISE: the door writes no units counter.');
        $this->assertArrayNotHasKey('refunded_value', $returned,
            'PREMISE: the door writes no value counter.');

        $this->assertSame(240.0, (float) DB::table('orders')->where('id', $order->id)->value('final_price'),
            'PREMISE: the door writes the order total DOWN -- 540.00 less the 300.00 line. That is '
            . 'the second of the two causes, and the ceiling used to be bounded by this figure.');
        $this->assertSame(20.0, (float) DB::table('orders')->where('id', $order->id)->value('tax_price'),
            'PREMISE: the recorded tax is NOT touched by a return (P1-INV-15 C), so J39\'s '
            . '"original recorded order amounts" are still on the row.');
        $this->assertSame(20.0, (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
            'PREMISE: and so is the recorded shipping.');
    }

    /**
     * PREMISE: the reconstruction is the RETURN WRITER'S OWN formula, not a second one.
     *
     * `performProductReturn()` rebuilds the base as `final_price + returnedAmountOf(flagged lines)`
     * and uses it to compute the next return. `Order::originalRecordedTotalFor()` is that
     * expression. If the two ever disagree a refund ceiling and a return total would be computed
     * from different ideas of the same order.
     */
    public function test_premise_the_reconstruction_agrees_with_the_return_writers_own_base(): void
    {
        [, $store] = $this->tenantThatMayRefund();
        $order = $this->canonicalOrder($store, 'Paid');

        $this->assertSame(540.0, Order::originalRecordedTotalFor(
            DB::table('orders')->where('id', $order->id)->first()
        ), 'with no flagged line the reconstruction IS the stored total, so no order that never '
         . 'met the return door is affected');

        $this->returnLine($order, 501);

        /*
         * THE WRITER'S OWN ARITHMETIC, OBSERVED RATHER THAN RESTATED. The second return's total is
         * `original_total - cumulative_returned`. With 501 (300.00) already back, returning 502
         * (200.00) must land on 540 - 500 = 40.00, which is only true if the base it rebuilt was
         * 540.00 -- the same figure the reconstruction answers.
         */
        $this->assertSame(540.0, Order::originalRecordedTotalFor(
            DB::table('orders')->where('id', $order->id)->first()
        ));

        $this->returnLine($order, 502);

        $this->assertSame(40.0, (float) DB::table('orders')->where('id', $order->id)->value('final_price'),
            'the writer rebuilt its base as 540.00, so the two agree');
        $this->assertSame(540.0, Order::originalRecordedTotalFor(
            DB::table('orders')->where('id', $order->id)->first()
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | §B — the finding, before and after
    |--------------------------------------------------------------------------
    */

    /** The whole order back through the line-return door, with the payment on record. */
    public function test_a_whole_return_through_the_line_return_door_now_carries_the_shipping_and_the_tax(): void
    {
        [, $store] = $this->tenantThatMayRefund();
        $order = $this->canonicalOrder($store, 'Paid');

        $this->returnWholeOrder($order);

        $entitlement = $this->entitlement($order);

        $this->assertTrue((bool) $entitlement['whole_order_returned'],
            'J49(B): every unit came back, so this is a whole-order return. Before the fix this '
            . 'was FALSE and the shipping and tax arms were both withheld.');
        $this->assertSame(500.0, (float) $entitlement['goods'], 'the returned goods');
        $this->assertSame(20.0, (float) $entitlement['shipping'], 'the shipping actually charged');
        $this->assertSame(20.0, (float) $entitlement['tax'], 'and the tax actually paid (J39)');
        $this->assertSame(540.0, (float) $entitlement['limit'],
            'AFTER: 540.00. BEFORE: 40.00 -- a 500.00 shortfall to a customer who had returned '
            . 'everything and paid 540.00.');
        $this->assertSame(
            RefundIntegrityService::BASIS_GOODS_SHIPPING_AND_TAX,
            (string) $entitlement['basis']
        );
        $this->assertSame(540.0, (float) $entitlement['order_total'],
            'the ORIGINAL recorded total, not the 40.00 the return door left behind');
        $this->assertSame(40.0, (float) $entitlement['order_total_recorded'],
            'and the stored figure is reported beside it: the components take the original, the '
            . 'bound takes the stored one, and here the LEDGER answers the bound so neither is '
            . 'standing in for the other');
        $this->assertSame(
            RefundIntegrityService::TOTAL_BEFORE_LINE_RETURNS,
            (string) $entitlement['order_total_source'],
            'and the audit row says which total was used, so a reader can tell the two apart'
        );
        $this->assertSame(
            RefundIntegrityService::BOUND_PAID_AMOUNT,
            (string) $entitlement['bound'],
            'still bounded by what actually arrived'
        );
        $this->assertFalse((bool) $entitlement['paid_ceiling_applied'],
            '540.00 of goods+shipping+tax against 540.00 collected: the bound does not bite');
    }

    /**
     * THE SECOND POPULATION — no `store_order_financials` row at all — IS **NOT** FIXED BY THIS
     * SLICE, AND THAT IS A DECISION WITH THE OWNER'S OWN TWO SENTENCES BEHIND IT.
     * ============================================================================================
     *
     * The ceiling's COMPONENTS are now right for this population too: the goods, the shipping and
     * the tax are read off the original recorded amounts, `whole_order_returned` is true, and the
     * computed ceiling is 540.00. The BOUND then clamps it back to the order's **stored** total,
     * which the return door wrote down to 40.00.
     *
     * RAISING THAT BOUND WAS THE FIRST FORM OF THIS FIX AND IT WAS WRONG. `J39`'s last sentence is
     * *"Never refund more than the eligible amount actually paid"* and `J7`'s is *"Do not
     * automatically settle an amount that cannot be justified by authoritative payment evidence."*
     * On a COD order the driver collects what is OWED at the door, so the written-down total IS
     * what arrived — measured on the real chain in
     * `RefundSettlementCarriesTheTaxTest::test_a_line_return_then_a_cod_collection_does_not_make_the_rest_unrefundable`,
     * which caught my first form raising a 240.00 bound to 540.00. Nothing on an `orders` row tells
     * a COD order collected post-return apart from a card order collected in full up front, so the
     * engine must not guess, and `store_order_financials.paid_amount` is the only authoritative
     * answer.
     *
     * SO THE SHORTFALL SURVIVES **FOR ORDERS WITH NO RECORDED PAYMENT**, by design, and the
     * entitlement now says so in two reported fields rather than silently: `order_total` 540.00
     * from `TOTAL_BEFORE_LINE_RETURNS`, `order_total_recorded` 40.00. `J260` asks the owner whether
     * a merchant should be told this in so many words at the door. Recording the payment against
     * the order is the merchant's existing route to the full 540.00, and the case above drives it.
     */
    public function test_the_same_return_with_no_financial_row_is_still_bounded_by_what_arrived(): void
    {
        [, $store] = $this->tenantThatMayRefund();
        $order = $this->canonicalOrder($store, 'Paid');

        $this->returnWholeOrder($order);

        DB::table('store_order_financials')->where('order_id', $order->id)->delete();

        $entitlement = $this->entitlement($order);

        $this->assertSame(
            RefundIntegrityService::BOUND_ORDER_TOTAL,
            (string) $entitlement['bound'],
            'PREMISE: with no ledger row the bound is the order total, which is the arm this case '
            . 'is about'
        );
        $this->assertSame(40.0, (float) $entitlement['bound_amount'],
            'the STORED total bounds it, unchanged by this slice. On a COD order that is what the '
            . 'driver collected, and nothing here can tell a COD order from a card one.');
        $this->assertSame(540.0, (float) $entitlement['order_total'],
            'the components still come from the ORIGINAL recorded amounts (J39)');
        $this->assertSame(40.0, (float) $entitlement['order_total_recorded'],
            'and the figure the bound used is reported separately, so an audit row and a reviewer '
            . 'can see that the two questions got different answers');
        $this->assertSame(500.0, (float) $entitlement['goods'], 'the goods really did all come back');
        $this->assertSame(20.0, (float) $entitlement['shipping']);
        $this->assertSame(20.0, (float) $entitlement['tax']);
        $this->assertTrue((bool) $entitlement['whole_order_returned']);
        $this->assertSame(40.0, (float) $entitlement['limit'],
            'so the ceiling is 40.00 — the shortfall survives for an order with NO recorded '
            . 'payment, which is J7\'s "do not settle what authoritative payment evidence cannot '
            . 'justify" rather than an oversight. J260.');
        $this->assertTrue((bool) $entitlement['paid_ceiling_applied'],
            'and the clamp reports that it bit, which is what distinguishes this from a 40.00 '
            . 'ceiling that was simply computed');
    }

    /**
     * "NEVER REFUND MORE THAN THE ELIGIBLE AMOUNT ACTUALLY PAID" — UNCHANGED.
     *
     * The clamp is the ruling's own last sentence and this fix must not walk round it. A delivered
     * COD order with nothing collected has every unit back and is still refused.
     */
    public function test_a_whole_return_on_an_order_with_nothing_collected_is_still_refused(): void
    {
        [, $store] = $this->tenantThatMayRefund();
        $order = $this->canonicalOrder($store, 'Unpaid');

        $this->returnWholeOrder($order);

        $entitlement = $this->entitlement($order);

        $this->assertTrue((bool) $entitlement['whole_order_returned'],
            'the goods really did all come back -- the refusal below must be about the MONEY');
        $this->assertSame(0.0, (float) $entitlement['limit'],
            'nothing was collected, so there is nothing to refund. J39-b, unchanged.');
        $this->assertSame(
            RefundIntegrityService::BASIS_NOTHING_PAID,
            (string) $entitlement['basis'],
            'and the basis names the reason, which is what the door turns into a sentence a '
            . 'merchant can act on'
        );
    }

    /** A PARTIAL return through the same door acquires neither arm — the ruling scopes both. */
    public function test_a_partial_return_through_the_line_return_door_acquires_no_shipping_or_tax(): void
    {
        [, $store] = $this->tenantThatMayRefund();
        $order = $this->canonicalOrder($store, 'Paid');

        $this->returnLine($order, 501);

        $entitlement = $this->entitlement($order);

        $this->assertFalse((bool) $entitlement['whole_order_returned'],
            'line 502 still holds every unit it was ordered with, so the order has not come back');
        $this->assertSame(300.0, (float) $entitlement['goods'], 'the one returned line');
        $this->assertSame(0.0, (float) $entitlement['shipping'], 'no shipping on a partial return');
        $this->assertSame(0.0, (float) $entitlement['tax'], 'and no tax');
        $this->assertSame(300.0, (float) $entitlement['limit']);
        $this->assertSame(RefundIntegrityService::BASIS_GOODS, (string) $entitlement['basis']);
        $this->assertSame(540.0, (float) $entitlement['order_total'],
            'the original total is still the one the ceiling is checked against, even though the '
            . 'order now records 240.00 as owed'
        );
    }

    /**
     * THE TWO DOORS ON ONE ORDER COMPOSE, AND DO NOT DOUBLE-COUNT.
     *
     * The request door scales a line's `final_price` down and banks the part it took in
     * `refunded_value`; the line-return door then flags the rest. The line's contribution must be
     * its ORIGINAL value once — 300.00 — and not 300.00 twice.
     */
    public function test_a_line_refunded_in_part_and_then_returned_contributes_its_value_once(): void
    {
        [, $store] = $this->tenantThatMayRefund();
        $order = $this->canonicalOrder($store, 'Paid');

        /* One of Alpha's three units through the request door's own arithmetic: the line keeps
           200.00 of value and banks 100.00, and its quantity drops to 2. */
        $this->writeLines($order, [
            ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 2,
             'final_price' => 200, 'refunded_qty' => 1, 'refunded_value' => 100],
            ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
        ]);

        $this->returnLine($order, 501);
        $this->returnLine($order, 502);

        $entitlement = $this->entitlement($order);

        $this->assertTrue((bool) $entitlement['whole_order_returned']);
        $this->assertSame(500.0, (float) $entitlement['goods'],
            'Alpha contributes 100.00 banked + 200.00 remaining = 300.00, ONCE, and Beta 200.00. '
            . 'Counting the flag and the counter independently would read 600.00.');
        $this->assertSame(5, $this->returnedUnitsReportedBy($entitlement),
            'and the units compose the same way: Alpha 1 counted + 2 flagged, Beta 2 flagged. '
            . 'Five is the order\'s whole original quantity, which is the point: this case first '
            . 'asserted 3 because I forgot Beta, and the real answer proves the composition is '
            . 'the ORIGINAL quantity rather than either door\'s half of it.'
        );
    }

    /**
     * AN UNREADABLE QUANTITY ON A FLAGGED LINE INVENTS NO UNITS.
     *
     * `null` is not zero anywhere else in this method and it must not become a unit here either.
     * The line's VALUE is still taken, because the flag is a statement about the whole line.
     */
    public function test_a_flagged_line_with_an_unreadable_quantity_contributes_no_units(): void
    {
        [, $store] = $this->tenantThatMayRefund();
        $order = $this->canonicalOrder($store, 'Paid');

        $this->writeLines($order, [
            ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 'not a number',
             'final_price' => 300, 'return' => 1],
            ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 0,
             'final_price' => 0, 'refunded_qty' => 2, 'refunded_value' => 200],
        ]);

        $entitlement = $this->entitlement($order);

        $this->assertSame(500.0, (float) $entitlement['goods'],
            'the flagged line\'s value is taken: the flag is about the line, not about its quantity'
        );
        $this->assertSame(2, $this->returnedUnitsReportedBy($entitlement),
            'and only the two units a counter actually records'
        );
        $this->assertTrue((bool) $entitlement['whole_order_returned'],
            'the flag satisfies the line, so the order has come back'
        );
    }

    /** An order of flagged lines that lost NOTHING is not a whole-order return. */
    public function test_flagged_lines_worth_nothing_at_all_are_not_a_whole_order_return(): void
    {
        [, $store] = $this->tenantThatMayRefund();
        $order = $this->canonicalOrder($store, 'Paid');

        $this->writeLines($order, [
            ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 0,
             'final_price' => 0, 'return' => 1],
        ]);

        $entitlement = $this->entitlement($order);

        $this->assertFalse((bool) $entitlement['whole_order_returned'],
            'no unit came back, so there is nothing for the shipping and tax arms to ride on'
        );
        $this->assertSame(0.0, (float) $entitlement['shipping']);
        $this->assertSame(0.0, (float) $entitlement['tax']);
    }

    /**
     * THE FALLBACK ARM WITH A FLAGGED SIBLING — FOUND BY REVIEWING MY OWN DIFF AGAINST THE
     * `tenant-authz-reviewer` CHECKLIST, NOT BY A TEST, AND IT IS A REAL WIDENING.
     * ============================================================================================
     *
     * `refundEntitlementLimit()` has three `return $fallback` arms, and one of them is reachable
     * with a `return`-flagged line present: `! is_array($line)` fires on a malformed SIBLING while
     * `Order::originalRecordedTotalFor()` — which skips non-array lines — still finds the flagged
     * one and raises the total. So the fallback's ceiling, which is the order total, moves from the
     * WRITTEN-DOWN figure to the ORIGINAL one for this population.
     *
     * MEASURED: with the payment on record the fallback ceiling goes **40.00 -> 340.00** on the
     * shape below — the stored 40.00 plus the 300.00 of the ONE flagged line the reconstruction can
     * still read. **It is a PARTIAL reconstruction, and that is the safe direction**: a malformed
     * line hides part of what came back, so the answer is LOWER than the true original total
     * (540.00) rather than higher. My first form of this case expected 540.00 and the measurement
     * refused it, which is the better answer and worth having found by executing rather than by
     * reasoning.
     *
     * **IT IS CORRECT, AND IT IS STILL A WIDENING THAT NEEDED A CASE.** The fallback's basis is
     * *"the pre-`J39` ceiling"* — the order's own recorded total — and the amount STILL OWED after a
     * return is not that total, it is the remainder. `J39` says *"use the original recorded order
     * amounts"* without excepting this arm. And the bound is untouched: the figure is still capped
     * by `store_order_financials.paid_amount`, so nothing exceeds what arrived, which the no-ledger
     * leg below drives. But it was not covered by any case in this file until the review asked
     * which arms the raised total reaches, so it is asserted here rather than left as a
     * consequence nobody had measured.
     *
     * The other two fallback arms cannot be reached with a flagged line present: an unreadable
     * `product_json` leaves the reconstruction nothing to read either (it returns the stored total
     * unchanged), and `! $anyCounter` is false whenever a line carries the flag.
     */
    public function test_the_fallback_arm_with_a_flagged_sibling_takes_the_original_total(): void
    {
        [, $store] = $this->tenantThatMayRefund();
        $order = $this->canonicalOrder($store, 'Paid');

        $this->returnWholeOrder($order);

        /* One line stays flagged and canonical; the other becomes a shape the loop refuses. */
        $lines = (array) json_decode(
            (string) DB::table('orders')->where('id', $order->id)->value('product_json'), true
        );

        $this->assertSame(1, (int) ($lines[0]['return'] ?? 0),
            'PREMISE: the surviving line really is flagged, or this drives a different arm');

        $this->writeLines($order, [$lines[0], 'not an array at all']);

        $entitlement = $this->entitlement($order);

        $this->assertSame(
            RefundIntegrityService::BASIS_ORDER_TOTAL,
            (string) $entitlement['basis'],
            'PREMISE: the malformed sibling really sent this down the fallback arm. If the basis is '
            . 'a goods one the loop now reads that shape and this case is measuring something else.'
        );
        $this->assertSame(340.0, (float) $entitlement['order_total'],
            'the stored 40.00 plus the 300.00 the ONE readable flagged line says came back — 40.00 '
            . 'before this slice. NOT 540.00: the malformed sibling hides its own 200.00 from the '
            . 'reconstruction as well as from the loop, so the answer is conservative.'
        );
        $this->assertSame(
            RefundIntegrityService::TOTAL_BEFORE_LINE_RETURNS,
            (string) $entitlement['order_total_source']
        );
        $this->assertSame(340.0, (float) $entitlement['limit'],
            'so the fallback ceiling is the order total as CHARGED (as far as it can be read) '
            . 'rather than as still owed. This is a WIDENING on this population and it is correct '
            . 'under J39, but it was found by reviewing the diff rather than by a test.'
        );
        $this->assertSame(0.0, (float) $entitlement['tax'],
            'and the fallback grants no tax arm, so the 340.00 is the total and not the total plus '
            . 'anything'
        );

        /* AND THE BOUND STILL HOLDS, which is what keeps the widening inside J39's last sentence. */
        DB::table('store_order_financials')->where('order_id', $order->id)->delete();

        $this->assertSame(40.0, (float) $this->entitlement($order)['limit'],
            'with no payment evidence the fallback is still clamped to the stored total. The '
            . 'widening rides on the ledger row, not on the reconstruction.'
        );
    }

    /**
     * `J7` — A NULL `orders.final_price` STAYS UNKNOWN.
     *
     * The owner: *"A missing `final_price` is **unknown, not zero and not an unlimited refund
     * entitlement**."* The reconstruction must not turn it into a number: an order with no recorded
     * total and a flagged line would otherwise acquire the flagged line's value as a total.
     */
    public function test_a_null_order_total_is_not_reconstructed_into_a_number(): void
    {
        [, $store] = $this->tenantThatMayRefund();
        $order = $this->canonicalOrder($store, 'Paid');

        $this->returnWholeOrder($order);

        DB::table('orders')->where('id', $order->id)->update(['final_price' => null]);
        DB::table('store_order_financials')->where('order_id', $order->id)->delete();

        $entitlement = $this->entitlement($order);

        $this->assertSame(0.0, (float) $entitlement['order_total'],
            'J7: unknown stays unknown. `Order::originalRecordedTotalFor()` must not add the '
            . 'returned lines to a NULL and call the answer a total.'
        );
        $this->assertSame(0.0, (float) $entitlement['limit'],
            'and with no total and no ledger row there is no authoritative figure to justify any '
            . 'amount, so the ceiling is nil and the door refuses with a reason'
        );
        $this->assertSame(
            RefundIntegrityService::TOTAL_AS_RECORDED,
            (string) $entitlement['order_total_source'],
            'nothing was reconstructed'
        );
        $this->assertSame(0.0, (float) $entitlement['order_total_recorded'],
            'and the bound had nothing to check against either'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{limit: float, basis: string, goods: float, shipping: float, tax: float, order_total: float, whole_order_returned: bool, tax_source: string, order_total_source: string, bound: string, bound_amount: float, paid_ceiling_applied: bool} */
    private function entitlement(Order $order): array
    {
        return app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first(),
            __METHOD__
        );
    }

    /**
     * The units the entitlement counted.
     *
     * `-1` when the key is absent, so a case that asserts a COUNT cannot be satisfied by the key
     * disappearing: `assertSame(3, ...)` would otherwise read `0` and pass for a shape where
     * nothing came back at all.
     */
    private function returnedUnitsReportedBy(array $entitlement): int
    {
        return array_key_exists('returned_units', $entitlement)
            ? (int) $entitlement['returned_units']
            : -1;
    }

    private function returnLine(Order $order, int $productId): array
    {
        return Order::product_return([
            'product_id' => $productId, 'variant_id' => 0, 'order_id' => $order->id,
        ]);
    }

    private function returnWholeOrder(Order $order): void
    {
        foreach ([501, 502] as $productId) {
            $this->assertSame('success', $this->returnLine($order, $productId)['status'],
                'PREMISE: the line-return door must accept both lines');
        }
    }

    private function writeLines(Order $order, array $lines): void
    {
        DB::table('orders')->where('id', $order->id)
            ->update(['product_json' => json_encode($lines)]);
    }

    /** @return array{0: User, 1: Store} */
    private function tenantThatMayRefund(): array
    {
        [, $store] = $this->makeTenant();
        $operator = $this->makePlatformAdmin([
            'current_store' => $store->id,
            'plan_id' => $this->planWithShipping()->id,
        ]);

        DB::table('order_refund_settings')->insert([
            'name' => 'shiping_deduct', 'is_active' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([501 => 'Alpha', 502 => 'Beta'] as $id => $name) {
            if (DB::table('products')->where('id', $id)->exists()) {
                continue;
            }
            DB::table('products')->insert([
                'id' => $id, 'name' => $name,
                'slug' => strtolower($name) . '-' . $this->uniqueFixtureRef(),
                'product_stock' => 10, 'variant_product' => 0, 'track_stock' => 1,
                'store_id' => $store->id, 'created_by' => $store->created_by,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return [$operator, $store];
    }

    private function planWithShipping(): Plan
    {
        $id = DB::table('plans')->insertGetId([
            'name' => 'Shipping plan ' . $this->uniqueFixtureRef(),
            'price' => 0, 'duration' => 'Lifetime',
            'themes' => json_encode(['stylique']), 'storage_limit' => '1000',
            'shipping_method' => 'on', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return Plan::findOrFail($id);
    }

    /** The canonical 540.00 order — 500 goods + 20 delivery + 20 tax. */
    private function canonicalOrder(Store $store, string $paymentStatus): Order
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'shopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'), 'store_id' => $store->id, 'status' => 1,
            'billable_id' => $store->created_by, 'billable_type' => User::class,
        ]);

        return $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'customer_id' => $shopper->id, 'is_guest' => 0, 'delivered_status' => 1,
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
            'payment_type' => 'pos', 'payment_status' => $paymentStatus,
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ]);
    }
}
