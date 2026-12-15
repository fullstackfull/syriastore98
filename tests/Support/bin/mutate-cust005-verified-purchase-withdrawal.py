#!/usr/bin/env python3
"""
MUTATION PROOF for `CUST-005` half two -- withdrawing the verified-purchase badge.

This project's TDD rule is stricter than the vendored skill's: after the fix, revert it and confirm
the test fails again. Half two is a reversal spread over five files, and a green suite proves only
that something cleared a column. These mutations prove WHICH assertion is load-bearing for WHICH
line, and three of them record measurements that would otherwise decay into prose.

FIVE LAYERS, because a test that only watched `VerifiedPurchaseReversal` would pass against two
observers that never called it:

  1. `VerifiedPurchaseReversal` -- the SELECTOR (which reviews this event names) and the WRITE
     (0 and not NULL, the pointer going with the verdict, a re-assessment and not a blanket zero).
  2. `OrderObserver::withdrawVerifiedPurchaseIfSettled()` -- the cancel/return trigger.
  3. `OrderRefundObserver::updated()` -- the refund trigger, and the state that moves money.
  4. `VerifiedPurchase::qualifyingOrders()` / `::settledRefundOrderIds()` -- clause 3b, the refund
     exclusion that keeps CREATION and WITHDRAWAL asking one question.
  5. the cache shape of clause 3b itself, which is mutation 16 and the reason this file matters.

MUTATION 16 IS THE POINT OF THE WHOLE ROSTER. Clause 3b was first written as a `whereNotExists`
subquery on the `Order::query()` read -- the obvious form, one query, and WRONG. `Order` is
`Cachable`, so that read is the caching package's `CachedBuilder` and its result is keyed on the
query; the entry is invalidated by writes to the `orders` MODEL and by nothing else, so a write to
`order_refunds` can never reach it. Measured 2026-12-05 in both directions: cold, the subquery
answered correctly; warmed by one read taken before the refund settled, it went on answering the
pre-refund order id afterwards. Mutation 16 restores that exact form and proves the suite says so,
so the split cannot be "simplified" back by a later reader who finds two queries where one would do.
Mutation 17 is its twin: the `static $memo` that was written in the replacement and taken out again,
because a static on a class method outlives the very write it is meant to observe.

TWO MUTATIONS ARE DECLARED `survives`, with the argument beside each. Both are precision or
defence-in-depth rather than behaviour, and filing them as expected survivors is what keeps a REAL
survivor visible in this list -- the fourth way a mutation run lies, in `mutate.py`'s own docstring.

Run from the repository root:
    python3 tests/Support/bin/mutate-cust005-verified-purchase-withdrawal.py
    python3 tests/Support/bin/mutate-cust005-verified-purchase-withdrawal.py --check
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

TEST = 'tests/Feature/Commerce/VerifiedPurchaseWithdrawalTest.php'

REVERSAL = 'app/Support/Commerce/VerifiedPurchaseReversal.php'
PREDICATE = 'app/Support/Commerce/VerifiedPurchase.php'
ORDER_OBSERVER = 'app/Observers/OrderObserver.php'
REFUND_OBSERVER = 'app/Observers/OrderRefundObserver.php'

CANCEL = 'test_cancelling_the_order_behind_a_review_withdraws_the_badge'
RETURN_ = 'test_returning_the_order_behind_a_review_withdraws_the_badge'
REFUND = 'test_refunding_the_order_behind_a_review_withdraws_the_badge'
UNSETTLED = 'test_a_refund_request_that_is_not_settled_leaves_the_badge_alone'
SECOND_ORDER = 'test_a_second_qualifying_order_keeps_the_badge_and_moves_the_pointer'
BYSTANDER = 'test_a_review_verified_by_another_order_is_not_withdrawn'
TENANCY = 'test_a_cancellation_in_one_store_never_withdraws_another_stores_badge'
UNASSESSED = 'test_an_unassessed_review_is_not_turned_into_a_refusal'
AT_CREATION = 'test_a_review_written_after_a_refund_is_recorded_unverified_at_creation'
FOREIGN_REFUND = 'test_a_refund_row_belonging_to_another_store_does_not_disqualify_the_order'
UNSETTLED_3B = 'test_an_unsettled_refund_row_does_not_disqualify_the_order_at_creation'

MUTATIONS = [
    # ---- 1. the selector: which reviews this event names -----------------------------------------
    Mutation(
        name='the review selector loses its store predicate (Testimonial has NO global scope)',
        path=REVERSAL,
        old="""        $reviews = Testimonial::query()
            ->where('store_id', $storeId)
            ->where('verified_order_id', $orderId)""",
        new="""        $reviews = Testimonial::query()
            ->where('verified_order_id', $orderId)""",
        test_file=TEST,
        filter=TENANCY,
    ),
    Mutation(
        name='the selector widens from THIS order to every assessed review in the store',
        path=REVERSAL,
        old="""            ->where('store_id', $storeId)
            ->where('verified_order_id', $orderId)
            ->get();""",
        new="""            ->where('store_id', $storeId)
            ->whereNotNull('verified_order_id')
            ->get();""",
        test_file=TEST,
        filter=BYSTANDER,
    ),
    Mutation(
        name='the selector becomes a retro-sweep of every review in the store, NULLs included',
        path=REVERSAL,
        old="""            ->where('store_id', $storeId)
            ->where('verified_order_id', $orderId)
            ->get();""",
        new="""            ->where('store_id', $storeId)
            ->get();""",
        test_file=TEST,
        # RE-FILTERED after it survived on `UNASSESSED`, and the reason is worth carrying: the NULL
        # row is guarded TWICE. The selector never names it (its `verified_order_id` is NULL), and
        # `reassess()`'s no-op branch would decline to write even if it did, because `(int) null`
        # and `(int) false` are both 0 and the pointer is null on both sides. So removing the
        # selector's key leaves the NULL row untouched and that case passes -- it measures the no-op
        # branch, not the selector. The BYSTANDER case is the one that measures the width.
        filter=BYSTANDER,
    ),

    # ---- 2. the write ----------------------------------------------------------------------------
    Mutation(
        name='a blanket zero instead of a re-assessment (takes a badge a second order supports)',
        path=REVERSAL,
        old="""            $replacement = VerifiedPurchase::orderIdFor(
                $review->user_id,
                $review->product_id,
                $storeId
            );""",
        new="""            $replacement = null;""",
        test_file=TEST,
        filter=SECOND_ORDER,
    ),
    Mutation(
        name='the withdrawal writes NULL rather than 0 (an absence of record, not a verdict)',
        path=REVERSAL,
        old='            $review->verified_purchase = $verified;',
        new='            $review->verified_purchase = $verified ?: null;',
        test_file=TEST,
        filter=CANCEL,
    ),
    Mutation(
        name='the evidence pointer is left naming the order that no longer supports the badge',
        path=REVERSAL,
        old="""            $review->verified_purchase = $verified;
            $review->verified_order_id = $replacement;""",
        new='            $review->verified_purchase = $verified;',
        test_file=TEST,
        filter=CANCEL,
    ),

    # ---- 3. the cross-store refusal: DEFENCE IN DEPTH, and declared as such ----------------------
    Mutation(
        name='reassessForOrderId() drops the refund-row/order store cross-check',
        path=REVERSAL,
        old="            if ($storeId !== null && (int) ($order->getAttributes()['store_id'] ?? 0) !== $storeId) {",
        new='            if (false) {',
        test_file=TEST,
        filter=FOREIGN_REFUND,
        # DELIBERATE SURVIVOR, and the reasoning is the whole value of the entry. Clause 3b MASKS
        # this: with the cross-check gone, the reversal runs with the ORDER's own store, re-asks
        # `orderIdFor()` with that store, and clause 3b's own store predicate then refuses the
        # foreign refund row -- so the order still qualifies and nothing moves. The behavioural
        # control is mutation 14, on clause 3b itself, and it IS caught. This one is kept because a
        # future change to clause 3b would unmask it, and because an undocumented survivor in this
        # list is indistinguishable from a real one.
        expected='survives',
    ),

    # ---- 4. the cancel / return trigger ----------------------------------------------------------
    Mutation(
        name='the cancel/return limb never calls the reversal',
        path=ORDER_OBSERVER,
        old='        \\App\\Support\\Commerce\\VerifiedPurchaseReversal::reassessForOrder($order);',
        new='        /* mutated: no call */',
        test_file=TEST,
        filter=CANCEL,
    ),
    Mutation(
        name='the trigger fires for cancellation only, so a whole-order RETURN keeps the badge',
        path=ORDER_OBSERVER,
        # THE ANCHOR CARRIES THE SIGNATURE DELIBERATELY: `reverseReferralRewardIfSettled()` below
        # is the same four lines, so the guard alone matches TWICE and would prove nothing. That is
        # `mutate.py`'s first way a run lies, met for real here.
        old="""    private function withdrawVerifiedPurchaseIfSettled(Order $order): void
    {
        if (! $order->wasChanged('delivered_status')) {
            return;
        }

        $state = \\App\\Support\\Orders\\FulfilmentStateMachine::stateOf(
            $order->getAttributes()['delivered_status'] ?? null
        );

        if ($state === null || ! in_array($state, \\App\\Support\\Orders\\FulfilmentStateMachine::TERMINAL, true)) {""",
        new="""    private function withdrawVerifiedPurchaseIfSettled(Order $order): void
    {
        if (! $order->wasChanged('delivered_status')) {
            return;
        }

        $state = \\App\\Support\\Orders\\FulfilmentStateMachine::stateOf(
            $order->getAttributes()['delivered_status'] ?? null
        );

        if ($state !== \\App\\Support\\Orders\\FulfilmentStateMachine::STATE_CANCELLED) {""",
        test_file=TEST,
        filter=RETURN_,
    ),
    Mutation(
        name='the limb loses its wasChanged(delivered_status) guard',
        path=ORDER_OBSERVER,
        old="""    private function withdrawVerifiedPurchaseIfSettled(Order $order): void
    {
        if (! $order->wasChanged('delivered_status')) {
            return;
        }

        $state""",
        new="""    private function withdrawVerifiedPurchaseIfSettled(Order $order): void
    {
        $state""",
        test_file=TEST,
        filter=CANCEL,
        # DELIBERATE SURVIVOR. The guard is a PRECISION control, not a behavioural one: with it
        # gone the limb re-assesses on any `orders` update, and because a re-assessment of an
        # unchanged order re-asks the same predicate and gets the same answer, the no-op branch
        # swallows it and no row moves. What it costs is one query per unrelated order write, which
        # no test can see and no assertion should pretend to. Kept so that a later reader removing
        # the guard "because nothing fails" finds the argument already written down.
        expected='survives',
    ),

    # ---- 5. the refund trigger -------------------------------------------------------------------
    Mutation(
        name='the refund observer never calls the reversal',
        path=REFUND_OBSERVER,
        old="""        \\App\\Support\\Commerce\\VerifiedPurchaseReversal::reassessForOrderId(
            $orderId,
            $storeId > 0 ? $storeId : null
        );""",
        new='        /* mutated: no call */',
        test_file=TEST,
        filter=REFUND,
    ),
    Mutation(
        name='the refund trigger acts on every state EXCEPT the one that moves money',
        path=REFUND_OBSERVER,
        old="        if ((string) ($attributes['refund_status'] ?? '') !== OrderRefundController::STATE_REFUNDED) {",
        new="        if ((string) ($attributes['refund_status'] ?? '') === OrderRefundController::STATE_REFUNDED) {",
        test_file=TEST,
        # RE-FILTERED after it survived on `UNSETTLED`. The inversion makes the observer run on
        # `Accept` and `Cancel` -- and NOTHING HAPPENS, because clause 3b is the authority and finds
        # no SETTLED refund row, so the re-assessment returns the same answer and writes nothing.
        # The two guards agree, which is the design, and it makes the inversion invisible from that
        # direction. It is fully visible from the other: the half that DOES move money stops
        # firing, which is what `REFUND` asserts.
        filter=REFUND,
    ),

    # ---- 6. clause 3b: creation and withdrawal ask ONE question ----------------------------------
    Mutation(
        name='clause 3b is dropped, so a refunded order still verifies a purchase AT CREATION',
        path=PREDICATE,
        old="""        $settled = self::settledRefundOrderIds($candidates, $storeId);

        if ($settled === []) {
            return $candidates;
        }

        return $candidates->reject(
            fn ($order) => in_array((int) $order->id, $settled, true)
        )->values();""",
        new='        return $candidates;',
        test_file=TEST,
        filter=AT_CREATION,
    ),
    Mutation(
        name='clause 3b loses its store cross-check: a foreign refund row disqualifies the order',
        path=PREDICATE,
        old="""            ->where(static function ($sameStore) use ($storeId) {
                $sameStore->whereNull('store_id')->orWhere('store_id', $storeId);
            })""",
        new='',
        test_file=TEST,
        filter=FOREIGN_REFUND,
    ),
    Mutation(
        name='clause 3b counts ANY refund row, so merely ASKING for a refund removes the badge',
        path=PREDICATE,
        old="            ->where('refund_status', OrderRefundController::STATE_REFUNDED)",
        new='',
        test_file=TEST,
        # THIS MUTATION FOUND A REAL HOLE IN THE SUITE, which is the only reason the roster exists.
        # It survived every case, because the ONLY instrument pointed at a non-settled refund drove
        # the refund DOOR, and the observer refuses to run for any state but `Refunded` -- so the
        # predicate was never re-asked and the stored badge stayed `1` whatever clause 3b now said.
        # Every other refund case settles, where the mutated and unmutated predicates agree.
        # `test_an_unsettled_refund_row_does_not_disqualify_the_order_at_creation` was written in
        # answer: it asks the PREDICATE directly, in all three non-settled states.
        filter=UNSETTLED_3B,
    ),

    # ---- 7. the two cache shapes that were measured and rejected ---------------------------------
    Mutation(
        name='THE MEASURED DEFECT: clause 3b back inside the CACHED Order::query() as a subquery',
        path=PREDICATE,
        old="""        $settled = self::settledRefundOrderIds($candidates, $storeId);

        if ($settled === []) {
            return $candidates;
        }

        return $candidates->reject(
            fn ($order) => in_array((int) $order->id, $settled, true)
        )->values();""",
        new="""        $settled = DB::table('order_refunds')
            ->whereColumn('order_refunds.order_id', 'orders.id')
            ->where('refund_status', OrderRefundController::STATE_REFUNDED);

        return Order::query()
            ->where('store_id', $storeId)
            ->where('customer_id', $customerId)
            ->where('is_guest', 0)
            ->whereNotIn('delivered_status', self::WITHDRAWN_FULFILMENT_STATUSES)
            ->whereNotExists($settled)
            ->orderBy('id')
            ->get(['id', 'product_json', 'product_id']);""",
        test_file=TEST,
        filter=AT_CREATION,
    ),
    Mutation(
        name='THE OTHER MEASURED DEFECT: the refund read memoised in a process-lifetime static',
        path=PREDICATE,
        old="""        /*
         * NOT MEMOISED, DELIBERATELY, and the obvious `static $memo` was written here first and
         * taken out again. A static cache on a class method lives for the whole PHP process, so it
         * would reproduce exactly the staleness this split exists to remove -- the refund observer
         * asks this question immediately AFTER the write that a cached answer predates. Called once
         * per `orderIdFor()`, which is once per review re-assessed, so there is nothing to save.
         */
        return DB::table('order_refunds')""",
        new="""        static $memo = [];

        $key = $storeId . ':' . implode(',', $ids);

        if (array_key_exists($key, $memo)) {
            return $memo[$key];
        }

        return $memo[$key] = DB::table('order_refunds')""",
        test_file=TEST,
        filter=AT_CREATION,
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
