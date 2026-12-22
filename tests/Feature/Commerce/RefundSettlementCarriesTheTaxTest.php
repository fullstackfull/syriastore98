<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Store;
use App\Models\User;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `J39`-a/b/c/d — THE OWNER'S RULINGS OF 2026-11-30 (batch five), WHICH COMPLETE THE TAX SLICE.
 * =================================================================================================
 *
 * WHAT THE INDEPENDENT FINANCIAL REVIEW FOUND, and why this file exists rather than another case in
 * `RefundTaxEntitlementTest`. The owner's ruling was *"A full refund **must include** the applicable
 * tax actually paid"* — a requirement on **the refund**. What shipped on 2026-11-30 raised the
 * **ceiling** from 520.00 to 540.00 and changed nothing about what any client sends. Measured end
 * to end on the canonical 540.00 order with the shipping box ticked: **the screen posts `$520.00`
 * — currency symbol and all, because it is the TEXT of a rendered cell — the settlement STORED
 * 520.00, `capped` came back false, and the tax did not come back.**
 *
 * AND THE TEST THAT LOOKED LIKE PROOF PASSED `'540'` STRAIGHT TO THE HANDLER
 * (`RefundTaxEntitlementTest::test_a_full_order_refund_can_now_recover_the_tax_the_customer_paid`),
 * so it proved the ceiling ADMITS 540 — not that a refund RECOVERS the tax. No client posts 540.
 * That is why every case here that is about the figure drives the **screen's own posted shape**:
 * the figure is read out of the rendered cell with the selector the page's own script uses
 * (`$("td.refunded_amount b").text()`), pushed through `updateFinalPrice` exactly as ticking the
 * shipping box does, and only then posted. {@see screenWouldPost()}.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * THE FOUR RULINGS, verbatim, and where each is answered
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `J39`-a *"Complete it: the figure must carry the tax."* — Add the tax term **server-side** so a
 *          full refund's amount INCLUDES the recorded tax, *"rather than relying on a client to
 *          send it."* Answered by {@see \App\Services\RefundIntegrityService::settlementAmount()},
 *          which is where it belongs because it is the only place every door shares and the only
 *          place no client can reach. §A below.
 *
 * `J39`-b *"Clamp against what was actually paid."* — `store_order_financials.paid_amount` replaces
 *          `orders.final_price` as the bound. §B below, including the fallback decision for an
 *          order with no financial row and the measurement behind it.
 *
 * `J39`-c *"Drop tax from the recomputation on a full refund."* — §C below. The **shipping** half of
 *          the same residual is pre-existing and STAYS, by the ruling's own wording, and §C asserts
 *          that it stays rather than leaving it to be noticed.
 *
 * `J39`-d three engineering corrections. §D below.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT MAKES THE CASES HERE DIFFERENT FROM THE TWO FILES THEY JOIN
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   * EVERY MONEY ASSERTION IS READ RAW. `Order` is `Cachable`; `order_refunds` is read through
 *     `DB::table()` for the same reason and because `OrderRefund` IS a scoped model, so a plain
 *     `find()` answers for whichever tenant happened to resolve.
 *   * THE ORDERS ARE **PAID**. `SecurityTestCase::makeOrder()` defaults to `payment_status =
 *     'Unpaid'`, which under `J39`-b means `paid_amount = 0.00` and NOTHING is refundable — the
 *     measured gap the ruling closes. A refund fixture that is not paid for cannot test a refund,
 *     so the fixtures here record the payment, and §B drives the unpaid shape deliberately.
 *   * BOTH PRINCIPALS. `J39`'s original two files drive only `makePlatformAdmin()`, so an
 *     authorization or tenancy regression is invisible to them. §A drives an ordinary merchant
 *     holding `Manage Order Refund Request` as well, and asserts they get the same figure.
 */
class RefundSettlementCarriesTheTaxTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /*
    |--------------------------------------------------------------------------
    | §A — THE FIGURE MUST CARRY THE TAX (J39-a)
    |--------------------------------------------------------------------------
    */

    /**
     * THE CASE THE REVIEW FOUND MISSING, driven through the screen's own posted shape.
     *
     * The merchant ticks "Refund Shipping Amount" and presses the refund button. Nothing on that
     * screen can express the tax: the view has zero editable `refund_amount` inputs and the figure
     * is read out of a rendered cell. So the only place the tax can be added is the server.
     */
    public function test_the_figure_the_screen_posts_comes_back_with_the_tax_included(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $posted = $this->screenWouldPost($operator, $order, $refundId, true);

        $this->assertSame('$520.00', $posted,
            'PREMISE, AND IT IS THE FINDING: with the shipping box ticked the screen posts the '
            . 'goods plus the shipping and NOTHING ELSE — currency symbol and all, because the '
            . 'figure is the TEXT of a rendered cell, which is also why '
            . '`RefundIntegrityService::toAmount()` strips anything that is not a digit or a dot. '
            . 'If this figure ever carries the tax, the client changed and the case below is '
            . 'measuring something else.');

        $paid = $this->settle($operator, $order, $refundId, $posted, true);

        $this->assertSame('Refunded', $paid['status'], 'the premise: an offline payment settles');
        $this->assertSame(540.0, (float) $paid['amount'],
            'J39-a: the server must complete the figure the screen posted with the 20.00 of tax '
            . 'the customer actually paid. This answered 520.00 and the tax did not come back.');
        $this->assertSame(
            540.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'and the STORED figure — what the customer is owed and what the audit trail shows — '
            . 'is the tax-inclusive one. The ceiling alone never moved this number.'
        );
        $this->assertFalse((bool) $paid['capped'],
            'and the merchant is NOT told their figure was reduced: it was completed, not capped');
        $this->assertStringContainsString('tax', (string) $paid['message'],
            'and they are told the tax was added, because a payout that silently grew by 20.00 is '
            . 'as bad as one that silently shrank');
    }

    /** The shipping box unticked: the tax still comes back, the shipping still does not. */
    public function test_a_goods_only_posted_figure_comes_back_with_the_tax_and_not_the_shipping(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $posted = $this->screenWouldPost($operator, $order, $refundId, false);

        $this->assertSame('500', $posted, 'PREMISE: unticked, the screen posts the goods alone');

        $paid = $this->settle($operator, $order, $refundId, $posted, false);

        $this->assertSame(520.0, (float) $paid['amount'],
            'the 20.00 of tax is added to the merchant\'s figure; the 20.00 of shipping is NOT, '
            . 'because the merchant did not ask for it. J1 keeps `shiping_deduct` the merchant\'s '
            . 'decision and this change must not quietly make it the server\'s.');
        $this->assertSame(
            520.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount')
        );
    }

    /**
     * AN INCLUSIVE-TAX ORDER IS NOT COMPLETED, BECAUSE ITS GOODS ALREADY CARRY THE TAX.
     *
     * FOUND BY SELF-REVIEW AFTER THE COMPLETION WAS WRITTEN, and it changed the implementation.
     * The first form added the tax to any positive figure on a whole-order return. On an
     * INCLUSIVE-tax order — a guest basket, where `Cart::cart_list_cookie()` records the tax and
     * does NOT add it to the charge — that is the double refund this slice's own analysis warns
     * about: the 20.00 is already inside the 500.00 of line prices, so a merchant who does not tick
     * the shipping box would have posted 500.00 and had it raised to 520.00, refunding the 20.00 of
     * SHIPPING THEY CHOSE TO KEEP under the name of tax. `shiping_deduct` is the merchant's
     * decision (`J1`) and not the server's.
     *
     * THE SIGNAL IS THE CEILING'S OWN CLAMP. `paid_ceiling_applied` means goods + shipping + tax
     * came to more than the order records as paid, which is exactly the signature of inclusive
     * pricing or an un-prorated coupon — in both, the three components are not a decomposition of
     * the charge, so a figure must not be topped up from them.
     *
     * THE COST, PINNED HERE RATHER THAN ONLY DOCUMENTED: a part-paid EXCLUSIVE order is not
     * completed either (`test_a_partially_paid_order_is_bounded_by_what_actually_arrived` is the
     * ceiling half), so such a refund can fall short of the bound by the clamp's margin. That is
     * the conservative direction.
     */
    public function test_an_inclusive_tax_order_is_not_completed_because_its_goods_already_carry_the_tax(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();

        /* THE INCLUSIVE SIGNATURE: the tax is recorded, and the charge does not include it. */
        $order = $this->paidOrder($store, ['final_price' => 520]);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $this->assertSame(520.0, $this->paidAmountOf($order),
            'PREMISE: the customer was charged — and paid — 520.00, not 540.00');

        /* RAW: `Order` is `Cachable` and the storefront request has just rewritten the lines. */
        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertTrue($entitlement['paid_ceiling_applied'],
            'PREMISE: the components (540.00) exceed what was paid (520.00), so the clamp bit — '
            . 'which is the signal the completion reads');
        $this->assertSame(520.0, $entitlement['limit']);

        $posted = $this->screenWouldPost($operator, $order, $refundId, false);
        $this->assertSame('500', $posted, 'PREMISE: the merchant keeps the shipping');

        $paid = $this->settle($operator, $order, $refundId, $posted, false);

        $this->assertSame(500.0, (float) $paid['amount'],
            'the goods already gave the tax back, so nothing is added — 520.00 here would be the '
            . 'shipping refunded under the name of tax');
        $this->assertSame(
            500.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount')
        );
        $this->assertStringNotContainsString('tax', (string) $paid['message'],
            'and the merchant is not told a tax was added when none was');
    }

    /**
     * `GAP-398`(B) — **THE RESIDUAL `NEW 3` RECORDED IS NOT THERE, AND THE PIN THAT STOOD HERE
     * MODELLED A SHAPE NEITHER RETURN DOOR WRITES.** Re-measured 2026-12-03.
     * ============================================================================================
     *
     * WHAT STOOD HERE, kept rather than deleted because this project records that a figure was
     * wrong and why. `test_pin_a_storefront_path_whole_return_is_not_a_whole_order_return` asserted
     * that a whole return reached through the storefront's own path can **never** satisfy
     * `whole_order_returned`, on the argument that `$everyLineEmpty` requires every line's `qty` to
     * be exactly 0 while `Order::performProductReturn()` never zeroes one. Both halves of that
     * argument are still true. **The conclusion is not**, because the predicate no longer reads
     * `qty` alone: the `$flaggedReturned` branch satisfies a line by its `return` flag, and that
     * branch IS the `J49`(B) fix — which the service's own docblock records in the PAST tense
     * (*"before this branch `$anyCounter` was FALSE for every such order"*, 500.00 shortfall) while
     * `GAP-398`(B) went on quoting the shortfall as live.
     *
     * AND THE PIN'S FIXTURE WAS NOT EITHER DOOR'S OUTPUT. It wrote `refunded_qty` and
     * `refunded_value` with `qty` left intact and **no `return` flag** — the request door's
     * counters on the line door's quantities. MEASURED on the canonical 500 goods / 20 shipping /
     * 20 tax order, through this file's own fixtures:
     *
     *     shape                                                  whole   goods   ship    tax    limit    basis
     *     the line door (`return: 1`, qty and final_price kept)   true    500.00  20.00  20.00  540.00   returned_goods_shipping_and_tax
     *     the request door (counters, qty 0, final_price 0)       true    500.00  20.00  20.00  540.00   returned_goods_shipping_and_tax
     *     the pin's own fixture (counters, qty kept, no flag)     false   500.00   0.00   0.00  500.00   returned_goods
     *
     * So **both real doors already qualify and already pay the shipping and the tax**, and the pin
     * was asserting a 40.00 shortfall against a fixture that reaches the platform through nothing.
     * A pin on a shape no writer produces is not a pin on a behaviour: it cannot redden when the
     * behaviour it names changes, and it reddens when something unrelated touches the predicate.
     *
     * THE THREE CASES BELOW REPLACE IT: one per door, driving the door ITSELF rather than a
     * hand-built imitation of its output, plus the historical shape kept as a pin on the
     * predicate's own posture (`null` is not empty) with its provenance stated. `GAP-398`(B)'s row
     * and §9 of `docs/development/phase-4/PHASE-04-J39-REFUND-FIGURE-COMPLETION.md` are corrected
     * to match, with the historical claim marked historical rather than removed.
     *
     * **WHAT IS LEFT, AND BOTH ITEMS ARE DIFFERENT FACTS FROM THE ONE THE ROW RECORDS.**
     *
     *   1. A POS order reaches NEITHER door —
     *      {@see test_a_pos_order_reaches_neither_return_door_and_keeps_its_whole_recorded_total} —
     *      so it never becomes a whole-order return at all; and because the no-counter fallback
     *      hands it its whole recorded total, which already contains the tax that was charged,
     *      there is no shortfall there.
     *   2. **A REAL SHORTFALL DOES REMAIN, AND IT IS `GAP-1111`, NOT THIS ROW.** The line door with
     *      no `store_order_financials` row qualifies and computes all three arms, and is then
     *      clamped to the written-down total — 40.00 on a 540.00 order —
     *      {@see test_the_line_doors_whole_order_return_is_still_clamped_with_no_ledger_row}. That
     *      is the `J39`-b BOUND, it is with the owner on `GAP-1111`, and raising it pays out more.
     *      The request door is NOT in that population
     *      ({@see test_the_request_door_is_not_clamped_by_a_missing_ledger_row}), which `GAP-1111`
     *      does not say. So the honest statement is: the MECHANISM `GAP-398`(B) named is closed,
     *      and the money question that remains belongs to a different row.
     *
     * `GAP-398`(A) — whether the completion should require the payout to be a full refund — is
     * untouched by any of this and stays with the owner.
     */
    public function test_the_line_return_door_is_a_whole_order_return_and_pays_the_shipping_and_the_tax(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);

        foreach ([501, 502] as $productId) {
            $returned = Order::product_return([
                'product_id' => $productId, 'variant_id' => 0, 'order_id' => $order->id,
            ]);

            $this->assertSame('success', (string) ($returned['status'] ?? ''),
                'PREMISE: the REAL door has to accept the line, or this case measures a fixture. '
                . json_encode($returned));
        }

        $lines = (array) json_decode(
            (string) DB::table('orders')->where('id', $order->id)->value('product_json'), true
        );

        /*
         * THE DOOR'S OWN OUTPUT, ASSERTED RATHER THAN ASSUMED — this is what the replaced pin got
         * wrong. Every line carries `return: 1`; `qty` and `final_price` are UNTOUCHED; and neither
         * counter is written. If any of that changes, the cases below are measuring a different
         * door and have to be rewritten against it.
         */
        foreach ($lines as $at => $line) {
            $this->assertSame(1, (int) ($line['return'] ?? 0), "line $at carries the return flag");
            $this->assertArrayNotHasKey('refunded_qty', $line, "line $at: the line door writes no counter");
            $this->assertArrayNotHasKey('refunded_value', $line, "line $at: nor a value counter");
        }

        $this->assertSame([3, 2], array_map(fn ($line) => (int) $line['qty'], $lines),
            'and the ordered quantities are left exactly as they were — which is WHY the predicate '
            . 'has to read the flag, and why reading `qty` alone produced the GAP-398(B) claim');
        $this->assertSame(
            40.0,
            (float) DB::table('orders')->where('id', $order->id)->value('final_price'),
            'PREMISE: the door wrote the total DOWN by what came back (540.00 - 500.00). The '
            . 'reconstruction in `Order::originalRecordedTotalFor()` is therefore load-bearing for '
            . 'every figure below, which is the J49(B) half of this.'
        );

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertTrue((bool) $entitlement['whole_order_returned'],
            'THE CORRECTION ITSELF. The line-return door DOES produce a whole-order return — the '
            . '`$flaggedReturned` branch satisfies the line by its flag. GAP-398(B) recorded the '
            . 'opposite, from before that branch existed.');
        $this->assertSame(20.0, (float) $entitlement['shipping'],
            'so the shipping arm is PAID, not withheld');
        $this->assertSame(20.0, (float) $entitlement['tax'],
            'and so is the tax the customer actually paid — the owner ruling GAP-398(B) said was '
            . 'unmet for this population');
        $this->assertSame(500.0, (float) $entitlement['goods'], 'the goods are the whole order');
        $this->assertSame(540.0, (float) $entitlement['limit'],
            'and the ceiling is the whole charge, not the 500.00 the replaced pin asserted');
        $this->assertSame(
            RefundIntegrityService::BASIS_GOODS_SHIPPING_AND_TAX,
            (string) $entitlement['basis'],
            'and the basis NAMES all three components, rather than `returned_goods`'
        );
        $this->assertSame(
            RefundIntegrityService::CHARGE_TAX_ON_TOP,
            (string) $entitlement['charge_shape'],
            'and the reconstructed total reconciles with the components, so the completion in '
            . '`settlementAmount()` can fire. The replaced pin asserted `charge_does_not_decompose` '
            . 'here, which is what a written-down total gives WITHOUT the reconstruction.'
        );
    }

    /**
     * THE SECOND DOOR, whose output is the one the replaced pin's fixture half-imitated: the
     * request door zeroes `qty` AND `final_price` and banks both in counters.
     *
     * Driven through `acceptedWholeOrderReturn()`, i.e. the storefront POST and the merchant's
     * acceptance, so the counters are the ones `order_refund_request()` really computes.
     */
    public function test_the_request_door_is_a_whole_order_return_and_pays_the_shipping_and_the_tax(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);

        $this->acceptedWholeOrderReturn($store, $order);

        $lines = (array) json_decode(
            (string) DB::table('orders')->where('id', $order->id)->value('product_json'), true
        );

        foreach ($lines as $at => $line) {
            $this->assertSame(0, (int) $line['qty'], "line $at: the request door zeroes the quantity");
            $this->assertSame(0.0, (float) $line['final_price'], "line $at: and the line price");
            $this->assertGreaterThan(0, (int) ($line['refunded_qty'] ?? 0), "line $at: counters are written");
            $this->assertGreaterThan(0.0, (float) ($line['refunded_value'] ?? 0), "line $at: value counter too");
            $this->assertSame(0, (int) ($line['return'] ?? 0), "line $at: and NO return flag — that is the other door");
        }

        $this->assertSame(
            540.0,
            (float) DB::table('orders')->where('id', $order->id)->value('final_price'),
            'PREMISE, AND IT IS THE DIFFERENCE BETWEEN THE DOORS: this one leaves the order total '
            . 'alone, so no reconstruction is needed and `charge_shape` decomposes directly.'
        );

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertTrue((bool) $entitlement['whole_order_returned'],
            'the request door produces a whole-order return through the `qty === 0` half of the '
            . 'predicate');
        $this->assertSame(20.0, (float) $entitlement['shipping'], 'the shipping arm is paid');
        $this->assertSame(20.0, (float) $entitlement['tax'], 'and the tax arm');
        $this->assertSame(500.0, (float) $entitlement['goods'], 'from the counters, not the lines');
        $this->assertSame(540.0, (float) $entitlement['limit'], 'the whole charge');
        $this->assertSame(
            RefundIntegrityService::BASIS_GOODS_SHIPPING_AND_TAX,
            (string) $entitlement['basis']
        );
        $this->assertSame(
            RefundIntegrityService::CHARGE_TAX_ON_TOP,
            (string) $entitlement['charge_shape']
        );
    }

    /**
     * THE HISTORICAL SHAPE, KEPT AS A PIN ON THE PREDICATE'S OWN POSTURE AND LABELLED AS NOT BEING
     * EITHER DOOR'S OUTPUT.
     * ============================================================================================
     *
     * This is the fixture the replaced pin built: the request door's counters with the line door's
     * quantities and no flag. **No writer in this application produces it** — asserted above, in
     * both directions, by driving each door and reading what it wrote — so this case makes NO claim
     * about a live population. What it does pin is the predicate's deliberate posture: a line that
     * still reports a remaining quantity is NOT empty, whatever its counters say, and
     * `$everyLineEmpty` is not `refunded_qty >= qty`.
     *
     * THAT POSTURE IS A MONEY RULE, which is why it keeps a pin: loosening it is one of the two
     * candidate remedies `GAP-398`(B) named, it pays out MORE (the shipping and the tax on an order
     * whose lines still report goods in the customer's hands), and it is the owner's decision
     * rather than an engineering one. `tests/Support/bin/mutate-j39-authz-review.py`'s mutation
     * `P3` applies exactly that loosening and this case is its control.
     *
     * The ledger-row and no-ledger-row figures are kept from the replaced pin, because the two
     * populations really do answer differently and one figure would describe neither.
     */
    public function test_the_shape_gap_398_b_recorded_is_written_by_neither_return_door(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);

        $lines = (array) json_decode(
            (string) DB::table('orders')->where('id', $order->id)->value('product_json'), true
        );

        $this->assertNotEmpty($lines, 'PREMISE: the fixture has lines to return');

        $units = 0;

        foreach ($lines as &$line) {
            $line['refunded_qty'] = $line['qty'] ?? 0;
            $line['refunded_value'] = $line['final_price'] ?? 0;
            $units += (int) ($line['qty'] ?? 0);
            /* `qty` left alone and NO `return` flag — which is what makes this nobody's output. */
        }
        unset($line);

        $this->assertGreaterThan(0, $units, 'PREMISE: the counters say units came back');

        DB::table('orders')->where('id', $order->id)->update([
            'product_json' => json_encode($lines),
            'final_price' => 340,
        ]);

        $withLedger = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertFalse((bool) $withLedger['whole_order_returned'],
            'A line that still reports a remaining quantity is not empty, whatever its counters '
            . 'say. If this is now true, `$everyLineEmpty` has been loosened to `refunded_qty >= '
            . 'qty` — which PAYS OUT MORE and is the owner decision recorded on GAP-398(B). Say so '
            . 'rather than resyncing this pin. NOTE: this shape is not written by either return '
            . 'door; the two cases above drive those, and both DO qualify.');
        $this->assertSame(0.0, (float) $withLedger['shipping'], 'the shipping arm is withheld');
        $this->assertSame(0.0, (float) $withLedger['tax'], 'and so is the tax arm');
        $this->assertSame(500.0, (float) $withLedger['limit'],
            'with a ledger row the ceiling is the counters alone: 500.00');
        $this->assertSame(
            RefundIntegrityService::CHARGE_NOT_DECOMPOSABLE,
            (string) $withLedger['charge_shape'],
            'and a total written down with no flagged line to reconstruct from no longer '
            . 'reconciles with the components either way'
        );

        /* THE SECOND POPULATION: no ledger row, so the written-down total bounds it as well. */
        DB::table('store_order_financials')->where('order_id', $order->id)->delete();

        $noLedger = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(340.0, (float) $noLedger['limit'],
            'the historical no-ledger-row population is bounded by the written-down order total as '
            . 'well. Separating the two is the point: one figure would describe neither.');
        $this->assertFalse((bool) $noLedger['whole_order_returned']);
    }

    /**
     * THE ONE REAL SHAPE THAT REACHES NO WHOLE-ORDER RETURN — AND IT LOSES NO TAX, WHICH IS WHY IT
     * IS NOT `GAP-398`(B)'s RESIDUAL BY ANOTHER NAME.
     * ============================================================================================
     *
     * A POS order's lines are `{name, quantity, price}` with no `product_id` and no `qty`
     * (`PosController`), so:
     *
     *   * `Order::linesAreReturnable()` refuses them and the LINE door answers *"This order cannot
     *     be returned from here."* — the refusal P1-INV-15 (A) added rather than a 500; and
     *   * the REQUEST door's own per-line check reads `$line['qty']`, absent here, so any requested
     *     quantity exceeds it and **no `order_refunds` row is written at all**.
     *
     * So no POS order can carry a return counter or a return flag, and `whole_order_returned` is
     * false for every one of them. MEASURED, and the second half is the part that matters: the
     * no-counter fallback hands such an order its **whole recorded total**, which already contains
     * the tax that was charged, so a POS refund is bounded by 540.00 rather than by a 500.00 goods
     * ceiling. There is no tax shortfall to report.
     *
     * Asserted here because "a shape that cannot reach the predicate" and "a shape that loses the
     * customer's tax" are two different statements, and `GAP-398`(B) conflated them.
     */
    public function test_a_pos_order_reaches_neither_return_door_and_keeps_its_whole_recorded_total(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store, [], [
            ['name' => 'Counter sale', 'quantity' => 2, 'price' => 250],
        ]);

        $throughTheLineDoor = Order::product_return([
            'product_id' => 501, 'variant_id' => 0, 'order_id' => $order->id,
        ]);

        $this->assertSame('error', (string) ($throughTheLineDoor['status'] ?? ''),
            'the line door refuses a POS order rather than half-returning it');
        $this->assertSame(
            __('This order cannot be returned from here.'),
            (string) ($throughTheLineDoor['message'] ?? ''),
            'AND BY ITS OWN REASON: `linesAreReturnable()` refused the SHAPE. A different refusal '
            . 'here (not delivered, already returned, no store_id) would mean this case measured '
            . 'a different gate — the "assert the reason, not just the refusal" rule.'
        );

        $shopper = Customer::where('id', $order->customer_id)->withoutGlobalScopes()->first();

        $this->actingAs($shopper, 'customers')
            ->post('/' . $store->slug . '/order-refund-request/' . $order->id, [
                'order_id' => $order->id, 'product_refund_id' => [501], 'quantity' => [2],
                'return_price' => ['P'], 'product_sub_total' => 500,
                'refund_reason' => 'Other', 'custom_refund_reason' => 'x',
            ])->assertStatus(302);

        $this->assertSame(
            0,
            DB::table('order_refunds')->where('order_id', $order->id)->count(),
            'and the request door wrote no refund row either, so no counter can exist'
        );
        $this->assertSame(
            json_encode([['name' => 'Counter sale', 'quantity' => 2, 'price' => 250]]),
            (string) DB::table('orders')->where('id', $order->id)->value('product_json'),
            'and the lines are untouched by both doors'
        );

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertFalse((bool) $entitlement['whole_order_returned'],
            'so a POS order never reaches the whole-order predicate');
        $this->assertSame(
            RefundIntegrityService::BASIS_ORDER_TOTAL,
            (string) $entitlement['basis'],
            'it takes the no-counter fallback'
        );
        $this->assertSame(540.0, (float) $entitlement['limit'],
            'AND THAT IS THE WHOLE RECORDED CHARGE, tax included — so the shortfall GAP-398(B) '
            . 'describes does not arise here. A goods ceiling would have been 0.00.');
    }

    /**
     * THE `return` FLAG SATISFIES A LINE WHOSE QUANTITY CANNOT BE READ — which corrects a sentence
     * in `refundEntitlementLimit()`'s own docblock that is now true only of an UNFLAGGED line.
     *
     * That docblock says *"A line whose `qty` is not a readable number counts as NOT empty, so an
     * unreadable shape WITHHOLDS the shipping rather than granting it"*. True before the
     * `$flaggedReturned` branch, and true today for a line with no flag. For a FLAGGED line the
     * flag decides, and the unreadable quantity contributes no units rather than withholding the
     * arm — which is the conservative direction for the UNIT count and the permissive one for the
     * ceiling, so it is worth asserting rather than inferring.
     *
     * Both unreadable shapes are driven, because `isset(...) && is_numeric(...)` answers `null` for
     * an ABSENT key and for a non-numeric one by two different limbs.
     */
    public function test_the_return_flag_satisfies_a_line_whose_quantity_is_unreadable(): void
    {
        foreach (['absent' => null, 'non-numeric' => '3abc'] as $label => $quantity) {
            [, $store] = $this->operatorWhoMayRefund();
            $order = $this->paidOrder($store);

            $lines = (array) json_decode(
                (string) DB::table('orders')->where('id', $order->id)->value('product_json'), true
            );

            $lines[0]['return'] = 1;
            $lines[1]['return'] = 1;

            if ($quantity === null) {
                unset($lines[0]['qty']);
            } else {
                $lines[0]['qty'] = $quantity;
            }

            DB::table('orders')->where('id', $order->id)->update([
                'product_json' => json_encode($lines),
                'final_price' => 40,
            ]);

            $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
                DB::table('orders')->where('id', $order->id)->first()
            );

            $this->assertTrue((bool) $entitlement['whole_order_returned'],
                $label . ': the flag satisfies the line, so the unreadable quantity does not '
                . 'withhold the arms');
            $this->assertSame(20.0, (float) $entitlement['shipping'], $label . ': shipping paid');
            $this->assertSame(20.0, (float) $entitlement['tax'], $label . ': tax paid');
            $this->assertSame(2, (int) $entitlement['returned_units'],
                $label . ': and the unreadable quantity contributes NO units — 2 from the readable '
                . 'line alone, never 5. An unreadable shape must not invent a unit.');
        }
    }

    /**
     * `GAP-398` / `J49-A` -- THE OWNER RULED ON 2026-12-03, AND THIS PIN IS **INVERTED**.
     * ============================================================================================
     *
     * WHAT THE PIN USED TO SAY, kept verbatim in its numbers because the inversion is only
     * legible against them. The completion gate was `$amount > 0 && $wholeOrder && $tax > 0 &&
     * $chargeShape === CHARGE_TAX_ON_TOP`. **`$wholeOrder` is a fact about the GOODS** -- every
     * line and every unit came back -- and **nothing in that gate required the PAYOUT to be a
     * full refund**, so ANY positive amount on a whole-order return received the order's WHOLE
     * recorded tax on top:
     *
     *     posted   settled   tax_added      <- MEASURED, and now WRONG by the ruling
     *     0.01      20.01      20.00
     *     1.00      21.00      20.00        <- the regression the owner named by name
     *     100.00   120.00      20.00
     *     250.00   270.00      20.00
     *     500.00   520.00      20.00        <- the screen's figure
     *     520.00   540.00      20.00        <- the screen's figure, shipping ticked
     *
     * THE RULING, quoted because this test is its instrument: *"A whole-order physical return
     * does not automatically authorize a full monetary refund or return of the entire recorded
     * tax... For partial monetary refunds, do not automatically add the order's entire recorded
     * tax. Calculate the applicable tax adjustment from the eligible refunded components and
     * approved tax treatment. Distinguish the requested payout from the tax-exclusive refund
     * basis... The regression case where a requested 1.00 payout becomes 21.00 solely because all
     * goods were returned must be corrected. Preserve all valid full-refund cases."*
     *
     * ---------------------------------------------------------------------------------------------
     * WHAT WAS IMPLEMENTED, AND WHY IT IS **NOT** THE COMPARISON THE REVIEW SUGGESTED
     * ---------------------------------------------------------------------------------------------
     *
     * The third financial review proposed `cents($amount) >= cents($goods + $shipping)`. The owner
     * refused it in the same breath as the ruling: *"Do not blindly introduce an unconditional
     * goods-plus-shipping comparison where approved shipping deductions, discounts or inclusive
     * taxes make that comparison incorrect"*, and, in the earlier `S21.4` ruling, *"Shipping must
     * not become newly taxable through this repair."*
     *
     * So the repair is PRO RATA ON THE NET TAXABLE MERCHANDISE, which needs no such comparison:
     *
     *     applicable_tax = min($tax, round($amount * $tax / $taxableBase, 2))
     *
     * `$taxableBase` is `order_total - shipping_recorded - tax`, which is the SAME identity that
     * established `CHARGE_TAX_ON_TOP` in the first place (`excess === coupon` means
     * `orderTotal = goods + shipping + tax - coupon`, so `orderTotal - shipping - tax` IS
     * `goods - coupon`). It is read, not re-derived, for the reason this file gives everywhere
     * else: a second derivation of a money figure is a second thing to drift.
     *
     * **THE APPROVED TAX TREATMENT IS MEASURED, NOT ASSUMED.** `SingleTaxApplication::forBasket()`
     * accumulates `$applicableTax` from `lineComponents()` over the PRODUCT LINES only;
     * `$deliveryPrice` is added to `charge`, `shipped`, `charge_if_band_stays` and
     * `charge_if_band_removed` and **never** to `$applicableTax`. So shipping is not in the
     * taxable base of a Store Syria order, and putting it there would be exactly the "newly
     * taxable shipping" the owner forbade. Asserted by
     * `{@see test_premise_the_approved_tax_treatment_leaves_shipping_out_of_the_taxable_base}`.
     *
     * ---------------------------------------------------------------------------------------------
     * WHY THE PRO RATA PRESERVES EVERY VALID FULL-REFUND CASE WITHOUT A GATE
     * ---------------------------------------------------------------------------------------------
     *
     * At `$amount === $taxableBase` the formula returns `$taxableBase * $tax / $taxableBase`, which
     * is `$tax` EXACTLY. A full refund therefore still carries the whole recorded tax, and it does
     * so arithmetically rather than through a second gate that could disagree with the payout. And
     * the `min($tax, ...)` cap is what preserves the shipping-ticked figure: a posted 520.00 on a
     * 500.00 taxable base would pro-rate to 20.80, which the cap holds at the 20.00 actually
     * recorded.
     *
     * CUMULATIVE SAFETY IS THE SAME ARITHMETIC. Bases that sum to the taxable base give tax
     * components that sum to `$tax` -- `b1*r + b2*r = (b1+b2)*r` -- so successive partial refunds
     * can neither duplicate the tax nor fall short of it. Where a later refund would still reach
     * past it, the UNCHANGED `min($amount + $applicable, $limit)` ceiling stops it, and `$limit`
     * already has `already_refunded` taken off it. The owner's *"Preserve the original captured
     * payment, currency, refund ceiling and prior settlement records"* is satisfied by changing
     * nothing about the ceiling.
     *
     * NO RETROSPECTIVE ADJUSTMENT IS MADE OR IMPLIED. This changes what a NEW settlement computes.
     * Historical rows are untouched, per *"No retrospective financial adjustment is authorized."*
     */
    public function test_a_partial_payout_on_a_whole_order_return_receives_only_its_own_share_of_the_tax(): void
    {
        /*
         * posted => [settled, tax_added]. Goods 500 / shipping 20 / tax 20 / `final_price` 540, no
         * coupon, so the net taxable merchandise is 500.00 and the effective rate is 4%.
         *
         * THE LAST TWO ROWS ARE THE ONLY FIGURES THE SHIPPED SCREEN CAN POST and BOTH ARE
         * UNCHANGED FROM THE PIN -- that is the ruling's "preserve all valid full-refund cases",
         * asserted here rather than argued.
         */
        $expected = [
            /* posted      settled  tax_added   was (pinned)  */
            '0.01' => [0.01, 0.0],      /* 20.01 / 20.00 -- a sub-cent share rounds to nothing */
            '1' => [1.04, 0.04],        /* 21.00 / 20.00 -- THE REGRESSION THE OWNER NAMED */
            '100' => [104.0, 4.0],      /* 120.00 / 20.00 */
            '250' => [260.0, 10.0],     /* 270.00 / 20.00 */
            '500' => [520.0, 20.0],     /* 520.00 / 20.00 -- UNCHANGED, the screen's figure */
            '520' => [540.0, 20.0],     /* 540.00 / 20.00 -- UNCHANGED, shipping ticked */
        ];

        foreach ($expected as $posted => [$settled, $taxAdded]) {
            [$operator, $store] = $this->operatorWhoMayRefund();
            $order = $this->paidOrder($store);
            $refundId = $this->acceptedWholeOrderReturn($store, $order);

            $paid = $this->settle($operator, $order, $refundId, (string) $posted, false);
            $row = $this->settledAuditPayload();

            $label = 'posted ' . $posted . ': ';

            $this->assertSame($settled, (float) ($paid['amount'] ?? 0),
                $label . 'the payout is the requested amount plus ONLY the tax share of that '
                . 'amount. If this moved, a money rule the owner ruled on (GAP-398 / J49-A, '
                . '2026-12-03) has changed -- say so rather than resyncing the number.');
            $this->assertSame($taxAdded, (float) ($row['tax_added'] ?? 0),
                $label . 'and the recorded tax_added is that share, not the order\'s whole tax');

            /* UNCHANGED, and deliberately re-asserted: the ceiling is the owner's "preserve the
               refund ceiling" and nothing in this repair may be read as licence to pass it. */
            $this->assertLessThanOrEqual((float) $row['cap_limit'], (float) $paid['amount'],
                $label . 'A PAYOUT ABOVE THE CEILING WOULD BE A DEFECT RATHER THAN A DECISION.');
            $this->assertFalse((bool) ($row['capped'] ?? true),
                $label . 'PREMISE: the clamp did not fire, or the row is measuring the clamp '
                . 'instead of the completion');

            /* THE RULING'S "distinguish the requested payout from the tax-exclusive refund
               basis", asserted on the recorded row rather than left to the reader. */
            $this->assertSame((float) $posted, (float) ($row['requested_amount'] ?? -1),
                $label . 'the REQUESTED payout is recorded as posted, distinct from the basis');
            $this->assertSame(500.0, (float) ($row['tax_basis'] ?? -1),
                $label . 'and the tax-exclusive basis the share was computed on is recorded too');
        }
    }

    /**
     * `J49-A`'s CAP, AND **THE REASON IT NEEDS A CASE OF ITS OWN: THE SHIPPED FIXTURE CANNOT
     * OBSERVE IT.** FOUND BY A SURVIVING MUTATION, NOT BY REVIEW.
     * ============================================================================================
     *
     * Mutation `J2` of `tests/Support/bin/mutate-j39-batch-five.py` drops the `min($tax, ...)` cap
     * from the share, so a payout covering untaxed shipping invents tax that was never charged. It
     * **SURVIVED** the ruling case above, and the arithmetic says it had to:
     *
     *     completed = payout + payout * tax / base,  and the ceiling is base + shipping + tax
     *
     * The largest payout a whole-order return can post is `goods + shipping`, i.e. `base +
     * shipping`, which gives `base + shipping + tax + shipping * tax / base` -- **always above the
     * ceiling**. So on every reachable figure the UNCHANGED `min($amount + $applicable, $limit)`
     * clamps the uncapped share back to exactly what the capped one produces, and the cap is
     * invisible. (`capped` does not report it either: that flag is the REQUEST-versus-limit clamp
     * in `cappedRefundAmount()`, not the completion's own `min`.)
     *
     * THE INPUT THAT SEPARATES THEM is a payout ABOVE the taxable base with headroom under the
     * ceiling, which needs `limit > base + tax` -- generous shipping and a high rate on small
     * goods. Goods 100 / shipping 100 / tax 50 / total 250: base 100, rate 50%, a posted 150.00
     * pro-rates to 75.00 uncapped against 50.00 recorded, and `150 + 75 = 225` is still under the
     * 250.00 ceiling. Capped: **200.00**. Uncapped: **225.00**. 25.00 of tax the order never
     * charged.
     *
     * DRIVEN AT THE SEAM rather than through a fixture, deliberately: the claim is about the
     * ARITHMETIC of the share, `settlementAmount()` is public and takes the entitlement as an
     * array, and building an order whose recorded tax is half its goods to reach one `min()` would
     * be a fixture asserting a shape the catalogue does not produce. The ruling case above drives
     * the real chain; this drives the one branch that chain cannot reach.
     */
    /**
     * `F1` -- A COUPON THAT NEARLY CANCELS THE GOODS MUST NOT REOPEN THE OWNER'S NAMED REGRESSION.
     *
     * FOUND BY THE INDEPENDENT FINANCIAL REVIEW OF THE `J49-A` IMPLEMENTATION, not by the
     * implementation's own tests, and it is the same defect the owner's ruling named -- arriving
     * through a door the ruling's arithmetic left open.
     *
     * The ruling's share is `payout * tax / taxable_base`, and `taxable_base` comes out of the
     * `CHARGE_TAX_ON_TOP` identity `goods + shipping + tax - coupon === order_total`, so
     *
     *     taxable_base = order_total - shipping - tax = goods - coupon
     *
     * A coupon approaching the goods value therefore drives the basis toward ZERO while the
     * recorded tax stays where it is, and the share -- a RATIO -- explodes:
     *
     *     goods 500.00  coupon 499.99  shipping 20.00  tax 20.00  charged 40.01
     *     taxable_base 0.01
     *     posted 1.00 -> share = min(20.00, 1.00 * 20.00 / 0.01) = min(20.00, 2000.00) = 20.00
     *     settled = min(1.00 + 20.00, 40.01) = 21.00
     *
     * WHICH IS THE OWNER'S OWN SENTENCE, VERBATIM: *"The regression case where a requested 1.00
     * payout becomes 21.00 solely because all goods were returned must be corrected."* The
     * pro-rata share corrected it for the canonical order and reintroduced it, to the cent, for a
     * couponed one. MEASURED at the implementing commit: 21.00.
     *
     * THE FIX IS A SANITY TEST ON THE IMPLIED RATE, NOT A SECOND BASIS. `tax / taxable_base` here
     * is 200,000%, and no tax regime charges more tax than the amount it is charged on. The stored
     * figures cannot say whether the tax was computed before or after the coupon -- the identity
     * constrains only the sum -- so inventing a basis would be the guess the ruling forbids
     * (*"do not invent statutory tax obligations"*). Where the implied rate is impossible the tax
     * is WITHHELD and the withholding is logged, which is the conservative arm the ruling already
     * names: *"Prevent cumulative refunds exceeding the legitimate entitlement."*
     *
     * A GENUINE >100% REGIME WOULD BE AN OWNER DECISION, stated here so a future reader does not
     * read the threshold as arithmetic. It is a policy floor, and it is set where it is because
     * every real rate (5-27%) and the 50% basis this file's own cap case uses are far below it.
     *
     * THE CONTROL IS THE POINT OF THE SECOND ROW: a coupon that leaves a sane basis must still
     * complete, or the fix would have bought the regression off by withholding the tax from every
     * couponed order -- *"Preserve all valid full-refund cases."*
     */
    public function test_a_coupon_that_nearly_cancels_the_goods_withholds_the_tax_instead_of_multiplying_it(): void
    {
        /* label => [coupon, posted, the expected settled figure, the tax it may add] */
        $shapes = [
            'THE SUBJECT: the basis is 0.01 and the implied rate 200,000%' => [499.99, '1', 1.00, 0.0],
            'and at the threshold: tax 20.00 on a basis of exactly 20.00 is 100%, which stands'
                => [480.00, '1', 2.00, 1.00],
            'CONTROL a coupon leaving a 100.00 basis shares the tax as the ruling says'
                => [400.00, '10', 12.00, 2.00],
        ];

        foreach ($shapes as $label => [$coupon, $posted, $expected, $expectedTax]) {
            [$operator, $store] = $this->operatorWhoMayRefund();

            $charged = round(540 - $coupon, 2);
            $order = $this->paidOrder($store, ['coupon_price' => $coupon, 'final_price' => $charged]);
            $refundId = $this->acceptedWholeOrderReturn($store, $order);

            $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
                DB::table('orders')->where('id', $order->id)->first()
            );

            $this->assertSame(
                RefundIntegrityService::CHARGE_TAX_ON_TOP,
                (string) $entitlement['charge_shape'],
                $label . ': PREMISE -- every row must reach the tax-on-top arm, or the case is '
                . 'measuring the withholding that shape already did for another reason.'
            );
            $this->assertSame(
                round(500 - $coupon, 2),
                (float) $entitlement['taxable_base'],
                $label . ': PREMISE -- the basis is the identity `goods - coupon`, which is what '
                . 'makes the ratio explode. Entitlement: ' . json_encode($entitlement)
            );

            $settled = $this->settle($operator, $order->fresh(), $refundId, $posted, false);

            $this->assertSame($expected, (float) ($settled['amount'] ?? 0),
                $label . ': THE PAYOUT. A requested ' . $posted . '.00 must not become '
                . number_format($expected + 20 - $expectedTax, 2) . ' because a coupon shrank the '
                . 'basis the tax share divides by (`F1`, found by the independent financial review '
                . 'of J49-A). Response: ' . json_encode($settled));

            /* AND WHAT THE MERCHANT IS TOLD MUST AGREE WITH WHAT THEY WERE PAID. The settled
               response carries no `tax_added` key -- the figure reaches the audit row, not the
               screen -- so the message is the observable, and it is the half a merchant would
               otherwise use to reconcile a payout that silently withheld the tax. */
            $taxSentence = 'The tax on the amount refunded was added';
            $message = (string) ($settled['message'] ?? '');

            if ($expectedTax > 0) {
                $this->assertStringContainsString($taxSentence, $message,
                    $label . ': the tax WAS added, so the sentence that says so must be there. '
                    . 'Message: ' . $message);
            } else {
                $this->assertStringNotContainsString($taxSentence, $message,
                    $label . ': the tax was WITHHELD, so a merchant must not be told it was added '
                    . '-- that sentence beside a 1.00 payout is the reconciliation the review '
                    . 'called for. Message: ' . $message);
            }
        }
    }

    public function test_the_tax_share_is_capped_at_the_tax_the_order_actually_recorded(): void
    {
        $service = app(RefundIntegrityService::class);

        /* Goods 100 + shipping 100 + tax 50 = 250 = the recorded total, so the charge decomposes
           as tax-on-top with no coupon and the taxable base is the 100.00 of goods. */
        $generousShipping = [
            'limit' => 250.0,
            'basis' => RefundIntegrityService::BASIS_GOODS_SHIPPING_AND_TAX,
            'goods' => 100.0,
            'shipping' => 100.0,
            'tax' => 50.0,
            'order_total' => 250.0,
            'whole_order_returned' => true,
            'tax_source' => RefundIntegrityService::TAX_SOURCE_RECORDED,
            'bound' => RefundIntegrityService::BOUND_PAID_AMOUNT,
            'bound_amount' => 250.0,
            'paid_ceiling_applied' => false,
            'charge_shape' => RefundIntegrityService::CHARGE_TAX_ON_TOP,
            'taxable_base' => 100.0,
        ];

        $settled = $service->settlementAmount('150', $generousShipping);

        $this->assertSame(200.0, $settled['amount'],
            'J49-A: the share is capped at the 50.00 the order actually recorded. 225.00 here '
            . 'means the cap is gone and the customer is being paid 25.00 of tax that was never '
            . 'charged on anything -- which is the direction the owner\'s "shipping must not '
            . 'become newly taxable through this repair" forbids.');
        $this->assertSame(50.0, $settled['tax_added'],
            'and tax_added is the whole recorded tax, not the uncapped 75.00 pro rata');

        $this->assertFalse($settled['capped'],
            'PREMISE: the request/limit clamp did not fire, so this case is measuring the '
            . 'completion\'s cap and not the ceiling. If this is TRUE the headroom has gone and '
            . 'the case has stopped separating the two.');
        $this->assertLessThan((float) $settled['limit'], (float) $settled['amount'],
            'PREMISE: and the completed figure is strictly BELOW the ceiling, which is the whole '
            . 'reason this input can see the cap at all');
    }

    /**
     * THE PREMISE THE WHOLE REPAIR RESTS ON, ASSERTED SO IT CANNOT DECAY SILENTLY: SHIPPING IS NOT
     * IN THE TAXABLE BASE OF A STORE SYRIA ORDER.
     *
     * If a later change ever taxed shipping, the pro rata above would under-refund the tax and
     * this would say so. Read from source with comments stripped, because this file's own prose
     * names `$deliveryPrice` beside `$applicableTax` several times and a naive grep reads those.
     */
    public function test_premise_the_approved_tax_treatment_leaves_shipping_out_of_the_taxable_base(): void
    {
        $source = $this->sourceWithoutComments(base_path('app/Support/Commerce/SingleTaxApplication.php'));

        $this->assertStringContainsString('$applicableTax += $components[\'tax\'];', $source,
            'PREMISE: the basket tax is still accumulated from the per-line components. If this '
            . 'moved, re-read where the tax comes from before trusting the pro rata.');

        $this->assertDoesNotMatchRegularExpression(
            '/\$applicableTax\s*\+?=[^;]*\$deliveryPrice/',
            $source,
            'SHIPPING HAS ENTERED THE TAXABLE BASE. The refund tax pro rata in '
            . 'RefundIntegrityService::settlementAmount() computes its basis as '
            . '`order_total - shipping_recorded - tax` precisely because shipping is NOT taxed '
            . 'here, and the owner ruled that "shipping must not become newly taxable through '
            . 'this repair". Both the order-creation treatment and the refund basis have to '
            . 'change together, with the owner, or the refund will under-refund the tax.'
        );
    }

    /**
     * AND THE PREMISE THAT MAKES `GAP-398` NON-BLOCKING: THE SHIPPED SCREEN CANNOT POST A PARTIAL
     * FIGURE.
     *
     * If the view ever grows an editable amount input, the shape pinned above stops needing a
     * hand-crafted POST and becomes reachable by an ordinary merchant — which would change the
     * severity of an open owner decision without anyone noticing. So the absence is asserted, not
     * assumed.
     *
     * BLADE COMMENTS ARE STRIPPED FIRST, because this view's own docblock DISCUSSES
     * `refund_amount` at length while explaining that there is no input for it — the
     * "a census is satisfied by prose about the thing it measures" trap CLAUDE.md records eight
     * times, here with the explanation as the prose. Measured both ways: the comment-stripped
     * source holds exactly the three script references and the hidden price input.
     */
    public function test_premise_the_refund_screen_has_no_editable_amount_input(): void
    {
        $source = (string) file_get_contents(
            base_path('resources/views/order/refund_details.blade.php')
        );

        $code = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);

        $this->assertNotSame($source, $code,
            'PREMISE: this view really does carry Blade comments, so stripping them is doing '
            . 'something. If it stops, re-read whether the census below is still scoped.');

        preg_match_all('/<input[^>]*>/i', $code, $inputs);

        foreach ($inputs[0] as $tag) {
            $this->assertStringNotContainsString('refund_amount', $tag,
                'THE REFUND SCREEN HAS GROWN AN EDITABLE AMOUNT INPUT. That makes `GAP-398`\'s '
                . 'partial-payout shape reachable by an ordinary merchant instead of by a '
                . 'hand-crafted POST, which changes the severity of an OPEN owner decision. Stop '
                . 'and report it: ' . $tag);
        }

        /* And the figure still comes from the rendered cell, which is what bounds what is postable. */
        $this->assertStringContainsString('$("td.refunded_amount b").text()', $code,
            'the posted amount is the TEXT of a rendered cell. If that changed, the two reachable '
            . 'figures in the pin above are no longer the two reachable figures.');
    }

    /**
     * CONDITION 2 OF THE THIRD INDEPENDENT FINANCIAL REVIEW — A WITHHELD TAX AND A ZERO-RATED ORDER
     * WERE INDISTINGUISHABLE FROM `audit_logs` ALONE.
     * ============================================================================================
     *
     * When the completion is withheld on a whole-order return carrying tax — `CHARGE_TAX_INSIDE_
     * THE_LINES` or `CHARGE_NOT_DECOMPOSABLE` — the `refund.settled` payload recorded
     * `tax_added = 0` and nothing else. An order with **no tax at all** records exactly the same
     * `0`. So from the durable record a deliberate withholding and a zero-rated order read
     * identically, and the only statement of WHICH was an `info`/`warning` line that **`F12`
     * establishes the observability census cannot see** (`SecurityLogInventoryTest::LEVELS` is
     * literally `['critical', 'warning']`, so the `info` is uninventoried by that file's own
     * design, and a log line is not a financial record in any case).
     *
     * `charge_shape` is the discriminator and it already exists — `refundEntitlementLimit()`
     * always populates it, which `test_every_entitlement_says_how_the_tax_was_charged` asserts —
     * so this is one key on an existing payload and changes no behaviour and no figure.
     *
     * BOTH DIRECTIONS, because a payload key that is always present discriminates nothing:
     *
     *   1. THE WITHHELD CASE records `tax_already_inside_the_lines` beside `tax_added = 0`, so the
     *      row says the tax was withheld ON PURPOSE and why.
     *   2. THE COMPLETED CASE records `tax_charged_on_top_of_the_lines` beside a POSITIVE
     *      `tax_added`, so the same key reads differently on the other path rather than being a
     *      constant.
     *
     * AND THE PAIR IS ASSERTED TO DISAGREE, not merely to be populated: that is what makes the
     * row reconstructible. A mutation writing a fixed string into the payload satisfies "the key
     * is there" on both and is caught only by the disagreement.
     */
    public function test_the_settled_audit_row_says_how_the_tax_was_charged(): void
    {
        /* ---- (1) WITHHELD: inclusive pricing, tax recorded, nothing added ---- */
        [$operator, $store] = $this->operatorWhoMayRefund();

        $inclusive = $this->paidOrder($store, ['final_price' => 520]);
        $inclusiveRefund = $this->acceptedWholeOrderReturn($store, $inclusive);

        $this->settle($operator, $inclusive, $inclusiveRefund,
            $this->screenWouldPost($operator, $inclusive, $inclusiveRefund, false), false);

        $withheld = $this->settledAuditPayload();

        $this->assertSame(0.0, (float) ($withheld['tax_added'] ?? -1),
            'PREMISE: this is the WITHHELD path. If a tax were added here the case is driving the '
            . 'completion instead and proves nothing about telling the two apart.');
        $this->assertSame(
            RefundIntegrityService::CHARGE_TAX_INSIDE_THE_LINES,
            (string) ($withheld['charge_shape'] ?? ''),
            'the durable record must say the tax was withheld BECAUSE the goods already carry it. '
            . 'Without this key `tax_added = 0` here is byte-identical to a zero-rated order, and '
            . 'the only other statement of which is an `info` line that F12 establishes the '
            . 'observability census cannot see.'
        );

        /* ---- (2) COMPLETED: tax on top, tax added ---- */
        [$operator2, $store2] = $this->operatorWhoMayRefund();

        $onTop = $this->paidOrder($store2);
        $onTopRefund = $this->acceptedWholeOrderReturn($store2, $onTop);

        $this->settle($operator2, $onTop, $onTopRefund,
            $this->screenWouldPost($operator2, $onTop, $onTopRefund, false), false);

        $completed = $this->settledAuditPayload();

        $this->assertGreaterThan(0.0, (float) ($completed['tax_added'] ?? 0),
            'PREMISE: this is the COMPLETED path, or the two halves are the same path twice');
        $this->assertSame(
            RefundIntegrityService::CHARGE_TAX_ON_TOP,
            (string) ($completed['charge_shape'] ?? ''),
            'and the same key reads differently on the completing path'
        );

        /* ---- and the two really disagree ---- */
        $this->assertNotSame(
            (string) $withheld['charge_shape'],
            (string) $completed['charge_shape'],
            'A CONSTANT DISCRIMINATES NOTHING. Both halves above pass with a fixed string written '
            . 'into the payload; only this assertion refuses one, which is why it is here rather '
            . 'than implied by the two.'
        );
    }

    /**
     * **CONDITION 5 — A COUPON THAT EXACTLY EQUALS THE TAX. MEASURED, PINNED, **NOT CHANGED**, AND
     * THE DEFECT AS DESCRIBED DOES NOT REPRODUCE — WHAT IS LEFT IS A MONEY DECISION.**
     * ============================================================================================
     *
     * THE SHAPE. Goods 500, shipping 20, tax 20, coupon 20, so `orders.final_price` is **520** and
     * `excess = cents(500 + 20 + 20) - cents(520) = 2000`, which equals the coupon in cents. The
     * `excess === $coupon` arm is tested first — deliberately, because an order whose coupon equals
     * its tax satisfies the exclusive expression — so `charge_shape` reads `CHARGE_TAX_ON_TOP`. The
     * merchant then UNTICKS "Refund Shipping Amount" and posts the goods-only figure the screen
     * yields, 500.00.
     *
     * MEASURED through the real door on both policy settings, with a no-coupon CONTROL (this test):
     *
     *     store policy   coupon   posted   tick   settled  tax_added  delivery_price after  basis
     *     shiping_deduct on   20   500.00   no    520.00     20.00           20.00          amount_actually_paid
     *     shiping_deduct on   20   520.00   yes   520.00      0.00            0.00          amount_actually_paid
     *     shiping_deduct off  20   500.00   no    520.00     20.00           20.00          returned_goods_and_tax
     *     CONTROL: no coupon   0   500.00   no    520.00     20.00           20.00          returned_goods_and_tax
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * WHAT THE MEASUREMENT SAYS, AND IT IS NOT WHAT THE FINDING SAID
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * (1) **IT IS THE SAME BEHAVIOUR AS THE NO-COUPON CONTROL**, which is already committed, pinned
     *     and green ({@see test_a_goods_only_posted_figure_comes_back_with_the_tax_and_not_the_shipping}).
     *     The coupon changes no branch: a goods-only posted figure is completed with the recorded
     *     tax and the shipping is not refunded, with or without it. So there is no coupon-specific
     *     classification defect to fix — the `excess === coupon` ordering is doing exactly what its
     *     docblock says.
     *
     * (2) **THE MERCHANT'S TICK IS HONOURED AS A SHIPPING DECISION.** `orders.delivery_price` is
     *     left at 20.00 — the box was unticked — and the 20.00 that was added is the recorded tax.
     *     Nothing reaches the shipping column.
     *
     * (3) **AND NOTHING IS OVER-REFUNDED.** The customer paid 520.00 and 520.00 came back. The
     *     clamp's own basis says so: `amount_actually_paid` with the ceiling at the charge.
     *
     * (4) **"THE COUPON HAD ALREADY CONSUMED THE TAX" IS NOT A FACT THIS PLATFORM HOLDS.** Nothing
     *     records WHICH component a flat coupon discounted — not `product_json`, which carries no
     *     tax key in either cart, and not `order_tax_details`, which is a breakdown of the same
     *     order-level figure. Every docblock in {@see \App\Services\RefundIntegrityService} refuses
     *     to apportion one, in terms: *"a guessed share written into a money column is worse than
     *     an unapportioned one."* So "the coupon consumed the tax" is one reading of 520.00; "the
     *     coupon consumed 20.00 of the goods" is another, and the order's own columns do not
     *     choose. `tax_added: 20.00` is true of the recorded columns, which is what
     *     *"use the original recorded order amounts"* asks the engine to use.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * WHAT **IS** REAL, AND WHY IT IS THE OWNER'S AND NOT AN ENGINEERING CORRECTION
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * In the no-coupon control the merchant RETAINS the 20.00 of shipping they charged (paid
     * 540.00, refunded 520.00). Here they retain **nothing** (paid 520.00, refunded 520.00),
     * because the coupon had already reduced the charge to goods + tax. So the economic effect of
     * unticking the shipping box is different on a couponed order, and a merchant reading the
     * screen would not expect that.
     *
     * **THE "FIX" IS A PAYOUT REDUCTION AND THE CUSTOMER PAYS FOR IT.** Making the unticked box win
     * here means settling **500.00** against 520.00 collected on a return of every unit — the
     * customer loses 20.00 on a full return. That is a change to what is paid out, which is
     * reserved to the owner in this project **even as a tightening**, and it runs against `J1`'s
     * *"Preserve statutory and customer refund rights"* and `J39`-a's *"a full refund must include
     * the applicable tax actually paid"*. `J371` is the nearest authority and points the same way:
     * *"merchants must confirm their actual shipping-refund policy once; do not assume old stored
     * settings represent intent."*
     *
     * SO THIS PINS WHAT HAPPENS, in both the couponed shape and the control, so the decision cannot
     * be made by a quiet edit — the same instrument, and the same reason, as the `GAP-398` pins
     * above it. It is not an endorsement. The owner question is recorded with these figures rather
     * than answered here, and the minimal remedy that costs no money is named with it: the settled
     * `audit_logs` row carries `tax_added` and `charge_shape` but **not the order's own
     * `coupon_price`**, so from the row alone a 20.00 completion on an uncouponed order and one on
     * an order whose unapportioned coupon equals its tax are indistinguishable — which is
     * CONDITION 2's own argument one step further out.
     */
    public function test_pin_a_coupon_equal_to_the_tax_still_completes_and_keeps_the_shipping_on_the_order(): void
    {
        /* label => [coupon, the store's disclosed shipping policy, the expected basis] */
        $shapes = [
            'coupon equals the tax, policy on' => [20, true, RefundIntegrityService::BASIS_AMOUNT_PAID],
            'coupon equals the tax, policy off' => [20, false, RefundIntegrityService::BASIS_GOODS_AND_TAX],
            /* THE CONTROL, and it is what makes this case a measurement rather than a story: if
               the couponed rows differ from this one, the coupon moved a branch. */
            'CONTROL no coupon, policy off' => [0, false, RefundIntegrityService::BASIS_GOODS_AND_TAX],
        ];

        foreach ($shapes as $label => [$coupon, $offersShipping, $expectedBasis]) {
            [$operator, $store] = $this->operatorWhoMayRefund();

            if (! $offersShipping) {
                /* `RefundPolicy::allows()` is default-deny, so removing the row is the disclosed
                   "shipping is deducted" answer rather than an absent fixture. */
                DB::table('order_refund_settings')->where('store_id', $store->id)->delete();
            }

            $charged = 540 - $coupon;

            $order = $this->paidOrder($store, ['coupon_price' => $coupon, 'final_price' => $charged]);
            $refundId = $this->acceptedWholeOrderReturn($store, $order);

            $this->assertSame((float) $charged, $this->paidAmountOf($order),
                $label . ' PREMISE: the ledger records the couponed charge as collected, so the '
                . 'bound is the charge and not the gross 540.00.');

            $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
                DB::table('orders')->where('id', $order->id)->first()
            );

            $this->assertSame(
                RefundIntegrityService::CHARGE_TAX_ON_TOP,
                (string) $entitlement['charge_shape'],
                $label . ': PREMISE AND THE SUBJECT — the `excess === $coupon` arm answers first, '
                . 'so a coupon equal to the tax reads as EXCLUSIVE. If this ever reads '
                . '`tax_already_inside_the_lines` the arms have been reordered, which would '
                . 'withhold the tax from every such order instead.'
            );
            $this->assertSame(20.0, (float) $entitlement['tax'],
                $label . ': and the tax arm is the whole recorded tax');

            /* THE GOODS-ONLY FIGURE THE SCREEN POSTS WITH THE BOX UNTICKED. */
            $posted = $this->screenWouldPost($operator, $order, $refundId, false);

            $this->assertSame('500', $posted,
                $label . ': PREMISE — the screen posts the returned goods and NOTHING ELSE. All '
                . 'three shapes post the same bytes, which is what makes the control a control: '
                . 'the coupon does not reach the cell, so the completion is the only thing that '
                . 'can move the figure. (Bare `500`, with no currency symbol, because the symbol '
                . 'is written into the cell by `updateFinalPrice()` on the TICKED path only — '
                . '{@see test_the_figure_the_screen_posts_comes_back_with_the_tax_included} posts '
                . '`$520.00` for exactly that reason. Measured both ways rather than assumed.)');

            $paid = $this->settle($operator, $order, $refundId, $posted, false);
            $row = $this->settledAuditPayload();

            $this->assertSame(520.0, (float) ($paid['amount'] ?? 0),
                $label . ': THE PIN. 500.00 posted, 520.00 settled. On the couponed rows that is '
                . 'the WHOLE charge, so the merchant retains none of the shipping they charged '
                . 'even though they unticked the box — which is the owner question, not a defect '
                . 'to be fixed here: settling 500.00 instead would take 20.00 off a customer who '
                . 'returned every unit. If you changed this, that is a payout change and it needs '
                . 'the owner.');
            $this->assertSame(20.0, (float) ($row['tax_added'] ?? 0),
                $label . ': and the audit row records the recorded tax as what was added');
            $this->assertSame($expectedBasis, (string) ($row['cap_basis'] ?? ''),
                $label . ': AND BY ITS OWN REASON. The two couponed rows reach 520.00 by different '
                . 'routes — the clamp against what was paid with the policy on, and the '
                . 'goods-and-tax ceiling with it off — so a case asserting only the figure would '
                . 'pass with either arm broken.');
            $this->assertFalse((bool) ($paid['capped'] ?? true),
                $label . ': and the merchant is not told their own figure was reduced');

            /*
             * THE MERCHANT'S TICK, HONOURED AS A SHIPPING DECISION — which is the half of the
             * finding that does NOT reproduce. The shipping column is untouched, so what the
             * completion added is the tax and not the shipping.
             */
            $this->assertSame(
                20.0,
                (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
                $label . ': `orders.delivery_price` is LEFT AT 20.00 because the box was unticked. '
                . 'Zeroing it is what `RefundAmonut()` does on a TICKED refund, and it is the only '
                . 'way the shipping arm can be refunded twice — so this assertion is what '
                . 'distinguishes "the tax was added" from "the shipping was refunded under the '
                . 'name of tax".'
            );

            /* AND NEVER MORE THAN WHAT ARRIVED, which is the invariant none of this may touch. */
            $this->assertLessThanOrEqual($this->paidAmountOf($order), (float) $paid['amount'],
                $label . ': A PAYOUT ABOVE WHAT THE LEDGER RECORDS AS COLLECTED WOULD BE A DEFECT '
                . 'rather than a decision. Nothing in this pin may be read as licence to exceed '
                . 'it.');
            $this->assertLessThanOrEqual((float) ($row['cap_limit'] ?? 0), (float) $paid['amount'],
                $label . ': nor above the ceiling its own audit row records');
        }
    }

    /**
     * `F1` — THE TOP FINDING OF THE SECOND INDEPENDENT FINANCIAL REVIEW: A COUPON SMALLER THAN THE
     * RECORDED TAX SILENTLY LOST `tax − coupon` ON EVERY FULL REFUND.
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * The completion was gated on `! $entitlement['paid_ceiling_applied']`, and that flag is
     * `cents(goods + shipping + tax) > cents(paid_amount)` — **true for ANY couponed order**,
     * because the order's lines are stored PRE-coupon. So the completion was suppressed and the
     * customer's tax never came back. Measured on real MariaDB, posting the maximum figure a real
     * client can send (the rendered cell plus `delivered_charge`, i.e. 520.00):
     *
     *     coupon  charged & paid  ceiling  clamp  payout  tax_added  SHORT BY
     *     0.00    540.00          540.00   false  540.00  20.00      0.00
     *     1.00    539.00          539.00   true   520.00   0.00     19.00
     *     5.00    535.00          535.00   true   520.00   0.00     15.00
     *     15.00   525.00          525.00   true   520.00   0.00      5.00
     *     20.00   520.00          520.00   true   520.00   0.00      0.00
     *     50.00   490.00          490.00   true   490.00   0.00      0.00
     *
     * `capped` came back FALSE on the rows that lost money and the reply was the bare "Refund
     * Amount successfully!", so nothing told the merchant the tax had been withheld — and through
     * the shipped screen they cannot post a larger figure, because the view has zero editable
     * `refund_amount` inputs. The one couponed case the slice shipped with used coupon = 50.00, the
     * single region where the clamp coincidentally lands on the right answer.
     *
     * **THE GATE'S INTENT WAS RIGHT AND ITS SIGNATURE WAS WRONG.** `paid_ceiling_applied` is the
     * signature of THREE different facts — inclusive-tax pricing, an un-prorated coupon, and a
     * part-paid or written-down order — and the completion needs only the first. The discriminator
     * is {@see \App\Services\RefundIntegrityService::howTheTaxWasCharged()}, measured below in both
     * directions on the same fixture family.
     *
     * WHY THE EXPECTED FIGURE IS "WHAT WAS CHARGED" ON EVERY ROW: the whole order came back, so the
     * customer is owed everything they handed over, and `paid_amount` equals the charge here.
     */
    public function test_a_coupon_smaller_than_the_tax_no_longer_loses_the_difference(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();

        /* coupon => what the customer was charged and paid, which is what must come back. */
        $sweep = [
            '0.00' => 540.0,
            '1.00' => 539.0,
            '5.00' => 535.0,
            '15.00' => 525.0,
            '20.00' => 520.0,
            '50.00' => 490.0,
        ];

        foreach ($sweep as $coupon => $owed) {
            $order = $this->paidOrder($store, [
                'coupon_price' => (float) $coupon,
                /* EXCLUSIVE pricing with a coupon: the signed-in cart adds the tax on top and then
                   the coupon comes off the whole thing. */
                'final_price' => 540.0 - (float) $coupon,
            ]);
            $refundId = $this->acceptedWholeOrderReturn($store, $order);

            $this->assertSame($owed, $this->paidAmountOf($order),
                'coupon ' . $coupon . ' PREMISE: this is what the customer handed over');

            $posted = $this->screenWouldPost($operator, $order, $refundId, true);

            $this->assertSame('$520.00', $posted,
                'coupon ' . $coupon . ' PREMISE: the screen posts goods + shipping whatever the '
                . 'coupon is — the cell is the shopper\'s own posted sub-total — so the tax can '
                . 'only be added server-side. If this figure changes, the client changed.');

            $paid = $this->settle($operator, $order, $refundId, $posted, true);

            $this->assertSame((float) $owed, (float) $paid['amount'],
                'coupon ' . $coupon . ': a full refund must return the tax the customer actually '
                . 'paid. Before `F1` this answered 520.00 for every coupon from 1.00 to 15.00, '
                . 'losing `tax − coupon` with capped = false and no message. Answered: '
                . $paid['amount']);
            $this->assertSame(
                (float) $owed,
                (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
                'coupon ' . $coupon . ': and the STORED figure is what the customer is owed'
            );
        }
    }

    /**
     * `F1` ALSO REMOVED A STATED COST, AND A REMOVED COST IS A BEHAVIOUR CHANGE THAT NEEDS PINNING.
     *
     * The old gate's documented price was that *"a part-paid EXCLUSIVE order is not completed
     * either, so its refund can fall short of the bound by the clamp's own margin"*. With the gate
     * asking about the CHARGE rather than about the clamp, such an order is completed up to the
     * bound — and nothing can step over it, because `min(…, $limit)` is bounded by the clamp that
     * already fired. This is the case that says so.
     *
     * 530.00 of 540.00 arrived. The merchant does not tick the shipping box, so they keep the
     * 20.00 delivery: 500.00 of goods plus the 20.00 of tax the customer paid is 520.00, which is
     * inside what arrived. The old code answered 500.00.
     */
    public function test_a_part_paid_order_is_now_completed_up_to_what_arrived(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        DB::table('store_order_financials')->where('order_id', $order->id)
            ->update(['payment_status' => 'partially_paid', 'paid_amount' => 530.00]);

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertTrue($entitlement['paid_ceiling_applied'],
            'PREMISE: the clamp bit — 540.00 of components against 530.00 collected');
        $this->assertSame(530.0, $entitlement['limit']);
        $this->assertSame(RefundIntegrityService::CHARGE_TAX_ON_TOP, $entitlement['charge_shape'],
            'PREMISE, AND IT IS THE POINT: a part-paid order still records its tax as charged ON '
            . 'TOP of its lines. The clamp firing says nothing about that.');

        $posted = $this->screenWouldPost($operator, $order, $refundId, false);
        $this->assertSame('500', $posted, 'PREMISE: the merchant keeps the shipping');

        $paid = $this->settle($operator, $order, $refundId, $posted, false);

        $this->assertSame(520.0, (float) $paid['amount'],
            'the customer\'s 20.00 of tax comes back, bounded by the 530.00 that arrived. The old '
            . 'gate answered 500.00 and the slice document called that "the cost of the rule".');
        $this->assertStringContainsString('tax', (string) $paid['message'],
            'and the merchant is told the server moved the figure');

        /* `tax_added` is not in the door's JSON -- it is in the audit row, which is the durable
           record of a payout that grew server-side. */
        $values = json_decode((string) DB::table('audit_logs')
            ->where('action', 'refund.settled')->orderByDesc('id')->value('new_values'), true);

        $this->assertSame(20.0, (float) ($values['tax_added'] ?? 0));
        $this->assertSame(530.0, (float) ($values['cap_limit'] ?? 0),
            'and the audit row records the bound that was actually applied');
    }

    /**
     * `F1`, THE DISCRIMINATOR ITSELF, in both directions and on the shape that collides with it.
     *
     * The second review's lead was that `components − charged` equals the TAX for inclusive pricing
     * and equals `orders.coupon_price` for a coupon, so the two are separable from data the order
     * already carries. Measured here: they are, PROVIDED the coupon is subtracted first — compare
     * the excess with the tax alone and an order whose coupon happens to equal its tax reads as
     * inclusive.
     *
     * AND THERE IS A THIRD SHAPE THAT COLLIDES WITH NEITHER, which this asserts rather than hides:
     * an order whose `final_price` a PRIOR SETTLED REFUND has already written down. Its excess is
     * the written-down amount, which matches neither arm, so the charge does not decompose and the
     * completion is WITHHELD — the conservative direction, and the same one the clamp took before.
     */
    public function test_the_charge_shape_separates_inclusive_pricing_from_a_coupon(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $service = app(RefundIntegrityService::class);

        $whole = [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ];

        /*
         * label => [final_price, coupon, paid_amount override or null, expected shape, what a
         * posted 520.00 must settle at].
         *
         * THE SETTLED FIGURE IS ASSERTED, NOT `tax_added > 0`, and the first form of this case got
         * that wrong: on the coupon-EQUALS-tax row the shape is `TAX_ON_TOP` and `tax_added` is
         * still 0.00, because the clamp has already put the bound (520.00) into the ceiling and
         * the posted figure is already 520.00 — there is nothing left to add, which is the right
         * answer and not a withheld completion. A "did the tax get added" assertion cannot tell
         * those two apart; "what left the business" can.
         */
        $cases = [
            'exclusive, no coupon' => [540, 0, null, RefundIntegrityService::CHARGE_TAX_ON_TOP, 540.0],
            'exclusive, coupon 5 (the F1 defect)' => [535, 5, null, RefundIntegrityService::CHARGE_TAX_ON_TOP, 535.0],
            'exclusive, coupon EQUAL to the tax' => [520, 20, null, RefundIntegrityService::CHARGE_TAX_ON_TOP, 520.0],
            'exclusive, coupon larger than the tax' => [490, 50, null, RefundIntegrityService::CHARGE_TAX_ON_TOP, 490.0],
            'inclusive, no coupon' => [520, 0, null, RefundIntegrityService::CHARGE_TAX_INSIDE_THE_LINES, 520.0],
            'inclusive, coupon 5' => [515, 5, null, RefundIntegrityService::CHARGE_TAX_INSIDE_THE_LINES, 515.0],
            /*
             * THE THIRD SHAPE. A prior SETTLED refund wrote `final_price` down from 540.00 to
             * 240.00 and `paid_amount` is PRESERVED at 540.00 (no refund path writes it), so the
             * clamp does NOT bite and the discriminator is the only thing deciding. Its excess is
             * 300.00, which is neither the coupon nor coupon + tax, so the charge does not
             * decompose and the completion is withheld: 520.00 settles, not 540.00.
             */
            'a prior return wrote the total down' => [240, 0, 540.00, RefundIntegrityService::CHARGE_NOT_DECOMPOSABLE, 520.0],
        ];

        foreach ($cases as $label => [$total, $coupon, $paidOverride, $expected, $settlesAt]) {
            $order = $this->paidOrder($store, [
                'final_price' => $total,
                'coupon_price' => $coupon,
                'product_json' => json_encode($whole),
            ]);

            if ($paidOverride !== null) {
                DB::table('store_order_financials')->where('order_id', $order->id)
                    ->update(['payment_status' => 'paid', 'paid_amount' => $paidOverride]);
            }

            $entitlement = $service->refundEntitlementLimit(
                DB::table('orders')->where('id', $order->id)->first()
            );

            $this->assertSame($expected, $entitlement['charge_shape'], $label);

            /* THE OTHER HALF: what the shape DOES to the money, so the discriminator cannot be
               right about the name and wrong about the figure. */
            $settled = $service->settlementAmount('520', $entitlement);

            $this->assertSame($settlesAt, $settled['amount'],
                $label . ': the figure that leaves the business must follow the shape');
        }

        $this->assertCount(7, $cases,
            'premise: every shape the discriminator answers, plus the collision the review asked '
            . 'to be looked for, is in the table');
    }

    /** A PARTIAL return must not acquire tax — the predicate is the ceiling's own. */
    public function test_a_partial_return_acquires_no_tax(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedPartialReturn($store, $order);

        $posted = $this->screenWouldPost($operator, $order, $refundId, false);

        $this->assertSame('100', $posted, 'PREMISE: one unit of Alpha came back, worth 100.00');

        $paid = $this->settle($operator, $order, $refundId, $posted, false);

        $this->assertSame(100.0, (float) $paid['amount'],
            'PARTIAL-REFUND ACCOUNTING PRESERVED: the owner scoped the tax arm to a FULL refund, '
            . 'and `whole_order_returned` — the same predicate the shipping arm already uses — is '
            . 'what decides it. A partial return that acquired 20.00 of tax would be refunding '
            . 'tax on goods the customer still has.');
        $this->assertSame(
            100.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount')
        );
        $this->assertStringNotContainsString('tax', (string) $paid['message']);
    }

    /**
     * THE COMPLETION'S OWN PREDICATE, DRIVEN AT THE SEAM — AND THIS CASE EXISTS BECAUSE A MUTATION
     * SURVIVED WITHOUT IT.
     *
     * `settlementAmount()` adds the tax only `if ($amount > 0 && $wholeOrder && $tax > 0)`. Deleting
     * `$wholeOrder` from that condition SURVIVED `test_a_partial_return_acquires_no_tax` above,
     * because the ceiling withholds the tax on a partial return anyway — `tax` is already 0.00, so
     * the two checks cannot disagree through the door and the guard was unobservable. CLAUDE.md's
     * skill names exactly that shape: *"a check that can never disagree with the one before it is a
     * trap, not depth: it cannot fail a test."*
     *
     * The honest answer is not to weaken the mutation but to ask what input makes them disagree, and
     * then to drive it. `settlementAmount()` is PUBLIC and takes the entitlement as an array, so the
     * input is a partial entitlement carrying a tax figure — which is precisely the shape that
     * arrives the day anyone prorates tax across a partial return, a change the ceiling's own
     * docblock says has to be re-decided rather than inherited. The guard is what makes the owner's
     * scoping survive that day, and this case is what makes the guard real.
     */
    public function test_the_completion_refuses_a_tax_arm_a_partial_entitlement_should_not_carry(): void
    {
        $service = app(RefundIntegrityService::class);

        $partialWithATaxFigure = [
            'limit' => 200.0,
            'basis' => RefundIntegrityService::BASIS_GOODS,
            'goods' => 100.0,
            'shipping' => 0.0,
            'tax' => 20.0,
            'order_total' => 540.0,
            'whole_order_returned' => false,
            'tax_source' => RefundIntegrityService::TAX_SOURCE_RECORDED,
            'bound' => RefundIntegrityService::BOUND_PAID_AMOUNT,
            'bound_amount' => 540.0,
            'paid_ceiling_applied' => false,
            /* `F1`: the completion's gate is now the CHARGE SHAPE rather than the clamp, and an
               absent key withholds, so this synthetic entitlement has to say that the tax was
               charged on top -- otherwise the control below would pass for the wrong reason and
               the case would stop measuring the whole-order predicate at all. */
            'charge_shape' => RefundIntegrityService::CHARGE_TAX_ON_TOP,
            /* `J49-A`, 2026-12-03: the completion now also needs the BASIS the tax was charged on,
               and an absent key withholds for the same reason `charge_shape` does -- so this
               synthetic entitlement has to carry one or the control below would pass by
               withholding rather than by honouring the predicate. 100.00 is chosen so the
               control's posted 100.00 IS a full refund of the taxable base and therefore still
               receives the whole tax; the third case drives a payout BELOW it. */
            'taxable_base' => 100.0,
        ];

        $settled = $service->settlementAmount('100', $partialWithATaxFigure);

        $this->assertSame(100.0, $settled['amount'],
            'the owner scoped the tax to a FULL refund, and the completion must honour that from '
            . 'its own arguments rather than relying on the ceiling having zeroed the tax for it');
        $this->assertSame(0.0, $settled['tax_added']);

        /* The control, on the same figures with the predicate flipped, so the case cannot pass by
           refusing every completion. */
        $whole = $service->settlementAmount('100', ['whole_order_returned' => true] + $partialWithATaxFigure);

        $this->assertSame(120.0, $whole['amount'], 'and a WHOLE-order entitlement is completed');
        $this->assertSame(20.0, $whole['tax_added']);

        /*
         * `J49-A`'s OWN CONTROL, ON THE SAME FIGURES: a whole-order entitlement whose PAYOUT is
         * half the taxable base receives half the tax, not all of it. Without this the case
         * measures the whole-order predicate alone and would pass unchanged if the share were
         * reverted to the order's entire recorded tax -- which is the regression the owner named.
         */
        $half = $service->settlementAmount('50', ['whole_order_returned' => true] + $partialWithATaxFigure);

        $this->assertSame(60.0, $half['amount'],
            'J49-A: a 50.00 payout on a 100.00 taxable base carries 10.00 of the 20.00 recorded '
            . 'tax. 70.00 here would be the whole tax on a half refund, which the owner ruled out.');
        $this->assertSame(10.0, $half['tax_added']);
        $this->assertSame(100.0, $half['tax_basis'],
            'and the row says what the share was computed against');
    }

    /**
     * A FIGURE THAT ALREADY CARRIES THE TAX IS NOT TOPPED UP TWICE, and is not reported as capped.
     *
     * No client posts this today — but `RefundTaxEntitlementTest` does, the API could, and a
     * completion that blindly added the tax would store 560.00 or report a reduction that did not
     * happen. The ceiling bounds the sum; this case is what says so.
     */
    public function test_a_figure_that_already_carries_the_tax_is_neither_topped_up_nor_capped(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $paid = $this->settle($operator, $order, $refundId, '540', true);

        $this->assertSame(540.0, (float) $paid['amount'], 'the sum is bounded by the ceiling');
        $this->assertFalse((bool) $paid['capped'],
            'and `capped` must stay FALSE: the merchant asked for exactly their entitlement, and a '
            . '"your amount was reduced" sentence here would be the GAP-316 failure mode — a '
            . 'confidently wrong message about a figure that was never reduced.');
    }

    /** A SIGNED REQUEST STAYS REFUSED. The tax completion must not turn 0.00 into a payout. */
    public function test_a_signed_request_is_still_refused_and_does_not_become_a_tax_refund(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $refused = $this->settleRaw($operator, $order, $refundId, '-500', false);

        $this->assertSame(422, $refused->status(),
            'RefundIntegrityService::toAmount() refuses a sign rather than reproducing the '
            . 'controller regex that turns -500 into 500');
        $this->assertSame(
            0.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'and NOTHING is stored. A completion that added the tax to a refused 0.00 would turn '
            . 'a refusal into a 20.00 payout — which is the one way this change could invent money.'
        );
    }

    /** The audit row must say how much of the payout the server added. */
    public function test_the_audit_row_records_the_tax_the_server_added(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $this->settle($operator, $order, $refundId, $this->screenWouldPost($operator, $order, $refundId, true), true);

        $values = json_decode((string) DB::table('audit_logs')
            ->where('action', 'refund.settled')->orderByDesc('id')->value('new_values'), true);

        $this->assertSame(540.0, (float) ($values['refund_amount'] ?? 0));
        $this->assertSame('$520.00', (string) ($values['requested_amount'] ?? ''),
            'THE ROW KEEPS WHAT THE CLIENT ACTUALLY POSTED, byte for byte -- currency symbol and '
            . 'all, because the screen posts the TEXT of a cell. That is what makes the completion '
            . 'visible to a reviewer, and it is also the evidence that no client sends a '
            . 'tax-inclusive figure.');
        $this->assertSame(20.0, (float) ($values['tax_added'] ?? 0),
            'J39-a: the server moved the figure, so the audit row has to record BY HOW MUCH. '
            . 'Without this, a payout 20.00 larger than the request is indistinguishable from a '
            . 'merchant who typed 540.');
    }

    /**
     * THE SAME FIGURE FOR AN ORDINARY MERCHANT.
     *
     * `J39`'s own two files drive only the platform operator, whom `isAbleTo()` REFUSES and who is
     * admitted by the operator limb instead — so neither can see an authorization regression. This
     * one holds `Manage Order Refund Request` and nothing else.
     */
    public function test_a_merchant_holding_the_permission_gets_the_same_completed_figure(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $posted = $this->screenWouldPost($merchant, $order, $refundId, true);
        $paid = $this->settle($merchant, $order, $refundId, $posted, true);

        $this->assertSame(540.0, (float) $paid['amount']);
        $this->assertSame(
            540.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount')
        );
    }

    /**
     * **CONDITION 4 — EVERY CASE IN THIS FILE DROVE THE SETTLEMENT BY DIRECT CALL, SO NOTHING
     * ASSERTED THE COMPLETED PAYOUT OVER THE REAL ROUTE.**
     * ============================================================================================
     *
     * MEASURED 2026-12-03: this file holds **zero** route drives — every case goes through
     * {@see settleRaw()}, i.e. `(new OrderRefundController())->RefundAmonut(Request::create(...))`.
     * Seven other test files reach `RefundAmonut` and all seven do the same; **not one of them
     * mentions `tax_added`.** `J39`-a asked for evidence that does not rest on direct-call tests,
     * and the review supplied it by hand, which is evidence that expires. This is that case,
     * committed.
     *
     * WHAT A DIRECT CALL CANNOT SEE, stated because it is the whole reason for the case rather
     * than a style preference: `Route::post('/refund-amount/{id}')` sits inside
     * `Route::middleware(['auth', 'xss', 'setlocate', 'verified'])` with `themelanguage` of its
     * own. A direct call runs none of them. So a direct-call suite is green whether the route
     * exists, whether `auth` admits the principal, whether `verified` refuses them, and whether
     * `XSS::handle()` rewrites the posted figure on the way in.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * A MERCHANT, NOT THE OPERATOR — AND THE PREMISE IS ASSERTED BECAUSE IT IS COUNTER-INTUITIVE
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * This application is on **Laratrust with `permissions_as_gates => false`**, so
     * `$user->can('Manage Order Refund Request')` is **ALWAYS false** and `isAbleTo()` is the real
     * question; and there is **no super-admin bypass**, so `isAbleTo()` alone REFUSES the platform
     * operator and `canManageRefunds()` has to test the operator FIRST. Both halves are asserted
     * below as premises, in both directions, because a case that drove only the operator would
     * pass with the permission limb deleted and a case that drove only a permission holder would
     * pass with the operator limb deleted. {@see test_the_operator_is_not_locked_out_by_the_spelling_of_their_type}
     * holds the other side.
     *
     * AND THE OPERATOR WOULD NOT HAVE REACHED THE HANDLER ANYWAY. `XSS::handle()`'s updater gate
     * fires for `type == 'super admin'` ONLY and redirects to `LaravelUpdater::welcome` under
     * `RefreshDatabase`, where every module migration is pending — so an operator-driven HTTP case
     * needs `satisfyUpdaterGate()` and a merchant-driven one does not. That asymmetry is exactly
     * why this case uses the merchant: it is the principal whose HTTP path is real.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * WHAT IS READ AND HOW
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     *   * THE FIGURE IS THE SCREEN'S OWN, currency symbol and all, as `$("td.refunded_amount
     *     b").text()` yields it — `'$500.00'` with the shipping box unticked and `'$520.00'` with
     *     it ticked, which {@see screenWouldPost()} measures. Both are posted, because those are
     *     the only two figures a shipped client can send.
     *   * THE STORED AMOUNT IS READ THROUGH `DB::table()`. `OrderRefund` is `Cachable`, so an
     *     Eloquent read can serve an in-memory instance rather than the row.
     *   * AND ITS PRESENCE IS ASKED THROUGH `withoutGlobalScopes()`. `OrderRefund` IS one of the
     *     eleven models `config/tenancy.php` really scopes, so a plain `OrderRefund::find()` in a
     *     test answers against whichever tenant happens to be resolved rather than against the
     *     table — which is how a cart test once reported a store-B row deleted while the raw table
     *     still held it.
     *   * THE AUDIT ROW CARRIES `tax_added`, which is the only durable record that the payout grew
     *     server-side. A direct-call case asserting the JSON alone would pass with the audit field
     *     dropped.
     */
    public function test_a_merchant_settles_the_completed_figure_over_the_real_route(): void
    {
        /* posted (exactly what the screen's cell yields) => [the completed payout, the tax added] */
        $reachable = [
            'shipping unticked' => ['$500.00', false, 520.0, 20.0],
            'shipping ticked' => ['$520.00', true, 540.0, 20.0],
        ];

        foreach ($reachable as $label => [$posted, $tickShipping, $expected, $expectedTax]) {
            [$merchant, $store] = $this->merchantWhoMayRefund();

            /*
             * THE PREMISES, in both directions. A merchant who is not the operator, who holds the
             * permission through Laratrust, and for whom Laravel's own Gate answers false.
             */
            $this->assertNotSame('super admin', strtolower(trim((string) $merchant->type)),
                'PREMISE: the principal must NOT be the platform operator, or this case is a '
                . 'second copy of the operator case and the permission limb is untested.');
            $this->assertTrue($merchant->isAbleTo('Manage Order Refund Request'),
                'PREMISE: and they must really hold the permission, through Laratrust');
            $this->assertFalse($merchant->can('Manage Order Refund Request'),
                'PREMISE, AND IT IS THE LOCAL FACT THAT BITES: `permissions_as_gates` is false in '
                . 'this application, so Laravel\'s Gate answers FALSE for a permission the user '
                . 'holds. If this ever becomes true somebody has enabled the bridge, and every '
                . '`isAbleTo()` call in the refund stack should be re-read before it is trusted.');

            $order = $this->paidOrder($store);
            $refundId = $this->acceptedWholeOrderReturn($store, $order);

            $this->assertSame(
                540.0,
                $this->paidAmountOf($order),
                $label . ' PREMISE: the ledger records the whole charge as collected, so `J39`-b\'s '
                . 'bound is 540.00 and the completion is not measuring the clamp.'
            );

            /*
             * EVERY OTHER REFUND ROW IN THE TABLE, before the post — asked with NO tenant
             * predicate, which is the only form in which the question is about the table. The
             * second iteration's store already has the first iteration's settled row, so "no
             * other row exists" is the wrong question; "nothing else moved" is the right one.
             */
            $othersBefore = \App\Models\OrderRefund::withoutGlobalScopes()
                ->where('id', '!=', $refundId)
                ->orderBy('id')
                ->get(['id', 'store_id', 'order_id', 'refund_status', 'refund_amount'])
                ->map(fn ($row) => $row->only(['id', 'store_id', 'order_id', 'refund_status', 'refund_amount']))
                ->all();

            /* THE REAL ROUTE, as the page's own script posts to it. */
            $this->actingAs($merchant, 'web');

            $response = $this->post(route('refund.amount', $order->id), [
                'refundId' => $refundId,
                'refund_amount' => $posted,
                'isTrendingChecked' => $tickShipping ? 'true' : 'false',
            ]);

            $this->assertNotSame(404, $response->getStatusCode(),
                $label . ': THE ROUTE HAS TO EXIST. A 404 satisfies every row assertion below it, '
                . 'which is this repository\'s second recorded way a regression test passes for '
                . 'the wrong reason.');
            $this->assertNotSame(302, $response->getStatusCode(),
                $label . ': and the principal has to get PAST `auth`, `xss`, `setlocate`, '
                . '`verified` and `themelanguage`. A redirect here is the middleware answering, '
                . 'not the handler — the `GAP-307` trap, which no status-code assertion on a 200 '
                . 'can distinguish from a refusal.');
            $response->assertOk();

            $body = (array) $response->json();

            $this->assertSame('Refunded', (string) ($body['status'] ?? ''),
                $label . ': PREMISE: an offline payment settles rather than awaiting a gateway');
            $this->assertSame($expected, (float) ($body['amount'] ?? 0),
                $label . ': `J39`-a over the REAL ROUTE — the server completes the figure the '
                . 'screen posted with the tax the customer paid. Nothing committed asserted this '
                . 'through the route before 2026-12-03.');
            $this->assertFalse((bool) ($body['capped'] ?? true),
                $label . ': and the merchant is not told their figure was reduced — it was '
                . 'completed, not capped');
            $this->assertStringContainsString('tax', (string) ($body['message'] ?? ''),
                $label . ': and they are told the tax was added, because a payout that silently '
                . 'grew is as bad as one that silently shrank');

            /* THE STORED FIGURE, RAW — `OrderRefund` is `Cachable`. */
            $stored = DB::table('order_refunds')->where('id', $refundId)->first();

            $this->assertNotNull($stored, $label . ': PREMISE: the refund row is still there');
            $this->assertSame($expected, (float) $stored->refund_amount,
                $label . ': and what the customer is owed — the figure the audit trail shows and '
                . 'the ledger reverses — is the tax-inclusive one, read from the table rather than '
                . 'through a cached model');
            $this->assertSame('Refunded', (string) $stored->refund_status,
                $label . ': and the row is terminal, so it cannot be settled a second time');

            /*
             * AND THE ROW IS THIS STORE'S, ASKED WITHOUT THE GLOBAL SCOPE — the only form in which
             * that question is about the table. Both directions: the row IS found for this store
             * and NO row exists for any other.
             */
            $settled = \App\Models\OrderRefund::withoutGlobalScopes()
                ->where('id', $refundId)
                ->first();

            $this->assertNotNull($settled,
                $label . ': the settled row is in the table, asked with no tenant predicate at all');
            $this->assertSame((int) $store->id, (int) $settled->store_id,
                $label . ': and it belongs to the store whose merchant settled it');
            $this->assertSame(
                1,
                \App\Models\OrderRefund::withoutGlobalScopes()
                    ->where('order_id', $order->id)
                    ->count(),
                $label . ': exactly one refund row exists for this order, so the figures above are '
                . 'not an aggregate of two'
            );
            $this->assertSame(
                $othersBefore,
                \App\Models\OrderRefund::withoutGlobalScopes()
                    ->where('id', '!=', $refundId)
                    ->orderBy('id')
                    ->get(['id', 'store_id', 'order_id', 'refund_status', 'refund_amount'])
                    ->map(fn ($row) => $row->only(['id', 'store_id', 'order_id', 'refund_status', 'refund_amount']))
                    ->all(),
                $label . ': AND NO OTHER ROW IN THE TABLE MOVED — not its status and not its '
                . 'amount. Asked through `withoutGlobalScopes()` because `OrderRefund` is one of '
                . 'the eleven models that really is scoped, so a plain read answers for whichever '
                . 'tenant happens to be resolved rather than for the table: an absence assertion '
                . 'made through the scope passes whether or not the rows are there.'
            );

            /* THE AUDIT FIELD, which is the only durable record that the figure grew. */
            $audit = $this->settledAuditPayload();

            $this->assertSame($expectedTax, (float) ($audit['tax_added'] ?? 0),
                $label . ': `audit_logs` records WHAT WAS ADDED and not merely the total. Without '
                . 'this field a completed payout and a merchant who posted the larger figure by '
                . 'hand are byte-identical in the audit trail.');
            $this->assertSame($expected, (float) ($audit['refund_amount'] ?? 0),
                $label . ': and the audit row\'s own `refund_amount` is the payout');
            $this->assertSame($posted, (string) ($audit['requested_amount'] ?? ''),
                $label . ': while `requested_amount` keeps what the client actually sent, symbol '
                . 'and all. The two keys together are what make a server-side completion '
                . 'reconstructible from `audit_logs` alone; either one by itself cannot say that '
                . 'the figure grew.');
            $this->assertLessThanOrEqual((float) ($audit['cap_limit'] ?? 0), $expected,
                $label . ': A PAYOUT ABOVE THE CEILING ITS OWN AUDIT ROW RECORDS WOULD BE A DEFECT '
                . 'rather than a decision — `F11`. `min($amount + $tax, $limit)` is what holds it.');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | §A2 — THE MERCHANT CAN SEE WHAT THEY ARE PAYING OUT, IN BOTH LANGUAGES
    |--------------------------------------------------------------------------
    */

    /**
     * The screen had **zero** occurrences of `tax` (case-insensitive), measured, which is why a
     * merchant could not cause the tax to be refunded and could not see that it would be.
     */
    public function test_the_refund_screen_shows_the_tax_it_will_pay_out_in_english(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $html = $this->renderScreen($operator, $order);

        $this->assertStringContainsString('Tax paid', $html,
            'the merchant must be able to SEE the tax component of what they are paying out; the '
            . 'screen named it nowhere at all');
        $this->assertStringContainsString('20.00', $html, 'and with the figure');
        $this->assertStringContainsString('540.00', $html,
            'and the total that will actually leave the business');
    }

    /**
     * `F1` ON THE SCREEN, which carried the same wrong signature as the payout.
     *
     * `show()` computed `includes_tax` as `tax > 0 && ! paid_ceiling_applied`, so on a couponed
     * order the screen ALSO told the merchant that no tax would be added — which was true, and was
     * the defect. The hint and the payout now ask the same question, so the screen cannot say one
     * thing while the server does another.
     *
     * THE HINT'S OLD "no tax is added" ARM IS GONE RATHER THAN REWORDED, and its string is removed
     * from both language files: the clamp and the tax are two independent facts, and one sentence
     * asserting both was wrong about the second for every couponed order.
     */
    public function test_the_screen_tells_a_couponed_merchant_the_tax_will_be_added(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store, ['coupon_price' => 5, 'final_price' => 535]);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $html = $this->renderScreen($operator, $order);

        /*
         * REWORDED 2026-12-03 FOR `J49-A`, AND THE OLD WORDING WAS A PROMISE THE SERVER NO LONGER
         * KEEPS. *"the tax recorded on the order is added"* was true while a whole-order return
         * completed every payout with the ENTIRE recorded tax; the owner ruled that a partial
         * payout gets only its own share, and `F5`/`F6` of the third independent financial review
         * then established that a partial payout needs no crafted request at all -- the posted
         * figure is the SHOPPER's own `product_sub_total`, carried to the merchant screen through
         * `order_refunds.product_refund_price`. So the old sentence would have over-stated the
         * payout on an ordinary order, which is the class of defect this very test was added for,
         * one ruling earlier. The new wording is true of both arms.
         */
        $this->assertStringContainsString('the tax on the amount being refunded is added automatically', $html,
            'the screen said the opposite on exactly the orders that lost the tax');
        $this->assertStringContainsString('limited to what this order records as paid', $html,
            'AND the bound is still disclosed — the two are separate sentences now, because they '
            . 'are separate facts and a couponed order has both');
        $this->assertStringNotContainsString('no tax is added', $html,
            'and the sentence that asserted both at once is gone, not reworded');
        $this->assertGreaterThan(0, $refundId);
    }

    /**
     * `F1` ON THE SCREEN, the inclusive half: the merchant is told WHY no tax is added, in Arabic
     * as well, because a half-translated financial hint is the defect
     * `RefusalReasonsAreTranslatedTest` exists for one screen along.
     */
    public function test_the_screen_explains_an_inclusive_order_in_both_languages(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store, ['final_price' => 520]);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $english = $this->renderScreen($operator, $order);

        $this->assertStringContainsString('already inside the item prices', $english,
            'the merchant keeps the tax out of the payout and is told the reason, which the old '
            . 'chain gave as "the refund is limited to what was paid" — the clamp, not the cause');

        app()->setLocale('ar');

        $arabic = $this->renderScreen($operator, $order);

        $this->assertStringContainsString('مُضمَّنة أصلاً في أسعار المنتجات', $arabic,
            'and an Arabic merchant gets the same explanation');
        $this->assertStringNotContainsString('already inside the item prices', $arabic,
            'with no English sentence beside it');
        $this->assertGreaterThan(0, $refundId);
    }

    /**
     * `F1`'s THIRD ARM ON THE SCREEN, which no other case renders.
     *
     * `CHARGE_NOT_DECOMPOSABLE` is the rarest of the three shapes — an order whose `final_price` a
     * prior settled refund wrote down — and it has its own Blade branch and its own translated
     * string. A view branch nothing renders is a branch nobody has read: this renders it in both
     * directions, which is CLAUDE.md's standing rule for any UI change.
     */
    public function test_the_screen_explains_a_charge_that_does_not_decompose(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        /* A prior settled refund wrote 540.00 down to 240.00; `paid_amount` is preserved. */
        $order = $this->paidOrder($store, ['final_price' => 240]);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        DB::table('store_order_financials')->where('order_id', $order->id)
            ->update(['payment_status' => 'paid', 'paid_amount' => 540.00]);

        $english = $this->renderScreen($operator, $order);

        $this->assertStringContainsString('do not add up to the amount it records as charged', $english,
            'the merchant is told the order does not reconcile, rather than being told nothing');

        app()->setLocale('ar');

        $arabic = $this->renderScreen($operator, $order);

        $this->assertStringContainsString('لا يطابق المبلغ المسجل كمحتسب عليه', $arabic);
        $this->assertStringNotContainsString('do not add up to the amount', $arabic,
            'with no English sentence beside it');
        $this->assertGreaterThan(0, $refundId);
    }

    public function test_the_refund_screen_shows_the_tax_it_will_pay_out_in_arabic(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        app()->setLocale('ar');

        $html = $this->renderScreen($operator, $order);

        $this->assertStringContainsString('الضريبة المدفوعة', $html,
            'an Arabic merchant must not be shown the English sentence while every sibling row on '
            . 'the same card is Arabic — the exact defect RefusalReasonsAreTranslatedTest exists '
            . 'for, one screen along');
        $this->assertStringNotContainsString('Tax paid', $html,
            'and the English string must not render beside it');
    }

    /*
    |--------------------------------------------------------------------------
    | §B — THE BOUND IS WHAT WAS ACTUALLY PAID (J39-b)
    |--------------------------------------------------------------------------
    */

    /**
     * THE MEASURED GAP: a delivered, `Unpaid`, `cod` order admitted 540.00 while `paid_amount` was
     * 0.00, and neither refund door read `payment_status` anywhere.
     */
    public function test_a_delivered_but_unpaid_cod_order_can_no_longer_be_refunded(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->unpaidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $this->assertSame(0.0, $this->paidAmountOf($order),
            'PREMISE: the financial row records that nothing has been collected on this order');

        $refused = $this->settleRaw($operator, $order, $refundId, '540', true);

        $this->assertSame(422, $refused->status());
        $this->assertStringContainsString('recorded as paid', (string) $refused->getContent(),
            'GAP-316\'S RULE, WHICH IS THE WHOLE DIFFICULTY OF THIS ARM: the sentence must name '
            . 'the REAL cause. "This refund request records no returned goods with any value" and '
            . '"this order\'s total is not a positive amount" are both FALSE for a 540.00 order '
            . 'whose goods came back, and a merchant told either tries a smaller figure and is '
            . 'refused identically. Response: ' . $refused->getContent());
        $this->assertSame(
            0.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'and no money figure is recorded'
        );
        $this->assertSame(
            'Accept',
            (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'and the refund is left approved-not-settled, so recording the payment and refunding '
            . 'afterwards is still open to the merchant'
        );
    }

    /** `partially_paid`: the bound is the part that arrived, not the order's total. */
    public function test_a_partially_paid_order_is_bounded_by_what_actually_arrived(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store, [], [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ]);

        DB::table('store_order_financials')->where('order_id', $order->id)->update([
            'payment_status' => 'partially_paid',
            'paid_amount' => 300.00,
            'remaining_amount' => 240.00,
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(300.0, $limit['limit'],
            '"Never refund more than the eligible amount actually paid." 500.00 of goods, 20.00 of '
            . 'shipping and 20.00 of tax came to 540.00, and 300.00 is what the customer paid.');
        $this->assertSame(RefundIntegrityService::BASIS_AMOUNT_PAID, $limit['basis']);
        $this->assertTrue($limit['paid_ceiling_applied']);
        $this->assertSame(RefundIntegrityService::BOUND_PAID_AMOUNT, $limit['bound']);
        $this->assertSame(300.0, $limit['bound_amount']);
    }

    /**
     * THE FALLBACK DECISION, AND THE TENSION THE RULING NAMES.
     *
     * *"Must fail closed for an order with no financial row **without** refusing legitimate refunds
     * on historical ones."* Those pull opposite ways, and this is the deliberate resolution:
     *
     *   * A ROW THAT SAYS NOTHING WAS PAID → nothing is refundable. That is the fail-closed half,
     *     and it is where the measured gap actually lives (the case above).
     *   * NO ROW AT ALL → the order's own recorded total, which is exactly the bound that shipped
     *     before this change. LOGGED, and reported through `bound` so an audit row says which
     *     bound applied.
     *
     * WHY, MEASURED: `store_order_financials` is created by `OrderObserver::created` →
     * `OrderFinancialService::createForOrder()` and by nothing else, the table's own migration is
     * dated 2026-11-02 and BACKFILLS NOTHING, and that observer SWALLOWS its own failure
     * (P4-F032 — a store with no wallet row lost the ledger entry permanently). So "no row" is not
     * a tampering shape, it is **every order older than the table** plus every order whose
     * observer threw. Refusing those would refuse a legitimate refund on a real, paid, historical
     * order — the one failure direction the null-permissive posture exists to avoid, and the
     * direction the owner's own sentence forbids.
     */
    public function test_an_order_with_no_financial_row_keeps_the_bound_that_shipped_before(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store, [], [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ]);

        DB::table('store_order_financials')->where('order_id', $order->id)->delete();

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(540.0, $limit['limit'],
            'the historical carve-out: the ceiling is the three components, bounded by the order\'s '
            . 'own recorded total exactly as before J39-b');
        $this->assertSame(RefundIntegrityService::BOUND_ORDER_TOTAL, $limit['bound']);
        $this->assertSame(540.0, $limit['bound_amount']);
        $this->assertFalse($limit['paid_ceiling_applied'], 'and the bound did not bite');
    }

    /**
     * THE FALLBACK ARMS ARE BOUNDED TOO, which is the half a reviewer finds first.
     *
     * `refundEntitlementLimit()` has a null-permissive fallback for an order whose lines record
     * nothing — it answers the ORDER TOTAL. If the paid bound applied only to the computed ceiling,
     * an unpaid order with unreadable lines would still admit its whole total, and a bound any
     * shape can walk round is not a bound.
     */
    public function test_the_order_total_fallback_is_bounded_by_what_was_paid_as_well(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $order = $this->unpaidOrder($store, ['product_json' => 'not json at all']);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(0.0, $limit['limit'],
            'the fallback is null-permissive about the LINES, not about the money: nothing was '
            . 'paid, so nothing may be refunded whatever the lines say');
        $this->assertSame(RefundIntegrityService::BASIS_NOTHING_PAID, $limit['basis'],
            'and the basis names the real cause, so the controller can choose the right sentence');
    }

    /**
     * `F3` — "NEVER MORE THAN ACTUALLY PAID" WAS UNENFORCED FOR THE ONE POPULATION THE ARM EXISTS
     * FOR, and the hole was the shape of its own guard rather than of its decision table.
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * The second independent financial review of `bcb23ad2e` measured this on real MariaDB:
     *
     *     ledger=paid  paid=0.00  final_price=NULL  -> bound_amount=0.00  limit=520.00
     *                                                  request 9,999,999 SETTLES 520.00
     *     ledger=paid  paid=0.00  final_price=''    -> SETTLES 520.00
     *     ledger=paid  paid=0.00  final_price=0     -> SETTLES 520.00
     *
     * `amountActuallyPaid()` answers `[0.0, BOUND_ORDER_TOTAL_SILENT]` for that row — a RECORDING
     * gap, by its own decision table, bounded by `orders.final_price` — and then there is no such
     * figure. `boundedByWhatWasPaid()`'s guard is `$bound > 0`, so it applied NOTHING and the
     * goods-and-shipping ceiling stood unbounded.
     *
     * THE POPULATION IS PRODUCED BY THE EXACT WRITER THE ARM EXISTS TO ACCOMMODATE.
     * `createForOrder()` sets `paid_amount = (float) ($order->final_price ?? 0)`, so an order
     * created `Paid` with no recorded total gets `paid`/`0.00` BY CONSTRUCTION — and `GAP-294`
     * records that NULL-`final_price` orders exist. With lines claiming 9,000.00 of goods it
     * settled 9,020.00 against a ledger recording 0.00 collected, and because the payment type is
     * offline `resolveRefundStatus()` returns `Refunded`: the merchant hands the cash back, and
     * `OrderEntitlementReversal::amountToReverse()` falls back to `paid_amount = 0.00`, so the
     * wallet is debited 0.00 and nothing in the books records the outflow.
     *
     * THE MAGNITUDE IS PRE-EXISTING — the range's parent `a3db891ff` had no bound at all — so this
     * is an INCOMPLETE implementation of the ruling rather than a regression. It is also NOT a
     * money ruling to close: before `J39` existed `RefundAmonut()` passed `$order->final_price` as
     * the ceiling, so an order with no recorded total was ALREADY refused. `J39`'s goods-based
     * ceiling made it payable; this restores the earlier answer and names the cause.
     */
    public function test_a_ledger_that_records_no_amount_on_an_order_with_no_total_bounds_a_refund_at_nothing(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $service = app(RefundIntegrityService::class);

        /* All THREE shapes the review measured. `orders.final_price` is a nullable `float`, so an
           empty string reaches it on SQLite (type affinity) and is coerced to 0 on MySQL under
           `strict => false` — both are the same question to this method and both are driven. */
        foreach (['NULL' => null, 'empty string' => '', 'zero' => 0] as $label => $recordedTotal) {
            $order = $this->paidOrder($store, [], [
                ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
                ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
            ]);

            /* RAW on purpose: this is the shape `createForOrder()` writes for such an order, and
               writing it through the model would re-run the observer. */
            DB::table('orders')->where('id', $order->id)->update(['final_price' => $recordedTotal]);
            DB::table('store_order_financials')->where('order_id', $order->id)->update([
                'payment_status' => 'paid',
                'paid_amount' => 0.00,
            ]);

            $row = DB::table('orders')->where('id', $order->id)->first();

            $this->assertSame(
                0.0,
                (float) DB::table('store_order_financials')->where('order_id', $order->id)->value('paid_amount'),
                $label . ' PREMISE: the ledger records a payment and no amount'
            );

            $entitlement = $service->refundEntitlementLimit($row);

            $this->assertSame(
                RefundIntegrityService::BOUND_ORDER_TOTAL_SILENT,
                $entitlement['bound'],
                $label . ' PREMISE: this is the GAP-294 recording-gap shape, not "nothing paid". '
                . 'If that ever changes this case is measuring a different row.'
            );
            $this->assertSame(0.0, (float) $entitlement['bound_amount'],
                $label . ' PREMISE: and the figure its decision table names does not exist');

            $settled = $service->settlementAmount('9999999', $entitlement);

            $this->assertSame(
                0.0,
                $settled['amount'],
                $label . ': the ledger records 0.00 collected and the order records no total, so '
                . 'there is NO figure to honour "never refund more than the eligible amount '
                . 'actually paid" against — and a ceiling with no bound is not bounded. This '
                . 'settled ' . $settled['amount'] . '.'
            );
            $this->assertSame(
                RefundIntegrityService::BASIS_NO_RECORDED_AMOUNT,
                $entitlement['basis'],
                $label . ': and the basis names the real cause, so the door can say which figure '
                . 'is missing instead of blaming the returned goods'
            );
        }
    }

    /**
     * `F3`, AT THE DOOR: the merchant is told WHICH figure is missing.
     *
     * GAP-316's rule. "This refund request records no returned goods with any value" is false for
     * an order whose every unit came back, and "nothing has been recorded as paid" is the wrong
     * half of the story for a ledger row that states a payment — the missing figure is the order's
     * own total, which is the one thing the merchant can record.
     */
    public function test_the_door_names_the_missing_figure_rather_than_the_returned_goods(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        DB::table('orders')->where('id', $order->id)->update(['final_price' => null]);
        DB::table('store_order_financials')->where('order_id', $order->id)->update([
            'payment_status' => 'paid',
            'paid_amount' => 0.00,
        ]);

        $refused = $this->settleRaw($operator, $order->fresh(), $refundId, '9999999', true);

        $this->assertSame(422, $refused->status(), (string) $refused->getContent());
        $this->assertStringContainsString('no recorded total', (string) $refused->getContent(),
            'the sentence must name the figure that is missing. Response: ' . $refused->getContent());
        $this->assertSame(
            0.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'and no money figure is recorded'
        );
    }

    /**
     * `F2` — THE BOUND WAS CURRENCY-BLIND, AND NEWLY SO.
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * `StoreCurrencyConversionService::convertStoreCurrentValues()` — reached from the merchant's
     * own Settings screen through `StoreCurrencyChange::apply()` — rewrites `orders.product_json`
     * line prices, `delivery_price`, `tax_price`, `coupon_price`, `return_price`, `final_price` AND
     * `orders.currency_code` for every `payment_type = 'cod'`, `delivered_status = 0` order. It
     * does **not** touch `store_order_financials` at all: neither `paid_amount` nor that table's
     * own `currency_code`.
     *
     * So the ceiling is in the order's NEW denomination and the bound is in the ledger's OLD one,
     * and `boundedByWhatWasPaid()` compared them as numbers. Measured by the second independent
     * financial review on real MariaDB:
     *
     *     order columns converted to SYP (goods 6,500,000 / ship 260,000 / tax 260,000,
     *                                     charged 7,020,000)
     *     ledger row untouched: currency_code USD, paid_amount 540.00
     *     -> basis=amount_actually_paid  clamped=true  limit=540.00
     *        posted 6,500,000  SETTLES 540.00  capped=true
     *
     * — and the merchant is told *"The amount was reduced to what this order records as paid, which
     * is the most that can be refunded."* on a refund that was fully owed, with a **7,019,460.00**
     * shortfall. BEFORE `J39`-b the bound was `orders.final_price`, the same denomination as the
     * components, so no mismatch was possible: this arrived with the bound.
     *
     * THE WINDOW IS NARROW AND THE ERROR IS A RATIO, NOT AN AMOUNT. `cod`, undelivered at the time
     * of the change, already flipped to `Paid` (`OrderController::order_payment_status()` has, by
     * its own docblock, no `delivered_status` predicate of any kind), then delivered, then
     * returned.
     *
     * THE FIX IS NOT A CONVERSION. Converting the bound at refund time would read `CurrencyRate` —
     * the store's CURRENT rates — which the ruling excludes in terms, and would put a rate
     * multiplication on a refund path. A figure in another denomination is simply not a bound for
     * this ceiling, so the historical bound in the RIGHT denomination applies and the disagreement
     * is logged at `critical`.
     */
    public function test_a_converted_order_is_not_bounded_by_a_figure_in_the_old_currency(): void
    {
        [, $store] = $this->operatorWhoMayRefund();

        DB::table('currency_rates')->insert([
            'store_id' => $store->id, 'currency_code' => 'SYP',
            /* NOT NULL and no default. */
            'currency_name' => 'Syrian Pound', 'symbol' => 'ل.س',
            'rate_per_usd' => 13000, 'is_active' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        /* The conversion's own predicate: `cod` and NOT YET DELIVERED. The order is flipped to
           `Paid` first, which is what gives the ledger row a positive `paid_amount` in USD.

           `payment_type` IS NAMED EXPLICITLY HERE AND IS THE ONE CASE IN THIS FILE THAT NEEDS
           `cod`: `StoreCurrencyChange::apply()` converts exactly the undelivered cash-on-delivery
           orders, so the shared fixture's `pos` would make the conversion a no-op and this case
           would measure nothing. The fixture therefore overrides it back. */
        $order = $this->paidOrder($store, ['delivered_status' => 0, 'payment_type' => 'cod'], [
            ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3,
                'orignal_price' => 100, 'total_orignal_price' => 300, 'final_price' => 300],
            ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2,
                'orignal_price' => 100, 'total_orignal_price' => 200, 'final_price' => 200],
        ]);

        /*
         * `J57` -- AND BECAUSE IT IS `cod`, THE 540.00 HAS TO BE EARNED RATHER THAN ASSUMED.
         *
         * `OrderFinancialService::createForOrder()` now withholds the credit for a COD order with
         * no recorded collection and writes the financial row UNPAID, so the premise below
         * (`paid_amount` = 540.00) is no longer a consequence of writing `Paid` into the order. It
         * is earned the way the owner's workflow says: a verified collection event, and then the
         * ordinary `syncFromOrder()` path completes the credit.
         *
         * THIS STRENGTHENS THE CASE RATHER THAN PROPPING IT UP. The premise it rests on -- "540.00
         * USD arrived and the ledger records it" -- is now true because a collection was recorded,
         * which is what "arrived" means for a COD order.
         */
        $courier = \App\Models\DeliveryBoy::create([
            'name' => 'Courier for store ' . $store->id,
            'email' => 'courier-' . $store->id . '-' . uniqid() . '@example.test',
            'contact' => '0100000000',
            'created_by' => (int) $store->created_by,
            'store_id' => $store->id,
        ]);

        $draft = base_path('database/migrations/_gate_f_pending/'
            . '0009_draft_create_cod_collection_events_table.php.draft');

        $this->assertFileExists($draft, 'the collection-events draft is gone, so a COD order can '
            . 'no longer be settled at all and this case cannot reach its own subject.');

        if (! \Illuminate\Support\Facades\Schema::hasTable(\App\Services\CodCollectionService::TABLE)) {
            (require $draft)->up();
        }


        /*
         * AND THE ORDER IS ASSIGNED TO THAT COURIER, WHICH `J270` MADE LOAD-BEARING. The owner's
         * ruling of 2026-12-03 requires a courier collection to be *"confirmation attributable to
         * the authenticated and authorized courier actually assigned to the order"*, so a courier
         * event settles only when the recorder IS the collector AND the collector is the courier
         * `orders.deliveryboy_id` names. Without this line the collection records and the credit is
         * withheld (`CodSettlementRule::REASON_COURIER_NOT_ASSIGNED`), and every figure here would
         * read zero for a reason this file is not about.
         *
         * SAVED THROUGH ELOQUENT, not `DB::table()->update()`: `Order` is `Cachable`, and CLAUDE.md
         * records three measured false readings from a raw write leaving later Eloquent reads --
         * route-model binding included -- serving the pre-write row. `OrderObserver::updated()` is
         * inert for this column (it keys on `payment_status`, `delivered_status`, `return_status`
         * and `return_price`), and `timestamps = false` keeps the fixture's own `updated_at`.
         */
        $assigned = \App\Models\Order::find($order->id);
        $assigned->deliveryboy_id = $courier->id;
        $assigned->timestamps = false;
        $assigned->save();
        $order->deliveryboy_id = $courier->id;

        $this->assertTrue(app(\App\Services\CodCollectionService::class)->record($order, [
            'collector_type' => 'courier',
            'collector_id' => $courier->id,
            'amount' => (float) $order->final_price,
            'collected_at' => '2026-12-01 09:00:00',
            /* A digit run, which `J270`'s traceable-reference floor requires. `$order->id` is it. */
            'evidence' => 'signed delivery note ' . $order->id,
            /* The courier confirms their own collection -- `J270`. See the sibling fixture in
               `CodCollectionAndRemittanceSeparationTest` for the full reasoning. */
            'recorded_by' => $courier->id,
            'recorded_by_type' => 'deliveryboy',
        ]), 'the collection event was refused, so no credit can follow and the premise below would '
            . 'read 0.00 for a reason this case is not about.');

        app(\App\Services\OrderFinancialService::class)->syncFromOrder(Order::find($order->id));

        $this->assertSame(540.0, $this->paidAmountOf($order),
            'PREMISE: 540.00 USD arrived and the ledger records it');
        $this->assertSame(
            strtoupper((string) DB::table('orders')->where('id', $order->id)->value('currency_code')),
            strtoupper((string) DB::table('store_order_financials')->where('order_id', $order->id)->value('currency_code')),
            'PREMISE, AND IT MATTERS: the two writers AGREE before the conversion, so whatever this '
            . 'case measures afterwards was caused by the conversion and not by the fixture'
        );

        /* THE REAL SERVICE, through the entry point the Settings screen uses. */
        $converted = \App\Services\StoreCurrencyChange::apply($store->id, 'SYP', fn () => null);
        $this->assertTrue($converted, 'PREMISE: the conversion ran');

        $row = DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame(7020000.0, (float) $row->final_price,
            'PREMISE: the ORDER is now denominated in SYP — 6,500,000 goods + 260,000 shipping + '
            . '260,000 tax');
        $this->assertSame('SYP', strtoupper((string) $row->currency_code));
        $this->assertSame(
            'USD',
            strtoupper((string) DB::table('store_order_financials')->where('order_id', $order->id)->value('currency_code')),
            'PREMISE: and the LEDGER row was not touched — this is the whole finding'
        );
        $this->assertSame(540.0, $this->paidAmountOf($order), 'PREMISE: nor was its figure');

        /* Deliver it, return every unit through the storefront door, and read the ceiling. */
        DB::table('orders')->where('id', $order->id)->update(['delivered_status' => 1]);
        $refundId = $this->acceptedWholeOrderReturn($store, $order->fresh());

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(
            RefundIntegrityService::BOUND_ORDER_TOTAL_CURRENCY_MISMATCH,
            $entitlement['bound'],
            'a figure recorded in another currency is not a bound on this ceiling, and the caller '
            . 'has to be able to tell that from a figure that genuinely bound it'
        );
        $this->assertSame(7020000.0, $entitlement['limit'],
            'so the bound is the order\'s own recorded total, in the order\'s own denomination — '
            . 'which is exactly the bound that shipped before J39-b and cannot be a ratio out. '
            . 'This answered 540.00, a 7,019,460.00 shortfall on a refund that was fully owed.');
        $this->assertFalse($entitlement['paid_ceiling_applied'],
            'and the merchant is not told their figure was reduced to what was paid');

        $service = app(RefundIntegrityService::class);

        $this->assertSame(6760000.0, $service->settlementAmount('6500000', $entitlement)['amount'],
            'posting the GOODS alone, the server completes the tax and leaves the shipping the '
            . 'merchant did not tick: 6,500,000 + 260,000. This answered 540.00.');
        $this->assertSame(7020000.0, $service->settlementAmount('6760000', $entitlement)['amount'],
            'and with the shipping ticked the whole charge comes back, in the currency the order '
            . 'now records. 540.00 was a 7,019,460.00 shortfall on a refund that was fully owed.');
        $this->assertGreaterThan(0, $refundId);
    }

    /**
     * `F4` PREMISE: the two records of "was this order paid" are read in ONE vocabulary.
     *
     * `RefundIntegrityService::orderPaymentState()` maps `orders.payment_status` -- free text, and
     * several doors write it -- into the enum `store_order_financials.payment_status` uses, so that
     * the comparison that decides a refund's bound cannot answer differently from the writer that
     * fills the ledger. Both are private, so both are driven by reflection: the point is that they
     * AGREE on every spelling the writer accepts, and a new spelling in either must be added to
     * both or this fails naming it.
     */
    public function test_premise_the_order_payment_vocabulary_matches_the_ledger_writer(): void
    {
        $refund = new \ReflectionMethod(RefundIntegrityService::class, 'orderPaymentState');
        $refund->setAccessible(true);

        $ledger = new \ReflectionMethod(\App\Services\OrderFinancialService::class, 'normalizePaymentStatus');
        $ledger->setAccessible(true);

        $service = app(RefundIntegrityService::class);
        $writer = app(\App\Services\OrderFinancialService::class);

        $spellings = [
            'Paid', 'paid', ' PAID ', 'success', 'succeeded', 'completed',
            'partial', 'partially_paid',
            'Unpaid', 'pending', 'processing', 'refund', 'refunded',
            'cancel', 'cancelled', 'canceled', '', 'something nobody writes',
        ];

        $recordsAPayment = 0;

        foreach ($spellings as $spelling) {
            $ledgerAnswer = (string) $ledger->invoke($writer, $spelling);
            $refundAnswer = (string) $refund->invoke($service, (object) ['payment_status' => $spelling]);

            $expected = in_array($ledgerAnswer, RefundIntegrityService::LEDGER_STATES_THAT_RECORD_A_PAYMENT, true)
                ? $ledgerAnswer
                : '';

            $this->assertSame($expected, $refundAnswer,
                'the refund ceiling and the ledger writer must agree about "' . $spelling . '": '
                . 'the writer says "' . $ledgerAnswer . '" and the ceiling says "' . $refundAnswer
                . '". A spelling added to one and not the other decides a refund bound on a word.');

            if ($expected !== '') {
                $recordsAPayment++;
            }
        }

        $this->assertSame(8, $recordsAPayment,
            'PREMISE: the table really exercises the spellings that DO record a payment, so the '
            . 'assertion above cannot be satisfied by everything answering "". Counted: '
            . $recordsAPayment);
    }

    /** PREMISE: no refund path writes `paid_amount`, which is what makes it usable as the bound. */
    public function test_premise_no_refund_path_writes_the_paid_amount(): void
    {
        $writers = [];
        $files = 0;

        /*
         * KEYED ON THE WRITE, NOT ON THE SPELLING, and the first form of this census was keyed on
         * the spelling: a bare `'paid_amount' =>` search reported `StoreFinanceController` as a
         * writer, where the occurrence is an `AuditLog::record()` FIELD carrying the value for a
         * reader. CLAUDE.md records that failure repeatedly. So each `store_order_financials`
         * statement is read, and only one that hands the column to `update()`/`insert()` counts.
         */
        foreach ($this->phpFilesUnderApp() as $relative) {
            $files++;
            $code = $this->sourceWithoutComments($relative);
            $offset = 0;

            while (($at = strpos($code, "table('store_order_financials')", $offset)) !== false) {
                $statement = $this->statementAt($code, $at, $relative);
                $offset = $at + 1;

                if (preg_match("/->(update|insert|insertGetId)\(\s*\[[^\]]*'paid_amount'\s*=>/s", $statement)) {
                    $writers[$relative] = true;
                }
            }
        }

        $this->assertGreaterThan(200, $files, 'PREMISE: the census really walked app/');

        $this->assertSame(
            ['app/Services/OrderFinancialService.php'],
            array_keys($writers),
            'ONE FILE writes `paid_amount`, and it is the payment ledger — `createForOrder()` '
            . 'behind its own `$exists` guard, `markFinancialAsPaid()` when a payment is '
            . 'confirmed, and `markFinancialAsUnpaid()` when one is reversed. If a REFUND path '
            . 'ever writes this column, the bound becomes a figure the refund workflow can move '
            . 'and this whole arm has to be re-decided. Found: ' . implode(', ', array_keys($writers))
        );

        /*
         * And the refund path's own ledger write, by what it contains and what it does not.
         *
         * THE WRITE IS SELECTED BY BEING A WRITE, AND THE FIRST FORM OF THIS TOOK WHICHEVER
         * STATEMENT CAME FIRST. It read `substr($reversal, strpos(...), 1200)` from the FIRST
         * occurrence of the table — which is a `lockForUpdate()->first()` SELECT — and the
         * `payment_status` assertion below passed only because 1,200 characters happened to reach
         * across 56 lines into the `update()` that follows it. Surfaced by the authorization
         * review's nit about fixed windows, and it is the stronger half of that nit: the window
         * was not merely at risk of becoming too SHORT, it was already spanning two unrelated
         * statements, so both assertions were being answered by a region neither was about. A
         * comment added between them would have broken the positive assertion and a deletion could
         * have let the negative one start covering unrelated code.
         *
         * Each occurrence is now bounded by its own statement and the WRITE is the one asked
         * about, which is the same "key on the write, not on the spelling" rule as the census
         * above.
         */
        $reversal = $this->sourceWithoutComments('app/Services/OrderEntitlementReversal.php');

        $block = null;
        $offset = 0;
        $statements = 0;

        while (($at = strpos($reversal, "table('store_order_financials')", $offset)) !== false) {
            $statement = $this->statementAt($reversal, $at, 'app/Services/OrderEntitlementReversal.php');
            $offset = $at + 1;
            $statements++;

            if (str_contains($statement, '->update(')) {
                $this->assertNull($block,
                    'the reversal has more than one write to the financial row, so "the write" is '
                    . 'ambiguous and this census has to be re-read rather than widened.');

                $block = $statement;
            }
        }

        $this->assertGreaterThan(1, $statements,
            'PREMISE: the reversal still reads AND writes the financial row. The old form of this '
            . 'census depended on the distance between those two statements without saying so.');

        $this->assertNotNull($block,
            'PREMISE: the refund path still writes the financial row at all');

        $this->assertStringContainsString("'payment_status' => \$reason", $block,
            'the reversal moves the STATE');
        $this->assertStringNotContainsString('paid_amount', $block,
            'and deliberately preserves `paid_amount` (P4-F124), which is what makes it a bound a '
            . 'refund cannot move. A settled refund that zeroed it would make a second refund '
            . 'impossible to bound and this clamp self-referential.');
    }

    /**
     * PREMISE, AND THE MEASUREMENT BEHIND THE FALLBACK: an order created through the product gets a
     * financial row, so a missing row means a historical order rather than an ordinary one.
     */
    public function test_premise_an_order_created_through_the_product_gets_a_financial_row(): void
    {
        [, $store] = $this->makeTenant();

        $missing = 0;

        for ($i = 0; $i < 20; $i++) {
            $order = $this->makeOrder($store, [
                'payment_status' => $i % 2 === 0 ? 'Paid' : 'Unpaid',
                'final_price' => 100 + $i,
            ]);

            if (! DB::table('store_order_financials')->where('order_id', $order->id)->exists()) {
                $missing++;
            }
        }

        $this->assertSame(0, $missing,
            '20 of 20 orders written through the model got a financial row, so the no-row shape is '
            . 'not produced by the ordinary path. The reachable causes are an order older than the '
            . '2026-11-02 migration (which backfills nothing) and an observer that threw and was '
            . 'swallowed — both historical, which is what the fallback is for.');
    }

    /*
    |--------------------------------------------------------------------------
    | §C — THE SETTLEMENT'S OWN RECOMPUTATION DROPS THE TAX ON A FULL REFUND (J39-c)
    |--------------------------------------------------------------------------
    */

    /**
     * MEASURED BEFORE THIS CHANGE: the platform pays 540.00 and leaves `orders.final_price` at
     * **40.00** — exactly delivery + tax — because the recomputation adds `tax_price` back.
     *
     * `orders.final_price` is read as revenue by `Support\Metrics\GrossMerchandiseValue`,
     * `Support\Metrics\PlatformAnalyticsFigures`, `Customer::total_spend()`,
     * `ActivityLog::totalspend()`, `Support\TopSellersByRevenue`, `CustomerDataTable` and
     * `ReportController`, so a fully refunded order was still contributing its tax to every one of
     * them. The SHIPPING half stays, by the ruling's own wording.
     */
    public function test_a_full_refund_no_longer_leaves_the_tax_in_the_order_total(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $this->settle($operator, $order, $refundId, $this->screenWouldPost($operator, $order, $refundId, true), false);

        $stored = DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame(20.0, (float) $stored->final_price,
            'J39-c: the recomputation must stop adding the 20.00 of tax back into a fully refunded '
            . 'order\'s total. This read 40.00.');
        $this->assertSame(20.0, (float) $stored->tax_price,
            'AND THE RECORDED TAX ITSELF IS UNTOUCHED. P1-INV-15 (C) stopped `product_return()` '
            . 'zeroing this column, and it is the source the ceiling reads; dropping the tax from '
            . 'the TOTAL must not become zeroing the tax.');
        $this->assertSame(0.0, (float) $stored->product_price,
            'and the goods are gone from the total, as before');
    }

    /** THE SHIPPING RESIDUAL IS PRE-EXISTING AND STAYS — asserted, not assumed. */
    public function test_the_shipping_half_of_the_residual_is_left_exactly_as_it_was(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $this->settle($operator, $order, $refundId, '540', false);

        $this->assertSame(
            20.0,
            (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
            'the shipping column is untouched'
        );
        $this->assertSame(
            20.0,
            (float) DB::table('orders')->where('id', $order->id)->value('final_price'),
            'and the 20.00 of shipping is STILL in the recomputed total. The owner\'s wording '
            . 'scopes J39-c to the tax; widening it to the shipping would be engineering writing a '
            . 'money rule, which is the one thing this slice must not do.'
        );
    }

    /** A PARTIAL refund still recomputes WITH the tax, because the order still carries taxed goods. */
    public function test_a_partial_refund_still_recomputes_with_the_tax(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedPartialReturn($store, $order);

        $this->settle($operator, $order, $refundId, '100', false);

        $this->assertSame(
            440.0,
            (float) DB::table('orders')->where('id', $order->id)->value('final_price'),
            'the lines still worth 400.00, plus 20.00 of shipping and the 20.00 of tax the '
            . 'customer paid on the goods they KEPT. Dropping the tax here would under-report the '
            . 'revenue of an order that is still largely alive.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | §D — THE THREE CLEANUPS (J39-d)
    |--------------------------------------------------------------------------
    */

    /**
     * (a) THE CLAMP COMPARED RAW DOUBLES AND FIRED ON A BINARY REPRESENTATION DIFFERENCE.
     *
     * MEASURED over 40,000 consistent synthetic orders — orders whose recorded total IS the exact
     * decimal sum of their three components, so every fire is spurious by construction — the raw
     * comparison fired on **roughly a seventh** of them. In cents the same 40,000 fire **0**
     * times. No money moves at a femto-cent, but each fire writes
     * `cap_basis = amount_actually_paid` into `audit_logs` and emits a warning naming three causes
     * that apply to NONE of them, and that warning is the control's only observability.
     *
     * **THE ONE-DECIMAL FIGURE IS GONE ON PURPOSE — `F9`.** This said **14.40%** (5,760), largest
     * spurious reduction **9.095e-13**, from a generator that was not committed; the review's own
     * returned **16.54%** over the same 40,000. The percentage and the largest reduction are both
     * functions of a distribution that was never stated. The generator is now
     * `tests/Support/Security/bin/measure-refund-bound-cents-incidence.php`, which states both and
     * answers 5,871 (14.68%) / 0 / 1.81899e-12 at seed 20261130. The CENTS figure is the
     * load-bearing one and it is not a sampling result.
     *
     * The triple below is one such order, chosen to look like real money: 499.00 of goods, 19.07
     * of shipping, 19.07 of tax, recorded total 537.14, float sum 537.1400000000001. It is from
     * the ORIGINAL generator and is kept rather than re-drawn, so the case does not move with a
     * seed.
     */
    public function test_the_bound_does_not_fire_on_a_binary_representation_difference(): void
    {
        [, $store] = $this->operatorWhoMayRefund();

        $order = $this->paidOrder($store, [
            'product_price' => 499.00, 'delivery_price' => 19.07, 'tax_price' => 19.07,
            'coupon_price' => 0, 'final_price' => 537.14,
        ], [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 1, 'refunded_value' => 499.00],
        ]);

        $this->assertTrue(
            499.00 + 19.07 + 19.07 > 537.14,
            'PREMISE: in raw doubles this sum really does exceed the total, which is what made the '
            . 'clamp fire. If this ever stops being true the case is measuring nothing.'
        );

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertFalse($limit['paid_ceiling_applied'],
            'the components agree with the total to the cent, so nothing was paid over and the '
            . 'clamp must not report that it bit');
        $this->assertSame(RefundIntegrityService::BASIS_GOODS_SHIPPING_AND_TAX, $limit['basis'],
            'and the basis stays the one that actually applied. `amount_actually_paid` here is a '
            . 'false financial record in audit_logs.');
        $this->assertSame(537.14, round($limit['limit'], 2));
    }

    /**
     * `F11` — THE PAYOUT EXCEEDED THE CEILING ITS OWN AUDIT ROW RECORDED.
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * `settlementAmount()` ends `round($amount, 2)` so that a femto-cent tail cannot reach a money
     * column. The ceiling it is bounded by was NOT rounded, so the two disagreed by up to half a
     * cent. Measured by the second independent financial review: components 100.125 + 5.005 +
     * 5.005 = **110.135**, `paid_amount` 110.14, a posted 105.13 stored **110.14** while `cap_limit`
     * in the `refund.settled` audit row read **110.135**.
     *
     * The "never more than actually paid" invariant SURVIVES that (110.14 is what was paid), so
     * this is half a cent plus an internally contradictory audit row — an audit row that says a
     * payout was larger than the ceiling it was computed from is unusable as evidence, which is the
     * whole reason that row carries `cap_limit` at all.
     *
     * THE FIX IS ONE NOTION OF CENTS APPLIED TO BOTH FIGURES, in {@see
     * \App\Services\RefundIntegrityService::boundedByWhatWasPaid()}, which is the single exit every
     * ceiling leaves through. It is the same quantisation `round($amount, 2)` already applied to the
     * payout, now applied to the ceiling as well, using the same `cents()` helper the bound's own
     * comparison uses — so a third answer to "how many cents is this" cannot appear.
     *
     * THE COST, NAMED: a three-decimal currency (KWD, BHD, OMR, TND) has its ceiling quantised to
     * two places, exactly as its payout already was. Honouring a currency's real minor unit needs a
     * per-currency figure that `currency_rates` does not carry, and inventing one is a money
     * decision rather than an engineering correction, so it is recorded and not guessed.
     */
    public function test_the_payout_never_exceeds_the_ceiling_its_own_audit_row_records(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();

        $order = $this->paidOrder($store, [
            'product_price' => 100.125, 'delivery_price' => 5.005, 'tax_price' => 5.005,
            'coupon_price' => 0, 'final_price' => 110.135,
        ], [
            ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 100.125],
        ]);

        DB::table('store_order_financials')->where('order_id', $order->id)
            ->update(['payment_status' => 'paid', 'paid_amount' => 110.14]);

        $refundId = $this->acceptedReturn($store, $order, [501], [3], 100.125);

        $paid = $this->settle($operator, $order, $refundId, '105.13', false);

        $values = json_decode((string) DB::table('audit_logs')
            ->where('action', 'refund.settled')->orderByDesc('id')->value('new_values'), true);

        $this->assertSame(110.14, (float) ($values['cap_limit'] ?? 0),
            'the audit row\'s ceiling is the one the payout was actually bounded by. It read '
            . '110.135 while the payout was 110.14, so the row said the payout exceeded its own '
            . 'ceiling.');
        $this->assertSame((float) $paid['amount'], (float) ($values['refund_amount'] ?? 0),
            'premise: the row records the figure that was stored');
        $this->assertLessThanOrEqual(
            (float) ($values['cap_limit'] ?? 0),
            (float) $paid['amount'],
            'and the payout is not larger than the ceiling its own audit row names'
        );
        $this->assertSame(
            (float) $paid['amount'],
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'and the stored figure is the one reported'
        );
    }

    /**
     * (b) THE BOUND APPLIES TO A PARTIAL RETURN TOO, AND THAT IS DELIBERATE.
     *
     * The docblocks and the two existing test files present the clamp as whole-order-only, because
     * that is where the tax and shipping arms live. It is not: the bound is on the AMOUNT, not on
     * the arms, and a partial return whose returned goods are worth more than the customer paid is
     * reachable — a prior return having written the total down is the ordinary way to get there.
     * Documented and pinned rather than left to be discovered by a merchant.
     */
    public function test_the_bound_applies_to_a_partial_return_too(): void
    {
        [, $store] = $this->operatorWhoMayRefund();

        $order = $this->paidOrder($store, [
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 50,
        ], [
            ['product_id' => 501, 'qty' => 2, 'final_price' => 200.0, 'refunded_qty' => 1, 'refunded_value' => 100.0],
            ['product_id' => 502, 'qty' => 2, 'final_price' => 200.0],
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(50.0, $limit['limit'],
            'the returned goods are worth 100.00 and the customer paid 50.00. "Never refund more '
            . 'than the eligible amount actually paid" is not scoped to full refunds.');
        $this->assertSame(RefundIntegrityService::BASIS_AMOUNT_PAID, $limit['basis']);
        $this->assertFalse($limit['whole_order_returned'],
            'PREMISE: this is a PARTIAL return, so the case is about the bound and not the arms');
        $this->assertSame(0.0, $limit['tax'], 'and it acquires no tax');
    }

    /**
     * `F4` — A LINE RETURN FOLLOWED BY A COD COLLECTION MADE THE REST PERMANENTLY UNREFUNDABLE.
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * THE SIX-STEP CHAIN, DRIVEN END TO END HERE RATHER THAN READ. The second independent financial
     * review verified each link by reading and executed only the `isSettled` step, so this case
     * exists to settle it by execution.
     *
     *   1. a delivered COD order, `Unpaid` (so the ledger row is `unpaid` / 0.00);
     *   2. the OWNING CUSTOMER calls `POST api/{slug}/product-return` (`routes/api.php` ->
     *      `Api\ApiController::product_return()` -> `Order::product_return()`), which restocks the
     *      line and writes `orders.return_price` UP and `orders.final_price` DOWN;
     *   3. the driver collects the written-down total, and the merchant records it by flipping
     *      `orders.payment_status` to `Paid` on the panel door
     *      (`OrderController::order_payment_status()`, which by its own docblock has no
     *      `delivered_status` predicate of any kind);
     *   4. `$order->save()` reaches `OrderObserver::updated()` ->
     *      `OrderFinancialService::syncFromOrder()` -> `markFinancialAsPaid()`, which RETURNS
     *      BEFORE WRITING ANYTHING because `SettledOrderRule::isSettled(1, <return_price>)` is true
     *      -- the `J20` refusal, whose purpose is to withhold the WALLET CREDIT. `paid_amount`
     *      stays 0.00 and the ledger state stays non-`paid`;
     *   5. the shopper files a refund request on the remaining lines;
     *   6. the merchant presses *Refund Amount* and is refused with *"Nothing has been recorded as
     *      paid on this order, so there is nothing to refund. Record the payment against the order
     *      first."* -- advice the platform will not honour, because recording the payment re-enters
     *      the same refused credit for as long as `return_price` stays positive.
     *
     * IT IS NEW. Before `J39`-b the bound was `orders.final_price`, which this chain writes DOWN but
     * leaves positive, so the remaining goods were refundable. The slice turned a payable refund
     * into a permanent refusal for this population.
     *
     * THE FIX IS THE DECISION TABLE'S OWN EXISTING ARM, EXTENDED BY ONE ROW RATHER THAN A NEW RULE.
     * `amountActuallyPaid()` already treats "the LEDGER states a payment but records no amount" as
     * a RECORDING GAP and bounds it by `orders.final_price` (`BOUND_ORDER_TOTAL_SILENT`, GAP-294).
     * This is the same disagreement with the other record naming the payment: the ORDER says paid,
     * the ledger has no figure. And it does NOT reopen the gap `J39`-b closed — that order was
     * `Unpaid` on `orders.payment_status` too, and the control below drives exactly it.
     */
    public function test_a_line_return_then_a_cod_collection_does_not_make_the_rest_unrefundable(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();

        $merchant = User::find($store->created_by);
        $this->grantPermission($merchant, 'Manage Order');

        $order = $this->unpaidOrder($store, [], [
            ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
            ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
        ]);

        $shopper = Customer::where('id', $order->customer_id)->withoutGlobalScopes()->first();

        /* STEP 2 — the owning customer's own line return, through the real route. */
        $returned = $this->withHeaders([
            'Authorization' => 'Bearer ' . $shopper->createToken('f4')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/product-return', [
            'order_id' => $order->id, 'product_id' => 501, 'variant_id' => 0,
        ]);

        $returned->assertStatus(200);

        $afterReturn = DB::table('orders')->where('id', $order->id)->first();

        $this->assertGreaterThan(0, (float) $afterReturn->return_price,
            'PREMISE (step 2): the line return wrote return_price UP. ' . $returned->getContent());
        $this->assertSame(240.0, (float) $afterReturn->final_price,
            'PREMISE: and the order total DOWN — 540.00 less the 300.00 line that came back');
        $this->assertSame(1, (int) $afterReturn->delivered_status,
            'PREMISE: a LINE return does not move delivered_status, which is what makes '
            . 'SettledOrderRule read return_price instead');

        $this->assertTrue(
            \App\Services\SettledOrderRule::isSettled($afterReturn->delivered_status, $afterReturn->return_price),
            'PREMISE (step 4): this is the predicate markFinancialAsPaid() refuses on'
        );

        /* STEP 3 — the merchant records the collection on the panel door. The handler answers
           JSON, so the ANSWER is asserted rather than the status code: a 200 on this door is also
           what a module gate's `redirect()->route('dashboard')` photographs as. */
        $flip = $this->actingAs($merchant, 'web')
            ->post(route('order.payment.status'), [
                'order_id' => $order->id,
                'payment_status' => 'Paid',
            ]);

        $flip->assertStatus(200);
        $this->assertSame('success', (string) ($flip->json('status') ?? ''),
            'PREMISE (step 3): the panel door accepted the payment. ' . $flip->getContent());

        $this->assertSame('Paid', (string) DB::table('orders')->where('id', $order->id)->value('payment_status'),
            'PREMISE (step 3): the ORDER records the payment');
        $this->assertSame(0.0, $this->paidAmountOf($order),
            'PREMISE (step 4): and the LEDGER does not — markFinancialAsPaid() returned before '
            . 'writing anything, which is the J20 refusal of the wallet credit');
        $this->assertNotSame('paid', strtolower((string) DB::table('store_order_financials')
            ->where('order_id', $order->id)->value('payment_status')),
            'PREMISE: nor does its state');

        /*
         * STEP 5 — the shopper files a refund request on what is left, through the storefront door.
         * NOT a whole-order return: `Order::product_return()` writes `['return' => 1]` on the line
         * it took back and LEAVES its `qty`, so line 501 still reads `qty 3` and the ceiling's
         * whole-order predicate is false. The first form of this case rewrote `product_json` by
         * hand to drop 501, which made it look like a whole-order return and collected a 20.00 tax
         * term the real chain does not reach — a fixture asserting a figure the product cannot
         * produce.
         */
        /* `quantity[]` is indexed by LINE POSITION, not by ticked box (the handler says so in
           terms), and line 0 is still 501 — so the units are [0, 2]. */
        $refundId = $this->acceptedReturn($store, $order->fresh(), [502], [0, 2], 200);

        /* STEP 6 — and the merchant may refund. */
        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(
            RefundIntegrityService::BOUND_ORDER_TOTAL_ORDER_RECORDS_PAYMENT,
            $entitlement['bound'],
            'the ORDER records a payment and the ledger has no figure for it — a disagreement '
            . 'between two records of the same fact, which the decision table already treats as a '
            . 'recording gap rather than as evidence that nothing was collected'
        );
        $this->assertSame(240.0, $entitlement['bound_amount'],
            'and the figure is the order\'s own written-down total, which is what the driver '
            . 'actually collected');
        /*
         * REVISED BY `J49`(B), 2026-12-02 — AND THE PREMISE IT REPLACES WAS A STATEMENT ABOUT THE
         * PREDICATE RATHER THAN ABOUT THE ORDER.
         *
         * It read: *"PREMISE: line 501 still carries its qty, so this is a PARTIAL return and no
         * tax or shipping term is in play — the case is about the bound alone"*, with
         * `assertFalse($entitlement['whole_order_returned'])` and a 200.00 ceiling.
         *
         * **Every unit of this order has come back**: 501's three through
         * `Order::product_return()` (which flags the line and leaves its `qty`) and 502's two
         * through the storefront request door (which zeroes the `qty` and writes the counter). The
         * old answer was false only because the ceiling could not READ the first door's flag, which
         * is exactly the `J49`(B) shortfall — so this case was unknowingly driving it, which is why
         * it is the test that found my first form of the fix. The order's components are now
         * goods 500.00 + shipping 20.00 + tax 20.00 = 540.00.
         *
         * **THE CASE'S OWN POINT IS UNCHANGED AND STILL ASSERTED**: the remaining goods are
         * refundable rather than permanently refused, and the figure is bounded by what the driver
         * actually collected. `paid_ceiling_applied` is now TRUE and asserted, which is the bound
         * doing its job on a larger entitlement — a stronger statement of the same thing, not a
         * weaker one. MEASURED: limit 240.00, basis `amount_actually_paid`, bound 240.00 from
         * `BOUND_ORDER_TOTAL_ORDER_RECORDS_PAYMENT`, `order_total` 540.00 reconstructed,
         * `order_total_recorded` 240.00.
         */
        $this->assertTrue($entitlement['whole_order_returned'],
            'J49(B): 501 came back through the line-return door and 502 through the request door, '
            . 'so every unit this order was ordered with has come back. If this is FALSE again the '
            . 'flag read has been removed — see ReturnFlagWholeOrderEntitlementTest.');
        $this->assertSame(500.0, $entitlement['goods'],
            'and the two doors compose: 300.00 flagged + 200.00 counted, once');
        $this->assertSame(240.0, $entitlement['limit'],
            'the ceiling is what the driver actually collected — the 540.00 of components clamped '
            . 'by the 240.00 bound, not the 540.00 J39\'s last sentence forbids');
        $this->assertTrue($entitlement['paid_ceiling_applied'],
            'and the clamp reports that it bit. This is the assertion that would have caught the '
            . 'first form of the J49(B) fix on its own.');

        $settled = $this->settle($operator, $order->fresh(), $refundId, '200', false);

        /*
         * 208.00 — AND IT WAS 220.00 UNTIL `J49-A`, WHICH IS THE OWNER'S RULING ARRIVING IN THIS
         * CASE RATHER THAN A FIGURE BEING RESYNCED.
         * ==========================================================================================
         *
         * The order is a whole-order return with 20.00 of recorded tax charged ON TOP of its lines,
         * so `J39`-a still completes the posted figure with the tax the customer paid. What changed
         * is HOW MUCH of it: the payout posted here is **200.00 against a 500.00 taxable base**, so
         * it is not a full refund, and `J49-A` (2026-12-03) scopes the completion to that payout's
         * own share — `200 / 500 * 20 = 8.00`. 208.00.
         *
         * WHY THE OLD 220.00 WAS THE DEFECT THE OWNER NAMED, in this case's own numbers: the other
         * 300.00 of goods came back through the LINE-return door and carries the other 12.00 of the
         * tax. Adding the whole 20.00 here refunds that 12.00 as well, so a second settlement on
         * the line-returned goods would have been paid tax that had already gone out — exactly the
         * *"Prevent duplicate tax refunds"* the ruling requires. The same shape as the 1.00 payout
         * that became 21.00; less extreme, and reached by the real chain rather than by hand.
         *
         * STILL UNDER THE 240.00 BOUND, so nothing exceeds what arrived — and now by more, which is
         * the conservative direction.
         */
        $this->assertSame(208.0, (float) $settled['amount'],
            'so the remaining goods are refundable. This answered a 422 — "Nothing has been '
            . 'recorded as paid on this order, so there is nothing to refund. Record the payment '
            . 'against the order first." — permanently, because recording the payment re-enters '
            . 'the same refused credit. Response: ' . json_encode($settled));
        $this->assertSame(
            /* 220.00 -> 208.00 [2026-12-03, J49-A]: the STORED figure moves with the settled one,
               and asserting both is the point -- a payout that is right in the response and wrong
               in `order_refunds` is the defect this pair exists to catch. */
            208.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'and the figure is stored'
        );
    }

    /**
     * `F4`'s CONTROL, on the same door: the gap `J39`-b actually closed stays closed.
     *
     * The measured gap was *"a delivered, **Unpaid**, cod order admitted 540.00 while paid_amount
     * was 0.00"*. `F4`'s fix reads `orders.payment_status`, so this drives the order that does NOT
     * record a payment and asserts it is still refused — otherwise the fix would be the gap coming
     * back by another name.
     */
    public function test_f4_does_not_reopen_the_unpaid_order_the_bound_was_written_for(): void
    {
        [, $store] = $this->operatorWhoMayRefund();

        $order = $this->unpaidOrder($store, [], [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ]);

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(RefundIntegrityService::BOUND_NOTHING_PAID, $entitlement['bound'],
            'neither record names a payment, so nothing is refundable — and the ORDER\'s own '
            . 'status is what separates this from F4\'s chain');
        $this->assertSame(0.0, $entitlement['limit']);
        $this->assertSame(RefundIntegrityService::BASIS_NOTHING_PAID, $entitlement['basis']);
    }

    /**
     * (c) `TAX_WITHHELD_UNREADABLE` WAS DEAD ON THE LIVE PATH, AND NOW IT IS NOT.
     *
     * `Order::$casts` carries `'tax_price' => 'float'`, so the cast ran before `is_numeric()` and a
     * stored `'20.00abc'` reached the ceiling as **20.00** — a guess about a money column, from the
     * method whose own docblock said withholding was "the whole point". The test and the MySQL
     * harness both exercised a `DB::table()` stdClass, which the live caller never passes.
     *
     * The ceiling now reads the RAW stored attribute for a persisted model, which is also the
     * literal reading of *"use the original recorded order amounts"*.
     */
    public function test_an_unreadable_recorded_tax_is_withheld_through_the_live_caller(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store, [], [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ]);

        DB::table('orders')->where('id', $order->id)->update(['tax_price' => '20.00abc']);

        (new Order())->flushCache();
        $reloaded = Order::find($order->id);

        $this->assertSame(20.0, $reloaded->tax_price,
            'PREMISE: the cast still hands a reader 20.00 for this value, which is exactly why the '
            . 'branch was unreachable');
        $this->assertSame('20.00abc', $reloaded->getRawOriginal('tax_price'),
            'PREMISE: and the raw stored bytes are still available to the one reader that must not '
            . 'guess');

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($reloaded);

        $this->assertSame(RefundIntegrityService::TAX_WITHHELD_UNREADABLE, $limit['tax_source'],
            'an unreadable money figure is withheld and SAID, from the live caller\'s own shape');
        $this->assertSame(0.0, $limit['tax']);
        $this->assertSame(520.0, $limit['limit'], 'the goods and the shipping are unaffected');
    }

    /*
    |--------------------------------------------------------------------------
    | THE INVARIANT AN INDEPENDENT FINANCIAL REVIEW SHOULD ATTACK FIRST
    |--------------------------------------------------------------------------
    */

    /**
     * **NO BRANCH OF THE COMPLETION CAN PAY OUT MORE THAN THE ORDER RECORDS AS PAID.**
     *
     * `RefundTaxEntitlementTest::test_a_recorded_total_is_always_an_upper_bound_on_the_ceiling`
     * asserts the same shape for the CEILING. This asserts it for the FIGURE THAT IS SETTLED, which
     * is the thing `J39`-a changed and the thing a reviewer actually cares about: the ceiling moving
     * is harmless if the stored amount is bounded, and a completion that could step over the bound
     * would be this slice introducing the defect it exists to close.
     *
     * DRIVEN WITH A HUGE REQUEST, so the cap bites on every row AND the completion is attempted on
     * top of the capped figure — the two interacting is the only way an overshoot could happen.
     *
     * The table is one row per shape the bound resolves to, not a sample: paid in full, part-paid,
     * nothing paid, no ledger row, a ledger row that states a payment but records no amount, a
     * whole-order return, a partial one, and the inclusive-tax and couponed shapes where the
     * components exceed the charge.
     */
    public function test_no_branch_settles_more_than_the_order_records_as_paid(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $service = app(RefundIntegrityService::class);

        $whole = [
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

        /* label => [paid?, total, coupon, lines, drop the ledger row?, ledger state override] */
        $cases = [
            'paid in full, whole order' => [true, 540, 0, $whole, false, null],
            'paid in full, partial' => [true, 540, 0, $partial, false, null],
            'paid in full, no counters' => [true, 540, 0, $noCounters, false, null],
            'paid in full, unreadable lines' => [true, 540, 0, 'not json at all', false, null],
            'inclusive tax (components exceed the charge)' => [true, 520, 0, $whole, false, null],
            'couponed (lines stored pre-coupon)' => [true, 490, 50, $whole, false, null],
            'part-paid' => [true, 540, 0, $whole, false, ['payment_status' => 'partially_paid', 'paid_amount' => 300.00]],
            'nothing paid' => [false, 540, 0, $whole, false, null],
            'no ledger row at all' => [true, 540, 0, $whole, true, null],
            'ledger states paid but records no amount' => [true, 540, 0, $whole, false, ['payment_status' => 'paid', 'paid_amount' => 0.00]],
            /*
             * `F3` — THE ROW THIS TABLE EXCLUDED BY CONSTRUCTION, and the `else` branch below said
             * so in its own message. The ledger states a payment, records no amount, AND the order
             * records no total, so the figure its decision table names does not exist. The second
             * independent financial review measured 520.00 settled here against a ledger recording
             * 0.00 collected; `$bound > 0` meant the bound applied nothing.
             */
            'ledger states paid, no amount, and the order records no total' => [true, null, 0, $whole, false, ['payment_status' => 'paid', 'paid_amount' => 0.00]],
        ];

        $admitted = 0;

        foreach ($cases as $label => [$paid, $total, $coupon, $lines, $dropRow, $override]) {
            $order = $this->anOrder($store, [
                'payment_status' => $paid ? 'Paid' : 'Unpaid',
                'final_price' => $total,
                'coupon_price' => $coupon,
                'product_json' => is_string($lines) ? $lines : json_encode($lines),
            ], null);

            if ($dropRow) {
                DB::table('store_order_financials')->where('order_id', $order->id)->delete();
            } elseif ($override !== null) {
                DB::table('store_order_financials')->where('order_id', $order->id)->update($override);
            }

            /* RAW, because `Order` is `Cachable` and the ledger row was just rewritten. */
            $entitlement = $service->refundEntitlementLimit(
                DB::table('orders')->where('id', $order->id)->first()
            );

            $settled = $service->settlementAmount('9999999', $entitlement);

            $bound = (float) $entitlement['bound_amount'];

            if ($bound > 0) {
                $this->assertLessThanOrEqual(
                    (int) round($bound * 100),
                    (int) round($settled['amount'] * 100),
                    $label . ': the SETTLED figure exceeded what the order records as paid ('
                    . $settled['amount'] . ' against ' . $bound . '). The ceiling moving is '
                    . 'harmless; this is not.'
                );
            } else {
                $this->assertSame(
                    0.0,
                    $settled['amount'],
                    $label . ': with no figure to bound by, the only safe answer is nothing. `F3` '
                    . 'added the row that measures this rather than excluding it — a goods-and-'
                    . 'shipping ceiling with no bound at all is not bounded, and the shape is '
                    . 'produced by `createForOrder()` itself.'
                );
            }

            $this->assertGreaterThanOrEqual(0.0, $settled['amount'],
                $label . ': and no branch turns a refund into a charge');

            if ($settled['amount'] > 0) {
                $admitted++;
            }
        }

        $this->assertCount(11, $cases, 'premise: every shape the bound resolves to is in the table');
        $this->assertGreaterThanOrEqual(9, $admitted,
            'THE OTHER HALF, so the invariant cannot be satisfied by refusing everything: at least '
            . 'nine of the eleven shapes must still admit a positive refund. Only "nothing paid" '
            . 'and `F3`\'s "no amount and no recorded total" are meant to answer 0.00. Admitted: '
            . $admitted);
    }

    /*
    |--------------------------------------------------------------------------
    | §E — THE FIGURES THE DOCUMENTS QUOTE ABOUT THESE FILES
    |--------------------------------------------------------------------------
    */

    /**
     * A DUPLICATED FIGURE IS ONLY SAFE IF SOMETHING CHECKS IT, and this one was not.
     *
     * `MASTER-PLAN-GAP-REGISTER.md` and `OWNER-DECISION-PACKAGE.md` both quoted
     * `RefundTaxEntitlementTest` as **19 cases**. The file had **22**: it was 19 at one commit and
     * three cases arrived in a later one that touched neither document -- while that commit's own
     * message quoted this very rule. Exactly the shape of the eleven stale docblocks CLAUDE.md
     * records for the model-caching census.
     *
     * KEYED ON THE FILE RATHER THAN ON A NUMBER, so it cannot be satisfied by editing the test.
     * Every `(N cases` either document writes beside one of these class names must equal the cases
     * that class actually declares, and the whole assertion is refused if it found no figures at
     * all -- a regex that matches nothing passes every loop over it.
     */
    public function test_the_documents_quote_the_real_case_counts(): void
    {
        $classes = [
            'RefundCapBasisTest',
            'RefundTaxEntitlementTest',
            'RefundSettlementCarriesTheTaxTest',
        ];

        $measured = [];

        foreach ($classes as $class) {
            $source = (string) file_get_contents(base_path('tests/Feature/Commerce/' . $class . '.php'));

            /* Both spellings this tree uses: a `test_`-prefixed method and a `#[Test]` attribute. */
            preg_match_all('/public function (test_\w+)/', $source, $prefixed);
            preg_match_all('/#\[Test\][\s\S]{0,200}?public function (\w+)/', $source, $attributed);

            $cases = array_unique(array_merge($prefixed[1], $attributed[1]));

            $this->assertGreaterThan(4, count($cases), $class . ': the case census read almost nothing');

            $measured[$class] = count($cases);
        }

        $this->assertSame(
            /* 58 -> 60 [2026-12-03, J49-A]: the GAP-398 pin was inverted into a ruling case, a
               premise case on the taxable base was added, and a third case was added for the
               share's CAP after mutation J2 survived -- the ceiling masks it on every figure the
               shipped chain can post, so it needed a seam-level input of its own.
               60 -> 61 the SAME DAY for `F1` of the third independent financial review: a coupon
               approaching the goods value shrinks the share's denominator, and a posted 1.00
               settled a measured 21.00 -- the owner's named regression, through another door. */
            ['RefundCapBasisTest' => 16, 'RefundTaxEntitlementTest' => 23, 'RefundSettlementCarriesTheTaxTest' => 61],
            $measured,
            'THE CASE COUNTS MOVED. That is allowed -- but the two documents quote them, so they '
            . 'have to move together, and this line is where a reader is told to go and change '
            . 'them. Measured: ' . json_encode($measured)
        );

        $quoted = 0;

        foreach (['docs/development/MASTER-PLAN-GAP-REGISTER.md', 'docs/development/OWNER-DECISION-PACKAGE.md'] as $document) {
            $text = (string) file_get_contents(base_path($document));

            foreach ($measured as $class => $cases) {
                preg_match_all('/' . $class . '`?\s*\((\d+) cases/', $text, $found);

                foreach ($found[1] as $figure) {
                    $quoted++;

                    $this->assertSame(
                        $cases,
                        (int) $figure,
                        $document . ' says ' . $class . ' has ' . $figure . ' cases; it has '
                        . $cases . '. The documents are the owner\'s record of what the evidence '
                        . 'is, so a stale figure there is a stale claim about a money path.'
                    );
                }
            }
        }

        $this->assertGreaterThanOrEqual(4, $quoted,
            'PREMISE: the documents really do quote these figures. A regex that matched nothing '
            . 'would make every assertion above vacuous, which is how the 19 survived.');
    }

    /**
     * AND THE SAME RATCHET FOR THE AUTHORIZATION REVIEW'S SCRIPT, WHICH GOT ITS OWN COUNT WRONG
     * ON ITS FIRST RUN.
     * ============================================================================================
     *
     * `tests/Support/bin/mutate-j39-authz-review.py` opened with *"NINETEEN one-change mutations,
     * 18 CAUGHT"* against a list of **twenty**, 19 caught. That is `F8` repeating inside the file
     * written to record `F8`'s lesson — and it is why the figure is asserted here rather than
     * trusted: a duplicated number is only safe if something checks it. The error is left in that
     * docstring as its own record, which is this project's convention for a wrong figure, so the
     * absence half below is keyed on the CLAIM and not on the digits.
     *
     * KEYED ON THE SCRIPT, like the case above and for the same reason: the count is read from the
     * mutation LIST, after the module docstring is removed, because the docstring discusses the
     * mutations at length and a census that read it would be satisfied by a sentence about them.
     *
     * THE DECLARED SURVIVOR IS ASSERTED BY NAME, because a survivor is only acceptable with its
     * argument written down, and this one's argument is load-bearing: `X3` removes `GAP-390`'s
     * mismatch guard, and its SURVIVAL is what attributes the cross-store refusal to tenancy
     * rather than to that guard. A `X3` that started being CAUGHT would mean the cross-store case
     * had quietly become a second copy of the mismatch case — which is what its first version
     * was, and what the harness caught.
     *
     * WHAT IS NOT ASSERTED: whether each mutation is still caught. That needs the suite run twenty
     * times over and is the script's own job.
     */
    public function test_the_authorization_review_script_quotes_its_real_mutation_count(): void
    {
        $path = base_path('tests/Support/bin/mutate-j39-authz-review.py');

        $this->assertFileExists($path,
            'PREMISE: the authorization review\'s mutations are COMMITTED, not a scratch file. A '
            . 'mutation run nobody else can repeat is an assertion, which is what `F9` was.');

        $script = (string) file_get_contents($path);
        $parts = explode('"""', $script, 3);

        $this->assertCount(3, $parts, 'PREMISE: the script still opens with a module docstring');

        [, $docstring, $list] = $parts;

        $declared = preg_match_all('/^    Mutation\($/m', $list);

        $this->assertSame(28, $declared,
            'THE AUTHORIZATION REVIEW\'S MUTATION COUNT MOVED. That is allowed — but the '
            . 'script\'s own docstring quotes it, so both move together. Counted in the list: '
            . $declared);

        $this->assertStringContainsString('TWENTY-EIGHT one-change mutations', $docstring,
            'the docstring states the count it holds');
        $this->assertStringContainsString('27 CAUGHT and ONE DECLARED SURVIVOR', $docstring,
            'and the outcome, which is the half that was wrong');

        /* The declared survivor, with its argument, by name. */
        $this->assertStringContainsString('DECLARED_SURVIVORS = [\'X3\']', $list,
            'the one survivor is declared in the script, not left for a reader to infer from the '
            . 'output');
        $this->assertStringContainsString('its SURVIVAL is the evidence', $docstring . $list,
            'and its argument is written down: a CAUGHT X3 would mean the cross-store case had '
            . 'become a second copy of the GAP-390 case');

        /*
         * AND THE WRONG FIGURE SURVIVES ONLY AS THE RECORD OF HAVING BEEN WRONG. Keyed on the
         * CLAIM shape, assembled from pieces, because this file is not the file being searched but
         * the next person to copy this pattern will search one that is — the case above failed on
         * its own source for exactly that.
         */
        $stale = 'TWEN' . 'TY one-change mutations';

        $this->assertStringNotContainsString($stale . ', 19', $docstring,
            'the superseded count may be recorded as an error, never restated as the count');
    }

    /**
     * **NOTHING IN THE SUITE EVER EXECUTED EITHER `J39` MUTATION ROSTER, SO A DEAD ANCHOR WAS
     * PERMANENT AND SILENT.** Condition 2 of the third independent financial review.
     * ============================================================================================
     *
     * MEASURED 2026-12-03, against both committed rosters: **FOUR of the 58 anchors were dead**,
     * two in each file, each printing `anchor appears 0 times -- NOT APPLIED, proves nothing`:
     *
     *     roster                        entry  what it controls                        killed by
     *     mutate-j39-batch-five.py      5      the `J39`-b bound revert                `J49`(B) renamed an argument
     *     mutate-j39-batch-five.py      15     every branch populates `charge_shape`   `GAP-1100` renamed a variable
     *     mutate-j39-authz-review.py    X1b    both tenant controls at the resolver    `GAP-1228` added an `(int)` cast
     *     mutate-j39-authz-review.py    P3     `GAP-398`(B)'s candidate remedy         the case it named was replaced
     *
     * Entry 5 is the single most important mutation in the set — it restores the bound that
     * shipped, so without it nothing proves the `J39`-b revert is observable at all. **Two of the
     * four were killed by the very fixes they were written to guard**, which is the shape worth
     * carrying: a mutation anchored on a line of the code it attacks dies when that code is
     * improved, and dies QUIETLY.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * WHY THE EXISTING RATCHETS COULD NOT SEE IT
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * {@see test_the_documents_quote_the_real_mutation_count} and
     * {@see test_the_authorization_review_script_quotes_its_real_mutation_count} read the roster
     * COUNT and some docstring words. A dead anchor changes neither: the entry is still there, the
     * `Mutation(` line is still counted, and the docstring still claims it is caught. So both
     * ratchets were green over four controls that measured nothing — the "a census keyed on the
     * wrong question" shape, with the right question being *does this anchor still occur*.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * IT ASKS THE HARNESS, RATHER THAN RE-IMPLEMENTING THE HARNESS
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * The rosters are Python, and their anchors are assembled from module constants, `+` and
     * `.replace()` — so a PHP parse of them would be a second, weaker copy of `mutate.py`'s own
     * reading, which is the duplicated-implementation hazard CLAUDE.md records for the brace
     * walker. `mutate.py` grew a `--check` mode instead: it asks the two questions `run()` asks at
     * run time (every anchor occurs EXACTLY ONCE; every filter names a method that exists) without
     * running anything, so it is seconds rather than the minutes a full run costs. This case drives
     * it, the same way `Phase03CoverageMatrixIsGeneratedTest` drives its generator's `--check`.
     *
     * **THE FILTER HALF IS NOT PADDING.** `P3`'s filter named a case that no longer exists, and
     * PHPUnit exits 0 when `--filter` selects nothing — the second way a mutation run lies, already
     * measured in this repository six times in one sitting. A dead filter and a dead anchor are the
     * same defect wearing different clothes.
     *
     * AND IT REFUSES A VACUOUS ANSWER. A checker that read no mutations at all would report
     * success, so the roster size is parsed out of the output and asserted — which is also what
     * keeps this case honest if a roster is ever renamed out from under it.
     */
    public function test_every_j39_mutation_anchor_and_filter_is_still_live(): void
    {
        /* roster => the number of mutations `--check` must report having read. */
        $rosters = [
            /* 31 -> 34 [2026-12-03, J49-A]: the tax share, its cap and the basis. */
            'tests/Support/bin/mutate-j39-batch-five.py' => 35,
            'tests/Support/bin/mutate-j39-authz-review.py' => 28,
        ];

        foreach ($rosters as $roster => $expected) {
            $path = base_path($roster);

            $this->assertFileExists($path,
                'PREMISE: the roster is COMMITTED. A mutation run nobody else can repeat is an '
                . 'assertion, which is what `F9` was.');

            $output = [];
            $status = 0;
            exec('cd ' . escapeshellarg(base_path()) . ' && python3 -I '
                . escapeshellarg($roster) . ' --check 2>&1', $output, $status);

            $report = implode("\n", $output);

            /*
             * THE SUMMARY LINE FIRST, because the harness prints its own module docstring before
             * it — and that docstring DISCUSSES dead anchors at length. A census over the whole
             * output would be satisfied, or broken, by prose about the thing it measures, which is
             * the trap CLAUDE.md records eight times. The figures are read from the one line the
             * checker emits for a machine.
             */
            $this->assertMatchesRegularExpression(
                '/^roster=(\d+) dead_anchors=(\d+) dead_filters=(\d+)$/m',
                $report,
                $roster . ': `--check` printed no summary line, so this case measured nothing. '
                . 'Read the output rather than trusting the exit code.' . "\n" . $report
            );

            preg_match('/^roster=(\d+) dead_anchors=(\d+) dead_filters=(\d+)$/m', $report, $figures);

            $this->assertSame($expected, (int) $figures[1],
                $roster . ' holds ' . $figures[1] . ' mutations and this case expects ' . $expected
                . '. THE ROSTER MOVED, which is allowed — but then '
                . '`test_the_documents_quote_the_real_mutation_count` has a figure to move too, and '
                . 'a roster this case reads as EMPTY would pass every assertion below it.');

            $this->assertSame(0, (int) $figures[2],
                $roster . ': ' . $figures[2] . ' anchor(s) occur zero or several times in the file '
                . 'they name, so those mutations are NOT APPLIED and prove nothing — a control that '
                . 'cannot fail. Re-point each on something stable: a method signature or one '
                . 'distinctive statement, never a block of code the next refactor will reword. '
                . 'Do NOT delete the entry; a mutation removed because it stopped applying is how a '
                . "mutation report becomes a formality.\n" . $report);

            $this->assertSame(0, (int) $figures[3],
                $roster . ': ' . $figures[3] . ' filter(s) name a test method that does not exist. '
                . 'PHPUnit exits 0 when `--filter` selects nothing, so such a mutation reports '
                . "SURVIVED against a run that executed no test at all.\n" . $report);

            $this->assertSame(0, $status,
                $roster . ': `--check` exited ' . $status . ". \n" . $report);
        }
    }
    /**
     * `F8` — THE MUTATION COUNT DISAGREED IN THREE PLACES, AND NOTHING CHECKED ANY OF THEM.
     *
     * The second independent financial review executed `mutate-j39-batch-five.py` and got **16
     * mutations, 14 CAUGHT, 2 SURVIVED**. The completion document said *"fifteen one-change reverts
     * … 13 caught"*; the script's own docstring said *"Eleven one-change mutations"*. Three
     * figures, three different numbers, one script — and the commit that introduced the figures
     * (`1b26ac5c2`) was written to enforce exactly the rule they broke.
     *
     * KEYED ON THE SCRIPT, so it cannot be satisfied by editing a document. The count is read from
     * the mutation LIST and not from the prose: the module docstring is stripped first, because it
     * discusses the mutations at length and a census that reads it would be satisfied by a sentence
     * about mutations — the inflation CLAUDE.md records eight times. The DECLARED survivors are read
     * from the docstring, since that is where a survivor's argument has to live.
     *
     * WHAT IS NOT ASSERTED, and why: whether each mutation is actually caught. That needs the
     * suite run 27 times over, which is the script's job and takes minutes. This asserts that the
     * FIGURES quoted about it are the figures it holds, which is what drifted.
     */
    public function test_the_documents_quote_the_real_mutation_count(): void
    {
        $script = (string) file_get_contents(base_path('tests/Support/bin/mutate-j39-batch-five.py'));

        /* The module docstring is everything between the first pair of `"""`. */
        $parts = explode('"""', $script, 3);

        $this->assertCount(3, $parts, 'PREMISE: the script still opens with a module docstring');

        [, $docstring, $list] = $parts;

        $declared = preg_match_all('/^    Mutation\($/m', $list);

        /* 31 -> 34 [2026-12-03, J49-A]: three mutations added for the tax share, its cap and
           the basis it is computed against. 34 -> 35 the SAME DAY for `F1` of the third
           independent financial review: `J4` reverts the sanity test on the implied tax rate,
           without which a coupon approaching the goods value multiplies the tax it shares. */
        $this->assertSame(35, $declared,
            'THE MUTATION COUNT MOVED. That is allowed — but the script\'s own docstring and '
            . 'docs/development/phase-4/PHASE-04-J39-REFUND-FIGURE-COMPLETION.md both quote it, so '
            . 'all three move together. Counted in the list: ' . $declared);

        $this->assertStringContainsString('THIRTY-FIVE one-change mutations', $docstring,
            'the script has to say how many it holds, in words a reader of the file sees first');
        $this->assertStringContainsString('32 CAUGHT and 3 declared survivors', $docstring,
            'and what the run answers, because "all caught" and "two kept with their argument" are '
            . 'different claims');

        /* The two declared survivors, by the numbers the docstring argues for. */
        /* '  3.' joined them on 2026-12-03: J49-A made that mutation harmless rather than
           uncaught, and the docstring carries the argument. */
        foreach (['  2b.', '  3.', '  11b.'] as $survivor) {
            $this->assertStringContainsString($survivor, $docstring,
                'a survivor is only acceptable with its argument written down: ' . $survivor);
        }

        $document = (string) file_get_contents(
            base_path('docs/development/phase-4/PHASE-04-J39-REFUND-FIGURE-COMPLETION.md')
        );

        $this->assertStringContainsString('thirty-five one-change mutations', $document,
            'and the completion document quotes the same figure. It said "fifteen" against a '
            . 'script holding sixteen, and nothing checked it.');
        $this->assertStringContainsString('32 caught, 3 declared survivors', $document);

        /*
         * THE STALE FIGURE IS QUOTED IN THE DOCUMENT ON PURPOSE -- §7 records what `F8` found, and
         * this project's convention is to invert a wrong figure rather than delete it. So the
         * absence assertion is SCOPED to the part of the document that makes claims, which is
         * everything before the findings record. A whole-document `assertStringNotContainsString`
         * fails on the sentence correcting the error, which is CLAUDE.md's prose-satisfies-a-census
         * trap with the sign reversed -- and it did fail on exactly that.
         */
        $claims = explode('## 7. The SECOND independent financial review', $document, 2);

        $this->assertCount(2, $claims, 'PREMISE: the findings record is still a section of its own');
        $this->assertStringNotContainsString('13 caught', $claims[0],
            'the stale figure is corrected where the document makes its claims, and survives only '
            . 'in the record of having been wrong');
    }

    /**
     * THE AUTHORIZATION REVIEW'S FIX 1 — `show()` HAS NO PERMISSION CHECK, AND THIS SLICE PUT THE
     * NEW MONEY FIGURES INTO IT.
     * ============================================================================================
     *
     * `canManageRefunds()` guards `index()` and all five mutators and **not** `show()`. That
     * asymmetry is pre-existing — the review confirmed it on the integration base `dfbe6b9c0` too,
     * and this controller's own docblock above `index()` describes it. What is NEW is what the
     * unguarded method now discloses: this slice added the refund-entitlement breakdown (returned
     * goods, shipping charged, tax paid, "most that can be refunded") and the nil-cause flags to
     * exactly that method, so a pre-existing gap started leaking more. Not cross-tenant, not a
     * write, no money moves — the principal is inside the store — which is why it is LOW and was
     * not a blocker, and is fixed anyway because the figures are the merchant's payout.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * THIS IS AN HTTP CASE ON PURPOSE, AND IT IS THE `GAP-307` TRAP INVERTED
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * CLAUDE.md's rule is that a handler-level check behind an `abort()`ing middleware is INVISIBLE
     * to an HTTP test. The inverse bit here: every other case in this file drives
     * `(new OrderRefundController())->show(...)` **directly**, which cannot see a permission check
     * either way, and the route's ownership control lives in `OrderDocumentAccessGuard::TARGETS`
     * (`refund-request/{refund_request}`) rather than in the handler. So the direct cases prove the
     * FIGURES and prove nothing about who may see them.
     *
     * **THE POSITIVE CONTROL IS WHAT MAKES THE REFUSAL ATTRIBUTABLE.** `OrderDocumentAccessGuard`
     * answers `abort(403)`, so a refusal alone would be the same observation whether the guard or
     * the handler produced it. The first half drives the SAME principal shape WITH the permission
     * and requires 200 plus the figures — which proves the whole stack (auth, the guard, the
     * ownership predicate, `themelanguage`) admits this caller. Only then does the second half's
     * refusal belong to the permission.
     *
     * AND IT IS KEYED ON THE REASON, not on the status: `show()`'s own `catch (\Throwable)` arm
     * redirects back with *"Something Went wrong."* and a missing row redirects too, so a bare
     * "it redirected" assertion passes for three different facts. The flash message is the
     * discriminator.
     *
     * THE PRINCIPAL IS REAL, NOT CONTRIVED: staff of this store holding `Manage Order` — which is
     * what gets them past the guard's ownership test in the ordinary way — and not
     * `Manage Order Refund Request`. That is the shape the review named.
     */
    public function test_the_refund_screen_refuses_a_principal_without_the_refund_permission(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRefund();
        $order = $this->paidOrder($store);
        $this->acceptedWholeOrderReturn($store, $order);

        $encrypted = Crypt::encrypt($order->id);

        /* ---- the positive control: the stack admits this principal shape ---- */
        $allowed = $this->makeStaff($merchant, ['plan_id' => $merchant->plan_id]);
        $this->grantPermission($allowed, 'Manage Order');
        $this->grantPermission($allowed, 'Manage Order Refund Request');

        $ok = $this->actingAs($allowed->fresh(), 'web')->get('/refund-request/' . $encrypted);

        $ok->assertStatus(200);
        $ok->assertSee('Refund breakdown', false);
        $ok->assertSee('Most that can be refunded', false);

        /* ---- the refusal: the same shape, minus the one permission ---- */
        $refused = $this->makeStaff($merchant, ['plan_id' => $merchant->plan_id]);
        $this->grantPermission($refused, 'Manage Order');

        $this->assertFalse($refused->fresh()->isAbleTo('Manage Order Refund Request'),
            'PREMISE: this principal must NOT hold the refund permission, or the case measures '
            . 'nothing. Laratrust, not spatie — isAbleTo(), never can().');

        $response = $this->actingAs($refused->fresh(), 'web')->get('/refund-request/' . $encrypted);

        $response->assertSessionHas('error', 'Permission denied.');

        /* And the figures this slice added are not in the body it did get. */
        $body = $response->getContent();

        foreach (['Refund breakdown', 'Most that can be refunded', 'Tax paid'] as $disclosed) {
            $this->assertStringNotContainsString($disclosed, (string) $body,
                'the refund-entitlement breakdown is the merchant\'s payout and must not be '
                . 'rendered for a principal refused the refund permission: ' . $disclosed);
        }
    }

    /**
     * THE AUTHORIZATION REVIEW'S FIX 2 — THE OPERATOR WAS LOCKED OUT OF EVERY REFUND DOOR BY A
     * RAW `===` ON `users.type`, AND THE FAILURE DIRECTION IS REFUSAL.
     * ============================================================================================
     *
     * `canManageRefunds()` read `$user->type === UserPolicy::PLATFORM_ADMIN`, a case- and
     * space-sensitive comparison against `'super admin'`. `UserPolicy::isOperator()` normalises
     * (`strtolower(rtrim($type, ' '))`, matching MySQL's PAD SPACE) and `UserPolicy`'s own note
     * records three sibling methods corrected for exactly this: `utf8mb4_unicode_ci` treats
     * `'Super Admin'` and `'super admin '` as EQUAL to the literal while PHP's `===` does not.
     *
     * **THE CONSEQUENCE IS THE INVERSE OF A HOLE AND WORSE FOR BEING INVISIBLE.** Such a row fails
     * the literal, then fails `isAbleTo()` — Laratrust's `permissions_as_gates` is false and there
     * is no super-admin bypass — so it is refused `index()`, `show()` and all five mutators. But
     * `StoreScope::isSuperAdmin()` uses `strtolower(trim())` and DOES recognise it, so the same row
     * gets unscoped reads elsewhere: the operator sees every store's data and can action none of
     * it. That is `P4-F089` — the defect `canManageRefunds()` was written to fix — surviving in the
     * spelling of the comparison.
     *
     * BOTH SPELLINGS THE POLICY ACCEPTS ARE DRIVEN, and they are not the same test: `'Super Admin'`
     * is the CASE half and `'super admin '` the PAD-SPACE half, and a fix that lower-cased without
     * trimming (or trimmed without lower-casing) passes one and fails the other. A tab is
     * deliberately NOT driven — `isOperator()` rtrims SPACE only, on purpose, because MySQL ignores
     * a trailing space and not a tab, so admitting a tab here would be looser than the database.
     *
     * OVER THE REAL ROUTE, because `canManageRefunds()` is `protected` and the thing being asserted
     * is that a real operator request is served. `type` is written with `forceFill`/`save` rather
     * than through the factory's default so the stored bytes are exactly the spelling under test.
     */
    public function test_the_operator_is_not_locked_out_by_the_spelling_of_their_type(): void
    {
        [, $store] = $this->merchantWhoMayRefund();
        $order = $this->paidOrder($store);
        $this->acceptedWholeOrderReturn($store, $order);

        $encrypted = Crypt::encrypt($order->id);

        foreach (['Super Admin' => 'the CASE half', 'super admin ' => 'the PAD-SPACE half'] as $spelling => $half) {
            $operator = $this->makePlatformAdmin([
                'current_store' => $store->id,
                'plan_id' => $this->planWithShipping()->id,
            ]);

            /* The stored bytes are the spelling under test. `save()` flushes the model cache. */
            $operator->type = $spelling;
            $operator->save();

            $this->assertSame($spelling, (string) User::withoutGlobalScopes()->find($operator->id)->type,
                $half . ' PREMISE: the row really carries this spelling, or the case measures the '
                . 'factory default instead. Model caching makes a raw write invisible here.');

            $this->assertFalse($operator->fresh()->isAbleTo('Manage Order Refund Request'),
                $half . ' PREMISE: the operator holds NO Laratrust permission, so only the '
                . 'operator limb can admit them. That is what makes this a test of the spelling.');

            $response = $this->actingAs($operator->fresh(), 'web')->get('/refund-request/' . $encrypted);

            $response->assertStatus(200);
            $response->assertSee('Refund breakdown', false);

            $this->assertNull(session('error'),
                $half . ': the operator was refused "' . (string) session('error')
                . '". A raw === on users.type refuses a row the database calls the platform admin, '
                . 'and StoreScope recognises it anyway — so they see the data and cannot act on it.');
        }
    }

    /**
     * `F10` OF THE SECOND INDEPENDENT FINANCIAL REVIEW, SETTLED BY EVIDENCE RATHER THAN BY
     * ASSERTION -- `cappedRefundAmount()` STILL COMPARES RAW DOUBLES, AND NO LIVE SHAPE REACHES IT.
     * ============================================================================================
     *
     * The review found that `cappedRefundAmount()`'s own `if ($amount > $limit)` was never moved
     * to cents when the BOUND's comparison was (`J39`-d), and could construct no client figure
     * that trips it. The slice's disposition was to leave it alone -- *"that method is the live
     * primitive whose own tests and two MySQL harnesses describe what runs, and changing its
     * arithmetic on an unreachable shape is the kind of churn a money path does not need"*. That
     * is a reasonable call and it was recorded as a JUDGEMENT. This is the measurement that makes
     * it a finding, because "unreachable" is a claim about the code and nothing checked it.
     *
     * THE TWO FACTS THAT TOGETHER CLOSE IT, and neither alone does:
     *
     *   1. THERE IS EXACTLY ONE CALLER IN THE APPLICATION, and it is `settlementAmount()`, which
     *      hands over `$entitlement['limit']`. Census over every PHP file under `app/`, keyed on
     *      the CALL and not on the spelling -- the same census shape, and the same reason, as
     *      {@see test_premise_no_refund_path_writes_the_paid_amount}: keyed on the spelling this
     *      matches three docblocks in `OrderRefundController` that discuss the method.
     *   2. EVERY `limit` IS CENT-ALIGNED. Each arm of `refundEntitlementLimit()` returns through
     *      `boundedByWhatWasPaid()`, which ends in `centAligned()` on all three of its exits
     *      (`F11`). So the LIMIT side of the comparison carries no sub-cent tail at all.
     *
     * WHY THAT IS ENOUGH, stated as arithmetic rather than as confidence. `toAmount()` builds the
     * request side with `(float)` over `preg_replace('/[^0-9.]/', '', ...)`, i.e. `strtod` of a
     * decimal string; `centAligned()` builds the limit as `cents / 100`. Both are correctly
     * rounded, so for any two-decimal figure they produce the SAME double and the comparison
     * cannot fire spuriously. A client posting MORE precision than that -- "110.135" against a
     * 110.13 ceiling -- is a real excess and capping it is correct, which is why this is not a
     * defect to fix but a reachability question to answer.
     *
     * THE RESIDUAL, NAMED: a caller that passed an UNALIGNED ceiling would reopen it, and the
     * census above is what stops one appearing. If `cappedRefundAmount()` ever acquires a second
     * application caller, this test fails and the question is live again -- which is the whole
     * point of pinning it rather than writing it down.
     */
    public function test_f10_the_only_live_caller_of_the_cap_hands_it_a_cent_aligned_ceiling(): void
    {
        /* (1) the census. */
        $callers = [];

        foreach ($this->phpFilesUnderApp() as $file) {
            $source = (string) file_get_contents($file);

            if (preg_match('/->cappedRefundAmount\s*\(/', $source) === 1) {
                $callers[] = str_replace(base_path() . '/', '', $file);
            }
        }

        $this->assertSame(['app/Services/RefundIntegrityService.php'], $callers,
            'F10 is unreachable only while the one caller hands the cap a cent-aligned ceiling. A '
            . 'second application caller reopens the question, because nothing else constrains '
            . 'what it would pass. Callers found: ' . implode(', ', $callers));

        /* And that caller is `settlementAmount()`, passing the entitlement's own limit. */
        $service = (string) file_get_contents(base_path('app/Services/RefundIntegrityService.php'));

        $this->assertStringContainsString(
            '$capped = $this->cappedRefundAmount($requested, $limit, $site);',
            $service,
            'the call passes `$limit`, which settlementAmount() takes from $entitlement[\'limit\']'
        );

        /* (2) the behavioural half: every ceiling the service produces is cent-aligned, and a
           merchant posting exactly it is NOT told their figure was reduced. */
        [$operator, $store] = $this->operatorWhoMayRefund();

        $shapes = [
            'the clean fixture' => ['final_price' => 540.0],
            /*
             * THE SHAPE THAT MAKES THE ALIGNMENT LOAD-BEARING, and the first draft of this case had
             * none -- which the mutation harness said out loud. Every shape it drove was CLAMPED,
             * so all of them left `boundedByWhatWasPaid()` through the clamp's exit and removing
             * `centAligned()` from the UNCLAMPED exit changed nothing they could see: the mutation
             * SURVIVED and the test was measuring the clamp again.
             *
             * `goods` is fixed at 500.00 by the fixture's own two lines (300 + 200, counted by the
             * real storefront door), so the tail has to come from the other two columns:
             * 500.00 + 19.07 + 19.07 is **538.14000000000010** as a double while its cent-aligned
             * value is 538.13999999999999. A `final_price` of 600.00 then puts the bound ABOVE the
             * ceiling, which is what routes it through the unclamped exit. The premise after the
             * loop asserts that this really happened rather than trusting the arithmetic above.
             */
            'a tail-carrying sum BELOW the bound, so the unclamped exit is the one taken' => [
                'delivery_price' => 19.07, 'tax_price' => 19.07,
                'coupon_price' => 0, 'final_price' => 600.00,
            ],
            'a coupon smaller than the tax' => ['coupon_price' => 5.0, 'final_price' => 535.0],
        ];

        $refunds = app(\App\Services\RefundIntegrityService::class);

        $alignmentMattered = [];

        foreach ($shapes as $label => $overrides) {
            $order = $this->paidOrder($store, $overrides);
            $this->acceptedWholeOrderReturn($store, $order);

            $entitlement = $refunds->refundEntitlementLimit(
                \App\Models\Order::find($order->id),
                __METHOD__
            );

            $limit = (float) $entitlement['limit'];

            $this->assertSame(round($limit, 2), $limit,
                $label . ': the ceiling carries a sub-cent tail, so the LIMIT side of F10\'s '
                . 'comparison is no longer aligned and a posted two-decimal figure could trip it. '
                . 'Limit: ' . var_export($limit, true));

            /* Did the alignment actually do something on an UNCLAMPED exit? If the raw component
               sum differs from the reported ceiling while the clamp did not fire, it did. */
            $rawSum = (float) $entitlement['goods']
                + (float) $entitlement['shipping']
                + (float) $entitlement['tax'];

            if ($entitlement['paid_ceiling_applied'] === false && $rawSum !== $limit) {
                $alignmentMattered[] = $label;
            }

            /* The exact figure, as a client would post it. */
            $settled = $refunds->settlementAmount(
                number_format($limit, 2, '.', ''),
                $entitlement,
                __METHOD__
            );

            $this->assertFalse($settled['capped'],
                $label . ': posting EXACTLY the ceiling was reported as capped, which is F10 '
                . 'firing on a representation difference -- the merchant is told their own figure '
                . 'was reduced when nothing reduced it (GAP-316). Limit ' . var_export($limit, true)
                . ' posted ' . number_format($limit, 2, '.', ''));

            $this->assertSame($limit, (float) $settled['amount'],
                $label . ': and the payout is the ceiling exactly');
        }

        $this->assertNotEmpty($alignmentMattered,
            'PREMISE, AND THE MUTATION HARNESS WROTE IT. No shape above reached the UNCLAMPED exit '
            . 'of boundedByWhatWasPaid() carrying a sub-cent tail, so nothing here observes '
            . 'centAligned() on that exit and this case would pass with it removed -- measured: '
            . 'the mutation SURVIVED. A ceiling whose components sum to something other than the '
            . 'ceiling, with the clamp not fired, is the one input that separates them.');
    }

    /**
     * `F9` OF THE SECOND INDEPENDENT FINANCIAL REVIEW, RATCHETED — THE INCIDENCE FIGURE IS QUOTED
     * IN FIVE PLACES AND ONLY ONE OF THEM CAN MEASURE IT.
     *
     * The 14.40% headline was not reproducible from this repository: the generator behind it was
     * deliberately not committed, and the review's own returned 16.54% over the same 40,000
     * orders. That is `F8`'s rule with a different figure — **a duplicated number is only safe if
     * something checks it** — so this is that check, and it is the reason the fix is not just a
     * sweep of four files.
     *
     * WHAT IS ASSERTED, AND WHY EACH HALF IS NEEDED:
     *
     *   1. THE GENERATOR STILL DECLARES THE DEFAULTS THE FIGURES WERE DRAWN AT. A quoted
     *      percentage is a figure about a distribution and a seed; if either default moves, every
     *      quotation of it silently stops being reproducible, which is the defect itself.
     *   2. EVERY FILE THAT QUOTES THE COMMITTED FIGURES QUOTES THE SAME ONES. Four do.
     *   3. NO FILE PRESENTS THE ONE-DECIMAL FIGURE AS A CURRENT MEASUREMENT. The old number
     *      SURVIVES ON PURPOSE in each file's own record of having been wrong — this project
     *      inverts a wrong figure rather than deleting it — so the absence assertion cannot be a
     *      whole-file `assertStringNotContainsString`. It is keyed on the two phrasings in which
     *      the old figure was ASSERTED rather than on the digits -- the loop below holds them, and
     *      this docblock deliberately does not spell them out, because writing a needle in the
     *      file the needle is searched for is the trap in the paragraph below this one. That is
     *      the same scoping `test_the_documents_quote_the_real_mutation_count` needed and for the
     *      same reason: a census keyed on the spelling reads prose correcting the error as the
     *      error. CLAUDE.md records that trap eight times.
     *
     * NOT A RUN OF THE GENERATOR. 40,000 orders of float arithmetic is a statistical measurement
     * of an IEEE-754 representation, not a behaviour, and its answer moves with the distribution —
     * asserting on it would ratchet an arbitrary choice. The generator's own docblock says so, and
     * the BEHAVIOUR is pinned by
     * {@see test_the_bound_does_not_fire_on_a_binary_representation_difference}.
     */
    public function test_the_documents_quote_the_committed_incidence_generator(): void
    {
        $generator = base_path('tests/Support/Security/bin/measure-refund-bound-cents-incidence.php');

        $this->assertFileExists($generator,
            'PREMISE: `F9` was closed by COMMITTING the generator. Without it every percentage '
            . 'quoted below is unreproducible again, which is the finding.');

        $source = (string) file_get_contents($generator);

        /* (1) the defaults the quoted figures were drawn at. */
        $this->assertStringContainsString(': 40000;', $source,
            'the quoted figures are for 40,000 orders; if the default order count moves, the '
            . 'figures quoted in four other files stop describing a run anyone can repeat');
        $this->assertStringContainsString(': 20261130;', $source,
            'and for seed 20261130 — a percentage without its seed is the F9 defect');

        /* (2) every file that quotes the committed run quotes the same run. */
        $quoters = [
            'app/Services/RefundIntegrityService.php',
            'tests/Feature/Commerce/RefundSettlementCarriesTheTaxTest.php',
            'tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php',
            'docs/development/OWNER-DECISION-PACKAGE.md',
            'docs/development/phase-4/PHASE-04-J39-REFUND-FIGURE-COMPLETION.md',
        ];

        foreach ($quoters as $relative) {
            $text = (string) file_get_contents(base_path($relative));

            $this->assertStringContainsString('14.68', $text,
                $relative . ' quotes the incidence, so it quotes the COMMITTED generator\'s figure');
            $this->assertStringContainsString('measure-refund-bound-cents-incidence.php', $text,
                $relative . ' has to name the script a reader can run, or the figure is an '
                . 'assertion again rather than a measurement');

            /*
             * (3) and does not present the unreproducible one as a measurement.
             *
             * THE NEEDLES ARE ASSEMBLED FROM PIECES, AND THAT IS NOT STYLE. This FILE is one of
             * the five it checks, so a needle written as one literal is found in the assertion
             * that looks for it: the first run of this test failed on its own source, naming this
             * file. A self-matching census is the same failure as a census satisfied by the prose
             * correcting the defect, which CLAUDE.md records eight times -- here with the test
             * itself as the prose. Concatenation keeps the bytes out of the file while the needle
             * stays exactly what it claims to be.
             */
            $stale = '14.4' . '0%';

            foreach (['fired on **' . $stale . '**', 'on **' . $stale . '** of'] as $claim) {
                $this->assertStringNotContainsString($claim, $text,
                    $relative . ': the ' . $stale . ' figure may survive only as the record of '
                    . 'having been wrong, never as a claim. Found: ' . $claim);
            }
        }

        /*
         * (4) AND THE REDUCTION FIGURE, WHICH THIS CASE DID NOT LOOK AT UNTIL 2026-12-03 — AND IT
         *     WAS WRONG IN THE OWNER'S OWN DECISION PACKAGE BY A FACTOR OF TWO.
         *     ────────────────────────────────────────────────────────────────────────────────────
         *
         *     `OWNER-DECISION-PACKAGE.md`'s `J39`-d row got the PERCENTAGE right, named the
         *     committed generator, explained `F9` — and then quoted, as *"no money moves"*, a
         *     ROUNDING of the SUPERSEDED uncommitted generator's largest reduction: half the
         *     committed generator's figure, in the same sentence that corrects the percentage
         *     beside it, while the right figure appears twice elsewhere in the same document. So
         *     the two halves of one measurement drifted apart inside one row, and the assertions
         *     above could not see it: they asserted that `14.68` is PRESENT and forbade two
         *     markdown spellings of the stale percentage.
         *
         *     **A LIST OF WRONG SPELLINGS TO FORBID IS ALWAYS SHORT BY THE ONE NOBODY THOUGHT
         *     OF** — CLAUDE.md's own lesson from the concatenation census that reported one
         *     dynamic raw-SQL site where there were fifteen. `assertStringNotContainsString` over
         *     two phrasings is a dangerous-spellings list wearing a safe-set costume: it passes
         *     for `9.1e-13`, for `9.095e-13`, for a figure rounded differently, and for a figure
         *     attached to a word nobody listed. (And the digits are not written in this
         *     docblock either, for the reason the paragraph below gives.)
         *
         *     SO THIS ENUMERATES THE SAFE SET INSTEAD. Every scientific-notation literal in each
         *     file is read — not the ones near a chosen word, and not a hunt for a known-bad digit
         *     string — and the SET must equal what the file is declared to be allowed to say. A
         *     figure nobody anticipated is caught by DEFAULT, because it is not in the set; a
         *     figure that disappears is caught too, which a forbid-list can never do.
         *
         *     WHY SOME FILES DECLARE MORE THAN ONE, stated so the sets read as deliberate:
         *       * the CURRENT figure, which every one of them must carry;
         *       * the SUPERSEDED one, which survives on purpose as the record of having been wrong
         *         — this project inverts a wrong figure rather than deleting it;
         *       * the generator's own two DISTRIBUTION figures — one for goods capped at 999.99
         *         and one for goods to 9999.99 — which are the measurement that makes "roughly a
         *         seventh" a statement about three runs rather than a hedge;
         *       * one figure that is not this measurement at all — the MySQL harness drives a
         *         triple whose float sum exceeds its own recorded total — declared rather than
         *         excluded by a pattern, because an exclusion keyed on a word is the defect again.
         *
         *     THIS FILE IS IN THE SET IT CHECKS, AND A SET COMPARISON IS SELF-MATCHING IN A WAY
         *     THE OLD FORBID-LIST WAS NOT — measured on the first run, which failed naming this
         *     file with the union of every figure it declares for the other six. A declaration
         *     site cannot be censused as a claim site. So the census of THIS file excludes this
         *     method's own body, by brace matching rather than by a character window, for the
         *     reason {@see statementAt()} records; and the digits stay out of the prose above, so
         *     what remains of this file is its genuine claim — the triple pinned by
         *     {@see test_the_bound_does_not_fire_on_a_binary_representation_difference}.
         */
        $allowed = [
            /* The service's clamp docblock: the current figure and the superseded one. */
            'app/Services/RefundIntegrityService.php' => ['1.81899e-12', '9.095e-13'],
            /* This file, with the declaration below excluded — so what is censused is the one
               claim it really makes, in `test_the_bound_does_not_fire_on_a_binary_representation_difference`'s
               docblock: the committed figure and the superseded one. */
            'tests/Feature/Commerce/RefundSettlementCarriesTheTaxTest.php' => ['1.81899e-12', '9.095e-13'],
            /* Plus §'s own driven triple, which is a fixture and not this measurement. */
            'tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php' => ['1.1e-13', '1.81899e-12', '9.095e-13'],
            /* The owner's package: the current figure, the superseded one, and the ROUNDING of the
               superseded one that stood in the J39-d row as a current measurement until
               2026-12-03. It is kept there as the record of having been wrong, which is why it is
               declared rather than forbidden — and why the figure it was wrong ABOUT is asserted
               present in the same row below. */
            'docs/development/OWNER-DECISION-PACKAGE.md' => ['1.81899e-12', '9.095e-13', '9.1e-13'],
            /* The completion document carries the distribution measurements as well. */
            'docs/development/phase-4/PHASE-04-J39-REFUND-FIGURE-COMPLETION.md' => [
                '1.81899e-12', '1.82e-12', '2.27e-13', '9.09e-13', '9.095e-13',
            ],
            /* The GAP register's own J39 row. */
            'docs/development/MASTER-PLAN-GAP-REGISTER.md' => ['1.81899e-12', '9.095e-13'],
            /* And the generator, whose docblock is where the distribution argument lives. */
            'tests/Support/Security/bin/measure-refund-bound-cents-incidence.php' => ['1.82e-12', '2.27e-13'],
        ];

        /*
         * THE GENERATOR IS THE ONE FILE THAT MUST **NOT** QUOTE THE FIGURE, and the first run of
         * this case asserted that it must — which is the duplicated-figure hazard arriving in the
         * assertion written to stop it. It COMPUTES the largest reduction and prints it; a copy of
         * the answer in its own source would be a second thing to drift, and the source of truth
         * would then have two. Its declared set is its distribution argument alone.
         */
        $produces = 'tests/Support/Security/bin/measure-refund-bound-cents-incidence.php';

        $current = '1.81899e-12';

        $this->assertStringContainsString(
            'largest spurious reduction: ' . $current,
            (string) shell_exec('cd ' . escapeshellarg(base_path()) . ' && php '
                . escapeshellarg('tests/Support/Security/bin/measure-refund-bound-cents-incidence.php')
                . ' 2>&1'),
            'THE GENERATOR ITSELF IS THE SOURCE OF TRUTH FOR THIS FIGURE, so it is RUN rather than '
            . 'read. That is the one thing the percentage half of this case deliberately does not '
            . 'do — a percentage is a statistical property of a distribution — but the largest '
            . 'reduction at a FIXED seed and distribution is a deterministic number, and the whole '
            . 'defect was a quotation of it nobody could check. ~10s.'
        );

        foreach ($allowed as $relative => $figures) {
            $text = (string) file_get_contents(base_path($relative));

            if ($relative === 'tests/Feature/Commerce/RefundSettlementCarriesTheTaxTest.php') {
                /* The declaration site, removed before the census — see the docblock. Brace
                   matching, so it cannot silently stop covering the array as the array grows. */
                $declaration = $this->methodBodyByBraces(
                    $text, 'test_the_documents_quote_the_committed_incidence_generator'
                );

                $this->assertNotSame('', $declaration,
                    'PREMISE: the declaration above has to be FOUND before it can be excluded. An '
                    . 'empty body here would leave this file censused as its own claim site, which '
                    . 'is the shape that failed this case\'s first run.');

                $text = str_replace($declaration, '', $text);
            }

            preg_match_all('/[0-9]+(?:\.[0-9]+)?[eE]-[0-9]+/', $text, $found);

            $measured = array_values(array_unique($found[0]));
            sort($measured);
            sort($figures);

            $this->assertSame($figures, $measured,
                $relative . ' quotes scientific-notation figures this case does not know about, or '
                . 'has lost one it is declared to carry. THE SET IS ENUMERATED ON PURPOSE rather '
                . 'than a list of wrong spellings being forbidden: a forbid-list is always short by '
                . 'the one nobody thought of, which is how `9.1e-13` sat in the owner\'s decision '
                . 'package. If you added a figure, declare it here WITH its generator and its '
                . 'distribution; if you removed one, say whether it was a claim or a record of '
                . 'having been wrong. Measured: ' . implode(', ', $measured));

            if ($relative === $produces) {
                $this->assertNotContains($current, $measured,
                    'the generator must not hard-code the figure it measures — see the note at '
                    . '`$produces`. It prints it, and the run above is what this case reads it '
                    . 'from.');

                continue;
            }

            $this->assertContains($current, $measured,
                $relative . ' no longer carries the committed generator\'s largest spurious '
                . 'reduction. Every file that QUOTES this measurement quotes the SAME run — the '
                . 'percentage and the reduction are two halves of one answer, and they drifted '
                . 'apart inside a single table row.');
        }

        /* AND THE ROW THE DEFECT WAS IN SAYS IT NOW, not merely somewhere in the document. */
        $package = (string) file_get_contents(base_path('docs/development/OWNER-DECISION-PACKAGE.md'));
        $rows = array_values(array_filter(
            explode("\n", $package),
            fn ($line) => str_contains($line, '`J39`-d three cleanups')
        ));

        $this->assertCount(1, $rows,
            'PREMISE: the `J39`-d decision row is still one line of the decision table. A '
            . 'whole-document search would have passed throughout the defect, because the correct '
            . 'figure was already elsewhere in the file.');
        $this->assertStringContainsString($current, $rows[0],
            'the `J39`-d row quotes the committed generator\'s largest spurious reduction. It '
            . 'quoted a rounding of the SUPERSEDED generator\'s instead — in the same sentence '
            . 'that corrects the percentage — and this assertion is scoped to the row for exactly '
            . 'that reason.');

        /* And the generator's own docblock keeps all three side by side, which is what makes
           "roughly a seventh" a statement about three runs rather than a hedge. `$stale` is
           reused from the loop above for the same reason it is assembled there. */
        $stale = '14.4' . '0';
        foreach ([$stale . '%', '16.54%', '14.68%'] as $figure) {
            $this->assertStringContainsString($figure, $source,
                'the generator names every figure that has been quoted, so a reader can see that '
                . 'only the order of magnitude is distribution-free: ' . $figure);
        }
    }

    /**
     * THE AUTHORIZATION REVIEW'S FIX 3, PINNED — THE WALLET DEBIT IS NOT COMPUTED FROM
     * `orders.final_price`, AND A DEFERRED OWNER DECISION SAID IT WAS.
     * ============================================================================================
     *
     * `RefundPolicy`'s class docblock classified the `shiping_deduct` toggle as a refund AMOUNT
     * decision — and therefore the owner's — on the premise that honouring it raises
     * `orders.final_price` *"and `final_price` is the figure `OrderEntitlementReversal::reverse()`
     * then takes back off the merchant's entitlement"*. The second half is FALSE.
     * `amountToReverse()` reads the `order_paid` **wallet transaction** amount and falls back to
     * `store_order_financials.paid_amount`; the only `final_price` in that whole file is a payload
     * field in the `Log::critical` inside its `catch`.
     *
     * WHY THIS IS WORTH A TEST RATHER THAN JUST A CORRECTION. The same client-supplied flag
     * (`$request->isTrendingChecked == 'true'`, which zeroes `delivery_price` before `J39`-c's
     * recomputation reads it) therefore moves a REVENUE and METRICS figure and not the wallet
     * debit — the benign direction. Read as originally stated, the deferral looked like it could
     * pay a merchant less than they were owed, which it cannot, and **an owner deferral resting on
     * a false premise is a decision nobody can take properly.** The deferral itself stands; only
     * its grounds change.
     *
     * KEYED ON THE AMOUNT METHOD AND NOT ON THE FILE, because the file legitimately contains the
     * string: a whole-file `assertStringNotContainsString('final_price')` would fail on the log
     * payload, which is exactly the "a census over comments/strings is satisfied by prose about
     * the thing it measures" trap CLAUDE.md records eight times — here with a log field as the
     * prose. The window is the method's own body, found by brace matching, so it cannot silently
     * stop covering the method as it grows.
     */
    public function test_premise_the_entitlement_reversal_amount_does_not_come_from_the_order_total(): void
    {
        $source = $this->sourceWithoutComments('app/Services/OrderEntitlementReversal.php');

        $body = $this->methodBodyByBraces($source, 'amountToReverse');

        $this->assertNotSame('', $body,
            'PREMISE: `OrderEntitlementReversal::amountToReverse()` must still exist and still be '
            . 'the method that decides the figure. If it was renamed or inlined, this census is '
            . 'measuring nothing and the RefundPolicy docblock it holds up has to be re-read.');

        $this->assertStringNotContainsString('final_price', $body,
            'FIX 3: the wallet debit must not be computed from `orders.final_price`. If it ever '
            . 'is, `RefundPolicy`\'s deferral of the `shiping_deduct` toggle becomes a refund '
            . 'AMOUNT decision after all — which is what that docblock wrongly claimed — and the '
            . 'toggle stops being the benign, metrics-only change it is now recorded as.');

        /* And the two figures it DOES read, so "not final_price" cannot be satisfied by reading
           nothing at all — a census that only forbids is satisfied by an empty method. */
        $this->assertStringContainsString("'order_paid'", $body,
            'the primary figure is the order_paid wallet transaction');
        $this->assertStringContainsString('paid_amount', $body,
            'and the fallback is store_order_financials.paid_amount');

        /* The claim is in RefundPolicy, so the correction has to be there to be read. */
        $policy = (string) file_get_contents(base_path('app/Services/RefundPolicy.php'));

        $this->assertStringContainsString('amountToReverse()', $policy,
            'RefundPolicy names the method whose behaviour its deferral now rests on');
        $this->assertStringNotContainsString(
            "`final_price` is the figure `OrderEntitlementReversal::reverse()` then",
            $policy,
            'and no longer states the premise this test refutes'
        );
    }

    /**
     * The newest `refund.settled` audit payload, decoded.
     *
     * Raw through `DB::table()` on purpose: `AuditLog` is one of the models `app/Models/` does NOT
     * make `Cachable`, but the read is of a row a request has just written and the point of this
     * helper is to read the DURABLE record rather than anything the service returned.
     */
    private function settledAuditPayload(): array
    {
        $row = DB::table('audit_logs')
            ->where('action', 'refund.settled')
            ->orderByDesc('id')
            ->value('new_values');

        $this->assertNotNull($row,
            'PREMISE: a `refund.settled` audit row exists. If the settlement was refused there is '
            . 'no payload to read and every assertion over it is vacuous.');

        return (array) json_decode((string) $row, true);
    }

    /**
     * A STATEMENT, BOUNDED BY ITS OWN END RATHER THAN BY A FIXED CHARACTER COUNT.
     *
     * The censuses above read `substr($code, $at, 2000)` and `substr($reversal, $at, 1200)`. The
     * review found the shape: **a fixed window silently stops covering the thing it measures as
     * that thing grows.** The assertion does not fail — it just starts reading less, so a
     * `paid_amount` key added past the cutoff would make `test_premise_no_refund_path_writes_the_paid_amount`
     * report "no writer" and pass. That is the same class of quiet decay as a stale line citation,
     * which CLAUDE.md requires be replaced by a question.
     *
     * So the window ends at the statement's own terminating `;`, and its ABSENCE FAILS rather than
     * truncating. A `;` cannot occur inside the array literal or the string arguments these
     * statements are made of, so the first one after the offset is the statement's end.
     */
    private function statementAt(string $code, int $at, string $where): string
    {
        $end = strpos($code, ';', $at);

        $this->assertNotFalse($end,
            'the statement at offset ' . $at . ' in ' . $where . ' has no terminating `;`, so '
            . 'this census cannot bound it. Read the file rather than widening a window.');

        return substr($code, $at, $end - $at + 1);
    }

    /**
     * A method's body, delimited by BRACE MATCHING rather than by a character count — same reason
     * as {@see statementAt()}, for a whole method instead of one statement. Returns `''` when the
     * method is not found, so the caller can assert the premise rather than silently measure an
     * empty string.
     */
    private function methodBodyByBraces(string $source, string $method): string
    {
        $at = strpos($source, 'function ' . $method . '(');

        if ($at === false) {
            return '';
        }

        $open = strpos($source, '{', $at);

        if ($open === false) {
            return '';
        }

        $depth = 0;
        $length = strlen($source);

        for ($i = $open; $i < $length; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;

                if ($depth === 0) {
                    return substr($source, $open, $i - $open + 1);
                }
            }
        }

        return '';
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store} */
    private function operatorWhoMayRefund(): array
    {
        [, $store] = $this->makeTenant();
        $operator = $this->makePlatformAdmin([
            'current_store' => $store->id,
            'plan_id' => $this->planWithShipping()->id,
        ]);

        $this->shippingRefundIsOffered($store);
        $this->catalogue($store);

        return [$operator, $store];
    }

    /** @return array{0: User, 1: Store} */
    private function merchantWhoMayRefund(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $merchant->current_store = $store->id;
        $merchant->plan_id = $this->planWithShipping()->id;
        $merchant->save();

        $this->shippingRefundIsOffered($store);
        $this->catalogue($store);

        return [$merchant->fresh(), $store];
    }

    /** The plan has to charge for shipping before the screen renders the shipping box at all. */
    private function planWithShipping(): Plan
    {
        $id = DB::table('plans')->insertGetId([
            'name' => 'Shipping plan ' . $this->uniqueFixtureRef(),
            'price' => 0,
            'duration' => 'Lifetime',
            /* NOT NULL and no default, both of them. */
            'themes' => json_encode(['stylique']),
            'storage_limit' => '1000',
            'shipping_method' => 'on',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Plan::findOrFail($id);
    }

    /** And the store has to have `shiping_deduct` switched on. */
    private function shippingRefundIsOffered(Store $store): void
    {
        DB::table('order_refund_settings')->insert([
            'name' => 'shiping_deduct', 'is_active' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** `show()` resolves every returned line to a `Product`, so the rows have to exist. */
    private function catalogue(Store $store): void
    {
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
    }

    /**
     * The canonical 540.00 order — 500 goods + 20 delivery + 20 tax — RECORDED AS PAID, so
     * `store_order_financials.paid_amount` is 540.00 and `J39`-b's bound is the real one.
     */
    private function paidOrder(Store $store, array $overrides = [], ?array $lines = null): Order
    {
        return $this->anOrder($store, array_merge(['payment_status' => 'Paid'], $overrides), $lines);
    }

    /** The same order with nothing collected: `paid_amount` 0.00. */
    private function unpaidOrder(Store $store, array $overrides = [], ?array $lines = null): Order
    {
        return $this->anOrder($store, array_merge(['payment_status' => 'Unpaid'], $overrides), $lines);
    }

    private function anOrder(Store $store, array $overrides, ?array $lines): Order
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'shopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'), 'store_id' => $store->id, 'status' => 1,
            'billable_id' => $store->created_by, 'billable_type' => User::class,
        ]);

        return $this->makeOrder($store, array_merge([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'customer_id' => $shopper->id,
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
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode($lines ?? [
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ], $overrides));
    }

    /** Every line, every unit — through the storefront door, so the counters are the real ones. */
    private function acceptedWholeOrderReturn(Store $store, Order $order): int
    {
        return $this->acceptedReturn($store, $order, [501, 502], [3, 2], 500);
    }

    /** One unit of Alpha, worth 100.00. */
    private function acceptedPartialReturn(Store $store, Order $order): int
    {
        return $this->acceptedReturn($store, $order, [501], [1, 0], 100);
    }

    private function acceptedReturn(Store $store, Order $order, array $ids, array $quantities, $subTotal): int
    {
        $shopper = Customer::where('id', $order->customer_id)->withoutGlobalScopes()->first();

        $this->actingAs($shopper, 'customers')
            ->post('/' . $store->slug . '/order-refund-request/' . $order->id, [
                'order_id' => $order->id, 'product_refund_id' => $ids, 'quantity' => $quantities,
                'return_price' => array_fill(0, count($quantities), 'P'),
                'product_sub_total' => $subTotal,
                'refund_reason' => 'Other', 'custom_refund_reason' => 'x',
            ])->assertStatus(302);

        $refundId = (int) DB::table('order_refunds')->where('order_id', $order->id)->max('id');

        $this->assertGreaterThan(0, $refundId, 'PREMISE: the storefront really recorded a refund');

        /* A storefront refund is born `Processing` and must be ACCEPTED before it can be settled. */
        $this->actingAs($this->operatorFor($order), 'web');

        $accepted = (new OrderRefundController())->updateRefundStatus(
            Request::create('/', 'POST', ['refund_id' => $refundId])
        );

        $this->assertSame(200, $accepted->status(),
            'PREMISE: the refund must reach `Accept`. ' . $accepted->getContent());

        return $refundId;
    }

    private function operatorFor(Order $order): User
    {
        return $this->makePlatformAdmin([
            'current_store' => $order->store_id,
            'plan_id' => $this->planWithShipping()->id,
        ]);
    }

    /** The rendered merchant screen, through the controller's own `show()`. */
    private function renderScreen(User $as, Order $order): string
    {
        $this->actingAs($as, 'web');

        $view = (new OrderRefundController())->show(Crypt::encrypt($order->id));

        $this->assertInstanceOf(\Illuminate\View\View::class, $view,
            'PREMISE: the refund screen must render at all. `show()` catches every throwable and '
            . 'redirects with "Something Went wrong.", so a broken fixture looks like a passing '
            . 'assertion everywhere else in this file.');

        return $view->render();
    }

    /**
     * EXACTLY WHAT THE PAGE'S OWN SCRIPT WOULD POST, and the reason this method exists.
     *
     * The review's finding is that the existing tests hand the handler a figure no client sends.
     * So this reads the figure the same way `refund_details.blade.php` does —
     * `$("td.refunded_amount b").text()` — and, when the shipping box is ticked, pushes it through
     * `updateFinalPrice` exactly as `$('.check-shipp').click()` does, taking the figure back out of
     * that response as the script writes it into the cell.
     */
    private function screenWouldPost(User $as, Order $order, int $refundId, bool $tickShipping): string
    {
        $html = $this->renderScreen($as, $order);

        $dom = new \DOMDocument();
        @$dom->loadHTML($html);
        $cells = (new \DOMXPath($dom))->query("//td[contains(@class,'refunded_amount')]/b");

        $this->assertSame(1, $cells->length,
            'PREMISE: the figure the script posts comes out of exactly one rendered cell. If the '
            . 'screen grew an editable input or a second cell, this method is no longer the '
            . 'client\'s shape and has to be rewritten against it.');

        $figure = trim($cells->item(0)->textContent);

        if (! $tickShipping) {
            return $figure;
        }

        /* The script's own arithmetic: the hidden input's value plus the delivered charge. */
        $delivered = (float) (Order::order_detail($order->id)['delivered_charge'] ?? 0);
        $finalPrice = (float) preg_replace('/[^0-9.]/', '', $figure) + $delivered;

        $this->actingAs($as, 'web');

        $updated = (new OrderRefundController())->updateFinalPrice(
            Request::create('/', 'POST', ['finalPrice' => $finalPrice, 'refundId' => $refundId]),
            $order->id
        );

        $body = json_decode((string) $updated->getContent(), true);

        $this->assertArrayHasKey('refund_amount', $body,
            'PREMISE: ticking the shipping box writes this value into the cell the refund button '
            . 'then reads. ' . $updated->getContent());

        /* `.html('<b class="abc">' + response.refund_amount + '</b>')`, then `.text()` of it. */
        return trim(strip_tags((string) $body['refund_amount']));
    }

    /** @return array<string, mixed> */
    private function settle(User $as, Order $order, int $refundId, string $amount, bool $tickShipping): array
    {
        return (array) json_decode(
            (string) $this->settleRaw($as, $order, $refundId, $amount, $tickShipping)->getContent(),
            true
        );
    }

    private function settleRaw(User $as, Order $order, int $refundId, string $amount, bool $tickShipping)
    {
        $this->actingAs($as, 'web');

        return (new OrderRefundController())->RefundAmonut(
            Request::create('/', 'POST', [
                'refundId' => $refundId,
                'refund_amount' => $amount,
                'isTrendingChecked' => $tickShipping ? 'true' : 'false',
            ]),
            $order->id
        );
    }

    /** @return array<int, string> every PHP file under `app/`, relative to the base path. */
    private function phpFilesUnderApp(): array
    {
        $found = [];

        $walker = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($walker as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $found[] = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');
            }
        }

        sort($found);

        return $found;
    }

    /** RAW: `store_order_financials` is read through the query builder everywhere it is read. */
    private function paidAmountOf(Order $order): float
    {
        return (float) DB::table('store_order_financials')
            ->where('order_id', $order->id)
            ->value('paid_amount');
    }


    /**
     * `GAP-1111` — THE ONE REAL SHAPE THAT IS STILL SHORT, AND IT IS SHORT FOR A DIFFERENT REASON
     * THAN `GAP-398`(B) RECORDED.
     * ============================================================================================
     *
     * The correction above establishes that both doors QUALIFY: `whole_order_returned` is true and
     * the shipping and tax arms are computed. That is the whole of `GAP-398`(B), and it is closed.
     *
     * It is not the whole of the money. Measured 2026-12-03 on the same canonical order, the line
     * door with **no `store_order_financials` row**:
     *
     *     whole_order_returned  true          goods 500.00   shipping 20.00   tax 20.00
     *     basis                 amount_actually_paid          (the CLAMP, not the components)
     *     bound                 orders.final_price_no_financial_row    bound_amount 40.00
     *     limit                 40.00         paid_ceiling_applied true
     *     settling a posted 540 -> amount 40.00, capped true, tax_added 0.00
     *
     * So the arms are PAID and then clamped away: the `J39`-b bound's no-row arm has only
     * `orders.final_price` to read, and the line door has written it DOWN to what is still owed.
     * **A 500.00 shortfall, and it is `GAP-1111`, which is with the owner** — the question there
     * being whether a `Paid` order with no ledger row may be bounded by the RECONSTRUCTED total
     * instead, and how a COD order collected AFTER the return is then to be told apart. Raising
     * the bound pays out more, so it is not an engineering call, and this case therefore pins the
     * CURRENT figure. **Do not resync it.** If it moves, the owner has ruled and the ruling is the
     * thing to cite.
     *
     * Note what is NOT wrong here: nothing exceeds the bound, `capped` is honest, and `tax_added`
     * is 0.00 rather than a figure the payout does not contain.
     */
    public function test_the_line_doors_whole_order_return_is_still_clamped_with_no_ledger_row(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);

        foreach ([501, 502] as $productId) {
            $returned = Order::product_return([
                'product_id' => $productId, 'variant_id' => 0, 'order_id' => $order->id,
            ]);
            $this->assertSame('success', (string) ($returned['status'] ?? ''),
                'PREMISE: the real door accepted the line. ' . json_encode($returned));
        }

        DB::table('store_order_financials')->where('order_id', $order->id)->delete();

        $this->assertSame(0, DB::table('store_order_financials')->where('order_id', $order->id)->count(),
            'PREMISE: this is the historical no-ledger-row population');
        $this->assertSame(
            40.0,
            (float) DB::table('orders')->where('id', $order->id)->value('final_price'),
            'PREMISE: and the door has written the recorded total DOWN, which is the only figure '
            . 'the no-row arm of the bound has to read'
        );

        $service = app(RefundIntegrityService::class);
        $entitlement = $service->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        /* The QUALIFICATION is fine — this is what separates GAP-1111 from GAP-398(B). */
        $this->assertTrue((bool) $entitlement['whole_order_returned'],
            'it IS a whole-order return even here, so the GAP-398(B) mechanism is not what is '
            . 'short: the arms below are computed, not withheld');
        $this->assertSame(20.0, (float) $entitlement['shipping'], 'the shipping arm is computed');
        $this->assertSame(20.0, (float) $entitlement['tax'], 'and so is the tax arm');
        $this->assertSame(
            RefundIntegrityService::BASIS_AMOUNT_PAID,
            (string) $entitlement['basis'],
            'and the basis then names the CLAMP rather than the three components, which is the '
            . 'honest half: the ceiling really is the bound here, not the arms'
        );

        /* THE BOUND is what clamps it, and that is the open owner question. */
        $this->assertSame(40.0, (float) $entitlement['limit'],
            'GAP-1111: the no-row arm of the J39-b bound reads the written-down total, so a '
            . 'customer who returned every unit of a 540.00 order is entitled to 40.00. This is '
            . 'WITH THE OWNER. Do not resync this figure — if it has moved, cite the ruling.');
        $this->assertSame('orders.final_price_no_financial_row', (string) $entitlement['bound'],
            'and the bound NAMES the arm, so the reason is reconstructible from the audit record');
        $this->assertTrue((bool) $entitlement['paid_ceiling_applied'],
            'and the clamp is declared rather than silent');

        $settled = $service->settlementAmount(540.0, $entitlement);

        $this->assertSame(40.0, (float) $settled['amount'], 'the payout is the clamp');
        $this->assertTrue((bool) $settled['capped'], 'and it is reported as capped');
        $this->assertSame(0.0, (float) $settled['tax_added'],
            'and NO tax is claimed to have been added, because none was: a `tax_added` the payout '
            . 'does not contain would be a false financial record, which is the half of this that '
            . 'is already right');
    }

    /**
     * AND THE SECOND DOOR IS NOT IN `GAP-1111`'s POPULATION AT ALL, which that row does not say.
     *
     * `order_refund_request()` zeroes the LINES and leaves `orders.final_price` alone, so the
     * no-row arm reads an intact 540.00 and the ceiling is the whole charge. Measured 2026-12-03:
     * limit 540.00, bound `orders.final_price_no_financial_row`, `paid_ceiling_applied` FALSE.
     *
     * So the 500.00 shortfall is a consequence of the LINE door writing the total down, not of the
     * missing ledger row by itself — which is worth knowing before anyone sizes the population.
     */
    public function test_the_request_door_is_not_clamped_by_a_missing_ledger_row(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);

        $this->acceptedWholeOrderReturn($store, $order);

        DB::table('store_order_financials')->where('order_id', $order->id)->delete();

        $this->assertSame(
            540.0,
            (float) DB::table('orders')->where('id', $order->id)->value('final_price'),
            'PREMISE: this door leaves the recorded total alone — that is the whole difference'
        );

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertTrue((bool) $entitlement['whole_order_returned']);
        $this->assertSame('orders.final_price_no_financial_row', (string) $entitlement['bound'],
            'PREMISE: it IS on the no-row arm, so this is the same arm GAP-1111 is about');
        $this->assertSame(540.0, (float) $entitlement['limit'],
            'and the arm is harmless here, because the figure it reads was never written down');
        $this->assertFalse((bool) $entitlement['paid_ceiling_applied'],
            'so no clamp is applied at all');
        $this->assertSame(20.0, (float) $entitlement['tax'], 'and the tax is payable in full');
    }
}
