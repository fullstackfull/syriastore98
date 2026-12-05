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

/**
 * `GAP-1220` / `GAP-1221` — A MONEY COLUMN IS ONLY WRITTEN WHEN THE MONEY MOVED, AND THE AUDIT ROW
 * RECORDS THE WRITE RATHER THAN THE REQUEST.
 * =================================================================================================
 *
 * THE OWNER'S RULINGS THIS FILE SERVES, VERBATIM.
 *
 *   `J1` (2026-12-02): *"Honour the merchant's disclosed deduct-shipping refund policy. **Never
 *   deduct shipping twice. Do not apply retrospective financial changes.**"*
 *
 *   `J39` (standing): *"**Never refund more than the eligible amount actually paid.**"*
 *
 *   `I6`: *"**Never label an approved request as refunded before genuine settlement evidence
 *   exists.**"*
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * `GAP-1220` — WHAT WAS WRONG: THE ZEROING WAS GATED ON THE **CEILING** AND NOT ON THE **PAYOUT**
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `GAP-1101` narrowed `RefundAmonut()`'s `orders.delivery_price = 0.0` write from *the client flag
 * alone* to *the flag AND the ceiling's own shipping arm*. Both halves are about whether the
 * shipping was REFUNDABLE. Neither asks whether it was REFUNDED — and the recompute three
 * statements below it, which is the only thing that carries the zeroed column into
 * `orders.final_price`, is gated on `$targetStatus === STATE_REFUNDED`.
 *
 * `RefundDriverRegistry::DRIVERS` is empty, so `settlementStatusFor()` answers `Accept` for every
 * ONLINE payment type: approved, **no money moved, no settlement recorded**. The write fired
 * anyway. MEASURED at the parent commit on the canonical 500 goods / 20 shipping / 20 tax order,
 * `final_price` 540.00, `paid_amount` 540.00, store policy ON, every line back through the
 * line-return door, `payment_type = stripe`, the shipping box ticked and 520.00 posted:
 *
 *     CLICK 1   limit 540.00   basis returned_goods_shipping_and_tax
 *               charge_shape tax_charged_on_top_of_the_lines
 *               settled 540.00 (the 20.00 of tax completed server-side), status **Accept**
 *               orders.delivery_price **20.00 -> 0.00**, and NO money moved
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * AND THE ZEROED COLUMN THEN DEFEATED `GAP-1117`'S FIX **THROUGH THE COLUMN**
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `GAP-1117` is *"withholding the shipping also withheld the customer's TAX"*, and its fix passes
 * `$shippingRecorded` — `orders.delivery_price` — to `howTheTaxWasCharged()` instead of the
 * policy-narrowed component, so that the merchant's shipping policy cannot narrow the tax
 * question. That fix reads the COLUMN. Click 1 had set the column to 0.00, so the narrowing
 * arrived persistently and the fix read the narrowed value anyway:
 *
 *     CLICK 2   shipping 0.00 AND shipping_recorded 0.00 (the column is 0.00)
 *               excess = cents(500 + 0 + 20) - cents(540) = -2000, matching neither `coupon`
 *               nor `coupon + tax`, so charge_shape **charge_does_not_decompose**
 *               the tax completion is withheld, limit 520.00
 *               `order_refunds.refund_amount` overwritten **540.00 -> 520.00**
 *
 * The customer is owed 540.00. `illegalTransition()` is bypassed when the honest target EQUALS the
 * current state (`Accept` -> `Accept`), and the screen's success handler only hides the button on
 * `Refunded`, so the second click is what the screen invites.
 *
 * THE FIX IS THE GATE THE RECOMPUTE BESIDE IT ALREADY USES, and the condition is now computed ONCE
 * before the transaction so the write and the audit row cannot disagree — which is `GAP-1221`.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * `GAP-1221` — THE AUDIT ROW RECORDED THE BOX, NOT THE COLUMN
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `recordRefundAction('refund.settled', …)` carried `'shipping_zeroed' => $request->
 * isTrendingChecked == 'true'` while the write was a three-term condition. MEASURED on a
 * PARTIALLY returned order (one line back, policy ON, ticked, 300.00 posted): settled 300.00,
 * `orders.delivery_price` correctly untouched at 20.00, and `audit_logs.new_values` recorded
 * `shipping_zeroed: true` for a column nothing had written — a false statement in a durable
 * financial record, on the reachable path, because `refund_details.blade.php` rendered the box
 * from `shipping_offered` and the plan's shipping method and looked at the RETURN STATE not at all.
 */
class RefundSettlementColumnWriteGateTest extends SecurityTestCase
{
    use RefreshDatabase;

    /*
    |--------------------------------------------------------------------------
    | GAP-1220 — the column follows the payout
    |--------------------------------------------------------------------------
    */

    /**
     * PREMISE, and it is the whole reachability of `GAP-1220`: an ONLINE payment type reaches this
     * door with a ceiling that GRANTS the shipping and a status that records NO settlement.
     *
     * Without both halves the case proves nothing — a type that settles would zero the column
     * legitimately, and a ceiling that withheld the shipping would never reach the write.
     */
    public function test_premise_an_online_type_is_approved_and_not_settled_while_the_ceiling_grants_the_shipping(): void
    {
        [, $store] = $this->tenant();
        $order = $this->canonicalOrder($store, 'stripe');
        $this->returnLines($order, [501, 502]);

        $this->assertSame(
            RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            app(RefundIntegrityService::class)->settlementStatusFor('stripe', null, __METHOD__),
            'PREMISE: no refund driver exists for any gateway, so an online type is APPROVED and '
            . 'not settled. If this ever answers Refunded, the case below is measuring a settled '
            . 'payout and GAP-1220 has to be re-derived.'
        );

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(20.0, (float) $entitlement['shipping'],
            'PREMISE: the ceiling grants the recorded shipping, so the write\'s own condition is '
            . 'satisfied and only the settlement gate can stop it');
        $this->assertSame(540.0, (float) $entitlement['limit'],
            'PREMISE: goods 500 + shipping 20 + tax 20');
    }

    /**
     * THE DEFECT: an approval that moved no money must not write the order's shipping column.
     *
     * Keyed on the STATUS as well as the column, because `delivery_price` 20.00 with a `Refunded`
     * status would be a different defect (a settled refund that failed to zero it).
     */
    public function test_an_approval_that_settles_nothing_does_not_zero_the_orders_delivery_price(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store, 'stripe');
        $refundId = $this->acceptedWholeOrderRefund($store, $order);

        $settled = $this->settle($operator, $order->fresh(), $refundId, '520', true);

        $this->assertSame(OrderRefundController::STATE_ACCEPT, (string) ($settled['status'] ?? ''),
            'PREMISE RE-ASSERTED AT THE DOOR: no gateway refund was issued, so the request is '
            . 'approved and not settled. Response: ' . json_encode($settled));
        $this->assertSame(540.0, (float) ($settled['amount'] ?? 0),
            'and the figure is still completed with the tax the customer paid — J39-a is not '
            . 'narrowed by this gate. Response: ' . json_encode($settled));

        $this->assertSame(
            20.0,
            (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
            'GAP-1220: NOTHING MOVED, so nothing on the order may be written down. Zeroing it '
            . 'here is J1\'s "do not apply retrospective financial changes" with no money behind '
            . 'it, and the column is what GAP-1117\'s fix reads.'
        );
    }

    /**
     * THE CONTROL, and it is what stops the gate being a blanket removal: a SETTLED refund still
     * zeroes the column exactly as `GAP-1101` left it.
     *
     * An offline type is settled by hand out of band, so `Refunded` is a true statement without a
     * provider — `OFFLINE_PAYMENT_TYPES` is the authority and `RefundIntegrityTest` pins it.
     */
    public function test_a_settled_refund_still_zeroes_the_orders_delivery_price(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store, 'cod');
        $refundId = $this->acceptedWholeOrderRefund($store, $order);

        $settled = $this->settle($operator, $order->fresh(), $refundId, '520', true);

        $this->assertSame(OrderRefundController::STATE_REFUNDED, (string) ($settled['status'] ?? ''),
            'PREMISE: an offline type settles. Response: ' . json_encode($settled));
        $this->assertSame(
            0.0,
            (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
            'THE CONTROL: the shipping really was refunded, so the order stops recording it as '
            . 'owed. A gate that also stopped THIS write would be J1\'s "never deduct shipping '
            . 'twice" broken in the other direction.'
        );
    }

    /**
     * THE CONSEQUENCE THE DEFECT ARRIVED AS: a second click on an unsettled approval used to
     * overwrite the recorded payout DOWNWARDS, because the first click had zeroed the column the
     * charge-shape question reads.
     *
     * Keyed on the `charge_shape` as well as the figure: 520.00 with a DECOMPOSABLE shape would be
     * a different defect, and `GAP-1117`'s own pin is keyed the same way for the same reason.
     */
    public function test_a_second_click_on_an_unsettled_approval_does_not_withhold_the_tax_it_already_recorded(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store, 'stripe');
        $refundId = $this->acceptedWholeOrderRefund($store, $order);

        $first = $this->settle($operator, $order->fresh(), $refundId, '520', true);

        $this->assertSame(540.0, (float) ($first['amount'] ?? 0),
            'PREMISE: the first click records the whole 540.00. Response: ' . json_encode($first));

        $entitlement = $this->entitlementFor($order);

        $this->assertSame(
            RefundIntegrityService::CHARGE_TAX_ON_TOP,
            (string) $entitlement['charge_shape'],
            'GAP-1220: the charge shape is a question about what the ORDER was charged, and the '
            . 'first click must not have changed the answer. `charge_does_not_decompose` here is '
            . 'the zeroed column defeating GAP-1117\'s fix persistently.'
        );
        $this->assertSame(20.0, (float) $entitlement['tax'],
            'and the recorded tax is still refundable');

        $second = $this->settle($operator, Order::find($order->id), $refundId, '520', true);

        $this->assertSame(540.0, (float) ($second['amount'] ?? 0),
            'and the second click records the same 540.00 rather than 520.00. Response: '
            . json_encode($second));
        $this->assertSame(
            540.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'THE FIGURE THE CUSTOMER IS OWED. 520.00 stored here is the payout record reduced by '
            . '20.00 of the customer\'s own tax, by a click that moved no money.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GAP-1221 — the audit row records the write
    |--------------------------------------------------------------------------
    */

    /**
     * A TICKED BOX ON A PARTIALLY RETURNED ORDER WRITES NOTHING, AND THE ROW NOW SAYS SO.
     *
     * The ceiling grants no shipping on a partial return (`$wholeOrderReturned ? … : 0.0`), so the
     * column is correctly untouched — and `audit_logs` recorded `shipping_zeroed: true` about it.
     */
    public function test_the_audit_row_records_the_column_that_was_written_and_not_the_box_that_was_ticked(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store, 'cod');
        $refundId = $this->acceptedPartialRefund($store, $order);

        $entitlement = $this->entitlementFor($order);

        $this->assertFalse((bool) $entitlement['whole_order_returned'],
            'PREMISE: a PARTIAL return, which is the state the box is on the screen of');
        $this->assertSame(0.0, (float) $entitlement['shipping'],
            'PREMISE: so the ceiling grants no shipping and the column must not be written');

        $settled = $this->settle($operator, Order::find($order->id), $refundId, '300', true);

        $this->assertSame(300.0, (float) ($settled['amount'] ?? 0),
            'PREMISE: the payout itself is unchanged by this row. Response: ' . json_encode($settled));
        $this->assertSame(20.0, (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
            'PREMISE: and the column really was left alone');

        $this->assertFalse($this->auditSaysTheShippingWasZeroed($refundId),
            'GAP-1221: `shipping_zeroed` is a claim about a column, and nothing wrote that column. '
            . 'A false statement in audit_logs is worse than a missing one, because the row is the '
            . 'durable record an operator reconstructs a payout from.'
        );
    }

    /** THE CONTROL: when the column really is zeroed, the row says so. */
    public function test_the_audit_row_records_the_zeroing_when_the_column_really_was_written(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store, 'cod');
        $refundId = $this->acceptedWholeOrderRefund($store, $order);

        $this->settle($operator, $order->fresh(), $refundId, '520', true);

        $this->assertSame(0.0, (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
            'PREMISE: this is the settled, whole-order, policy-on shape, so the column IS zeroed');
        $this->assertTrue($this->auditSaysTheShippingWasZeroed($refundId),
            'and the row records it. A constant `false` in that slot would satisfy the case above '
            . 'on its own.'
        );
    }

    /**
     * AND THE ROW IS FALSE FOR AN APPROVAL TOO, which is `GAP-1220` seen from the audit side: the
     * box was ticked, the ceiling granted the shipping, and no column moved because no money did.
     */
    public function test_the_audit_row_claims_no_zeroing_on_an_approval_that_settled_nothing(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store, 'stripe');
        $refundId = $this->acceptedWholeOrderRefund($store, $order);

        $this->settle($operator, $order->fresh(), $refundId, '520', true);

        $this->assertSame(20.0, (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
            'PREMISE: GAP-1220 — nothing settled, so nothing was zeroed');
        $this->assertFalse($this->auditSaysTheShippingWasZeroed($refundId),
            'so the row must not claim it was. The write and this key are now ONE expression '
            . 'computed once, which is why they cannot drift apart again.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GAP-1221 — the screen stops offering a control the server will not pay
    |--------------------------------------------------------------------------
    */

    /**
     * THE BOX IGNORED THE RETURN STATE, WHICH IS WHY A MERCHANT COULD TICK IT ON AN ORDER WHOSE
     * CEILING GRANTS NO SHIPPING AT ALL.
     *
     * `RefundPolicy`'s docblock says the box, the ceiling and the 422 are *"ONE answer"*. The
     * LITERAL property held — the 422 fires only when the policy is off, and the box renders only
     * when it is on, so no refusal ever contradicted a rendered box. The stronger sentence did
     * not: the shipping ARM also requires the whole order to have come back, and the box asked
     * about the policy and the plan alone.
     *
     * Driven over the REAL route, because the layout reads `Request::route()` and a direct
     * `show()` call renders nothing.
     */
    public function test_the_shipping_box_is_not_offered_on_an_order_whose_ceiling_grants_no_shipping(): void
    {
        [$operator, $store] = $this->tenant();
        $partial = $this->canonicalOrder($store, 'cod');
        $this->acceptedPartialRefund($store, $partial);

        $this->assertSame(0.0, (float) $this->entitlementFor($partial)['shipping'],
            'PREMISE: the ceiling grants no shipping on this order');

        $this->assertStringNotContainsString(
            'Refund Shipping Amount',
            $this->screen($operator, $partial),
            'GAP-1221: the screen offered a control whose only effect is to add a delivery charge '
            . 'the server will not pay, and whose tick was then recorded in audit_logs as a '
            . 'column write. GAP-1102 closed the policy axis of this disagreement; this is the '
            . 'return-state axis it did not cover.'
        );
    }

    /** THE CONTROL: the box IS still offered where the server really will pay the shipping. */
    public function test_the_shipping_box_is_still_offered_on_a_whole_order_return(): void
    {
        [$operator, $store] = $this->tenant();
        $whole = $this->canonicalOrder($store, 'cod');
        $this->acceptedWholeOrderRefund($store, $whole);

        $this->assertSame(20.0, (float) $this->entitlementFor($whole)['shipping'],
            'PREMISE: the ceiling grants the shipping here');

        $this->assertStringContainsString(
            'Refund Shipping Amount',
            $this->screen($operator, $whole),
            'THE CONTROL. A screen that simply dropped the box would satisfy the case above and '
            . 'remove a disclosed, payable refund component, which is the opposite error.'
        );

        /*
         * AND IN BOTH DIRECTIONS, because CLAUDE.md requires it of any UI change and because a
         * control that renders only in English is a control half the merchants do not have. The
         * markup is untouched -- only the render CONDITION moved -- so this asserts that the
         * condition is direction-neutral rather than re-checking the layout.
         *
         * The locale is set on the PRINCIPAL: `SetLocate` is appended to the whole `web` group and
         * reads `users.language`, so an `app()->setLocale()` from the test body is overwritten
         * before the view renders.
         */
        DB::table('users')->where('id', $operator->id)->update(['language' => 'ar']);
        (new User)->flushCache();

        $this->assertStringContainsString(
            'مبلغ شحن الإرجاع',
            $this->screen($operator, $whole),
            'an Arabic merchant is offered the same control'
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

        /* The store's disclosed policy: shipping IS refundable. `GAP-1100` made this a premise of
           every case that measures a shipping-bearing ceiling. */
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

    /**
     * The canonical 500 goods / 20 shipping / 20 tax order, charged and paid 540.00.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * `GAP-1231` — THE *"PAID 540.00"* IN THAT SENTENCE WAS NEVER WRITTEN, AND ONE CASE WAS BORN
     * RED BECAUSE OF IT
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * This file's own header states the fixture as *"`final_price` 540.00, **`paid_amount`
     * 540.00**"*. The second half was prose: `makeOrder()` saves the order, `OrderFinancialService`
     * writes the ledger row **`payment_status = 'unpaid'`, `paid_amount = 0`**, and nothing here
     * ever corrected it. Measured 2026-12-02 on the integration tip: `ledger={"…","payment_status":
     * "unpaid","paid_amount":0,"customer_total":540,…}` beside `orders.payment_status = 'Paid'`.
     *
     * **THOSE TWO ROWS DISAGREEING IS THE EXACT SHAPE `F4` EXISTS TO RESOLVE**, and the engine
     * resolved it the documented way: with no authoritative ledger figure, `amountActuallyPaid()`
     * takes the order's own `final_price` as the stand-in — and `Order::product_return()` has
     * already written that column DOWN by what came back. So on a partially returned order the
     * paid bound was **240.00** (540.00 less the returned 300.00 line), and
     * `test_the_audit_row_records_the_column_that_was_written_and_not_the_box_that_was_ticked`
     * failed its own premise: *"Failed asserting that 240.0 is identical to 300.0"*, with
     * `capped: true` and *"the amount was reduced to the total recorded for this order"*.
     *
     * **THE ENGINE IS RIGHT AND WAS NOT CHANGED.** `RefundIntegrityService` and this file are
     * byte-identical to `02dbf1efd`, the commit that created this file, and `5ac0a60c5` — `J49`(B),
     * which made the bound read the STORED total — is an ancestor of it. So the case was **red the
     * moment it merged**; the *"settled 300.00"* in the header was measured before that bound
     * existed. Verified by removing an unrelated lane's working changes and re-running: still
     * 240.00.
     *
     * **AND RAISING THE BOUND WOULD BE A REAL DEFECT, which is why the fix is here and not there.**
     * `RefundIntegrityService` records that handing the reconstructed 540.00 to that call was *the
     * first form of the `J49`(B) fix*, and that
     * `RefundSettlementCarriesTheTaxTest::test_a_line_return_then_a_cod_collection_does_not_make_the_rest_unrefundable`
     * caught it: in the COD chain the written-down total IS what the driver collected, so the
     * reconstruction admitted *"a refund of more than twice what was taken"*. That test still pins
     * `bound_amount` at **240.00** by name. This fixture is indistinguishable from that chain —
     * `cod`, `payment_status = 'Paid'`, no ledger figure, one line returned — so the engine cannot
     * and must not tell them apart.
     *
     * **SO THE LEDGER IS NOW WRITTEN TO SAY WHAT THE HEADER ALWAYS CLAIMED**, which makes the
     * authoritative `BOUND_PAID_AMOUNT` arm the one that answers and takes the `F4` stand-in out of
     * every case in this file. That is a repair to the instrument, not a relaxation: these cases are
     * about a shipping COLUMN and an AUDIT ROW, and keying them on a stand-in that an unrelated
     * owner-reserved area (`GAP-1223`, `GAP-1225`) is still moving would make them go red for
     * reasons with nothing to do with their subject.
     */
    private function canonicalOrder(Store $store, string $paymentType): Order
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
            'payment_type' => $paymentType, 'payment_status' => 'Paid',
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ]);

        $this->recordTheLedgerPayment($order);

        return $order;
    }

    /**
     * The ledger says the 540.00 arrived — the half of this fixture's stated premise that was prose.
     *
     * `UPDATE` and not `insert`: `OrderFinancialService` already wrote a row for the saved order and
     * `store_order_financials.order_id` is UNIQUE. The affected-row count is asserted so that a
     * change to that writer cannot turn this into a silent no-op and hand the cases back to the
     * `F4` stand-in — which is precisely how the premise went missing the first time.
     */
    private function recordTheLedgerPayment(Order $order): void
    {
        $updated = DB::table('store_order_financials')
            ->where('order_id', $order->id)
            ->update(['paid_amount' => 540, 'payment_status' => 'paid', 'remaining_amount' => 0]);

        $this->assertSame(1, $updated,
            'PREMISE: the ledger row OrderFinancialService writes must exist and be the one updated, '
            . 'or every bound in this file silently falls back to the F4 order-total stand-in');

        $this->assertSame(
            540.0,
            (float) DB::table('store_order_financials')->where('order_id', $order->id)->value('paid_amount'),
            'PREMISE: and it must record the payment this fixture has always claimed'
        );
    }

    /** @return array<string, mixed> */
    private function entitlementFor(Order $order): array
    {
        return app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );
    }

    /** Every line, through the LINE-RETURN door — the one that stamps `return: 1`. */
    private function acceptedWholeOrderRefund(Store $store, Order $order): int
    {
        $this->returnLines($order, [501, 502]);

        return $this->acceptedRefundRow($store, $order, [[501, 3], [502, 2]], 500);
    }

    /** One line of two, so the order is PARTIALLY returned and the shipping arm is 0.00. */
    private function acceptedPartialRefund(Store $store, Order $order): int
    {
        $this->returnLines($order, [501]);

        return $this->acceptedRefundRow($store, $order, [[501, 3]], 300);
    }

    /** @param array<int, int> $productIds */
    private function returnLines(Order $order, array $productIds): void
    {
        foreach ($productIds as $productId) {
            $this->assertSame('success', Order::product_return([
                'product_id' => $productId, 'variant_id' => 0, 'order_id' => $order->id,
            ])['status'], 'PREMISE: the line-return door must accept the line');
        }
    }

    /** @param array<int, array{0: int, 1: int}> $lines */
    private function acceptedRefundRow(Store $store, Order $order, array $lines, $subTotal): int
    {
        $payload = [];

        foreach ($lines as [$productId, $quantity]) {
            $payload[] = [
                'product_refund_id' => $productId, 'return_price' => 'P', 'quantity' => $quantity,
            ];
        }

        return (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id,
            'refund_status' => OrderRefundController::STATE_ACCEPT,
            'refund_reason' => 'Other',
            'custom_refund_reason' => 'x',
            'product_refund_id' => json_encode($payload),
            'product_refund_price' => $subTotal,
            'refund_amount' => 0,
            'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function settle(User $as, Order $order, int $refundId, string $amount, bool $tickShipping): array
    {
        $this->actingAs($as, 'web');

        $response = (new OrderRefundController())->RefundAmonut(
            Request::create('/', 'POST', [
                'refundId' => $refundId,
                'refund_amount' => $amount,
                'isTrendingChecked' => $tickShipping ? 'true' : 'false',
            ]),
            $order->id
        );

        $this->assertSame(200, $response->status(),
            'PREMISE: the settlement door must have been reached. Response: ' . $response->getContent());

        return (array) json_decode((string) $response->getContent(), true);
    }

    /**
     * The `refund.settled` row's own claim about the column.
     *
     * Read out of `new_values` rather than asserted as a substring: `shipping_zeroed` is a JSON
     * boolean and `false` would also satisfy a search for the key's name.
     */
    private function auditSaysTheShippingWasZeroed(int $refundId): bool
    {
        $row = DB::table('audit_logs')
            ->where('action', 'refund.settled')
            ->where('subject_id', $refundId)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($row,
            'PREMISE: the settled payout must have recorded an audit row at all. Without one this '
            . 'case asserts nothing, which is how a "no false claim" assertion passes vacuously.');

        $values = (array) json_decode((string) $row->new_values, true);

        $this->assertArrayHasKey('shipping_zeroed', $values,
            'PREMISE: and that row must still carry the key. A removed key is not a fix — it is '
            . 'the same loss of the record, silently.');

        return (bool) $values['shipping_zeroed'];
    }

    /** The merchant's refund screen over its real route, which is the only way the layout renders. */
    private function screen(User $as, Order $order): string
    {
        $response = $this->actingAs($as->fresh(), 'web')
            ->get('/refund-request/' . \Illuminate\Support\Facades\Crypt::encrypt($order->id));

        $this->assertSame(200, $response->status(),
            'PREMISE: the refund screen must render. `show()` catches every throwable and '
            . 'redirects with "Something Went wrong.", so a broken fixture reads as an absent box.');

        $html = $response->getContent();

        /* The block's own marker rather than one of its labels: every label is translated, so an
           English premise would fail on the Arabic leg for a reason that has nothing to do with
           what is being measured. */
        $this->assertStringContainsString('data-ss-refund-breakdown', $html,
            'PREMISE: and the entitlement block must be on it, so an absent shipping box is a '
            . 'decision this screen made rather than a block that did not render at all.');

        return $html;
    }
}
