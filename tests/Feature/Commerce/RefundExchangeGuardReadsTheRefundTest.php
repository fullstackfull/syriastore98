<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Order;
use App\Services\OrderExchange;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `GAP-1004` — THE THREE FINDINGS AN INDEPENDENT REVIEW RETURNED AGAINST THE EXCHANGE/REFUND GUARD
 * AFTER IT HAD ALREADY MERGED ONTO THE MONEY PATH.
 *
 * The guard `OrderRefundController::exchangeAlreadyPaidForALine` was written, tested and merged, and
 * then read by somebody who had not written it. Three things came back. This file is one group per
 * finding, each one **RED before its fix**, which is the only reason to believe any of it.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * 1. THE APPROVAL DOOR PASSED THE REFUND ROW WHERE THE GUARD READ AN ORDER ID
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `updateRefundStatus()` resolves one row, `findRefundInCurrentStore($request->refund_id)` — an
 * `OrderRefund` — and called the two-parameter guard as `($order, $order)`. The guard derived the
 * exchange question from the FIRST, so the query was
 * `where('original_order_id', $refund->id)`: **different key spaces.** Normally no row matches, the
 * guard answers "proceed", and the refund is approved. The cash was still stopped by the payout
 * door's correct call, so this was never a live double payment — but the documented property
 * *"refuses at the approval door and again at the payout door"* was false for the first half, and
 * finding 3 below is reachable only through it.
 *
 * **The only test of it could not tell the correct code from the incorrect code.**
 * `J41ExchangeFinancialReviewTest` creates one `orders` row and then its first `order_refunds` row,
 * so under `RefreshDatabase` on SQLite both ids were **1** — measured, `order_id=1 refund_id=1` —
 * and the wrong read landed on the right row by arithmetic coincidence. With the ids separated, the
 * approval case answered HTTP **200**, body `{"status":"Accept"}`, stored status `Accept`; the
 * payout case stayed green. That asymmetry IS the finding, and the separation is kept permanently
 * in that file (`separateTheRefundIdSpaceFromTheOrderIdSpace()`).
 *
 * **Both failure directions are driven here**, because a guard that is merely inert is only half the
 * defect: `test_the_approval_door_is_not_fooled_by_an_exchange_on_the_order_whose_id_is_the_refunds`
 * is the FALSE REFUSAL — a legitimate refund declined because another order of the same store
 * happens to carry the refund's id and has an exchange on a product the refund also names.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * 3. CANCEL-AFTER-EXCHANGE WAS UNGUARDED, AND FINDING 1 FUNNELLED THE MERCHANT INTO IT
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The guard had exactly two call sites and `CancelRefundStatus()` was not one of them. That door has
 * no payout, which is why it read as harmless; it writes the order's `product_json`,
 * `product_price` and `final_price` **upwards**. The five-step sequence is
 * `test_the_cancel_door_refuses_a_refund_an_exchange_has_already_paid_for` and every step is a
 * merchant click in one tenant on one order.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * 5. "FAILS CLOSED" WAS DECLARED IN A DOCBLOCK AND OPEN TWO PARAGRAPHS BELOW IT
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * An individual `product_refund_id` entry failing `FILTER_VALIDATE_INT` was `continue`d — the one
 * entry that could not be shown NOT to overlap was the one let through — and
 * `OrderExchange::productsAlreadyExchanged()` answered `[]` ("nothing has been exchanged") for an
 * identifier it had just established it could not read. **Neither is reachable from the shipped
 * writer**, which is asserted here as a premise rather than remembered, so both are class removals;
 * the two groups below drive them through the guard anyway, because an unreachable open direction in
 * a money guard is one refactor away from being reachable.
 */
class RefundExchangeGuardReadsTheRefundTest extends J41OrderExchangeTest
{
    use RefreshDatabase;

    /** `delivered()` is private on the grandparent fixture; this is the one seam needed. */
    private function fixture(array $overrides = []): array
    {
        $m = new \ReflectionMethod(J41OrderExchangeTest::class, 'delivered');
        $m->setAccessible(true);

        return $m->invoke($this, $overrides);
    }

    /**
     * A refund row in the production shape of the only shipped writer.
     *
     * `$id` is explicit where a case needs the refund's own id to be a particular number — which is
     * the whole subject of finding 1 and cannot be arranged any other way.
     */
    private function refundNaming($productId, $amount, string $status, $storeId, $orderId, $id = null): int
    {
        $row = [
            'order_id' => $orderId,
            'store_id' => $storeId,
            'refund_status' => $status,
            'refund_reason' => 'wrong size',
            'product_refund_id' => json_encode([
                ['product_refund_id' => $productId, 'return_price' => (string) $amount, 'quantity' => 2],
            ]),
            'product_refund_price' => (string) $amount,
            'refund_amount' => $amount,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if ($id !== null) {
            $row['id'] = $id;
        }

        return (int) DB::table('order_refunds')->insertGetId($row);
    }

    private function recordExchange(array $f, array $overrides = []): array
    {
        return OrderExchange::record($f['order'], array_merge([
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $overrides), $f['merchant']);
    }

    private function mayManageRefunds($merchant): void
    {
        $this->grantPermission(\App\Models\User::find($merchant->id), 'Manage Order Refund Request');
        (new \App\Models\User())->flushCache();
        $this->actingAs(\App\Models\User::find($merchant->id));
    }

    private function approveRefund($refundId)
    {
        $request = Request::create('/refund-request/status', 'POST', ['refund_id' => $refundId]);
        $request->setLaravelSession(app('session.store'));

        return (new OrderRefundController())->updateRefundStatus($request);
    }

    private function cancelRefund($refundId, $subtotal = '200')
    {
        $request = Request::create('/refund-request/cancel', 'POST', [
            'refund_id' => $refundId,
            'subtotal' => $subtotal,
        ]);
        $request->setLaravelSession(app('session.store'));

        return (new OrderRefundController())->CancelRefundStatus($request);
    }

    /** `RefundAmonut(Request $request, $id)` — the second argument is the route's order id. */
    private function payRefund($refundId, $orderId)
    {
        $request = Request::create('/refund-request/amount', 'POST', [
            'refundId' => $refundId,
            'refund_amount' => '200',
        ]);
        $request->setLaravelSession(app('session.store'));

        return (new OrderRefundController())->RefundAmonut($request, $orderId);
    }

    private function restockRefund($refundId)
    {
        $request = Request::create('/refund-request/stock', 'POST', ['refund_id' => $refundId]);
        $request->setLaravelSession(app('session.store'));

        return (new OrderRefundController())->RefundStock($request);
    }

    /** The whole `orders` row, raw — `Order` is `Cachable` and an Eloquent read can serve a stale one. */
    private function orderRow($orderId)
    {
        return DB::table('orders')->where('id', $orderId)->first();
    }

    private function message($response): string
    {
        return (string) ($response->getData(true)['message'] ?? '');
    }

    // ════════════════════════════════════════ 1. THE GUARD READS THE REFUND'S OWN ORDER

    /**
     * **THE FALSE-REFUSAL DIRECTION OF FINDING 1, which is the half a refusal-only test cannot see.**
     *
     * The inert direction is caught by `J41ExchangeFinancialReviewTest` once its ids differ. This is
     * the other one: a refund that is perfectly legitimate, declined because an UNRELATED order of
     * the same store happens to carry the refund's id and has an exchange on a product the refund
     * also names. Before the fix the guard asked `original_order_id = $refund->id`, matched that
     * other order's exchange, and answered 422 for an order with no exchange at all.
     *
     * The exchange on the decoy order is inserted directly rather than recorded through
     * `OrderExchange::record()`, and that is deliberate: what is under test is the guard's READ of
     * `order_exchanges`, the row has to sit on a second order inside the SAME store, and `record()`
     * would have to be given a second delivered order and returned line to produce one row whose
     * only interesting property is its `original_order_id`. The columns written are the ones the
     * guard's query names plus the table's not-null set.
     *
     * Keyed on the sentence and not the status: this handler authors several 422s, and asserting
     * "not 422" would also pass for a 404 from a missing row — the same status, the opposite fact.
     */
    public function test_the_approval_door_is_not_fooled_by_an_exchange_on_the_order_whose_id_is_the_refunds(): void
    {
        $f = $this->fixture();

        /* The refund takes an EXPLICIT id that no order holds yet, and the decoy order is then
           given that same id. Two rows, one number: exactly the collision the old read could not
           survive -- and it has to be arranged, because the natural ids are 1 and 1, which is the
           coincidence that hid the defect in the first place. */
        $refundId = $this->refundNaming(
            $f['returned']->id, 200, 'Processing', $f['store_id'], $f['order']->id, 777
        );

        $this->assertSame(777, $refundId, 'premise: the explicit refund id was taken');

        $decoy = new Order();
        $decoy->id = $refundId;
        $decoy->store_id = $f['store_id'];
        $decoy->delivered_status = 1;
        $decoy->payment_type = 'stripe';
        $decoy->payment_status = 'Paid';
        $decoy->final_price = 10;
        $decoy->product_json = json_encode([]);
        $decoy->save();

        $this->assertNotSame(
            (int) $f['order']->id,
            (int) $decoy->id,
            'premise: the decoy must be a DIFFERENT order from the refund\'s own'
        );
        $this->assertSame(
            $refundId,
            (int) $decoy->id,
            'premise: the decoy order\'s id must equal the refund\'s id, or this case tests nothing'
        );

        DB::table(OrderExchange::TABLE)->insert([
            'store_id' => $f['store_id'],
            'original_order_id' => $decoy->id,
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'units' => 1,
            'original_refundable' => '100.00',
            'replacement_price' => '100.00',
            'difference' => '0.00',
            'direction' => OrderExchange::DIRECTION_EVEN,
            'settlement_state' => OrderExchange::SETTLEMENT_NOT_REQUIRED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            [],
            OrderExchange::productsAlreadyExchanged($f['store_id'], $f['order']->id),
            'premise: the refund\'s own order has no exchanged product'
        );
        $this->assertSame(
            [(int) $f['returned']->id],
            OrderExchange::productsAlreadyExchanged($f['store_id'], $decoy->id),
            'premise: the DECOY order does, on the product the refund names'
        );

        $this->mayManageRefunds($f['merchant']);

        $response = $this->approveRefund($refundId);

        $this->assertStringNotContainsString(
            'exchange has already been recorded',
            $this->message($response),
            'a legitimate refund was refused because the guard asked about the order whose id '
            . 'equals the REFUND\'s id rather than the refund\'s own order. This is the second '
            . 'failure direction of the same one-character defect.'
        );
        $this->assertSame(200, $response->status(), $this->message($response));
        $this->assertSame(
            OrderRefundController::STATE_ACCEPT,
            DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'and the legitimate refund must actually have been approved'
        );
    }

    /**
     * **THE PREMISE THE PAYOUT DOOR'S UNCHANGED BEHAVIOUR RESTS ON, ASSERTED RATHER THAN ARGUED.**
     *
     * The conversion to one parameter changed `RefundAmonut()` from reading the ORDER's ids to
     * reading the REFUND's. That is a no-op there **because of two statements in the handler**, and
     * if either is ever removed this case fails instead of the equivalence quietly lapsing:
     *
     *   * the `GAP-390` check refuses unless `order_refund->order_id === order->id`, so the two
     *     numbers the guard could read are the same number by the time it runs;
     *   * both rows come from finders filtered on `getCurrentStore()`, so both `store_id`s are that
     *     one value.
     *
     * Driven through the real door for both legs: a mismatched pair is refused BEFORE the guard (so
     * the guard never sees disagreeing ids), and a matching pair reaches the guard and is refused by
     * it for the exchange — proving the guard still fires on the identical input it used to receive.
     */
    public function test_premise_the_payout_door_cannot_reach_the_guard_with_a_refund_and_order_that_disagree(): void
    {
        $f = $this->fixture();

        [$state, , $reason] = $this->recordExchange($f);
        $this->assertSame(OrderExchange::EXCHANGED, $state, 'premise: ' . $reason);

        $refundId = $this->refundNaming(
            $f['returned']->id, 200, RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            $f['store_id'], $f['order']->id
        );

        /* A second order of the same store, so the mismatch leg is refused by the comparison and
           not by the tenant predicate. */
        $other = new Order();
        $other->store_id = $f['store_id'];
        $other->delivered_status = 1;
        $other->payment_type = 'stripe';
        $other->payment_status = 'Paid';
        $other->final_price = 10;
        $other->product_json = json_encode([]);
        $other->save();

        $this->mayManageRefunds($f['merchant']);

        // LEG 1 — the ids disagree. Refused before the guard, with the missing-row sentence.
        $mismatch = $this->payRefund($refundId, $other->id);

        $this->assertSame(404, $mismatch->status());
        $this->assertStringContainsString(
            'Refund request not found',
            $this->message($mismatch),
            'the GAP-390 comparison is what makes the refund\'s order_id and the route order\'s id '
            . 'one number by the time the exchange guard reads either'
        );

        // LEG 2 — the ids agree, so the guard runs on exactly the input it used to be handed.
        $matching = $this->payRefund($refundId, $f['order']->id);

        $this->assertSame(422, $matching->status());
        $this->assertStringContainsString(
            'exchange has already been recorded',
            $this->message($matching),
            'the payout door must still refuse an already-exchanged line after the guard was '
            . 'converted to read the refund row'
        );

        $this->assertSame(
            (int) DB::table('order_refunds')->where('id', $refundId)->value('order_id'),
            (int) $f['order']->id,
            'and the two ids the guard could have read are the same number'
        );
        $this->assertSame(
            (int) DB::table('order_refunds')->where('id', $refundId)->value('store_id'),
            (int) $this->orderRow($f['order']->id)->store_id,
            'as are the two store ids'
        );
        $this->assertSame(
            RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'and nothing was paid'
        );
    }

    // ════════════════════════════════════════ 3. THE CANCEL DOOR

    /**
     * **FINDING 3, THE WHOLE SEQUENCE, EVERY STEP A MERCHANT CLICK IN ONE TENANT ON ONE ORDER.**
     *
     *   1. the shopper requests a refund of a line           — `Processing`
     *   2. the merchant records an exchange on that same line — full credit, replacement stock out
     *   3. the merchant approves the refund                   — **succeeded**, because of finding 1
     *   4. the merchant clicks Refund                         — correctly refused by the payout door
     *   5. the merchant clicks Cancel                         — the only door still answering
     *
     * Step 5 restored `qty` and rewrote `product_price` and `final_price` **upwards** with the
     * exchange row untouched: the order then bills the customer in full for goods they returned
     * while the exchange says they were credited for them, the merchant owes a difference no rail
     * will pay, and because `Cancel` is not in `RESTOCKABLE_STATES` the returned units can never be
     * credited to inventory although the replacement units have left.
     *
     * The sequence is driven with step 3 forced by a DIRECT WRITE, because after finding 1's fix the
     * approval door refuses it — and that is the point of keeping the case: this state is reachable
     * only for a row left behind by the window in which the approval guard was inert, and the cancel
     * guard is what answers for those rows. A guard reachable only through the one it duplicates
     * would be decoration; a guard for the state that exists when the first one has failed is not.
     *
     * Every figure the door would have written is asserted, not just the status — a 422 is also what
     * three unrelated rules on this handler answer.
     */
    public function test_the_cancel_door_refuses_a_refund_an_exchange_has_already_paid_for(): void
    {
        $f = $this->fixture();

        // 1. the shopper's request, in the state the storefront writer leaves it.
        $refundId = $this->refundNaming(
            $f['returned']->id, 200, OrderRefundController::STATE_PROCESSING,
            $f['store_id'], $f['order']->id
        );

        // 2. the exchange. `Processing` is neither counted nor in flight, so it is recorded.
        [$state, $row, $reason] = $this->recordExchange($f);
        $this->assertSame(OrderExchange::EXCHANGED, $state, 'premise: ' . $reason);
        $this->assertNotNull($row, 'premise: the exchange row exists');

        $exchangeBefore = DB::table(OrderExchange::TABLE)
            ->where('original_order_id', $f['order']->id)->first();
        $orderBefore = $this->orderRow($f['order']->id);

        $this->mayManageRefunds($f['merchant']);

        // 3. approval. The guard now refuses it, which is finding 1's fix -- asserted, because the
        //    sequence's reachability is itself a claim.
        $approval = $this->approveRefund($refundId);
        $this->assertSame(422, $approval->status());
        $this->assertStringContainsString(
            'exchange has already been recorded',
            $this->message($approval),
            'premise: the approval door is the first door and it must now refuse'
        );

        //    forced, so the rest of the sequence is reachable at all.
        DB::table('order_refunds')->where('id', $refundId)
            ->update(['refund_status' => RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED]);
        (new \App\Models\OrderRefund())->flushCache();

        // 4. the payout door. Correctly refused before this work and still refused.
        $payout = $this->payRefund($refundId, $f['order']->id);
        $this->assertStringContainsString(
            'exchange has already been recorded',
            $this->message($payout),
            'premise: the cash is stopped, which is what leaves Cancel as the only door'
        );

        // 5. THE FINDING. Cancel must refuse, and refuse with the exchange's own sentence.
        $cancel = $this->cancelRefund($refundId);

        $this->assertSame(422, $cancel->status(), $this->message($cancel));
        $this->assertStringContainsString(
            'exchange has already been recorded',
            $this->message($cancel),
            'the cancel door rewrote the order\'s totals UPWARDS for a line an exchange had '
            . 'already credited. End state before the fix: the customer billed in full for '
            . 'returned goods, an exchange row saying they were credited, and no restock '
            . 'possible because Cancel is not in RESTOCKABLE_STATES.'
        );

        // NOTHING IN THE WORLD MOVED. The refusal's whole justification.
        $orderAfter = $this->orderRow($f['order']->id);

        $this->assertSame(
            (string) $orderBefore->final_price,
            (string) $orderAfter->final_price,
            'the order\'s final_price must not have been rewritten upwards'
        );
        $this->assertSame(
            (string) $orderBefore->product_price,
            (string) $orderAfter->product_price,
            'nor its product_price'
        );
        $this->assertSame(
            (string) $orderBefore->product_json,
            (string) $orderAfter->product_json,
            'nor the quantities on its lines'
        );
        $this->assertSame(
            RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'and the refund must not have been moved to Cancel'
        );
        $this->assertEquals(
            $exchangeBefore,
            DB::table(OrderExchange::TABLE)->where('original_order_id', $f['order']->id)->first(),
            'and the exchange row is untouched'
        );
    }

    /**
     * **THE COST OF THE THREE REFUSALS, ASSERTED RATHER THAN DESCRIBED — `GAP-1232`.**
     *
     * The guard now answers at all three doors, and `LEGAL_TRANSITIONS` gives `Processing` exactly
     * two exits (`Accept`, `Cancel`) and `Accept` two more (`Refunded`, `Cancel`). So once an
     * exchange has credited a line that a `Processing` request also names, **that request can reach
     * no terminal state at all** — it freezes, and the merchant is left a row they cannot clear.
     *
     * **This is reachable by ordinary clicks, which is why it is asserted here and not left as a
     * sentence.** Nothing stops a merchant recording an exchange while a request sits in
     * `Processing`: `aRefundIsAwaitingSettlement()` looks only at `Accept`, and
     * `creditAlreadyCommitted()` counts only settled and approved rows. The `Accept` case in the
     * finding-3 test above needed a direct write to reach; this one needs nobody's help.
     *
     * **Frozen is still the right answer** — it is the only state in which no wrong figure is
     * written, and every alternative moves money or rewrites the order's totals. The remedy is a
     * terminal *"settled by exchange"* state, which is a new state plus merchant UI and therefore
     * not this lane's; `GAP-1232` records it. If that state is ever added, this case goes red and
     * tells its author to come here, which is the point of pinning a cost.
     *
     * Each refusal is keyed on its own SENTENCE, because this handler authors several 422s and
     * "all three refused" is the claim — not "all three answered 422".
     */
    public function test_a_processing_request_against_an_exchanged_line_can_reach_no_terminal_state(): void
    {
        $f = $this->fixture();

        $refundId = $this->refundNaming(
            $f['returned']->id, 200, OrderRefundController::STATE_PROCESSING,
            $f['store_id'], $f['order']->id
        );

        /* PREMISE: a `Processing` request does not stop the exchange being recorded, so this state
           is reached without any direct write. */
        [$state, , $reason] = $this->recordExchange($f);
        $this->assertSame(OrderExchange::EXCHANGED, $state,
            'premise: a Processing request must not block the exchange, or the freeze below is not '
            . 'reachable by ordinary use: ' . $reason);

        $this->assertSame(
            OrderRefundController::STATE_PROCESSING,
            DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'premise: and the request is still Processing'
        );
        $this->assertSame(
            [OrderRefundController::STATE_ACCEPT, OrderRefundController::STATE_CANCEL],
            OrderRefundController::LEGAL_TRANSITIONS[OrderRefundController::STATE_PROCESSING],
            'premise: Processing has exactly these two exits, so refusing both is a freeze'
        );

        $this->mayManageRefunds($f['merchant']);

        $orderBefore = $this->orderRow($f['order']->id);

        // EXIT 1 — approve.
        $approve = $this->approveRefund($refundId);
        $this->assertSame(422, $approve->status(), $this->message($approve));
        $this->assertStringContainsString('exchange has already been recorded', $this->message($approve));

        // EXIT 2 — cancel.
        $cancel = $this->cancelRefund($refundId);
        $this->assertSame(422, $cancel->status(), $this->message($cancel));
        $this->assertStringContainsString('exchange has already been recorded', $this->message($cancel));

        // AND THE PAYOUT DOOR, which is not an exit from `Processing` but is the other button.
        $payout = $this->payRefund($refundId, $f['order']->id);
        $this->assertStringContainsString('exchange has already been recorded', $this->message($payout));

        // THE FREEZE, and nothing moved while it happened.
        $this->assertSame(
            OrderRefundController::STATE_PROCESSING,
            DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'the request is frozen in Processing -- GAP-1232, the named cost of the three refusals'
        );
        $this->assertSame(
            (string) $orderBefore->final_price,
            (string) $this->orderRow($f['order']->id)->final_price,
            'and the order\'s total was never rewritten, which is why frozen is the safe direction'
        );
        $this->assertSame(
            (string) $orderBefore->product_json,
            (string) $this->orderRow($f['order']->id)->product_json,
            'nor its lines'
        );
    }

    /**
     * **AND THE CANCEL DOOR STILL CANCELS A REFUND NO EXCHANGE HAS PAID FOR.**
     *
     * The control for the case above, and it is not optional: a guard that refused every
     * cancellation would satisfy every assertion in it. This is also the case that proves the
     * refusal is attributable to the exchange rather than to any of the three other 422s this
     * handler authors — same fixture, same door, no exchange row, and the totals move.
     */
    public function test_a_cancellation_with_no_exchange_against_the_line_still_restores_the_order(): void
    {
        $f = $this->fixture();

        $refundId = $this->refundNaming(
            $f['returned']->id, 200, OrderRefundController::STATE_PROCESSING,
            $f['store_id'], $f['order']->id
        );

        $this->assertSame(
            [],
            OrderExchange::productsAlreadyExchanged($f['store_id'], $f['order']->id),
            'premise: no exchange has been recorded against this order'
        );

        $this->mayManageRefunds($f['merchant']);

        $response = $this->cancelRefund($refundId);

        $this->assertSame(200, $response->status(), $this->message($response));
        $this->assertSame(
            OrderRefundController::STATE_CANCEL,
            DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'the ordinary rejection must still work'
        );

        $lines = json_decode((string) $this->orderRow($f['order']->id)->product_json, true);

        $this->assertSame(
            4,
            (int) $lines[0]['qty'],
            'and the refunded units must still be given back to the line (2 ordered + 2 restored)'
        );
    }

    // ════════════════════════════════════════ 5. THE DECLARED POSTURE, NOW ACTUALLY HELD

    /**
     * **AN ENTRY WHOSE PRODUCT CANNOT BE READ REFUSES INSTEAD OF BEING SKIPPED.**
     *
     * The loop did `if ($productId !== false && in_array(...))`, so an entry failing
     * `FILTER_VALIDATE_INT` fell through to the next iteration and, if it was the only entry, to
     * "proceed" — the one entry that could not be shown NOT to overlap being the one allowed
     * through, one paragraph below a docblock declaring FAILS CLOSED.
     *
     * The premise that this is a CLASS removal and not a live hole is asserted in the same breath,
     * because "not reachable today" is the claim that decides whether a lane may land it:
     * `J41ExchangeFinancialReviewTest::test_premise_the_only_writer_of_product_refund_id_emits_json_entries`
     * pins the shipped writer, and the row below is written by this test, not by the product.
     */
    public function test_an_unreadable_product_entry_refuses_rather_than_being_skipped(): void
    {
        $f = $this->fixture();

        [$state, , $reason] = $this->recordExchange($f);
        $this->assertSame(OrderExchange::EXCHANGED, $state, 'premise: ' . $reason);

        $refundId = $this->refundNaming(
            $f['returned']->id, 200, OrderRefundController::STATE_PROCESSING,
            $f['store_id'], $f['order']->id
        );

        /* A readable list with ONE unreadable entry, so the skip is the only thing between it and
           "proceed". `'5abc'` is the value CLAUDE.md names: `is_numeric` rejects it and MySQL
           coerces it to row 5, which is why the parse is `FILTER_VALIDATE_INT`. */
        DB::table('order_refunds')->where('id', $refundId)->update([
            'product_refund_id' => json_encode([
                ['product_refund_id' => '5abc', 'return_price' => '200', 'quantity' => 2],
            ]),
        ]);
        (new \App\Models\OrderRefund())->flushCache();

        $this->mayManageRefunds($f['merchant']);

        $response = $this->approveRefund($refundId);

        $this->assertSame(422, $response->status(), $this->message($response));
        $this->assertStringContainsString(
            'could not be read',
            $this->message($response),
            'an entry the guard could not parse was skipped, so a refund whose only named item was '
            . 'unreadable was approved against an order that HAS an exchange'
        );
        $this->assertSame(
            OrderRefundController::STATE_PROCESSING,
            DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'and it must not have been approved'
        );
    }

    /**
     * **AN IDENTIFIER THE EXCHANGE CHECK CANNOT READ ANSWERS "I COULD NOT TELL", NOT "NOTHING WAS
     * EXCHANGED".**
     *
     * `productsAlreadyExchanged()` returned `[]` — a positive answer meaning *"no product of this
     * order has been exchanged"* — for a store or order id that failed validation, four lines below
     * its own FAILS CLOSED paragraph. It returns `null` now, and the guard refuses.
     *
     * Driven at the unit seam as well as through the door, because the door can only reach it with a
     * refund whose `order_id` is NULL — a shape the shipped writer never produces (asserted) and
     * which the payout door's `GAP-390` comparison rejects outright, so the door alone could not
     * show which way the service answers.
     *
     * **AND THE MISSING-TABLE CASE IS DELIBERATELY NOT THIS.** *"There is no `order_exchanges`
     * table"* is a complete answer: with no table no exchange exists, so no line has been paid for
     * in goods. Failing closed on it would refuse every refund on every installation that has not
     * run the migration, which is the lockout direction `FinancePermission` is on record for.
     */
    public function test_an_unreadable_identifier_refuses_rather_than_answering_nothing_was_exchanged(): void
    {
        $f = $this->fixture();

        $this->assertNull(
            OrderExchange::productsAlreadyExchanged($f['store_id'], 'not-an-id'),
            'an order id the check cannot parse must answer "I could not tell"'
        );
        $this->assertNull(
            OrderExchange::productsAlreadyExchanged('not-an-id', $f['order']->id),
            'and so must a store id'
        );
        $this->assertNull(
            OrderExchange::productsAlreadyExchanged($f['store_id'], 0),
            'and a zero, which no row can carry'
        );

        /* THE CONTROL that keeps the three above from passing vacuously. */
        $this->assertSame(
            [],
            OrderExchange::productsAlreadyExchanged($f['store_id'], $f['order']->id),
            'while a readable pair with no exchange answers "nothing", which is what lets a refund '
            . 'through at all'
        );

        /* And the door refuses such a refund rather than approving it. */
        $refundId = $this->refundNaming(
            $f['returned']->id, 200, OrderRefundController::STATE_PROCESSING,
            $f['store_id'], null
        );

        $this->mayManageRefunds($f['merchant']);

        $response = $this->approveRefund($refundId);

        $this->assertSame(422, $response->status(), $this->message($response));
        $this->assertStringContainsString(
            'could not be checked',
            $this->message($response),
            'a refund whose order cannot be identified was approved on the reading that nothing '
            . 'had been exchanged'
        );
    }

    /**
     * **THE PREMISE BOTH FINDING-5 CASES REST ON: the shipped writer never produces either shape.**
     *
     * Stated as a measurement rather than as a sentence in a commit message, because "not reachable
     * today" is what made both tightenings a lane's to land. The storefront's refund writer is the
     * only one, and it sets `order_id` and `store_id` from rows it has already resolved.
     */
    public function test_premise_the_shipped_refund_writer_sets_both_identifiers(): void
    {
        /*
         * WHITESPACE-COLLAPSED, because the assignments are column-aligned in the writer and a
         * reformat would otherwise fail a premise whose CLAIM was still true -- the stale-citation
         * hazard CLAUDE.md records, in its smallest form. The same failure class is live on this
         * tree in another file: `PreOrderAndBackorderStayIndependentTest` pins
         * `ProductStockService::mustNotOversell` by the literal `stock_order_status`, and that
         * method now delegates to `BackorderPolicy::permitsOversell`, so its premise fails while its
         * claim holds.
         */
        $writer = preg_replace(
            '/[ \t]+/',
            ' ',
            (string) file_get_contents(base_path('app/Http/Controllers/AccountProfileController.php'))
        );

        $this->assertStringContainsString(
            '$order_refund->order_id = $order->id;',
            $writer,
            'premise: the shipped writer takes order_id from an order row it resolved'
        );
        $this->assertStringContainsString(
            '$order_refund->store_id = $store->id;',
            $writer,
            'premise: and store_id from a store row it resolved'
        );
    }
}
