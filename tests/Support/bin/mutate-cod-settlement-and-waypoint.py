#!/usr/bin/env python3
"""
MUTATIONS FOR `J57` (COD collection and settlement) AND `H4` (the Pending waypoint).

Both rulings touch MONEY and STOCK, and the lane's instruction is to mutation-prove every such
path. Each mutation below reverts exactly one decision and names the case that must notice.

TWO ARE DECLARED `survives` AND THE REASONING IS BESIDE THEM, because a mutation list that files an
expected equivalence next to a real survivor is the fourth way a mutation run lies -- see
`mutate.py`'s own header.

Run from the repository root:  python3 tests/Support/bin/mutate-cod-settlement-and-waypoint.py
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

RULE = 'app/Services/CodSettlementRule.php'
SERVICE = 'app/Services/CodCollectionService.php'
FINANCIAL = 'app/Services/OrderFinancialService.php'
CONTROLLER = 'app/Http/Controllers/CodCollectionController.php'
MACHINE = 'app/Support/Orders/FulfilmentStateMachine.php'
WEBHOOK = 'app/Http/Controllers/Api/DeliverySyriaOrderController.php'
ADMIN = 'app/Http/Controllers/Api/DashboardController.php'

WORKFLOW = 'tests/Feature/Commerce/CodSettlementWorkflowTest.php'
EVIDENCE = 'tests/Unit/Commerce/CodEvidenceDecisionTest.php'
WAYPOINT = 'tests/Feature/Commerce/InTransitCancelWaypointTest.php'

MUTATIONS = [
    # =============================================================================================
    #  J57 -- the credit gate. The money half, live today.
    # =============================================================================================
    Mutation(
        name='J57-1 the credit guard never refuses (the whole defect restored)',
        path=FINANCIAL,
        old='                if ($codRefusal !== null) {',
        new='                if (false) {',
        test_file=WORKFLOW,
        filter='test_a_bare_paid_on_a_cod_order_credits_nothing',
    ),
    Mutation(
        name='J57-2 a missing collection event is not a refusal',
        path=RULE,
        old="""        if ($event === null) {
            return self::REASON_NO_EVENT;
        }""",
        new="""        if ($event === null) {
            return null;
        }""",
        test_file=WORKFLOW,
        filter='test_a_bare_paid_on_a_cod_order_credits_nothing',
    ),
    Mutation(
        name='J57-3 the gate reads one COD spelling instead of all of them',
        path=RULE,
        old="        if ($order === null || ! $verification->isCashOnDelivery($paymentType === null ? null : (string) $paymentType)) {",
        new="        if ($order === null || trim((string) $paymentType) !== 'cod') {",
        test_file=WORKFLOW,
        filter='test_the_credit_gate_covers_every_cash_on_delivery_spelling',
    ),
    Mutation(
        name='J57-4 the refusal is silent (no reason reaches an operator)',
        path=FINANCIAL,
        old="                    \\Log::warning('Refused to credit a cash-on-delivery order with no authoritative collection evidence.', [",
        new="                    \\Log::warning('Something happened.', [",
        test_file=WORKFLOW,
        filter='test_the_withheld_credit_is_logged_with_its_reason',
    ),
    Mutation(
        name='J57-5 an event that does NOT settle the order is accepted as settling it',
        path=RULE,
        old="""        if (! $verification->codMayBeSettled($asAtCollection, $event)) {
            return self::REASON_EVENT_DOES_NOT_SETTLE;
        }""",
        new="""        if (false) {
            return self::REASON_EVENT_DOES_NOT_SETTLE;
        }""",
        test_file=WORKFLOW,
        # WAS A DECLARED SURVIVOR AND IS NOW CAUGHT, which is the better outcome and was the
        # INDEPENDENT REVIEW's doing. The argument for the survival was sound -- the write door
        # refuses a non-settling amount, so no such row arrives through the product -- and it was
        # also the argument for the branch being untestable, which was wrong: a row written RAW is
        # exactly what the branch guards (a legacy row, or a future COD-statement importer), and
        # `test_a_legacy_event_that_does_not_settle_the_order_refuses_the_credit` writes one.
        filter='test_a_legacy_event_that_does_not_settle_the_order_refuses_the_credit',
    ),
    Mutation(
        name='J57-6 the status is NOT normalised out of the approved predicate',
        path=RULE,
        old='        $asAtCollection->payment_status = PaymentVerificationService::STATUS_PENDING;',
        new='        $asAtCollection->payment_status = PaymentVerificationService::STATUS_PAID;',
        test_file=WORKFLOW,
        filter='test_a_recorded_verified_collection_settles_the_order_and_credits_the_wallet',
    ),

    # =============================================================================================
    #  J57 -- the door gate, live once the approved mechanism exists.
    # =============================================================================================
    Mutation(
        name='J57-7 the panel door never refuses an unevidenced settlement',
        path='app/Http/Controllers/OrderController.php',
        old='        if ($codRefusal !== null) {\n            \\Illuminate\\Support\\Facades\\Log::warning(\'COD settlement refused',
        new='        if (false) {\n            \\Illuminate\\Support\\Facades\\Log::warning(\'COD settlement refused',
        test_file=WORKFLOW,
        filter='test_once_the_mechanism_is_available_the_door_refuses_an_unevidenced_settlement',
    ),
    Mutation(
        name='J57-8 the door gate fires even while the mechanism is unavailable',
        path=RULE,
        old="""        if (! self::mechanismIsAvailable()) {
            return null;
        }""",
        new="""        if (false) {
            return null;
        }""",
        test_file=WORKFLOW,
        filter='test_where_the_migration_has_not_run_the_column_write_is_preserved',
    ),
    Mutation(
        name='J57-9 the door gate fires on Unpaid as well as Paid',
        path=RULE,
        old="        if (strcasecmp(trim((string) $newPaymentStatus), PaymentVerificationService::STATUS_PAID) !== 0) {",
        new="        if (false) {",
        test_file=WORKFLOW,
        # WAS A DECLARED SURVIVOR AND IS NOW CAUGHT. The equivalence argument was that every case in
        # this file writes `Paid` -- true, and it meant the guard's whole purpose was untested. The
        # INDEPENDENT REVIEW asked what the mutation would actually DO in production: refuse the
        # REVERSE transition, locking a merchant out of correcting a COD order they marked paid by
        # mistake. `test_a_cod_order_can_still_be_moved_back_to_unpaid` is that request.
        filter='test_a_cod_order_can_still_be_moved_back_to_unpaid',
    ),

    # =============================================================================================
    #  J57 -- the recording surface.
    # =============================================================================================
    Mutation(
        name='J57-10 the recording door drops its authorization',
        path=CONTROLLER,
        old="        $this->authorize('recordCashCollection', $order);",
        new='        // authorize removed',
        test_file=WORKFLOW,
        filter='test_a_merchant_cannot_record_a_collection_against_another_stores_order',
    ),
    Mutation(
        name='J57-11 the recording door takes its store from request input',
        path=CONTROLLER,
        old="        $order = Order::findOrFail((int) $validated['order_id']);",
        new="        $order = Order::findOrFail((int) $validated['order_id']);\n        $order->store_id = $request->input('store_id', $order->store_id);",
        test_file=WORKFLOW,
        filter='test_a_merchant_cannot_record_a_collection_against_another_stores_order',
        # DECLARED SURVIVOR, AND THE REASON IS THE POINT. The policy is asked about the order it
        # LOADED, so overwriting `store_id` afterwards cannot defeat it -- the guard authorises the
        # same row the write uses. It is listed to record that ordering: moving this line ABOVE the
        # `authorize()` call would be a real bypass, and this mutation is what a reader should run
        # to see the difference.
        expected='survives',
    ),
    Mutation(
        name='J57-12 the collection amount need not settle the order',
        path=SERVICE,
        old='        if (abs((float) $event[\'amount\'] - $owed) > self::AMOUNT_TOLERANCE) {',
        new='        if (false) {',
        test_file=WORKFLOW,
        filter='test_a_collection_that_does_not_settle_the_order_is_refused',
    ),
    Mutation(
        name='J57-13 a cash collection may be recorded against a card order',
        path=SERVICE,
        old="""        if (! app(PaymentVerificationService::class)->isCashOnDelivery(
            $paymentType === null ? null : (string) $paymentType
        )) {""",
        new='        if (false) {',
        test_file=WORKFLOW,
        filter='test_the_recording_door_refuses_a_non_cod_order',
    ),
    Mutation(
        name='J57-14 the four approved fields are not required',
        path=SERVICE,
        old="""        $reason = $this->rejectionReason($event);

        if ($reason !== null) {
            return $reason;
        }""",
        new='        $reason = null;',
        test_file=WORKFLOW,
        filter='test_the_recording_door_refuses_an_event_missing_any_approved_field',
    ),
    Mutation(
        name='J57-15 the unavailable mechanism reports success instead of naming GATE F',
        path=CONTROLLER,
        old='        if (! $collections->isAvailable()) {',
        new='        if (false) {',
        test_file=WORKFLOW,
        filter='test_the_recording_door_refuses_legibly_where_the_migration_has_not_run',
    ),

    # =============================================================================================
    #  J57 -- the configurable-and-unset half.
    # =============================================================================================
    Mutation(
        name='J57-16 any evidence is authoritative even under a filled cell',
        path=RULE,
        old="""        if ($kinds === []) {
            return true;
        }""",
        new='        return true;',
        test_file=EVIDENCE,
        filter='test_a_filled_cell_refuses_evidence_of_another_kind',
    ),
    Mutation(
        name='J57-17 an EMPTY cell denies instead of applying the approved minimum',
        path=RULE,
        old="""        if ($kinds === []) {
            return true;
        }""",
        new="""        if ($kinds === []) {
            return false;
        }""",
        test_file=EVIDENCE,
        filter='test_while_unset_any_present_evidence_is_authoritative',
    ),
    # J57-18 WAS DEAD IN BOTH WAYS AND NEITHER CANDIDATE NAME WAS ITS CLAIM. REWRITTEN 2026-12-17.
    #
    # It read `$kinds = (array) config('cod.authoritative_evidence.' . $collectorType, [])` ->
    # the flattened union of every cell, against
    # `CodEvidenceDecisionTest::test_a_filled_cell_does_not_bind_another_collector`. The anchor
    # occurs ZERO times (the read moved into `governingEvidenceKinds()` and is keyed on `$subject`)
    # and the case no longer exists -- so the arm changed no bytes, and `--check` reported both.
    #
    # THE TWO OBVIOUS RE-POINTS ARE BOTH WRONG, and the reason is the `J410` limb-2 ruling of
    # 2026-12-04. `..._refuses_evidence_of_another_kind` is about a KIND inside one cell, not about
    # keying at all. `..._binds_every_collector_a_caller_could_name` is the INVERSE of the dead
    # case: the owner ruled that "caller-selected strings must not determine which security or
    # evidence policy applies", so a filled `courier` cell now deliberately governs an event a
    # merchant LABELLED `merchant`. Aiming this mutation there would make it produce the product's
    # own intended behaviour and SURVIVE, which reads as "the assertion is weaker than it looks".
    #
    # WHAT SURVIVED THE RULING IS THE HALF THIS ARM NOW MEASURES, in that case's own words: "the
    # keying survives where it means something" -- a collector type the platform DERIVES, whose
    # value no caller chose, is still judged by its own cell alone. So the subject set is
    # `evidencePolicySubjects($event)` and NOT "every cell", and dropping that distinction is
    # exactly the mutation this arm was written to make.
    Mutation(
        name='J57-18 the cells stop being keyed by collector type at all, so a cell governs a '
             'collector the platform DERIVED rather than one a caller could have named',
        path=RULE,
        old="""        foreach (self::evidencePolicySubjects($event) as $subject) {
            foreach ((array) config('cod.authoritative_evidence.' . $subject, []) as $kind) {
                $kinds[] = $kind;
            }
        }""",
        new="""        foreach ((array) config('cod.authoritative_evidence', []) as $cell) {
            foreach ((array) $cell as $kind) {
                $kinds[] = $kind;
            }
        }""",
        test_file='tests/Unit/Commerce/CodEvidencePolicySubjectTest.php',
        filter='test_a_couriers_own_confirmation_is_judged_by_the_courier_vocabulary_alone',
    ),

    # =============================================================================================
    #  J57 -- the merchant's screen. Found by the independent review, so it is mutated too.
    # =============================================================================================
    Mutation(
        name='J57-19 the order screen shows a refusal as a SUCCESS toast again',
        path='resources/views/order/view.blade.php',
        old='                    if (data && data.status === false) {',
        new='                    if (false) {',
        test_file=WORKFLOW,
        filter='test_the_order_screen_reports_a_refused_payment_status_as_an_error',
    ),
    Mutation(
        name='J57-20 the select loses the stored value it is reset to',
        path='resources/views/order/view.blade.php',
        old="                                    'data-ss-last-value' => $order['payment_status'],\n",
        new='',
        test_file=WORKFLOW,
        filter='test_the_order_screen_reports_a_refused_payment_status_as_an_error',
    ),

    # =============================================================================================
    #  H4 -- the Pending waypoint.
    # =============================================================================================
    Mutation(
        name='H4-1 no target is unwritable (the whole defect restored)',
        path=MACHINE,
        old='    public const UNWRITABLE_TARGETS = [self::PENDING];',
        new='    public const UNWRITABLE_TARGETS = [];',
        test_file=WAYPOINT,
        filter='test_the_webhook_two_hop_cancel_no_longer_restocks_goods_in_transit',
    ),
    Mutation(
        name='H4-2 the same, measured on the admin door',
        path=MACHINE,
        old='    public const UNWRITABLE_TARGETS = [self::PENDING];',
        new='    public const UNWRITABLE_TARGETS = [];',
        test_file=WAYPOINT,
        filter='test_the_admin_door_two_hop_cancel_no_longer_restocks_goods_in_transit',
    ),
    Mutation(
        name='H4-3 the target predicate always permits',
        path=MACHINE,
        old="""        $to = self::stateOf($rawTo);

        if ($to === null || ! in_array($to, self::UNWRITABLE_TARGETS, true)) {
            return null;
        }""",
        new='        return null;',
        test_file=WAYPOINT,
        filter='test_the_target_rule_speaks_only_about_pending',
    ),
    Mutation(
        name='H4-4 the WEBHOOK stops composing the target predicate',
        path=WEBHOOK,
        old='            ?? FulfilmentStateMachine::refusalForTargetState($order->delivered_status, $newStatus)\n',
        new='',
        test_file=WAYPOINT,
        filter='test_the_webhook_refuses_pending_as_a_target_from_every_in_flight_state',
    ),
    Mutation(
        name='H4-5 the ADMIN door stops composing the target predicate',
        path=ADMIN,
        old="""                ?? \\App\\Support\\Orders\\FulfilmentStateMachine::refusalForTargetState(
                    $order->delivered_status,
                    $newDeliveredStatus
                )
""",
        new='',
        test_file=WAYPOINT,
        filter='test_the_admin_door_refuses_pending_as_a_target_from_every_in_flight_state',
    ),
    Mutation(
        name='H4-6 the ECHO exemption is removed (the shipped app breaks)',
        path=MACHINE,
        old='        if ($from === null || $from === $to) {',
        new='        if ($from === null) {',
        test_file=WAYPOINT,
        filter='test_an_echo_of_pending_on_a_pending_order_is_not_refused',
        # DECLARED SURVIVOR, AND THE REASON IS WORTH READING. Both doors drop an echo BEFORE they
        # consult the machine -- the webhook by its same-status early return, the admin door by
        # `$deliveredStatusChanges` -- so this exemption cannot be observed through either today.
        # It is written anyway because a THIRD door composing these predicates without its own echo
        # check would start refusing the shipped app's commonest request. The unit-level case
        # `test_the_target_rule_speaks_only_about_pending` DOES catch it, which is why the rule is
        # pinned apart from the doors as well as through them.
        expected='survives',
    ),
    Mutation(
        name='H4-7 the withdrawn over-reach: 7 and 8 become unwritable too',
        path=MACHINE,
        old='    public const UNWRITABLE_TARGETS = [self::PENDING];',
        new='    public const UNWRITABLE_TARGETS = [self::PENDING, self::STATE_PARTIALLY_PAID, self::STATE_PRE_ORDER];',
        test_file=WAYPOINT,
        filter='test_the_other_targets_out_of_an_in_flight_state_are_unchanged',
    ),
    Mutation(
        name='H4-8 an unrecognised from-state becomes stranded out of Pending',
        path=MACHINE,
        old='        if ($from === null || $from === $to) {',
        new='        if ($from === $to) {',
        test_file=WAYPOINT,
        filter='test_an_unrecognised_from_state_is_not_governed_by_the_target_rule',
    ),
    Mutation(
        name='H4-9 the refusal stops being the machine\'s own sentence',
        path=MACHINE,
        old="""        if ($from === null || $from === $to) {
            return null;
        }

        return (string) __(self::MESSAGE_NOT_PERMITTED);""",
        new="""        if ($from === null || $from === $to) {
            return null;
        }

        return 'Not allowed.';""",
        test_file=WAYPOINT,
        filter='test_the_webhook_refuses_pending_as_a_target_from_every_in_flight_state',
    ),
    Mutation(
        name='H4-10 the target predicate is composed BEFORE refusalForLeaving, losing attribution',
        path=WEBHOOK,
        old="""        $refusal = FulfilmentStateMachine::refusalForLeaving($order->delivered_status)
            ?? FulfilmentStateMachine::refusalForTargetState($order->delivered_status, $newStatus)""",
        new="""        $refusal = FulfilmentStateMachine::refusalForTargetState($order->delivered_status, $newStatus)
            ?? FulfilmentStateMachine::refusalForLeaving($order->delivered_status)""",
        test_file=WAYPOINT,
        filter='test_the_already_closed_from_states_are_still_closed_by_their_own_rules',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
