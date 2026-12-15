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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-294` / `J7` -- AN ORDER WITH NO RECORDED TOTAL BUT AUTHORITATIVE PAYMENT EVIDENCE WAS
 * REFUSED AT ZERO BY ONE ARM OF THE CEILING AND PAID BY THE OTHER.
 * =================================================================================================
 *
 * THE OWNER'S RULING, `J7`, 2026-12-02, verbatim: *"A missing `final_price` is **unknown, not zero
 * and not an unlimited refund entitlement**. Do not automatically settle an amount that cannot be
 * justified by authoritative payment evidence. **Obtain the required production aggregate through
 * an authorized operator.**"*
 *
 * SO THE RULING HAS THREE CLAUSES AND THE SHIPPED CODE SATISFIED TWO. A NULL total is not treated
 * as an unlimited entitlement (`Order::originalRecordedTotalFor()` reconstructs nothing for a
 * non-numeric total, and `GAP-317` refused the `NOT NULL DEFAULT 0` migration), and the refusal
 * names the cause rather than blaming the merchant's figure (`GAP-316`). The clause that was NOT
 * satisfied is **"not zero"**: an order whose total is absent was capped at 0.00 even where the
 * platform held the authoritative payment figure the ruling's own second sentence names.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * THE MEASUREMENT THAT CHOSE THE FIX, taken on `4b448d561` through the real door before anything
 * was changed. Six shapes, one request of 500.00 each, `pos` order, 500 goods / 20 shipping /
 * 20 tax:
 *
 *     shape                                              limit    basis                      HTTP
 *     A  NULL total, line counters, ledger paid 540.00   520.00   returned_goods_and_shipping  200
 *     B  NULL total, line counters, ledger paid   0.00     0.00   no_recorded_amount...        422
 *     C  NULL total, line counters, NO ledger row         0.00   no_recorded_amount...         422
 *     D  NULL total, NO counters,   ledger paid 540.00     0.00   order_total                  422
 *     E  total 540, line counters,  ledger paid 540.00   540.00   returned_goods_shipping_tax  200
 *     F  total 540, NO counters,    ledger paid 540.00   540.00   order_total                  200
 *
 * **A AND D CARRY IDENTICAL PAYMENT EVIDENCE AND DISAGREE BY 520.00**, and D and F differ only by a
 * column that was never written. That is the defect: not "the ceiling reads `final_price`" (the
 * ceiling has not been the order total since `J39`) but "the null-permissive FALLBACK arm reads the
 * order total as its stand-in, and when that stand-in is absent it discards the authoritative
 * figure it has already read and reported as `bound_amount`".
 *
 * WHY THE FALLBACK ARM IS NOT "NOTHING CAME BACK, SO NOTHING IS REFUNDABLE". Shape F settles
 * 540.00 on lines that record exactly as little. The arm exists because an order whose lines carry
 * no counter must keep the pre-`J39` ceiling *"so no legacy refund becomes unpayable"*
 * ({@see RefundIntegrityService::refundEntitlementLimit()}), and it is reached by real orders: a
 * refund row written before the counters existed, a `product_json` truncated by
 * `orders.product_json` being `text()` under `strict => false`, or a non-canonical line shape.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT WAS **NOT** DONE, each because an owner decision already refuses it
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   * `final_price` is NOT made `NOT NULL DEFAULT 0` and nothing is backfilled -- `GAP-317` closed
 *     that as a decision, measured on real MariaDB by
 *     `verify-null-final-price-ceiling-on-mysql.php` §E: the ALTER REWRITES existing NULLs to 0,
 *     irreversibly, and a NULL ("unknown") and a 0.00 ("nothing to pay") are different claims on a
 *     money column.
 *   * The total is NOT RE-SOURCED. Nothing here reconstructs `final_price` from
 *     `product_price + delivery_price + tax_price - coupon_price` or from the line sum. That is the
 *     shape `PRICE-007` and `J7`'s first clause refuse, and
 *     `test_the_ceiling_is_not_a_reconstructed_order_total` is the control that keeps it refused:
 *     the ceiling for shape D is the PAYMENT figure and moves with it, not with the components.
 *   * No arm with no authoritative payment evidence becomes payable. B, C, the `Unpaid` order
 *     `J39`-b was written for, the `F2` currency mismatch and the `GAP-1103` exhausted order are
 *     each pinned below, still nil, still with their own sentence.
 *
 * AND THE CEILING CAN NEVER EXCEED WHAT WAS PAID, which is `J39`'s last sentence: the substituted
 * figure IS `store_order_financials.paid_amount`, read by {@see RefundIntegrityService::amountActuallyPaid()}
 * and already the bound every other arm is clamped by. `test_the_substituted_ceiling_is_the_payment_and_not_the_lines`
 * drives an order whose lines are worth five times what was collected.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * EIGHT MUTATIONS DRIVEN AGAINST THE IMPLEMENTATION; **FIVE CAUGHT, THREE DECLARED SURVIVORS**, and
 * the survivors are recorded rather than hidden because each one says something a reader needs.
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * CAUGHT: dropping the absent-total guard (3 cases -- healthy orders' ceilings move, which is the
 * regression this slice is most at risk of); leaving the basis at `BASIS_ORDER_TOTAL` (2); not
 * reporting the bound in `paid_ceiling_applied` (1); dropping the authoritative-payment guard (1,
 * and ONLY after `test_pin_a_total_only_the_coercion_can_read_does_not_become_a_payment_basis` was
 * added for it -- see that case for why it first survived); dropping both guards together (1).
 *
 * **SURVIVOR 1 -- dropping `cents($bound) > 0` alone.** With the authoritative guard in place the
 * bound comes from `amountActuallyPaid()`'s `if ($paid > 0)` branch, so it is positive by
 * construction except for a sub-cent figure `store_order_financials.paid_amount` cannot hold. And
 * {@see RefundIntegrityService::boundedByWhatWasPaid()} runs over the substituted value immediately
 * afterwards, where its own non-positive arm answers identically. The guard is kept because the arm
 * ORDER in that method is not this arm's to depend on, and it is declared because no case in this
 * file can distinguish it.
 *
 * **SURVIVOR 2 -- substituting the gross payment instead of the figure net of prior settlements.**
 * `boundedByWhatWasPaid()` clamps whatever is substituted back to `$bound`, so the net-of-
 * settlements property is enforced TWICE and cannot be mutated away from this arm alone.
 * `test_the_substituted_ceiling_is_net_of_refunds_already_settled` still measures the property; it
 * simply cannot attribute it to one of the two enforcements.
 *
 * **SURVIVOR 3 -- substituting a figure DERIVED FROM THE ORDER'S COMPONENTS**
 * (`max($bound, toAmount($order->product_price))`), which is the `PRICE-007` re-sourcing mutation
 * and the most important of the three. It survives for the same reason: the clamp. So *"no
 * reconstruction can raise a ceiling on this arm"* is a STRUCTURAL property of the method rather
 * than something these cases enforce -- which is stronger than a test, and is why
 * `test_the_ceiling_is_not_a_reconstructed_order_total` is written as a claim about what the
 * ceiling TRACKS (it follows the payment through 0.00, 100.00, 540.00) rather than as a claim about
 * what the expression reads.
 */
class NullRecordedTotalRefundCeilingTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The sentence `GAP-316` added for an order whose total is absent. */
    private const NO_TOTAL_WORDING = 'no recorded total';

    /*
    |--------------------------------------------------------------------------
    | The defect
    |--------------------------------------------------------------------------
    */

    /**
     * THE DEFECT, AT THE SERVICE AND THEN AT THE DOOR.
     *
     * Shape D: the order records no total, its lines record no counter, and `store_order_financials`
     * records 540.00 collected in the order's own currency. Before the fix the ceiling was 0.00 and
     * the merchant was told to record a total they have no screen to record.
     */
    #[Test]
    public function test_an_order_with_no_recorded_total_is_refundable_up_to_what_it_records_as_paid(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();

        $order = $this->orderWithNoCounters($store);
        $this->forgetTheRecordedTotal($order);
        $this->ledgerRecords($order, 'paid', 540.00);

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(
            540.0,
            (float) $entitlement['limit'],
            'GAP-294: the order records no total, but the platform records 540.00 collected on it '
            . 'in the order\'s own currency -- which is exactly the "authoritative payment '
            . 'evidence" J7 names. A ceiling of ' . $entitlement['limit'] . ' refuses every '
            . 'legitimate refund on it. Basis: ' . $entitlement['basis']
        );

        $this->assertSame(
            RefundIntegrityService::BASIS_AMOUNT_PAID,
            (string) $entitlement['basis'],
            'and the basis says which figure the ceiling came from, so the merchant\'s "the amount '
            . 'was reduced to ..." sentence names the payment record rather than an order total '
            . 'that does not exist'
        );

        $this->assertSame(
            RefundIntegrityService::BOUND_PAID_AMOUNT,
            (string) $entitlement['bound'],
            'PREMISE: and it is the authoritative source. If this is ever an orders.final_price '
            . 'stand-in instead, this case is measuring a shape the fix deliberately leaves alone.'
        );

        $this->assertTrue(
            (bool) $entitlement['paid_ceiling_applied'],
            'the audit row\'s `bounded_by_what_was_paid` has to be true: the ceiling IS the paid '
            . 'figure, and a false there would under-report what bounded a payout'
        );

        /*
         * AND NOT ONE COMPONENT MOVES -- WHICH IS WHAT KEEPS THE EXCHANGE DOOR AT 0.00.
         *
         * `OrderExchange` is the one caller that passes the ENTITLEMENT ITSELF as the requested
         * amount rather than a merchant-typed figure, so *"every loose ceiling in the engine becomes
         * an automatic payout"* (its own docblock, from an independent financial review). It is
         * therefore the surface a raised ceiling could leak into without anybody typing a number.
         * It cannot here: the credit is clamped unconditionally to
         * `max(0.0, $entitlement['goods'])`, and the fallback arm's `goods` is 0.00 BY CONSTRUCTION
         * -- the arm is reached precisely because no line records anything. Asserted rather than
         * reasoned about, so that a future change moving a component on this arm reds here instead
         * of appearing as an exchange credit.
         */
        foreach (['goods', 'shipping', 'tax'] as $component) {
            $this->assertSame(
                0.0,
                (float) $entitlement[$component],
                'the substitution moves the LIMIT and nothing else. `' . $component . '` is 0.00 on '
                . 'this arm by construction, and OrderExchange clamps its credit to `goods`, so a '
                . 'component moving here would put an automatic payout on a door nobody typed a '
                . 'figure into.'
            );
        }

        /* AND THROUGH THE REAL DOOR, because a handler-level figure is not a merchant outcome. */
        $refundId = $this->refundRow($order, $store);
        [$status, $message, $settled] = $this->payOut($operator, $order, $refundId, '540');

        $this->assertSame(200, $status, 'the merchant is no longer refused. Message: ' . $message);
        $this->assertSame(
            540.0,
            $settled,
            'and the amount recorded against the refund row is what was collected'
        );
    }

    /**
     * THE SAME ORDER, BEFORE THE PAYMENT IS RECORDED AND AFTER -- so the ceiling is demonstrably a
     * function of the PAYMENT record and not of anything reconstructed from the order's own
     * components.
     *
     * This is the control that keeps `PRICE-007` refused. The components never move: goods 500,
     * shipping 20, tax 20, coupon 0 throughout. Only `store_order_financials.paid_amount` moves,
     * and the ceiling moves with it -- 0.00, then 100.00, then 540.00. A reconstruction of
     * `final_price` would have answered 540.00 in all three.
     */
    #[Test]
    public function test_the_ceiling_is_not_a_reconstructed_order_total(): void
    {
        [, $store] = $this->operatorWhoMayRefund();

        $order = $this->orderWithNoCounters($store);
        $this->forgetTheRecordedTotal($order);

        $seen = [];

        foreach ([0.00, 100.00, 540.00] as $paid) {
            $this->ledgerRecords($order, 'paid', $paid);
            $seen[number_format($paid, 2)] = (float) $this->entitlementFor($order)['limit'];
        }

        $this->assertSame(
            ['0.00' => 0.0, '100.00' => 100.0, '540.00' => 540.0],
            $seen,
            'the ceiling has to track the amount recorded as PAID. If it answered 540.00 for all '
            . 'three it would have been reconstructed from the order\'s own components, which is '
            . 'the implementation PRICE-007 and J7 refuse. Measured: ' . json_encode($seen)
        );
    }

    /**
     * AND IT IS THE PAYMENT, NOT THE LINES: an order whose lines are worth five times what the
     * platform records as collected is still bounded by the collection.
     *
     * `J39`, last sentence: *"Never refund more than the eligible amount actually paid."*
     */
    #[Test]
    public function test_the_substituted_ceiling_is_the_payment_and_not_the_lines(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();

        $order = $this->orderWithNoCounters($store, [
            ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 3000],
            ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 2000],
        ]);
        $this->forgetTheRecordedTotal($order);
        $this->ledgerRecords($order, 'paid', 100.00);

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(
            100.0,
            (float) $entitlement['limit'],
            'the lines claim 5,000.00 and the platform records 100.00 collected; the ceiling is the '
            . 'collection'
        );

        $refundId = $this->refundRow($order, $store);
        [$status, $message, $settled] = $this->payOut($operator, $order, $refundId, '5000');

        $this->assertSame(200, $status, (string) $message);
        $this->assertSame(100.0, $settled, 'and a 5,000.00 request settles 100.00');
        $this->assertStringContainsString(
            'records as paid',
            $message,
            'and the merchant is told which figure reduced it. Message: ' . $message
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Healthy orders: the ceilings that must NOT move
    |--------------------------------------------------------------------------
    */

    /**
     * THE REGRESSION CONTROL THIS WHOLE SLICE RIDES ON. An order WITH a recorded total takes the
     * same fallback arm and its ceiling is unchanged -- shape F of the table above, 540.00 before
     * and after.
     */
    #[Test]
    public function test_control_an_order_with_a_recorded_total_keeps_the_ceiling_it_had(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();

        $order = $this->orderWithNoCounters($store);
        $this->ledgerRecords($order, 'paid', 540.00);

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(540.0, (float) $entitlement['limit'],
            'a healthy order\'s fallback ceiling is its own recorded total, exactly as before');
        $this->assertSame(RefundIntegrityService::BASIS_ORDER_TOTAL, (string) $entitlement['basis'],
            'and it still says so: the order total is the stand-in, not the payment record');
        $this->assertFalse((bool) $entitlement['paid_ceiling_applied'],
            'and the paid bound did not bite, because the two figures agree');

        $refundId = $this->refundRow($order, $store);
        [$status, , $settled] = $this->payOut($operator, $order, $refundId, '540');

        $this->assertSame(200, $status);
        $this->assertSame(540.0, $settled);
    }

    /**
     * AND A RECORDED TOTAL **SMALLER** THAN THE PAYMENT STILL WINS, which is the half that proves
     * the substitution is conditional on the total being ABSENT rather than on the payment being
     * larger.
     *
     * A written-down total beside a full collection is a real shape:
     * `Order::performProductReturn()` writes `final_price` down by what came back and never touches
     * `store_order_financials` ({@see RefundIntegrityService::amountActuallyPaid()} records it).
     * Raising such an order's ceiling to the payment would be a money change nobody ruled.
     */
    #[Test]
    public function test_control_a_recorded_total_below_the_payment_is_still_the_fallback_ceiling(): void
    {
        [, $store] = $this->operatorWhoMayRefund();

        $order = $this->orderWithNoCounters($store, null, ['final_price' => 240]);
        $this->ledgerRecords($order, 'paid', 540.00);

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(240.0, (float) $entitlement['limit'],
            'the order records 240.00 and the ledger 540.00; the fallback stand-in is the order\'s '
            . 'own total and stays 240.00');
        $this->assertSame(RefundIntegrityService::BASIS_ORDER_TOTAL, (string) $entitlement['basis']);
    }

    /**
     * A GENUINELY ZERO TOTAL IS NOT AN ABSENT ONE, and it keeps its own refusal.
     *
     * `is_numeric(0)` is true, so no substitution happens and the merchant is told their order's
     * total is not a positive amount -- the sentence `GAP-316` separated from the missing-total one
     * precisely so the two facts are not collapsed.
     */
    #[Test]
    public function test_control_a_zero_total_is_not_treated_as_an_absent_one(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();

        $order = $this->orderWithNoCounters($store, null, ['final_price' => 0]);
        $this->ledgerRecords($order, 'paid', 540.00);

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(0.0, (float) $entitlement['limit'],
            'an order that genuinely came to zero has nothing to refund, whatever a ledger row '
            . 'says, and a payment against it is a disagreement to investigate rather than a '
            . 'ceiling to grant');
        $this->assertSame(RefundIntegrityService::BASIS_ORDER_TOTAL, (string) $entitlement['basis']);

        $refundId = $this->refundRow($order, $store);
        [$status, $message] = $this->payOut($operator, $order, $refundId, '50');

        $this->assertSame(422, $status);
        $this->assertStringNotContainsString(self::NO_TOTAL_WORDING, $message,
            'and it is NOT told its total is missing -- that would be the second wrong answer '
            . 'GAP-316 exists to prevent. Message: ' . $message);
        $this->assertStringContainsString('not a positive amount', $message,
            'Message: ' . $message);
    }

    /**
     * THE COMPUTED ARM IS UNTOUCHED -- shape A, which already worked.
     *
     * An order with no recorded total whose lines DO record what came back keeps its
     * goods-and-shipping ceiling of 520.00 and its own basis. The tax arm is still withheld for
     * want of a recorded total (`TAX_WITHHELD_NO_RECORDED_TOTAL`), which is `GAP-362`'s stated
     * residual under `J39` and is deliberately not widened here.
     */
    #[Test]
    public function test_control_the_computed_ceiling_for_such_an_order_is_unchanged(): void
    {
        [, $store] = $this->operatorWhoMayRefund();

        $order = $this->orderWithCounters($store);
        $this->forgetTheRecordedTotal($order);
        $this->ledgerRecords($order, 'paid', 540.00);

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(520.0, (float) $entitlement['limit'],
            'the goods that came back plus the shipping charged, bounded by the 540.00 collected');
        $this->assertSame(
            RefundIntegrityService::BASIS_GOODS_AND_SHIPPING,
            (string) $entitlement['basis'],
            'and the computed arm still names the components, not the payment: the substitution '
            . 'is confined to the fallback'
        );
        $this->assertSame(
            RefundIntegrityService::TAX_WITHHELD_NO_RECORDED_TOTAL,
            (string) $entitlement['tax_source'],
            'and the tax is still withheld for want of a recorded total -- GAP-362\'s stated '
            . 'residual under J39, which this slice does not widen'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Every nil arm that must STAY nil
    |--------------------------------------------------------------------------
    */

    /**
     * `F3` OF THE SECOND INDEPENDENT FINANCIAL REVIEW -- the `createForOrder()` shape.
     *
     * `paid_amount = (float) ($order->final_price ?? 0)`, so an order created `Paid` with no
     * recorded total gets `paid`/`0.00` BY CONSTRUCTION. A ledger state naming a payment beside no
     * amount is a RECORDING GAP, not authoritative evidence of a figure, so nothing is substituted
     * and the refusal still names the missing total.
     */
    #[Test]
    public function test_pin_a_ledger_that_records_a_payment_but_no_amount_is_still_nil(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();

        $order = $this->orderWithNoCounters($store);
        $this->forgetTheRecordedTotal($order);
        $this->ledgerRecords($order, 'paid', 0.00);

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(
            RefundIntegrityService::BOUND_ORDER_TOTAL_SILENT,
            (string) $entitlement['bound'],
            'PREMISE: this is the recording-gap shape, which is bounded by the order total by its '
            . 'own decision table -- and there is no such figure'
        );
        $this->assertSame(0.0, (float) $entitlement['limit'],
            'F3: a ledger row that states a payment and records no amount is not a figure, so '
            . 'there is nothing to justify a settlement with');
        $this->assertSame(
            RefundIntegrityService::BASIS_NO_RECORDED_AMOUNT,
            (string) $entitlement['basis']
        );

        $refundId = $this->refundRow($order, $store);
        [$status, $message] = $this->payOut($operator, $order, $refundId, '540');

        $this->assertSame(422, $status);
        $this->assertStringContainsString(self::NO_TOTAL_WORDING, $message, 'Message: ' . $message);
    }

    /**
     * AN ORDER WITH NO FINANCIAL ROW AT ALL -- the historical carve-out.
     *
     * The stand-in there is the order's own recorded total, and this order has none, so the
     * platform holds nothing authoritative at all. `J7`: do not settle.
     */
    #[Test]
    public function test_pin_an_order_with_no_financial_row_and_no_total_is_still_nil(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();

        $order = $this->orderWithNoCounters($store);
        $this->forgetTheRecordedTotal($order);
        DB::table('store_order_financials')->where('order_id', $order->id)->delete();

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(
            RefundIntegrityService::BOUND_ORDER_TOTAL,
            (string) $entitlement['bound'],
            'PREMISE: the no-row carve-out, whose stand-in is the order total'
        );
        $this->assertSame(0.0, (float) $entitlement['limit'],
            'and with no total either there is no authoritative figure of any kind');
        $this->assertSame(
            RefundIntegrityService::BASIS_NO_RECORDED_AMOUNT,
            (string) $entitlement['basis']
        );

        $refundId = $this->refundRow($order, $store);
        [$status, $message] = $this->payOut($operator, $order, $refundId, '540');

        $this->assertSame(422, $status);
        $this->assertStringContainsString(self::NO_TOTAL_WORDING, $message, 'Message: ' . $message);
    }

    /**
     * `J39`-b -- NOTHING COLLECTED IS STILL NOTHING TO REFUND, and its refusal names the PAYMENT
     * rather than the total, which is the one remedy that merchant has.
     */
    #[Test]
    public function test_pin_an_order_with_nothing_recorded_as_paid_is_still_nil(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();

        $order = $this->orderWithNoCounters($store, null, ['payment_status' => 'Unpaid']);
        $this->forgetTheRecordedTotal($order);
        $this->ledgerRecords($order, 'unpaid', 0.00);

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(0.0, (float) $entitlement['limit']);
        $this->assertSame(
            RefundIntegrityService::BASIS_NOTHING_PAID,
            (string) $entitlement['basis'],
            'J39-b: the ledger records that nothing was ever collected, and no absent total makes '
            . 'that payable'
        );

        $refundId = $this->refundRow($order, $store);
        [$status, $message] = $this->payOut($operator, $order, $refundId, '540');

        $this->assertSame(422, $status);
        $this->assertStringContainsString('recorded as paid', $message, 'Message: ' . $message);
    }

    /**
     * `F2` -- A PAYMENT IN ANOTHER DENOMINATION IS NOT A BOUND, SO IT IS NOT A CEILING EITHER.
     *
     * `StoreCurrencyConversionService::convertStoreCurrentValues()` rewrites the order's money
     * columns and `orders.currency_code` and touches `store_order_financials` not at all, so the
     * two records can be in different denominations. Comparing them as numbers made a refund wrong
     * by an exchange RATIO. The substitution must not reintroduce that by using the figure as a
     * ceiling rather than as a bound.
     */
    #[Test]
    public function test_pin_a_payment_in_another_currency_is_not_substituted_for_the_missing_total(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();

        $order = $this->orderWithNoCounters($store, null, ['currency_code' => 'SYP']);
        $this->forgetTheRecordedTotal($order);
        $this->ledgerRecords($order, 'paid', 540.00, 'USD');

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(
            RefundIntegrityService::BOUND_ORDER_TOTAL_CURRENCY_MISMATCH,
            (string) $entitlement['bound'],
            'PREMISE: the two records disagree about the denomination, so the paid figure is not '
            . 'comparable with the order\'s own columns'
        );
        $this->assertSame(0.0, (float) $entitlement['limit'],
            'F2: a figure in another currency is not authoritative evidence of THIS order\'s '
            . 'amount, and substituting it would make the ceiling wrong by an exchange ratio');
        $this->assertSame(
            RefundIntegrityService::BASIS_NO_RECORDED_AMOUNT,
            (string) $entitlement['basis']
        );

        $refundId = $this->refundRow($order, $store);
        [$status] = $this->payOut($operator, $order, $refundId, '540');

        $this->assertSame(422, $status);
    }

    /**
     * `GAP-1103` -- AN ORDER WHOSE PAYMENT HAS ALREADY GONE BACK KEEPS ITS OWN SENTENCE.
     *
     * The bound is cumulative across the order's settled refunds, so the substitution must use the
     * figure AFTER that subtraction or a second full payout becomes available on exactly the
     * population this slice makes payable.
     */
    #[Test]
    public function test_pin_an_order_whose_payment_has_already_been_refunded_is_still_nil(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();

        $order = $this->orderWithNoCounters($store);
        $this->forgetTheRecordedTotal($order);
        $this->ledgerRecords($order, 'paid', 540.00);

        DB::table('order_refunds')->insert([
            'order_id' => $order->id, 'refund_status' => 'Refunded', 'refund_reason' => 'Other',
            'product_refund_id' => json_encode([[
                'product_refund_id' => 501, 'return_price' => 'P', 'quantity' => 3,
            ]]),
            'refund_amount' => 540.00, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(0.0, (float) $entitlement['limit'],
            'GAP-1103: the 540.00 this order records as collected has already gone back, so there '
            . 'is nothing left whatever its total says');
        $this->assertSame(
            RefundIntegrityService::BASIS_ALREADY_REFUNDED,
            (string) $entitlement['basis'],
            'and the basis is the one with no remedy, so the merchant is not sent to record a '
            . 'total that would change nothing'
        );

        $refundId = $this->refundRow($order, $store);
        [$status, $message] = $this->payOut($operator, $order, $refundId, '540');

        $this->assertSame(422, $status);
        $this->assertStringContainsString('already been refunded in full', $message,
            'Message: ' . $message);
    }

    /**
     * THE ONE SHAPE THAT SEPARATES THE *"IS IT AUTHORITATIVE"* GUARD FROM THE *"IS IT POSITIVE"*
     * ONE -- found by mutating each away and watching both survive.
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * For a NULL total the two guards are redundant: every non-`BOUND_PAID_AMOUNT` answer of
     * {@see RefundIntegrityService::amountActuallyPaid()} stands `orders.final_price` in, which is
     * `toAmount(null)` = 0.00, so either guard alone refuses all of them. **They stop being
     * redundant where `is_numeric()` and `toAmount()` DISAGREE about the same bytes**, and they do:
     * `is_numeric('540abc')` is FALSE while `toAmount('540abc')` strips the string to `'540'` and
     * answers 540.00, so the stand-in bound is POSITIVE on an order this slice's first guard counts
     * as having no readable total.
     *
     * WITHOUT THE AUTHORITATIVE GUARD THE FIGURE IS RIGHT AND THE SENTENCE IS A LIE: the ceiling is
     * 540.00 either way (the stand-in and the substitution are the same number), and the merchant
     * would be told *"the amount was reduced to what this order records as paid"* about an order
     * whose ledger row records nothing of the sort. That is `GAP-316`'s defect exactly -- a refusal
     * or a cap naming a record the merchant cannot act on -- which is why the basis is asserted
     * here rather than only the limit.
     *
     * The shape is reachable in this suite by SQLite's type affinity (a non-convertible TEXT value
     * stays TEXT in a NUMERIC column) and is coerced on MySQL under `strict => false`; it is pinned
     * for the DISAGREEMENT it demonstrates rather than as a claim about production data.
     */
    #[Test]
    public function test_pin_a_total_only_the_coercion_can_read_does_not_become_a_payment_basis(): void
    {
        [, $store] = $this->operatorWhoMayRefund();

        $order = $this->orderWithNoCounters($store);
        DB::table('orders')->where('id', $order->id)->update(['final_price' => '540abc']);
        $this->ledgerRecords($order, 'paid', 0.00);

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(
            RefundIntegrityService::BOUND_ORDER_TOTAL_SILENT,
            (string) $entitlement['bound'],
            'PREMISE: the ledger states a payment and records no amount, so the bound is an '
            . 'orders.final_price stand-in rather than the payment record'
        );
        $this->assertSame(
            540.0,
            (float) $entitlement['bound_amount'],
            'PREMISE: and toAmount() reads 540.00 out of a value is_numeric() refuses -- which is '
            . 'what makes the positive-bound guard pass on an order the absent-total guard admits'
        );
        $this->assertSame(
            RefundIntegrityService::BASIS_ORDER_TOTAL,
            (string) $entitlement['basis'],
            'the ceiling came from the ORDER TOTAL stand-in, and saying it came from the payment '
            . 'record would tell this merchant their cap was "what this order records as paid" '
            . 'about a ledger row that records no amount at all'
        );
        $this->assertFalse(
            (bool) $entitlement['paid_ceiling_applied'],
            'and the audit row must not claim a payment bounded a payout it did not bound'
        );
    }

    /**
     * AND A PARTIAL PRIOR SETTLEMENT LEAVES EXACTLY THE REMAINDER, which is the other half of
     * `GAP-1103`: the substituted figure is the bound AFTER the subtraction, not the gross
     * `paid_amount`.
     */
    #[Test]
    public function test_the_substituted_ceiling_is_net_of_refunds_already_settled(): void
    {
        [, $store] = $this->operatorWhoMayRefund();

        $order = $this->orderWithNoCounters($store);
        $this->forgetTheRecordedTotal($order);
        $this->ledgerRecords($order, 'paid', 540.00);

        DB::table('order_refunds')->insert([
            'order_id' => $order->id, 'refund_status' => 'Refunded', 'refund_reason' => 'Other',
            'product_refund_id' => json_encode([[
                'product_refund_id' => 501, 'return_price' => 'P', 'quantity' => 1,
            ]]),
            'refund_amount' => 120.00, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(420.0, (float) $entitlement['limit'],
            '540.00 collected less the 120.00 already settled. The gross figure would have made '
            . 'the order\'s payment refundable once per refund row.');
        $this->assertSame(
            RefundIntegrityService::BOUND_LESS_PRIOR_SETTLEMENTS,
            (string) $entitlement['bound']
        );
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

        /* Several handlers read the platform admin through `Cache::remember('admin_details', ...)`,
           so a fixture written after a previous read would otherwise be invisible. */
        Cache::forget('admin_details');

        return [$operator, $store];
    }

    /** The plan has to charge for shipping before the refund screen renders the shipping box. */
    private function planWithShipping(): Plan
    {
        $id = DB::table('plans')->insertGetId([
            'name' => 'gap294-' . $this->uniqueFixtureRef(),
            'price' => 0, 'duration' => 'Lifetime',
            'themes' => json_encode(['stylique']), 'storage_limit' => '1000',
            'shipping_method' => 'on',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Plan::findOrFail($id);
    }

    /**
     * The canonical 500 goods / 20 shipping / 20 tax order, delivered and paid, whose lines record
     * NO return counter and NO return flag -- so the entitlement takes its null-permissive
     * fallback arm. That arm is the subject of every case here.
     *
     * `'pos'` rather than `'cod'`, for `RefundSettlementCarriesTheTaxTest`'s reason: a cash-on-
     * delivery order whose collection nobody has recorded writes an UNPAID financial record at
     * creation (`J57`), so on a `cod` fixture every ceiling would measure the COD gate instead of
     * its own subject. `pos` is an offline type in both lists, so a refund of one settles with no
     * gateway call.
     */
    private function orderWithNoCounters(Store $store, ?array $lines = null, array $overrides = []): Order
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'shopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id, 'status' => 1,
            'billable_id' => $store->created_by, 'billable_type' => User::class,
        ]);

        return $this->makeOrder($store, array_merge([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'customer_id' => $shopper->id, 'is_guest' => 0, 'delivered_status' => 1,
            'payment_status' => 'Paid', 'payment_type' => 'pos',
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20, 'coupon_price' => 0,
            'final_price' => 540,
            'product_json' => json_encode($lines ?? [
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ], $overrides));
    }

    /** The same order whose lines DO record what came back -- the computed arm. */
    private function orderWithCounters(Store $store): Order
    {
        return $this->orderWithNoCounters($store, [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ]);
    }

    /**
     * Drop the recorded total, RAW, and assert the premise.
     *
     * Raw because `makeOrder()` casts and `Order::$casts` would not carry a null through; the model
     * cache is then flushed by reading the row back through {@see entitlementFor()}, which reads
     * `DB::table()` rather than Eloquent for exactly that reason.
     */
    private function forgetTheRecordedTotal(Order $order): void
    {
        DB::table('orders')->where('id', $order->id)->update(['final_price' => null]);

        $this->assertNull(
            DB::table('orders')->where('id', $order->id)->value('final_price'),
            'premise: the order really records no total'
        );
    }

    /** What `store_order_financials` records for this order. */
    private function ledgerRecords(Order $order, string $state, float $paid, ?string $currency = null): void
    {
        $values = ['payment_status' => $state, 'paid_amount' => $paid, 'updated_at' => now()];

        if ($currency !== null) {
            $values['currency_code'] = $currency;
        }

        $updated = DB::table('store_order_financials')->where('order_id', $order->id)->update($values);

        $this->assertSame(1, $updated,
            'premise: the order has exactly one financial row to record this against. '
            . 'OrderObserver::created writes it; if it did not, every case here would be '
            . 'measuring the no-row carve-out instead.');
    }

    /**
     * The entitlement, read from the raw row.
     *
     * `DB::table()` rather than `Order::find()`: `Order` is `Cachable`, and these fixtures write
     * `final_price` and the ledger raw, so an Eloquent read would serve the pre-write row and every
     * assertion would measure the fixture rather than the fix.
     */
    private function entitlementFor(Order $order): array
    {
        return app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first(),
            __CLASS__
        );
    }

    private function refundRow(Order $order, Store $store): int
    {
        return (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id, 'refund_status' => 'Accept', 'refund_reason' => 'Other',
            'product_refund_id' => json_encode([[
                'product_refund_id' => 501, 'return_price' => 'P', 'quantity' => 3,
            ]]),
            'refund_amount' => 0, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * The real door.
     *
     * @return array{0:int,1:string,2:float} status, message, and what was recorded against the row
     */
    private function payOut(User $as, Order $order, int $refundId, string $amount): array
    {
        $this->actingAs($as, 'web');

        $response = (new OrderRefundController())->RefundAmonut(
            Request::create('/refund-amount/' . $order->id, 'POST', [
                'refundId' => $refundId,
                'refund_amount' => $amount,
                'isTrendingChecked' => 'false',
            ]),
            $order->id
        );

        return [
            $response->getStatusCode(),
            (string) (json_decode($response->getContent(), true)['message'] ?? ''),
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
        ];
    }
}
