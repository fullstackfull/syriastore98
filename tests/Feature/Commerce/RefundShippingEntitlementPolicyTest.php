<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Store;
use App\Models\User;
use App\Services\RefundIntegrityService;
use App\Services\RefundPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-1100` / `J1` — THE **ENTITLEMENT** HONOURS THE DISCLOSED DEDUCT-SHIPPING POLICY, NOT JUST
 * THE CLIENT FLAG.
 * =================================================================================================
 *
 * THE OWNER'S RULING, VERBATIM (2026-12-02): *"Honour the merchant's disclosed deduct-shipping
 * refund policy where applicable. **Never deduct shipping twice. Do not apply retrospective
 * financial changes.** Preserve statutory and customer refund rights."*
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT WAS WRONG, AND IT WAS LIVE
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `J1`'s first enforcement gated **the client flag** (`isTrendingChecked`) and nothing else, while
 * `RefundIntegrityService::refundEntitlementLimit()`'s shipping arm read
 *
 *     $shipping = $wholeOrderReturned ? $this->toAmount($order->delivery_price ?? null) : 0.0;
 *
 * — unconditional, consulting no policy at all. So the GATE guarded a flag and the MONEY was
 * granted regardless. MEASURED at the parent commit, store with `shiping_deduct = 0`, canonical
 * 500 goods / 20 shipping / 20 tax order, both lines back through the line-return door, POST
 * `refund_amount=540` **without the flag**:
 *
 *     entitlement        shipping 20.00   limit 540.00   basis returned_goods_shipping_and_tax
 *     response           HTTP 200   amount 540.00   capped false
 *     order_refunds      refund_amount 540.00   refund_status Refunded
 *     orders             delivery_price 20.00 (NOT zeroed)   final_price 520.00
 *
 * The 20.00 of shipping went to the customer AND stayed on the order as owed — which is the
 * "twice" the ruling names, in the direction that costs the merchant. The 422 never fires because
 * the request never mentions the flag, and the flag is not what grants the money.
 *
 * Right number under `J1` for that store is **520.00**: goods 500.00 + tax 20.00, no shipping.
 *
 * WHY NOTHING SAW IT. `ShippingRefundPolicyTest` drove the ticked arm against a policy-OFF store
 * and both arms against a policy-ON store; its unticked case **asserted this hole as intended
 * behaviour** and is revised in the same change, its old reasoning kept verbatim. That case's
 * FORMER NAME is deliberately not written here: this repository's own rule is that a citation of a
 * renamed test is worse than none, because it can assert the opposite of what the code does. It is
 * now `ShippingRefundPolicyTest::test_an_unticked_request_is_not_refused_by_this_gate_but_is_still_bounded_by_the_policy`.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * THE POLICY IS NOW READ WHERE THE MONEY IS DECIDED, AND IT IS STILL EXACTLY ONE DOOR
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The read moved from `OrderRefundController::RefundAmonut()` to
 * `RefundIntegrityService::refundEntitlementLimit()`, and the controller now reads the
 * entitlement's own `shipping_offered` rather than asking a second time. That is deliberate and
 * `RefundPolicyEnforcementTest::test_the_shipping_deduction_toggle_is_read_at_exactly_one_door`'s
 * expected set moved with it: the toggle decides WHAT MAY BE REFUNDED, so it belongs beside the
 * ceiling, and one answer now serves the ceiling, the refusal, the screen's breakdown AND the
 * screen's own render condition — which is what closes the screen/server disagreement the policy
 * class's docblock records (`GAP-1102`).
 *
 * **NOT A RETROSPECTIVE CHANGE**, by the ruling's third sentence: nothing stored is revisited. The
 * entitlement is computed per request, and a store that has not saved the Refund tab sees exactly
 * the goods and tax it was always entitled to — the shipping arm is the only thing that narrows.
 *
 * **STATUTORY AND CUSTOMER RIGHTS PRESERVED**, by the fourth: the goods and the recorded tax are
 * refundable exactly as before. It is the shipping component alone that a store which has
 * disclosed a deduct-shipping policy does not pay.
 */
class RefundShippingEntitlementPolicyTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * PREMISE: the fixture reaches the arm under test at all.
     *
     * Without this every figure below could be the order-total fallback, which has shipping 0.00
     * for a reason that has nothing to do with the policy.
     */
    public function test_premise_the_whole_order_return_reaches_the_shipping_arm(): void
    {
        [, $store] = $this->tenant(shippingOffered: true);
        $order = $this->canonicalOrder($store);
        $this->returnEveryLine($order);

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertTrue((bool) $entitlement['whole_order_returned'],
            'PREMISE: J49(B) makes this a whole-order return, which is the only shape whose '
            . 'ceiling has a shipping arm at all');
        $this->assertSame(20.0, (float) $entitlement['shipping'],
            'PREMISE: and with the policy ON the recorded shipping is granted, once');
        $this->assertSame(540.0, (float) $entitlement['limit'],
            'PREMISE: goods 500 + shipping 20 + tax 20');
    }

    /** THE DEFECT: a store that discloses a deduct-shipping policy grants no shipping. */
    public function test_the_entitlement_grants_no_shipping_when_the_store_does_not_offer_it(): void
    {
        [, $store] = $this->tenant(shippingOffered: false);
        $order = $this->canonicalOrder($store);
        $this->returnEveryLine($order);

        $this->assertFalse(RefundPolicy::allows(RefundPolicy::SHIPPING_DEDUCT, $store->id),
            'PREMISE: the store has disclosed that shipping is deducted');

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(0.0, (float) $entitlement['shipping'],
            'J1: the store\'s disclosed policy is that shipping is not refunded, so the ceiling '
            . 'may not grant it. 20.00 here is the live defect GAP-1100 records.');
        $this->assertSame(520.0, (float) $entitlement['limit'],
            'so the ceiling is goods 500 + tax 20 = 520.00, not 540.00');
        $this->assertFalse((bool) $entitlement['shipping_offered'],
            'and the entitlement SAYS which answer it took, so the refusal, the screen and the '
            . 'ceiling cannot disagree about one merchant\'s disclosed terms');
        $this->assertSame(
            RefundIntegrityService::SHIPPING_WITHHELD_POLICY,
            (string) $entitlement['shipping_source'],
            'keyed on the REASON: 0.00 shipping is also what a partial return answers, and those '
            . 'are opposite facts'
        );
    }

    /** THE CONTROL. The same order in a store that DOES offer it keeps the shipping. */
    public function test_the_entitlement_grants_the_shipping_when_the_store_does_offer_it(): void
    {
        [, $store] = $this->tenant(shippingOffered: true);
        $order = $this->canonicalOrder($store);
        $this->returnEveryLine($order);

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(20.0, (float) $entitlement['shipping'],
            'the control: without it a gate that withheld the shipping from everybody would read '
            . 'as a correct policy gate');
        $this->assertTrue((bool) $entitlement['shipping_offered']);
        $this->assertSame(
            RefundIntegrityService::SHIPPING_RECORDED_WHOLE_ORDER,
            (string) $entitlement['shipping_source']
        );
    }

    /**
     * AND THE PAYOUT FOLLOWS, which is the figure that matters.
     *
     * Driven through the real door with NO flag, because that is the shape the screen posts by
     * default and the shape in which this reached a customer.
     */
    public function test_an_unflagged_request_pays_no_shipping_in_a_store_that_does_not_offer_it(): void
    {
        [$operator, $store] = $this->tenant(shippingOffered: false);
        $order = $this->canonicalOrder($store);
        $refundId = $this->acceptedWholeOrderRefund($store, $order);

        $settled = $this->settle($operator, $order->fresh(), $refundId, '540', false);

        $this->assertSame(520.0, (float) ($settled['amount'] ?? 0),
            'J1: 500 goods + 20 recorded tax. 540.00 is the live defect — the shipping paid out '
            . 'against a disclosed policy that forbids it. Response: ' . json_encode($settled));
        $this->assertTrue((bool) ($settled['capped'] ?? false),
            'and the merchant is TOLD the figure was reduced, rather than being handed a quiet '
            . 'correction on a money path');
        $this->assertSame(520.0, (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'and 520.00 is what the refund row records');
        $this->assertSame(20.0, (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
            'NOT ZEROED: the shipping was not refunded, so the order still records it as owed. '
            . 'Zeroing it as well would be the second deduction J1 forbids.');
    }

    /**
     * `GAP-1222` — AND THE SENTENCE THE MERCHANT READS NAMES THE CEILING THAT APPLIED.
     * =============================================================================================
     *
     * The case above asserts `capped === true` and not the MESSAGE, and that is exactly where this
     * defect lived. `GAP-1100` introduced `BASIS_GOODS_AND_TAX` at `refundEntitlementLimit()`'s
     * `elseif ($tax > 0)` arm — the ceiling of a whole-order return in a store whose disclosed
     * policy withholds the shipping — and the capped-message `match` at the end of
     * `RefundAmonut()` grew no arm for it. The constant was written at one site and read nowhere.
     *
     * MEASURED at the parent commit on exactly this state (policy OFF, whole order back, 540.00
     * posted): `basis = returned_goods_and_tax`, `limit = 520.00`, `capped = true`, and the
     * merchant was told *"The amount was reduced to the order total."* — the `default` arm. The
     * order total is **540.00** and the amount was reduced to **520.00**, because their own
     * disclosed policy withheld the shipping. That is `GAP-316`: the sentence names a figure that
     * is not the ceiling, so the merchant retries against the wrong number and is refused
     * identically.
     *
     * REACHABLE WITHOUT A CRAFTED POST, which is why it is not cosmetic: the figure the screen
     * posts is the shopper's own `product_refund_price` cell, and a request whose returned goods
     * are worth more than the policy-narrowed ceiling caps on the ordinary path.
     */
    public function test_the_capped_sentence_names_the_goods_and_tax_ceiling_rather_than_the_order_total(): void
    {
        [$operator, $store] = $this->tenant(shippingOffered: false);
        $order = $this->canonicalOrder($store);
        $refundId = $this->acceptedWholeOrderRefund($store, $order);

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(
            RefundIntegrityService::BASIS_GOODS_AND_TAX,
            (string) $entitlement['basis'],
            'PREMISE: this is the basis with no arm. If the basis has changed, the sentence this '
            . 'case is about is no longer the one the merchant reads.'
        );
        $this->assertSame(520.0, (float) $entitlement['limit'], 'PREMISE: goods 500 + tax 20');

        $settled = $this->settle($operator, $order->fresh(), $refundId, '540', false);

        $this->assertTrue((bool) ($settled['capped'] ?? false),
            'PREMISE: the cap must have bitten, or there is no sentence to check. Response: '
            . json_encode($settled));

        $message = (string) ($settled['message'] ?? '');

        $this->assertStringContainsString(
            'the value of the returned goods plus the tax paid',
            $message,
            'GAP-1222 / GAP-316: the sentence must name the ceiling that applied. Message: ' . $message
        );
        $this->assertStringNotContainsString(
            'reduced to the order total',
            $message,
            'and must NOT name the order total, which is 540.00 while the ceiling is 520.00. A '
            . 'merchant told the wrong ceiling retries against the wrong number.'
        );
    }

    /**
     * `GAP-1222` — THE CONTROL, and it is what stops the arm above being satisfied by a sentence
     * that is wrong somewhere else: the FIVE existing bases keep their own sentences.
     *
     * The shipping-bearing ceiling of the same order in a store that offers the refund is
     * `returned_goods_shipping_and_tax`, and it must still say so.
     */
    public function test_the_shipping_bearing_ceiling_keeps_its_own_capped_sentence(): void
    {
        [$operator, $store] = $this->tenant(shippingOffered: true);
        $order = $this->canonicalOrder($store);
        $refundId = $this->acceptedWholeOrderRefund($store, $order);

        /* 600.00 is above the 540.00 ceiling, so the cap bites on the shipping-bearing basis. */
        $settled = $this->settle($operator, $order->fresh(), $refundId, '600', false);

        $this->assertTrue((bool) ($settled['capped'] ?? false),
            'PREMISE: the cap must have bitten. Response: ' . json_encode($settled));
        $this->assertStringContainsString(
            'the shipping charged and the tax paid',
            (string) ($settled['message'] ?? ''),
            'THE CONTROL: the existing arm is untouched. Message: ' . json_encode($settled)
        );
    }

    /** THE CONTROL on the payout: the same request in a store that offers it pays the shipping. */
    public function test_an_unflagged_request_in_a_store_that_offers_it_still_reaches_the_ceiling(): void
    {
        [$operator, $store] = $this->tenant(shippingOffered: true);
        $order = $this->canonicalOrder($store);
        $refundId = $this->acceptedWholeOrderRefund($store, $order);

        $settled = $this->settle($operator, $order->fresh(), $refundId, '540', false);

        $this->assertSame(540.0, (float) ($settled['amount'] ?? 0),
            'the control: the policy is on, so the whole 540.00 remains payable. Response: '
            . json_encode($settled));
    }

    /**
     * `GAP-1117` — WITHHOLDING THE SHIPPING MUST NOT WITHHOLD THE **TAX**. A DEFECT THIS SLICE'S
     * OWN FIX INTRODUCED, found while measuring `GAP-1100`'s severity.
     *
     * The shipping arm narrows a COMPONENT. `howTheTaxWasCharged()` asks whether the recorded tax
     * is already inside the line prices, and its arithmetic is about HOW THE ORDER WAS CHARGED —
     * its own docblock calls it *"a question about the four figures the ORDER itself recorded"*.
     * Handed the narrowed component, `excess = cents(500 + 0 + 20) − cents(540)` is NEGATIVE, which
     * since `GAP-1104` answers `CHARGE_NOT_DECOMPOSABLE`, so `settlementAmount()`'s tax completion
     * was withheld too. MEASURED: the policy-OFF payout fell to **500.00** where `J39`'s tax
     * ruling — unconditional on a whole-order return — makes it 520.00. The customer lost 20.00 of
     * their own tax because of the merchant's shipping policy.
     *
     * Fixed by passing the order's RECORDED shipping to the charge-shape question while the
     * entitlement component stays narrowed. Keyed on the SHAPE as well as the figure, because
     * 500.00 and a decomposable shape would be a different defect from 500.00 and an
     * undecomposable one.
     */
    public function test_withholding_the_shipping_does_not_also_withhold_the_customers_tax(): void
    {
        [$operator, $store] = $this->tenant(shippingOffered: false);
        $order = $this->canonicalOrder($store);
        $refundId = $this->acceptedWholeOrderRefund($store, $order);

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(0.0, (float) $entitlement['shipping'],
            'PREMISE: the shipping really is withheld');
        $this->assertSame(20.0, (float) $entitlement['tax'],
            'and the recorded tax is NOT: J39\'s tax sentence is unconditional on a whole-order '
            . 'return and says nothing about the shipping policy');
        $this->assertSame(
            RefundIntegrityService::CHARGE_TAX_ON_TOP,
            (string) $entitlement['charge_shape'],
            'GAP-1117: the charge shape is computed from the order\'s RECORDED shipping, so the '
            . 'order still decomposes. charge_does_not_decompose here means the narrowed component '
            . 'was passed to the tax question, which withholds the completion and costs the '
            . 'customer their own tax.'
        );

        $settled = $this->settle($operator, $order->fresh(), $refundId, '500', false);

        $this->assertSame(520.0, (float) ($settled['amount'] ?? 0),
            'so the screen\'s own figure still recovers the tax: 500 goods + 20 recorded tax. '
            . '500.00 is the second reduction nobody ruled. Response: ' . json_encode($settled));
    }

    /**
     * **HOW FAR THIS ACTUALLY REACHED, MEASURED RATHER THAN ASSERTED — AND IT IS NARROWER THAN
     * "LIVE".**
     *
     * The review reported `GAP-1100` as live today, and the ceiling really did admit money the
     * store's disclosed policy forbids. But the SCREEN cannot post the figure that collects it.
     * `resources/views/order/refund_details.blade.php` has no editable amount input: the refund
     * button posts the TEXT of a rendered cell (`$("td.refunded_amount b").text()`), which is the
     * refund request's own `product_refund_price`, and the only thing that raises it is the shipping
     * box's `updateFinalPrice` POST — **and that box renders only when the policy is ON**. So in a
     * store that discloses a deduction the merchant can post the goods and nothing else, and the
     * payout is goods + recorded tax either way.
     *
     * THE 540.00 THEREFORE NEEDED A HAND-CRAFTED POST, which is the same severity shape
     * `GAP-398` records for the tax completion. That does not make the ceiling correct — a bound
     * that admits what the policy forbids is a control defect whether or not the shipped client
     * exercises it — but the row says so, because "live payout" and "control defect reachable by a
     * crafted request" are different facts and a reader will act on them differently.
     *
     * ASSERTED, so the severity claim cannot decay: if the view grows an editable amount input, or
     * the cell starts carrying the shipping for a policy-OFF store, this case fails and the row's
     * severity has to be re-read.
     */
    public function test_the_screens_own_figure_pays_the_same_either_way_so_the_overpayout_needed_a_crafted_post(): void
    {
        $payouts = [];

        foreach ([true, false] as $offered) {
            [$operator, $store] = $this->tenant(shippingOffered: $offered);
            $order = $this->canonicalOrder($store);
            $refundId = $this->acceptedWholeOrderRefund($store, $order);

            /* 500.00 is `order_refunds.product_refund_price` for this fixture, i.e. the text of the
               cell the refund button posts when no shipping box has raised it. */
            $this->assertSame(
                500.0,
                (float) DB::table('order_refunds')->where('id', $refundId)->value('product_refund_price'),
                'PREMISE: the figure the screen posts is the refund row\'s own recorded goods'
            );

            $settled = $this->settle($operator, $order->fresh(), $refundId, '500', false);
            $payouts[$offered ? 'offered' : 'withheld'] = (float) ($settled['amount'] ?? -1);
        }

        $this->assertSame(520.0, $payouts['withheld'],
            'policy OFF: goods 500 + recorded tax 20, and the shipping box does not render, so '
            . 'this is the only figure the screen can post');
        $this->assertSame(520.0, $payouts['offered'],
            'policy ON, box untouched: the same. So the two states differ only in what a CRAFTED '
            . 'request can collect, which is what GAP-1100\'s severity turns on.');

        $source = file_get_contents(base_path('resources/views/order/refund_details.blade.php'));
        $this->assertSame(
            0,
            preg_match('/<input[^>]*name=(["\'])refund_amount\1/', (string) $source),
            'and the view still has NO editable refund amount input. If it grows one, the crafted '
            . 'POST becomes a click and GAP-1100\'s severity has to be re-read.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store} */
    private function tenant(bool $shippingOffered): array
    {
        [, $store] = $this->makeTenant();
        $operator = $this->makePlatformAdmin([
            'current_store' => $store->id,
            'plan_id' => $this->planWithShipping()->id,
        ]);

        if ($shippingOffered) {
            DB::table('order_refund_settings')->insert([
                'name' => 'shiping_deduct', 'is_active' => 1, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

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

    private function canonicalOrder(Store $store): Order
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
            'payment_type' => 'pos', 'payment_status' => 'Paid',
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ]);
    }

    private function returnEveryLine(Order $order): void
    {
        foreach ([501, 502] as $productId) {
            $this->assertSame('success', Order::product_return([
                'product_id' => $productId, 'variant_id' => 0, 'order_id' => $order->id,
            ])['status'], 'PREMISE: the line-return door must accept both lines');
        }
    }

    private function acceptedWholeOrderRefund(Store $store, Order $order): int
    {
        $this->returnEveryLine($order);

        $refundId = (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id,
            'refund_status' => 'Accept',
            'refund_reason' => 'Other',
            'custom_refund_reason' => 'x',
            'product_refund_id' => json_encode([
                ['product_refund_id' => 501, 'return_price' => 'P', 'quantity' => 3],
                ['product_refund_id' => 502, 'return_price' => 'P', 'quantity' => 2],
            ]),
            'product_refund_price' => 500,
            'refund_amount' => 0,
            'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame('Accept', (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'PREMISE: the refund must be in the one state the settlement door accepts');

        return $refundId;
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
}
