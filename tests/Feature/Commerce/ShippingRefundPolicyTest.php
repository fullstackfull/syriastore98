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
 * **HALF TWO — "NEVER DEDUCT SHIPPING TWICE" WAS CLAIMED TO BE ALREADY TRUE, AND IT WAS NOT. THE
 * CLAIM IS KEPT VERBATIM BECAUSE IT IS WHY TWO LIVE DEFECTS SURVIVED THIS FILE.**
 *
 * It read: *"I looked for a double count and did not find one: the ceiling, the posted figure and
 * the settlement recompute each read `orders.delivery_price` once, and the flag zeroes the column
 * inside the same transaction AFTER the ceiling is computed. But the `J49`(B) fix in this same
 * workstream widened the ceiling to include the shipping for a population that previously got
 * none, which is exactly the change that could introduce a second count — so the property is
 * pinned in the shape CLAUDE.md prescribes for a refuted lead: a negative that cannot decay, so a
 * regression says so instead of passing."*
 *
 * The search was real and it was scoped to the shape every case here drives: a WHOLE-ORDER return
 * with the box TICKED. Two things outside that shape were live, both found by the independent
 * financial review of this change:
 *
 *   `GAP-1100`  the ENTITLEMENT granted the recorded shipping with no regard to the policy, so an
 *               UNTICKED request against a policy-OFF store was paid it — the gate guarded the flag
 *               and not the money. `RefundShippingEntitlementPolicyTest` owns it.
 *   `GAP-1103`  the flag's zeroing was the only anti-double-count device, and an UNTICKED first
 *               refund leaves the column standing: two rows posted 540.00 unticked paid **1080.00**
 *               against 540.00 collected. `RefundCumulativeCapTest` owns it; the bound is now
 *               cumulative and depends on no flag.
 *
 * And `GAP-1101`: the flag zeroed `delivery_price` on a PARTIAL return, where the ceiling grants no
 * shipping at all, so the charge left the order's recorded total with nobody paid for it.
 *
 * Three cases below are revised rather than deleted, each keeping its old reasoning verbatim: the
 * unticked case (which asserted the `GAP-1100` hole as intended behaviour), the second-refund
 * control (which proved its property for the ticked path and generalised it to all), and this
 * paragraph.
 *
 * MEASURED FIGURES on the canonical 500 goods / 20 shipping / 20 tax order, whole-order return
 * through the line-return door, policy ON, this file. The payouts are what the SCREEN posts in each
 * state (500.00 unticked, 520.00 ticked), which is the half the first form of that case got wrong:
 *
 *     box ticked   payout 540.00   = 500 goods + 20 shipping + 20 tax   delivery_price -> 0.00
 *     box unticked payout 520.00   = 500 goods +  0 shipping + 20 tax   delivery_price -> 20.00
 *
 * The difference between the two payouts is **exactly the recorded shipping, once**. Posting the
 * CEILING (540.00) instead, policy OFF now pays 520.00 and policy ON 540.00 — the same difference,
 * and the figure that separates `GAP-1100`'s two states.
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

    /**
     * A request that does NOT tick the box is not refused by this GATE — **and the first form of
     * this case read that as the policy having no say in the money, which was the live defect.**
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════
     * THE PREMISE IS REVISED, AND THE OLD REASONING IS KEPT VERBATIM BECAUSE IT IS WHY `GAP-1100`
     * SURVIVED THE CHANGE THAT WAS SUPPOSED TO CLOSE IT
     * ═════════════════════════════════════════════════════════════════════════════════════════
     *
     * It looped over both policy states and asserted **520.00 in both**, with the message: *"policy
     * <x>: an unticked request asks for no shipping, so this gate has no opinion about it. A gate
     * that refused here would block every ordinary refund in a store that has not saved the Refund
     * tab — which is most of them, since nothing seeds that table."*
     *
     * The first sentence is true of the GATE and false of the MONEY: at the time,
     * `refundEntitlementLimit()`'s shipping arm granted the recorded shipping unconditionally, so
     * an unticked request against a policy-OFF store was paid the shipping anyway. The case could
     * not see it because it posted **500.00** — the goods — and the ceiling clamped nothing, so
     * both arms answered 520.00 for different reasons. Posting the ceiling instead separates them:
     * policy ON pays 540.00 and policy OFF pays 520.00. The independent financial review measured
     * the difference at a POSTED 540.00, where policy OFF settled the full 540.00.
     *
     * The second sentence stands and is why the gate is unchanged: a store that never saved the
     * Refund tab must still be able to refund goods and tax. That is now asserted as the figure
     * rather than as a prediction.
     */
    public function test_an_unticked_request_is_not_refused_by_this_gate_but_is_still_bounded_by_the_policy(): void
    {
        $payouts = [];

        foreach ([true, false] as $offered) {
            [$operator, $store] = $this->tenant(shippingOffered: $offered);
            $order = $this->canonicalOrder($store);
            $refundId = $this->acceptedWholeOrderRefund($store, $order);

            /* The CEILING is posted, not the goods: at 500.00 both arms answer 520.00 through the
               tax completion and the difference the policy makes is invisible. */
            $response = $this->settleRaw($operator, $order->fresh(), $refundId, '540', false);

            $this->assertSame(200, $response->status(),
                'policy ' . var_export($offered, true) . ': an unticked request asks for no '
                . 'shipping, so THIS GATE has no opinion about it and must not refuse. A gate that '
                . 'refused here would block every ordinary refund in a store that has not saved '
                . 'the Refund tab — which is most of them, since nothing seeds that table. '
                . 'Response: ' . $response->getContent());

            $settled = (array) json_decode((string) $response->getContent(), true);
            $payouts[$offered ? 'offered' : 'withheld'] = (float) ($settled['amount'] ?? -1);

            $this->assertSame(20.0, (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
                'and the delivery charge is untouched either way: an unticked request never '
                . 'zeroes the column, which is GAP-1103\'s half of this and why the zeroing was '
                . 'never an anti-double-count device');
        }

        $this->assertSame(540.0, $payouts['offered'],
            'policy ON: goods 500 + shipping 20 + tax 20, and the posted ceiling is payable');
        $this->assertSame(520.0, $payouts['withheld'],
            'policy OFF: goods 500 + tax 20. GAP-1100 — 540.00 here is the shipping paid out '
            . 'against a store whose disclosed terms forbid it, by a request that never mentioned '
            . 'the flag this gate guards.');
        $this->assertSame(20.0, round($payouts['offered'] - $payouts['withheld'], 2),
            'and the two states differ by the recorded shipping, exactly once');
    }

    /**
     * `GAP-1101` — THE FLAG DOES NOT ZERO `orders.delivery_price` ON AN ORDER WHOSE CEILING GRANTS
     * NO SHIPPING.
     *
     * THE SHAPE THIS FILE COULD NOT SEE: every other case here drives a WHOLE-ORDER return, and
     * the shipping arm is scoped to exactly that. The box's render condition in
     * `resources/views/order/refund_details.blade.php` reads the store's policy and the plan's
     * shipping method and looks at the return state not at all, so it is on the screen of a
     * PARTIALLY returned order too.
     *
     * MEASURED at the parent commit, policy ON, one line of 300.00 back out of 500.00, POST 320.00
     * with the box ticked: ceiling 300.00 (`returned_goods`), payout clamped to 300.00 with the
     * merchant told it was *"reduced to the value of the returned goods"* — **and the same request
     * zeroed `delivery_price`**, after which the settled recompute wrote `orders.final_price`
     * 520.00 where 540.00 was right. The shipping left the order's recorded total with nobody paid
     * for it: `J1`'s *"never deduct shipping twice"* and *"do not apply retrospective financial
     * changes"*, costing the merchant a revenue record rather than the customer a payout.
     */
    public function test_a_ticked_flag_does_not_zero_the_shipping_on_a_partial_return(): void
    {
        [$operator, $store] = $this->tenant(shippingOffered: true);
        $order = $this->canonicalOrder($store);

        $this->assertSame('success', Order::product_return([
            'product_id' => 501, 'variant_id' => 0, 'order_id' => $order->id,
        ])['status'], 'PREMISE: ONE line of two comes back, so this is a partial return');

        $refundId = (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id, 'refund_status' => 'Accept', 'refund_reason' => 'Other',
            'custom_refund_reason' => 'x',
            'product_refund_id' => json_encode([
                ['product_refund_id' => 501, 'return_price' => 'P', 'quantity' => 3],
            ]),
            'product_refund_price' => 300, 'refund_amount' => 0, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertFalse((bool) $entitlement['whole_order_returned'],
            'PREMISE: the ceiling knows this is not a whole-order return');
        $this->assertSame(0.0, (float) $entitlement['shipping'],
            'PREMISE: so it grants no shipping at all — which is what makes zeroing the column a '
            . 'deduction nobody paid for');
        $this->assertSame(
            RefundIntegrityService::SHIPPING_WITHHELD_PARTIAL_RETURN,
            (string) $entitlement['shipping_source'],
            'and for THIS reason rather than the policy one: 0.00 shipping carries two opposite '
            . 'facts and a case keyed on the figure alone cannot tell them apart'
        );

        $settled = $this->settle($operator, $order->fresh(), $refundId, '320', true);

        $this->assertSame(300.0, (float) ($settled['amount'] ?? 0),
            'PREMISE: the payout is clamped to the returned goods. Response: ' . json_encode($settled));
        $this->assertTrue((bool) ($settled['capped'] ?? false),
            'PREMISE: and the merchant is told it was reduced');

        $this->assertSame(20.0, (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
            'GAP-1101: the shipping was NOT refunded, so the order must still record it as owed. '
            . '0.00 here is the shipping leaving the order\'s recorded total with nobody paid for '
            . 'it, and it reaches orders.final_price through the settled recompute.');
        $this->assertSame(540.0, (float) DB::table('orders')->where('id', $order->id)->value('final_price'),
            'and the recomputed total still carries the delivery charge: 500 of lines + 20 '
            . 'shipping + 20 tax. 520.00 is the figure the zeroed column produced.');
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
     * ═════════════════════════════════════════════════════════════════════════════════════════
     * **THE CONTROL IS REVISED, AND THE OLD ONE WAS A FALSE GENERALISATION** (`GAP-1103`)
     * ═════════════════════════════════════════════════════════════════════════════════════════
     *
     * It read, verbatim: *"The flag zeroes `orders.delivery_price`, so the ceiling's shipping arm
     * reads 0.00 for every later refund on that order. Driven rather than reasoned about, because
     * this is the shape in which 'twice' would actually reach a customer."* Its assertion was
     * *"so no later refund on this order can acquire a shipping arm. If this becomes 20.00 the
     * shipping is refundable twice, which is the ruling's own prohibition."*
     *
     * Every word of that is true **of a TICKED first refund**, and the message generalises to every
     * later refund. The independent financial review measured the unticked path: policy ON, whole
     * order returned, two rows, both posted 540.00 **unticked** — refund #1 pays 540.00 and leaves
     * `delivery_price` at 20.00, so refund #2's shipping arm reads 20.00 again and pays 540.00
     * again. **1080.00 against 540.00 collected**, goods, shipping and tax each paid twice. The
     * unticked path is the default and the figure the screen posts by default, which is why the one
     * shape the file could not see was the ordinary one.
     *
     * **THE DOUBLE-COUNT DEFENCE IS KEPT BY ANOTHER MEANS AND THE PROPERTY IS ASSERTED ON BOTH
     * ARMS.** `refundEntitlementLimit()` now subtracts this order's already-SETTLED refunds from
     * the bound (`lessWhatIsAlreadyRefunded()`), which depends on no client flag and on no column
     * being zeroed. So the figure asserted below is the one that matters — what the order's refunds
     * add up to — and it is measured for a ticked AND an unticked first refund, neither of them
     * capped. `RefundCumulativeCapTest` carries the rest of that property, including the control
     * that a PARTIAL first refund still leaves the remainder payable.
     */
    public function test_the_shipping_cannot_be_refunded_a_second_time_on_the_same_order(): void
    {
        foreach ([true, false] as $firstWasTicked) {
            [$operator, $store] = $this->tenant(shippingOffered: true);
            $order = $this->canonicalOrder($store);
            $first = $this->acceptedWholeOrderRefund($store, $order);

            $settledFirst = $this->settle(
                $operator, $order->fresh(), $first, $firstWasTicked ? '520' : '540', $firstWasTicked
            );

            $this->assertSame(540.0, (float) ($settledFirst['amount'] ?? 0),
                'PREMISE (' . var_export($firstWasTicked, true) . '): the first refund pays the '
                . 'whole 540.00, shipping included. Response: ' . json_encode($settledFirst));
            $this->assertFalse((bool) ($settledFirst['capped'] ?? true),
                'PREMISE: and it is not capped, or the figures below measure the ceiling');

            $this->assertSame(
                $firstWasTicked ? 0.0 : 20.0,
                (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
                'PREMISE, AND THE DIFFERENCE BETWEEN THE TWO ARMS: only a TICKED refund zeroes '
                . 'the column. The unticked arm is the one the old control could not see.'
            );

            /* A SECOND refund row only — the lines are already back, and `product_return()`'s
               replay guard refuses a second return of the same line by design. */
            $second = $this->acceptedRefundRow($store, $order);
            $response = $this->settleRaw($operator, $order->fresh(), $second, '540', false);

            $this->assertSame(422, $response->status(),
                'nothing remains payable, so the second refund is refused. Response: '
                . $response->getContent());
            $this->assertStringContainsString('already been refunded in full', (string) $response->getContent(),
                'and the merchant is told the real cause rather than being sent to record a '
                . 'payment or return some goods, which is GAP-316\'s standing rule');

            $this->assertSame(
                540.0,
                (float) DB::table('order_refunds')->where('order_id', $order->id)->sum('refund_amount'),
                'THE PROPERTY, on both arms: the order\'s refunds total exactly what the customer '
                . 'paid, once. 1080.00 is the defect GAP-1103 measured on the unticked arm.'
            );
        }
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

    /**
     * A refund row in the one state the settlement door accepts, WITHOUT returning any line.
     *
     * Separate from {@see acceptedWholeOrderRefund()} because `Order::product_return()`'s replay
     * guard refuses a second return of the same line by design, so a case that needs a SECOND
     * refund row on an already-returned order cannot go through that helper.
     */
    private function acceptedRefundRow(Store $store, Order $order): int
    {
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
