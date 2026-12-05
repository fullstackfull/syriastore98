#!/usr/bin/env python3
"""
BITE ROSTER FOR `ORD-003`'s FOURTH DIMENSION AND `ORD-009`'s SIXTH REASON (2026-12-05).

Nine mutations across the three files the slice changed. What each is guarding against is the
reason the slice exists: a projection that reported `ORD-003`'s fulfilment dimension as having "no
representation anywhere in the schema" for three days AFTER `ORD-008` created the table, and a
follow-up centre that could not see an order nobody had started preparing.

ALL NINE ARE EXPECTED TO BE CAUGHT. One of them was a declared survivor for exactly one run,
and the comment beside it records why that was the wrong place to leave it.
"""
import sys, pathlib
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from mutate import Mutation, main  # noqa: E402

DIM = 'app/Support/Orders/OrderStateDimensions.php'
FOLLOW = 'app/Support/Orders/OrderFollowUp.php'
CTRL = 'app/Http/Controllers/OrderFollowUpController.php'

T_DIM = 'tests/Unit/Commerce/Ord003StateDimensionsTest.php'
T_FOLLOW = 'tests/Feature/Commerce/OrderFollowUpCentreTest.php'

MUTATIONS = [
    # ── the projection ───────────────────────────────────────────────────────────────────────────
    Mutation(
        name='the fulfilment dimension goes back to a hard-coded absence',
        path=DIM,
        old='            self::FULFILMENT => $fulfilment,',
        new='            self::FULFILMENT => self::UNKNOWN,',
        test_file=T_DIM,
        filter='test_the_fulfilment_dimension_is_reported_when_the_caller_supplies_it',
    ),
    Mutation(
        name='the retired reason is returned again',
        path=DIM,
        old="            return [self::UNKNOWN, self::REASON_FULFILMENT_NOT_SUPPLIED];",
        new="            return [self::UNKNOWN, self::REASON_NO_FULFILMENT_STATE_EXISTS];",
        test_file=T_DIM,
        filter='test_the_retired_no_fulfilment_state_reason_is_never_returned',
    ),
    Mutation(
        name='an unrecognised stage is passed through verbatim',
        path=DIM,
        old="""        if ($stage === null) {
            return [self::UNKNOWN, self::REASON_VALUE_OUTSIDE_VOCABULARY];
        }""",
        new="""        if ($stage === null) {
            return [$rawFulfilmentStage, null];
        }""",
        test_file=T_DIM,
        filter='test_a_stage_outside_the_vocabulary_is_not_projected',
    ),
    Mutation(
        name='forOrder stops reading the attached stage',
        path=DIM,
        old='            $order->fulfilment_stage ?? null\n        );',
        new='            null\n        );',
        test_file=T_DIM,
        filter='test_for_order_reads_an_attached_stage_and_invents_nothing',
    ),
    Mutation(
        name='a missing stage is read as not_started instead of unknown',
        path=DIM,
        old="            return [self::UNKNOWN, self::REASON_FULFILMENT_NOT_SUPPLIED];",
        new="            return [FulfilmentStage::NOT_STARTED, null];",
        test_file=T_FOLLOW,
        filter='test_a_confirmed_order_with_no_stage_supplied_raises_nothing',
    ),

    # ── the follow-up reason ─────────────────────────────────────────────────────────────────────
    Mutation(
        name='the reason fires for any confirmed order, picked or not',
        path=FOLLOW,
        old='            if ($fulfilment === FulfilmentStage::NOT_STARTED) {',
        new='            if ($fulfilment !== null) {',
        test_file=T_FOLLOW,
        filter='test_an_order_already_being_prepared_is_not_listed',
    ),
    Mutation(
        name='the reason is dropped from the declared vocabulary',
        path=FOLLOW,
        old='        self::AWAITING_PREPARATION,\n    ];',
        new='    ];',
        test_file=T_FOLLOW,
        filter='test_the_reasons_are_returned_in_the_declared_urgency_order',
    ),

    # ── the controller ───────────────────────────────────────────────────────────────────────────
    Mutation(
        name='confirmed orders are excluded from the superset query again',
        path=CTRL,
        old='        FulfilmentStateMachine::STATE_PICKED_UP,',
        new='        FulfilmentStateMachine::STATE_CONFIRMED,\n        FulfilmentStateMachine::STATE_PICKED_UP,',
        test_file=T_FOLLOW,
        filter='test_the_centre_lists_an_order_waiting_to_be_prepared',
    ),
    Mutation(
        name="the batch reader loses its store predicate",
        path='app/Services/OrderFulfilment.php',
        old="                ->where('store_id', $store)\n                ->whereIn('order_id', array_values($ids))",
        new="                ->whereIn('order_id', array_values($ids))",
        test_file='tests/Feature/Commerce/Ord008FulfilmentStageRecordTest.php',
        filter='test_the_batch_reader_refuses_another_stores_rows',
        # THIS WAS A DECLARED SURVIVOR FOR ONE RUN, AND THE REASON IS THE POINT.
        #
        # Pointed at the follow-up screen's own cross-tenant case it SURVIVED, correctly: that
        # screen hands `stagesFor()` ids its own `where('store_id')` already filtered, so dropping
        # the predicate cannot change what it renders. The defence was real and unprovable from
        # there -- and `order_fulfilment_stages` is not in `config/tenancy.php`'s `scoped_models`,
        # so no global scope would supply it for the next caller.
        #
        # Rather than file it as equivalent, the service-level case was written and the mutation
        # re-pointed at it. A defence that cannot be proved is one nobody will notice losing.
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
