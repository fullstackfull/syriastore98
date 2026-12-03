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
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-1104` / `GAP-1105` — THE ORDER'S OWN FIGURES, READ THE SAME WAY BY EVERY PATH THAT READS
 * THEM.
 * =================================================================================================
 *
 * TWO DEFECTS, ONE SHAPE: a figure the engine reconstructs disagreed with the figure the engine
 * computes from, and the disagreement reached a payout. Both were found by the independent
 * financial review of the `I6`/`J1` refund change.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * `GAP-1104` — A **NEGATIVE** EXCESS WAS READ AS *"THE TAX WAS CHARGED ON TOP"*
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `howTheTaxWasCharged()` decides whether `orders.tax_price` is already inside the line prices,
 * and `settlementAmount()` adds the recorded tax to a whole-order payout **only** when the answer
 * is `CHARGE_TAX_ON_TOP`. The arithmetic the constants' docblock states is
 *
 *     exclusive:  final_price = lines − coupon + shipping + tax     → excess = coupon
 *     inclusive:  final_price = lines − coupon + shipping           → excess = coupon + tax
 *
 * with `excess := cents(goods + shipping + tax) − cents(order_total)`. Those are the only two
 * answers the arithmetic supports, and everything else is `CHARGE_NOT_DECOMPOSABLE` — *"the
 * reachable cause is a prior settled refund having written `final_price` down"*, in that arm's own
 * words. **But a shortcut above them answered `CHARGE_TAX_ON_TOP` for any `excess <= 0`**, on the
 * reasoning *"the components do not exceed the charge, so there is nothing to explain"*. That
 * reasoning covers the arm's own anticipated direction and misses the opposite one: a recorded
 * total that is too LARGE, where the components are far below the charge and the decomposition
 * says nothing at all.
 *
 * MEASURED at the parent commit, inclusive-tax guest shape charged 520.00, whole order back
 * through the line-return door, two refunds of 500.00 posted:
 *
 *     refund #1   reconstruction 520.00   shape tax_already_inside_the_lines   settled 500.00
 *                 (the tax correctly withheld)
 *                 — and then `RefundAmonut()`'s settled branch rewrote `orders.final_price` to
 *                   520.00, because `$lineTotal` sums the FLAGGED lines, which the line-return
 *                   door leaves at full value
 *     refund #2   reconstruction **1020.00** against a true 520.00
 *                 excess = cents(540) − cents(1020) < 0 → shape flips to
 *                 **tax_charged_on_top_of_the_lines** → settled **520.00** on a posted 500.00,
 *                 with the merchant told *"the tax recorded on this order was added"*
 *
 * Right number 500.00. `settlementAmount()`'s own docblock says `min(..., $ceiling)` makes exactly
 * this unreachable.
 *
 * TWO DEFENCES NOW, AND BOTH ARE KEPT DELIBERATELY. The shape arm is corrected here, and
 * `GAP-1103`'s cumulative bound would independently hold refund #2 to the 20.00 remaining. A money
 * path with one defence is a money path with none the day that defence is edited.
 *
 * **THE `final_price` REWRITE ITSELF IS NOT FIXED HERE, AND THAT IS A DISPOSITION RATHER THAN AN
 * OMISSION.** `$lineTotal` summing flagged lines contradicts the invariant
 * `Order::originalRecordedTotalFor()` depends on — *"`final_price` is what is still owed; flagged
 * lines have been taken off"* — so the rewrite is the root of the overstatement. Changing it moves
 * `orders.final_price`, which `RefundPolicy`'s docblock measures as the revenue figure read by
 * `GrossMerchandiseValue`, `PlatformAnalyticsFigures`, `Customer::total_spend()`,
 * `TopSellersByRevenue`, `OrderExport`, `CodCollectionService` and `ReportController`. That is a
 * recorded-revenue change and it is the owner's; it is `GAP-1106`, and the case below PINS the
 * present rewrite so the decision cannot be made by a quiet edit.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * `GAP-1105` — TWO COPIES OF ONE FORMULA COERCED THE SAME BYTES DIFFERENTLY
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `Order::returnedAmountOf()` and the live summation in `Order::performProductReturn()` both read
 * `(float) ($line['final_price'] ?? 0)`; `refundEntitlementLimit()`'s goods arm requires
 * `is_numeric()`. MEASURED with `final_price = "300abc"` on a two-line order whose other line is
 * 200.00, both flagged returned:
 *
 *     reconstruction (the cast)   540.00   — it read 300
 *     goods (is_numeric)          200.00   — it read nothing
 *
 * So the ceiling's components and the total they are compared against were built from different
 * readings of one line, and the shipping and the tax were granted on an order whose returned goods
 * are partly unreadable. **FIXED IN THE WRITER'S TWO COPIES, NOT BY TEACHING THE CEILING TO CAST**:
 * a cast that invents 300.00 out of `"300abc"` is money from nowhere, and the conservative reading
 * is already the ceiling's. `"1e6"` is NOT this defect — `is_numeric('1e6')` is true and both
 * paths read 1,000,000 — and the case below says so, because a finding withdrawn silently is worse
 * than one that was never raised.
 *
 * **SQLITE FIGURES, AND THE REAL-ENGINE HALF IS ELSEWHERE.** MySQL with `'strict' => false`
 * coerces such a write to a number on the way in, so `"300abc"` may not survive a production
 * insert at all; `tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php` carries
 * that measurement, and no MySQL is reachable in this container.
 */
class RefundReconstructionConsistencyTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /*
    |--------------------------------------------------------------------------
    | §A — GAP-1104, the charge shape
    |--------------------------------------------------------------------------
    */

    /**
     * PREMISE: the two decomposable shapes still read as they did, so the fix below is a narrowing
     * of one arm and not a change of the decision.
     */
    public function test_premise_the_two_decomposable_shapes_are_unchanged(): void
    {
        [, $store] = $this->tenant();

        /* EXCLUSIVE, no coupon: 500 + 20 + 20 = 540 = the charge. Excess exactly 0. */
        $exclusive = $this->returnedOrder($store, reconstructsTo: 540);
        $this->assertSame(
            RefundIntegrityService::CHARGE_TAX_ON_TOP,
            (string) $this->entitlementFor($exclusive)['charge_shape'],
            'an order whose components exactly equal its charge records the tax on top, and that '
            . 'is the arm the payout completion fires on'
        );

        /* INCLUSIVE guest shape: the charge is 520 and the 20 of tax is inside the lines. */
        $inclusive = $this->returnedOrder($store, reconstructsTo: 520);
        $this->assertSame(
            RefundIntegrityService::CHARGE_TAX_INSIDE_THE_LINES,
            (string) $this->entitlementFor($inclusive)['charge_shape'],
            'excess = coupon + tax, so the tax is already in the goods and must not be added again'
        );
    }

    /** THE DEFECT: components far BELOW the recorded charge are not "the tax on top". */
    public function test_a_recorded_total_above_the_components_does_not_decompose(): void
    {
        [, $store] = $this->tenant();

        /* A reconstructed charge of 1020.00 against components of 540.00: excess is -480.00. This
           is the figure the live chain produces -- an inclusive order charged 520.00 whose stored
           total a prior settlement rewrote back up to 520.00 while the lines stay flagged. */
        $order = $this->returnedOrder($store, reconstructsTo: 1020);
        $entitlement = $this->entitlementFor($order);

        $this->assertSame(1020.0, (float) $entitlement['order_total'],
            'PREMISE: the recorded total really is above the components');
        $this->assertSame(
            RefundIntegrityService::CHARGE_NOT_DECOMPOSABLE,
            (string) $entitlement['charge_shape'],
            'GAP-1104: a negative excess matches NEITHER of the two expressions this platform '
            . 'knows how to charge tax with, so the conservative arm is the honest answer. '
            . 'tax_charged_on_top_of_the_lines here is what adds the recorded tax to the payout.'
        );
    }

    /**
     * AND THE PAYOUT FOLLOWS — driven end to end through the shape that produced it.
     *
     * Two settled refunds on one order, which needs the engine property rather than a shipped door
     * (see `RefundCumulativeCapTest`'s premise case for the single-writer guard).
     */
    public function test_a_second_refund_on_an_inclusive_order_is_not_handed_the_tax_on_top(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store, finalPrice: 520, paid: 520);
        $this->returnEveryLine($order);

        $first = $this->acceptedRefund($store, $order);
        $settledFirst = $this->settle($operator, $order->fresh(), $first, '500');

        $this->assertSame(500.0, (float) ($settledFirst['amount'] ?? 0),
            'PREMISE: the tax is inside the lines, so the first refund returns the goods and no '
            . 'more. Response: ' . json_encode($settledFirst));
        $this->assertStringNotContainsString('tax', (string) ($settledFirst['message'] ?? ''),
            'PREMISE: and the merchant is not told a tax was added — the response carries the '
            . 'sentence, not the figure');

        /*
         * `GAP-1106` -- THE PRESENT `final_price` REWRITE IS PINNED HERE, NOT FIXED.
         *
         * The settled branch recomputes `orders.final_price` from `$lineTotal`, which sums the
         * flagged lines at full value, so the total goes back UP to the charge and the
         * reconstruction then adds the flagged lines again. That is the root of the
         * overstatement; changing it moves a recorded REVENUE figure and is an owner decision.
         * If this assertion fails, somebody has changed it: read GAP-1106's row first.
         */
        $this->assertSame(520.0, (float) DB::table('orders')->where('id', $order->id)->value('final_price'),
            'GAP-1106, PINNED: the settled branch rewrites the order total from every line '
            . 'including the returned ones. This is the cause of the 1020.00 reconstruction and '
            . 'it is deliberately left standing — it is a revenue figure and the owner\'s call.');
        $this->assertSame(1020.0, Order::originalRecordedTotalFor(
            DB::table('orders')->where('id', $order->id)->first()
        ), 'GAP-1106, PINNED: and so the reconstruction overstates by the flagged lines, once.');

        $second = $this->acceptedRefund($store, $order);
        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(
            RefundIntegrityService::CHARGE_NOT_DECOMPOSABLE,
            (string) $entitlement['charge_shape'],
            'GAP-1104: the overstated total does not decompose, so the tax completion may not fire'
        );
        $this->assertSame(20.0, (float) $entitlement['limit'],
            'GAP-1103, the second defence: 520.00 arrived and 500.00 has gone back, so 20.00 '
            . 'remains. Both defences are asserted because one defence is none.');

        $response = $this->settleRaw($operator, $order->fresh(), $second, '500');
        $settledSecond = (array) json_decode((string) $response->getContent(), true);

        $this->assertSame(20.0, (float) ($settledSecond['amount'] ?? 0),
            'and 20.00 is paid, not 520.00. Response: ' . $response->getContent());
        $this->assertStringNotContainsString('tax', (string) ($settledSecond['message'] ?? ''),
            'with no tax added on top — "the tax recorded on this order was added, so a full '
            . 'refund returns the tax the customer paid" was the sentence a merchant was shown '
            . 'over the second payout, and it was false');
        $this->assertSame(
            520.0,
            (float) DB::table('order_refunds')->where('order_id', $order->id)->sum('refund_amount'),
            'THE PROPERTY: the order\'s refunds total exactly what the customer was charged, once'
        );
    }

    /**
     * `J400` / `GAP-1106` — THE TWO RETURN DOORS WRITE A FULLY REFUNDED ORDER'S TOTAL 500.00 APART,
     * AND THE `J39-c` INVARIANT WAS ASSERTED ON ONE OF THEM.
     * =============================================================================================
     *
     * THE MISSING ASSERTION, AND IT IS THE REASON THE DIVERGENCE SURVIVED. `J39-c`'s own comment
     * states the intended figure in terms — *"a fully refunded order's total is its delivery charge
     * minus its coupon"* — and `RefundSettlementCarriesTheTaxTest::
     * test_the_shipping_half_of_the_residual_is_left_exactly_as_it_was` asserts **20.00** for the
     * canonical order. That case drives the STOREFRONT REQUEST door, which scales a line's
     * `final_price` down and banks `refunded_value`, so a full refund leaves the lines at 0.00 and
     * the recompute lands on 20.00 by itself.
     *
     * `Order::performProductReturn()` — the LINE-RETURN door — stamps `return: 1` and leaves `qty`
     * and `final_price` exactly as they were, and `RefundAmonut()`'s settled branch sums every line
     * with no `return` check. `RefundCumulativeCapTest` drives that door in five cases and asserts
     * `delivery_price`, `limit`, `already_refunded`, `bound` and the refund sums — never
     * `orders.final_price`. So the one invariant that distinguishes the two doors was asserted on
     * the door that satisfies it.
     *
     * MEASURED 2026-12-02 on the canonical 500 goods / 20 shipping / 20 tax order, `final_price`
     * 540.00, every line back through the line-return door, 540.00 settled:
     *
     *     orders.final_price     **520.00**   (J39-c's stated figure: 20.00)
     *     orders.product_price   **500.00**   (the request door writes 0.00)
     *     originalRecordedTotalFor()  **1020.00** against a true 540.00
     *
     * The platform has refunded 540.00 of this order and raised its recorded total by 480.00.
     *
     * **PINNED, NOT FIXED, AND THE REASON IS `GAP-1106`'S OWN DISPOSITION.** `orders.final_price`
     * is a recorded revenue figure — `CodCollectionService`'s driver cash among its readers — and
     * changing what a settled refund writes there changes recorded revenue on a live population,
     * which is reserved to the owner. The 520.00-versus-20.00 pair, the options and their
     * consequences are written up for the owner in
     * `docs/development/phase-4/PHASE-04-J400-SETTLED-RECOMPUTE-DOOR-DIVERGENCE.md`.
     *
     * The existing `GAP-1106` pin above covers an INCLUSIVE-tax order charged 520.00. This one is
     * the canonical exclusive-tax order, which is the fixture every other figure in this family is
     * quoted on, and it adds `product_price` — the half no case asserted at all. If either fails,
     * read `J400` before changing it: a green test here and a green 20.00 in
     * `RefundSettlementCarriesTheTaxTest` are the two halves of the question.
     */
    public function test_the_line_return_door_records_the_full_charge_as_the_settled_total(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store, finalPrice: 540, paid: 540);
        $this->returnEveryLine($order);

        $this->assertSame(
            40.0,
            (float) DB::table('orders')->where('id', $order->id)->value('final_price'),
            'PREMISE: the line-return door wrote the total DOWN by what came back, so what is '
            . 'stored before the settlement is the amount still owed'
        );

        $settled = $this->settle($operator, $order->fresh(), $this->acceptedRefund($store, $order), '540');

        $this->assertSame(540.0, (float) ($settled['amount'] ?? 0),
            'PREMISE: the whole 540.00 is paid out. Response: ' . json_encode($settled));

        $row = DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame(520.0, (float) $row->final_price,
            'J400 / GAP-1106, PINNED: the settled branch sums the FLAGGED lines at full value, so '
            . 'the order the platform has just refunded 540.00 of records 520.00 of revenue where '
            . 'J39-c\'s own comment states 20.00 — and the request door produces exactly that '
            . '20.00. If this reads 20.00, somebody has taken option 2 of J400: that moves a '
            . 'recorded revenue figure and CodCollectionService\'s driver cash with it, so read '
            . 'the owner question first.');
        $this->assertSame(500.0, (float) $row->product_price,
            'and the goods half of the same rewrite: 500.00 of product revenue on an order with '
            . 'no goods left. The request door writes 0.00.');
        $this->assertSame(1020.0, Order::originalRecordedTotalFor($row),
            'and the reconstruction then adds the flagged lines a second time — the figure '
            . 'GAP-1104\'s docblock measured and hardened the charge-shape question against '
            . 'rather than fixing the writer');
    }

    /**
     * `J400` — THE SAME DOOR WITH THE SHIPPING BOX **TICKED**, WHICH IS WHERE THE REVIEW'S 500.00
     * CAME FROM. Re-measured 2026-12-03.
     * =============================================================================================
     *
     * **A FIGURE WITHOUT ITS REQUEST SHAPE IS NOT A MEASUREMENT.** `J400`'s record quoted
     * `orders.final_price` **520.00** on the line-return door without saying that the merchant's
     * *"Refund Shipping Amount"* box was UNTICKED — and a later independent financial review
     * measured the same door at **500.00** and reported the record as stale, attributing the 20.00
     * to *"`J39-c` removed exactly the 20.00 tax"*.
     *
     * NEITHER FIGURE SUPERSEDES THE OTHER AND THE STATED CAUSE IS WRONG. Measured on one fixture,
     * both tick states, 540.00 settled:
     *
     *     isTrendingChecked   final_price   product_price   delivery_price   originalRecordedTotalFor()
     *     false (unticked)      520.00         500.00           20.00              1020.00
     *     true  (ticked)        500.00         500.00            0.00              1000.00
     *
     * The 20.00 between them is the **delivery charge**, which `RefundAmonut()` zeroes on a ticked
     * refund before the recompute reads it. `J39-c`'s removal of the tax is already in BOTH
     * readings — the pre-`J39-c` unticked figure was 540.00 — so "the tax" cannot be the
     * difference. Correcting the record from 520.00 to 500.00 would have made it wrong and
     * reddened the green pin above.
     *
     * SO THIS PINS THE OTHER STATE rather than resyncing a number: `J400`'s divergence is about
     * the GOODS the recompute sums (500.00, unchanged in both rows and the whole of the question
     * the owner approved excluding), and the delivery charge moves independently with a flag the
     * merchant sets. With both pinned, neither figure can be quoted at the other's request shape.
     *
     * `J400` WAS APPROVED ON 2026-12-03 — *"Exclude the appropriately flagged returned/refunded
     * lines from the erroneous recomputation"*, under a mandatory independent financial review. Both
     * rows move to `delivery_price` alone when that lands (20.00 unticked, 0.00 ticked); these pins
     * are what will say so, and the one above names the owner question in its message.
     */
    public function test_ticking_the_shipping_box_takes_the_delivery_charge_off_the_same_settled_total(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store, finalPrice: 540, paid: 540);
        $this->returnEveryLine($order);

        $this->assertSame(
            40.0,
            (float) DB::table('orders')->where('id', $order->id)->value('final_price'),
            'PREMISE: the same starting state as the unticked case — the line-return door wrote '
            . 'the total down by what came back'
        );

        $settled = $this->settle(
            $operator, $order->fresh(), $this->acceptedRefund($store, $order), '540', true
        );

        $this->assertSame(540.0, (float) ($settled['amount'] ?? 0),
            'PREMISE: the SAME payout as the unticked case, so the two differ only in the flag. '
            . 'Response: ' . json_encode($settled));

        $row = DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame(0.0, (float) $row->delivery_price,
            'PREMISE AND THE CAUSE: ticking the box zeroes the delivery charge before the '
            . 'recompute reads it. That — not the tax — is the 20.00 between 520.00 and 500.00.');
        $this->assertSame(500.0, (float) $row->final_price,
            'J400: THE REVIEW\'S 500.00, and it is the TICKED request. The record\'s 520.00 is the '
            . 'unticked one and both are correct; if you came here to resync one to the other, '
            . 'read PHASE-04-J400-SETTLED-RECOMPUTE-DOOR-DIVERGENCE.md first.');
        $this->assertSame(500.0, (float) $row->product_price,
            'and the GOODS half is identical in both tick states — which is why J400 is about the '
            . 'flagged-line sum and not about the delivery charge');
        $this->assertSame(1000.0, Order::originalRecordedTotalFor($row),
            'and the reconstruction adds the flagged lines a second time here too, 20.00 lower '
            . 'than the unticked 1020.00 for the same reason');
    }

    /**
     * `J400` — THE OTHER DOOR, SIDE BY SIDE, SO THE DIVERGENCE IS ONE ASSERTION RATHER THAN TWO
     * FILES.
     *
     * The same economic event — every unit of the canonical order returned and 540.00 refunded —
     * through the storefront request door's line shape. `RefundSettlementCarriesTheTaxTest` asserts
     * the 20.00 through the real HTTP door; this reproduces its LINE SHAPE directly so that both
     * figures are measured by one method on one fixture, which is what makes the 500.00 gap a fact
     * rather than an inference across two test files.
     */
    public function test_the_request_doors_line_shape_records_the_figure_j39c_states(): void
    {
        [$operator, $store] = $this->tenant();

        /* The request door's shape: `final_price` scaled DOWN to 0.00, the refunded part banked. */
        $order = $this->canonicalOrder($store, finalPrice: 540, paid: 540, lines: [
            ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 0, 'final_price' => 0, 'refunded_qty' => 3, 'refunded_value' => 300],
            ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 0, 'final_price' => 0, 'refunded_qty' => 2, 'refunded_value' => 200],
        ]);

        $entitlement = $this->entitlementFor($order);

        $this->assertTrue((bool) $entitlement['whole_order_returned'],
            'PREMISE: the counters say every unit came back, so this is the same event as the case '
            . 'above');
        $this->assertSame(540.0, (float) $entitlement['limit'], 'PREMISE: and the same ceiling');

        $settled = $this->settle($operator, $order->fresh(), $this->acceptedRefund($store, $order), '540');

        $this->assertSame(540.0, (float) ($settled['amount'] ?? 0),
            'PREMISE: and the same payout. Response: ' . json_encode($settled));

        $row = DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame(20.0, (float) $row->final_price,
            'J400: THE SAME EVENT, 500.00 APART. This door leaves the delivery charge and nothing '
            . 'else, which is exactly what J39-c\'s comment states — and the line-return door '
            . 'records 520.00. Only one of the two can be the figure the owner wants.');
        $this->assertSame(0.0, (float) $row->product_price,
            'and 0.00 of product revenue on an order with no goods left');
    }

    /*
    |--------------------------------------------------------------------------
    | §B — GAP-1105, one coercion
    |--------------------------------------------------------------------------
    */

    /** THE DEFECT: an unreadable line value is read as 0.00 by the ceiling and as 300 by the cast. */
    public function test_an_unreadable_line_value_is_read_the_same_way_by_both_paths(): void
    {
        [, $store] = $this->tenant();

        $order = $this->canonicalOrder($store, finalPrice: 40, paid: 540, lines: [
            ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => '300abc', 'return' => 1],
            ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200, 'return' => 1],
        ]);

        $row = DB::table('orders')->where('id', $order->id)->first();
        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit($row);

        $this->assertSame(200.0, (float) $entitlement['goods'],
            'PREMISE: the ceiling\'s goods arm requires is_numeric, so "300abc" contributes '
            . 'nothing. That reading is the conservative one and it is kept.');
        $this->assertSame(240.0, Order::originalRecordedTotalFor($row),
            'GAP-1105: the reconstruction must read the SAME line the same way — 40.00 stored '
            . 'plus the 200.00 it can read. 540.00 here is the bare cast inventing 300.00 out of '
            . '"300abc", which is money from nowhere and disagrees with the goods arm it is '
            . 'compared against.');
        $this->assertSame(240.0, (float) $entitlement['order_total'],
            'and the total the components are decomposed against is that same figure');
    }

    /**
     * AND SCIENTIFIC NOTATION IS **NOT** THIS DEFECT — a withdrawal, stated rather than dropped.
     *
     * `is_numeric('1e6')` is true and `(float) '1e6'` is 1000000.0, so BOTH paths read the same
     * number. The magnitude is held by the bound, which is the designed control. A reader who
     * believed `is_numeric()` filtered it would be wrong in the direction that matters.
     */
    public function test_scientific_notation_is_read_identically_by_both_paths_and_is_bounded(): void
    {
        [, $store] = $this->tenant();

        $order = $this->canonicalOrder($store, finalPrice: 40, paid: 540, lines: [
            ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => '1e6', 'return' => 1],
            ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200, 'return' => 1],
        ]);

        $row = DB::table('orders')->where('id', $order->id)->first();
        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit($row);

        $this->assertTrue(is_numeric('1e6'),
            'the premise of the withdrawal: PHP reads scientific notation as numeric, so no '
            . 'is_numeric guard excludes it');
        $this->assertSame(1000200.0, (float) $entitlement['goods'],
            'both paths read 1,000,000 — there is no disagreement to fix here');
        $this->assertSame(1000240.0, Order::originalRecordedTotalFor($row),
            'and the reconstruction agrees with it');
        $this->assertSame(540.0, (float) $entitlement['limit'],
            'WHAT ACTUALLY HOLDS IT is the bound: store_order_financials.paid_amount. That is the '
            . 'designed control and it is working.');
    }

    /** THE CLAMP IS IN BOTH COPIES OF THE FORMULA, which is the rule this file inherits. */
    public function test_the_numeric_guard_is_in_both_copies_of_the_formula(): void
    {
        $source = $this->sourceWithoutComments('app/Models/Order.php');

        $this->assertStringNotContainsString(
            "\$returned += (float) (\$line['final_price'] ?? 0);",
            $source,
            'GAP-1105: returnedAmountOf() must not cast an unreadable line value. The two copies '
            . 'of this formula are pinned against each other by SecondReturnTotalTest, so a guard '
            . 'in one and not the other makes a refund ceiling and a return total disagree about '
            . 'one order.'
        );
        $this->assertStringNotContainsString(
            "\$return_price += (float) (\$product['final_price'] ?? 0);",
            $source,
            'and neither may the live summation in performProductReturn(), for the same reason '
            . 'and in the same words its own docblock already gives: "`?? 0` IS NOT A CHOICE MADE '
            . 'HERE -- IT IS THE SIBLING\'S ANSWER."'
        );
        $this->assertSame(
            2,
            preg_match_all('/is_numeric\(\s*\$(?:line|product)\[\'final_price\'\]\s*\)/', $source),
            'exactly two copies, both guarded. A third would be a third reading of one column.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store} */
    private function tenant(): array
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

    /** @param  array<int, array<string, mixed>>|null  $lines */
    private function canonicalOrder(Store $store, float $finalPrice, float $paid, ?array $lines = null): Order
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'shopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'), 'store_id' => $store->id, 'status' => 1,
            'billable_id' => $store->created_by, 'billable_type' => User::class,
        ]);

        $order = $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'customer_id' => $shopper->id, 'is_guest' => 0, 'delivered_status' => 1,
            'payment_type' => 'cod', 'payment_status' => 'Paid',
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => $finalPrice,
            'product_json' => json_encode($lines ?? [
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ]);

        DB::table('store_order_financials')->where('order_id', $order->id)->update(['paid_amount' => $paid]);

        return $order;
    }

    /**
     * An order whose every line is FLAGGED returned, with a chosen recorded total.
     *
     * The flag is written directly rather than through `product_return()`, because that door also
     * writes the total DOWN and the recorded total is exactly what these cases vary.
     */
    private function returnedOrder(Store $store, float $reconstructsTo): Order
    {
        /* `originalRecordedTotalFor()` = the STORED total plus the flagged lines, so the stored
           figure is the reconstruction target less the 500.00 of flagged lines. Writing the stored
           figure directly instead would make every case here measure a different quantity from
           the one the live chain produces. */
        return $this->canonicalOrder($store, finalPrice: $reconstructsTo - 500, paid: 540, lines: [
            ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300, 'return' => 1],
            ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200, 'return' => 1],
        ]);
    }

    /** @return array<string, mixed> */
    private function entitlementFor(Order $order): array
    {
        return app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );
    }

    private function returnEveryLine(Order $order): void
    {
        foreach ([501, 502] as $productId) {
            $this->assertSame('success', Order::product_return([
                'product_id' => $productId, 'variant_id' => 0, 'order_id' => $order->id,
            ])['status'], 'PREMISE: the line-return door must accept both lines');
        }
    }

    private function acceptedRefund(Store $store, Order $order): int
    {
        return (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id, 'refund_status' => 'Accept', 'refund_reason' => 'Other',
            'custom_refund_reason' => 'x',
            'product_refund_id' => json_encode([
                ['product_refund_id' => 501, 'return_price' => 'P', 'quantity' => 3],
                ['product_refund_id' => 502, 'return_price' => 'P', 'quantity' => 2],
            ]),
            'product_refund_price' => 500, 'refund_amount' => 0, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function settle(User $as, Order $order, int $refundId, string $amount, bool $tickShipping = false): array
    {
        $response = $this->settleRaw($as, $order, $refundId, $amount, $tickShipping);

        $this->assertSame(200, $response->status(),
            'PREMISE: the settlement door must have been reached. Response: ' . $response->getContent());

        return (array) json_decode((string) $response->getContent(), true);
    }

    /**
     * `$tickShipping` DEFAULTS TO THE SHAPE EVERY CASE HERE ALREADY DROVE — the box unticked — so
     * adding it changes no existing measurement. It is a parameter at all because `J400`'s record
     * quoted a figure WITHOUT saying which tick state produced it, and a later review read the same
     * door as 20.00 lower for that reason; the two states are now driven side by side.
     */
    private function settleRaw(User $as, Order $order, int $refundId, string $amount, bool $tickShipping = false)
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
}
