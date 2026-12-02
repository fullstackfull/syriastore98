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
 * `J1` — THE DISCLOSED DEDUCT-SHIPPING POLICY, AND SHIPPING COUNTED EXACTLY ONCE.
 * =================================================================================================
 *
 * THE OWNER'S RULING, VERBATIM (2026-12-02): *"Honour the merchant's disclosed deduct-shipping
 * refund policy where applicable. **Never deduct shipping twice.** Do not apply retrospective
 * financial changes. Preserve statutory and customer refund rights."*
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * TWO HALVES, AND THE SECOND IS A **PINNED NEGATIVE** RATHER THAN A FIX
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * **HALF ONE — THE POLICY IS NOW HONOURED.** `shiping_deduct` gated markup and nothing else;
 * `RefundPolicy`'s docblock records at length why engineering declined to enforce it without a
 * ruling, and `RefundPolicyEnforcementTest` pinned that non-enforcement in a case whose message was
 * *"If this assertion fails, somebody has enforced it: read GAP-140's row and get an owner decision
 * first."* `J1` is that decision, and that case is now
 * `RefundPolicyEnforcementTest::test_the_shipping_deduction_toggle_is_read_at_exactly_one_door`,
 * inverted rather than deleted. Measured here: a
 * hand-crafted `isTrendingChecked=true` against a store whose policy is OFF used to zero
 * `orders.delivery_price` and have the shipping added to the payout; it is now refused with the
 * cause named, and nothing is written.
 *
 * **HALF TWO — "NEVER DEDUCT SHIPPING TWICE" IS ALREADY TRUE, AND THAT IS WORTH ASSERTING RATHER
 * THAN ASSUMING.** I looked for a double count and did not find one: the ceiling, the posted figure
 * and the settlement recompute each read `orders.delivery_price` once, and the flag zeroes the
 * column inside the same transaction AFTER the ceiling is computed. **But the `J49`(B) fix in this
 * same workstream widened the ceiling to include the shipping for a population that previously got
 * none**, which is exactly the change that could introduce a second count — so the property is
 * pinned in the shape CLAUDE.md prescribes for a refuted lead: a negative that cannot decay, so a
 * regression says so instead of passing.
 *
 * MEASURED FIGURES on the canonical 500 goods / 20 shipping / 20 tax order, whole-order return
 * through the line-return door, policy ON, this file:
 *
 *     box ticked   payout 540.00   = 500 goods + 20 shipping + 20 tax   delivery_price -> 0.00
 *     box unticked payout 520.00   = 500 goods +  0 shipping + 20 tax   delivery_price -> 20.00
 *
 * The difference between the two payouts is **exactly the recorded shipping, once**.
 */
class ShippingRefundPolicyTest extends SecurityTestCase
{
    use RefreshDatabase;

    /*
    |--------------------------------------------------------------------------
    | §A — the policy is honoured
    |--------------------------------------------------------------------------
    */

    /**
     * PREMISE: the gate is wired to the same row the settings screen writes, and it is default-deny.
     *
     * Without this, every refusal below could be a refusal for some other reason.
     */
    public function test_premise_the_policy_gate_reads_the_stores_own_row(): void
    {
        [, $store] = $this->tenant(shippingOffered: false);

        $this->assertSame('shiping_deduct', RefundPolicy::SHIPPING_DEDUCT,
            'the constant must be the column value the settings screen writes, or the gate asks '
            . 'about a row nobody sets');
        $this->assertFalse(RefundPolicy::allows(RefundPolicy::SHIPPING_DEDUCT, $store->id),
            'absent is OFF — `order_refund_settings` is seeded by nothing and a row appears only '
            . 'when a merchant saves the Refund tab, so "never configured" and "configured off" '
            . 'are the same claim to the merchant');

        DB::table('order_refund_settings')->insert([
            'name' => 'shiping_deduct', 'is_active' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertTrue(RefundPolicy::allows(RefundPolicy::SHIPPING_DEDUCT, $store->id),
            'and the gate can answer YES, so a refusal below is about the policy and not about a '
            . 'gate that always refuses');
    }

    /** The hand-crafted POST a store with the policy OFF is now refused, with the cause named. */
    public function test_the_shipping_flag_is_refused_when_the_store_does_not_offer_it(): void
    {
        [$operator, $store] = $this->tenant(shippingOffered: false);
        $order = $this->canonicalOrder($store);
        $refundId = $this->acceptedWholeOrderRefund($store, $order);

        $before = (float) DB::table('orders')->where('id', $order->id)->value('delivery_price');
        $this->assertSame(20.0, $before, 'PREMISE: the order records a delivery charge to lose');

        $response = $this->settleRaw($operator, $order->fresh(), $refundId, '520', true);

        $this->assertSame(422, $response->status(),
            'J1: the store discloses that shipping is deducted, so the shipping component may not '
            . 'be included. Response: ' . $response->getContent());

        /*
         * KEYED ON THE REASON, not on the status. A 422 on this door is also what the nil-ceiling
         * arms answer, so a status assertion alone cannot tell "the policy refused this" from
         * "nothing was recorded as paid" — which is the refusal-without-its-reason trap.
         */
        $this->assertStringContainsString(
            'does not offer a shipping refund',
            (string) $response->getContent(),
            'and the merchant is told WHICH setting, so they can act on it'
        );

        $this->assertSame(20.0, (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
            'NOTHING WAS WRITTEN: the delivery charge still stands. A refusal that had already '
            . 'zeroed the column would be the retrospective financial change J1 forbids.');
        $this->assertSame('Accept', (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'and the refund did not move');
        $this->assertSame(0.0, (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'and nothing was paid out');
    }

    /**
     * THE CONTROL, and it is the assertion that stops the case above passing vacuously.
     *
     * The same request against a store whose policy IS on must succeed. Without it, a gate that
     * refused every request would read as a correct policy gate.
     */
    public function test_the_same_request_is_accepted_when_the_store_does_offer_it(): void
    {
        [$operator, $store] = $this->tenant(shippingOffered: true);
        $order = $this->canonicalOrder($store);
        $refundId = $this->acceptedWholeOrderRefund($store, $order);

        $settled = $this->settle($operator, $order->fresh(), $refundId, '520', true);

        $this->assertSame(540.0, (float) ($settled['amount'] ?? 0),
            'the policy is on, so the whole 540.00 is payable: the screen posts 520.00 with the '
            . 'box ticked (goods + shipping) and J39-a completes it with the 20.00 of recorded '
            . 'tax. Response: ' . json_encode($settled));
        $this->assertFalse((bool) ($settled['capped'] ?? true),
            'and it is NOT capped — a figure that only matched because the ceiling clamped it '
            . 'would pass this case for the wrong reason, which is how the first form of it read '
            . '540.00 from a posted 540.00');
        $this->assertSame(0.0, (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
            'and the flag did what it has always done');
    }

    /** A request that does NOT tick the box is unaffected by the policy, either way. */
    public function test_a_request_without_the_flag_is_never_refused_by_this_gate(): void
    {
        foreach ([true, false] as $offered) {
            [$operator, $store] = $this->tenant(shippingOffered: $offered);
            $order = $this->canonicalOrder($store);
            $refundId = $this->acceptedWholeOrderRefund($store, $order);

            $settled = $this->settle($operator, $order->fresh(), $refundId, '500', false);

            $this->assertSame(520.0, (float) ($settled['amount'] ?? 0),
                'policy ' . var_export($offered, true) . ': an unticked request asks for no '
                . 'shipping, so this gate has no opinion about it. A gate that refused here would '
                . 'block every ordinary refund in a store that has not saved the Refund tab — '
                . 'which is most of them, since nothing seeds that table. Response: '
                . json_encode($settled));
            $this->assertSame(20.0, (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
                'and the delivery charge is untouched');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | §B — "never deduct shipping twice", as a pinned negative
    |--------------------------------------------------------------------------
    */

    /**
     * THE SHIPPING IS COUNTED EXACTLY ONCE ACROSS THE WHOLE FLOW.
     *
     * Three places read `orders.delivery_price` on this path — the ceiling's shipping arm, the
     * figure the screen posts, and the settlement's own recompute of `orders.final_price` — and the
     * flag zeroes the column between the first and the third. The property asserted is the
     * DIFFERENCE between the two toggle states: it must be the recorded shipping, once, and never
     * twice.
     */
    public function test_the_shipping_is_counted_exactly_once_across_the_two_toggle_states(): void
    {
        $payouts = [];

        foreach ([true, false] as $ticked) {
            [$operator, $store] = $this->tenant(shippingOffered: true);
            $order = $this->canonicalOrder($store);
            $refundId = $this->acceptedWholeOrderRefund($store, $order);

            $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
                DB::table('orders')->where('id', $order->id)->first()
            );

            $this->assertTrue((bool) $entitlement['whole_order_returned'],
                'PREMISE: J49(B) made this a whole-order return, which is what put the shipping '
                . 'into the ceiling in the first place and is why this property needs pinning');
            $this->assertSame(20.0, (float) $entitlement['shipping'],
                'PREMISE: the ceiling counts the recorded shipping ONCE');
            $this->assertSame(540.0, (float) $entitlement['limit'],
                'PREMISE: goods 500 + shipping 20 + tax 20, each once');

            /*
             * THE FIGURES THE SCREEN ITSELF POSTS, and this is the half the first form of this case
             * got wrong. `refund_details.blade.php` has NO editable amount input: it posts the TEXT
             * of a rendered cell, which is 500.00 (the returned goods) and 520.00 once
             * `updateFinalPrice` has added the shipping for a ticked box. Posting 540.00 made the
             * ticked arm CAPPED, so both arms answered 540.00 and the difference read 0.00 — a
             * case that could not have seen a double count at all.
             */
            $settled = $this->settle(
                $operator, $order->fresh(), $refundId, $ticked ? '520' : '500', $ticked
            );

            $this->assertFalse((bool) ($settled['capped'] ?? true),
                'neither arm may be capped, or the difference measures the ceiling rather than '
                . 'the shipping. Response: ' . json_encode($settled));

            $payouts[$ticked ? 'ticked' : 'unticked'] = (float) ($settled['amount'] ?? -1);
        }

        $this->assertSame(540.0, $payouts['ticked'], 'ticked: 500 goods + 20 shipping + 20 tax');
        $this->assertSame(520.0, $payouts['unticked'], 'unticked: 500 goods + 20 tax, no shipping');

        $this->assertSame(
            20.0,
            round($payouts['ticked'] - $payouts['unticked'], 2),
            'THE PROPERTY: the two states differ by the recorded shipping EXACTLY ONCE. 40.00 '
            . 'would be the shipping counted twice — the ceiling\'s arm and the posted figure both '
            . 'adding it — which is the shape J1\'s "never deduct shipping twice" forbids and which '
            . 'the J49(B) widening of the ceiling is the change most likely to introduce.'
        );
    }

    /**
     * AND A SECOND REFUND ON THE SAME ORDER CANNOT ADD THE SHIPPING AGAIN.
     *
     * The flag zeroes `orders.delivery_price`, so the ceiling's shipping arm reads 0.00 for every
     * later refund on that order. Driven rather than reasoned about, because this is the shape in
     * which "twice" would actually reach a customer.
     */
    public function test_the_shipping_cannot_be_refunded_a_second_time_on_the_same_order(): void
    {
        [$operator, $store] = $this->tenant(shippingOffered: true);
        $order = $this->canonicalOrder($store);
        $refundId = $this->acceptedWholeOrderRefund($store, $order);

        $this->assertSame(540.0, (float) ($this->settle(
            $operator, $order->fresh(), $refundId, '520', true
        )['amount'] ?? 0), 'PREMISE: the first refund pays the shipping');

        $this->assertSame(0.0, (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
            'PREMISE: and the column is zeroed');

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(0.0, (float) $entitlement['shipping'],
            'so no later refund on this order can acquire a shipping arm. If this becomes 20.00 '
            . 'the shipping is refundable twice, which is the ruling\'s own prohibition.');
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
            'payment_type' => 'cod', 'payment_status' => 'Paid',
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ]);
    }

    /**
     * The whole order back through the line-return door, then a refund row accepted.
     *
     * The LINE-RETURN door deliberately — this is the `J49`(B) population, which is the one whose
     * ceiling now carries a shipping arm and therefore the one where a double count would appear.
     */
    private function acceptedWholeOrderRefund(Store $store, Order $order): int
    {
        foreach ([501, 502] as $productId) {
            $this->assertSame('success', Order::product_return([
                'product_id' => $productId, 'variant_id' => 0, 'order_id' => $order->id,
            ])['status'], 'PREMISE: the line-return door must accept both lines');
        }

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
}
