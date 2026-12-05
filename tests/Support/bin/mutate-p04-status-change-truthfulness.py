#!/usr/bin/env python3
"""
P4-F038 / P4-F039 -- is `AdminApiStatusChangeAnswersTruthfullyTest` load-bearing in both halves?

The failing-first run already showed the test red against unmodified source (3 failed, 4 passed).
That proves the whole fix is load-bearing TOGETHER. It does not prove each PIECE is, and this fix
has four pieces that fail independently:

  M1  the label fix, reverted for ONE rung only. A fix applied to two of the three shifted rungs
      would leave a real defect, so a test that only drives `confirmed` must not be the only guard.
  M2  the refusal check removed. Back to `if ($responce)` -- the original P4-F038.
  M3  the label delegated WHOLE, dropping the pre-order branch. This is the tidier fix, and it
      relabels a pre-order `Pending`. If the suite does not catch this, the next person who tidies
      the ternary reintroduces the defect one rung down.
  M4  the envelope inverted -- every answer an error. Passes the P4-F038 case and breaks the
      product, which is what the control case exists to refuse.
  M5  the `! empty($responce)` guard removed. Proves the guard is NOT noise: with it gone an
      auto-vivified array turns the `Something went wrong.` limb into a success.

M5 is expected to SURVIVE and is listed anyway. Its limb is unreachable through the route today
(`FulfilmentStateMachine` + F81 mean the engine always answers an array), so no route-driven test
can see it. Recording that honestly is the point: the guard is there for faithfulness to the
previous answer, not because a test demands it, and the next reader should not have to guess which.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/Api/DashboardController.php'
TEST = 'tests/Feature/Security/AdminApiStatusChangeAnswersTruthfullyTest.php'

MUTATIONS = [
    Mutation(
        name='M1 the label fix reverted for the `shipped` rung only',
        path=CONTROLLER,
        old="""            $responce['order_status'] = $order->delivered_status == 8
                ? __('Pre Order')
                : $order->delivered_status_string;""",
        new="""            $responce['order_status'] = $order->delivered_status == 8
                ? __('Pre Order')
                : ($order->delivered_status == 6 ? 'delivered' : $order->delivered_status_string);""",
        test_file=TEST,
        filter='test_every_rung_is_labelled_as_the_model_labels_it',
    ),
    Mutation(
        name='M2 the P4-F038 refusal check removed',
        path=CONTROLLER,
        old="""        if (($responce['status'] ?? null) === 'error') {
            return $this->error($responce);
        }

        if ($responce) {""",
        new="""        if ($responce) {""",
        test_file=TEST,
        filter='test_a_refused_transition_is_not_reported_as_success',
    ),
    Mutation(
        name='M3 the label delegated whole, dropping the pre-order branch',
        path=CONTROLLER,
        old="""            $responce['order_status'] = $order->delivered_status == 8
                ? __('Pre Order')
                : $order->delivered_status_string;""",
        new="""            $responce['order_status'] = $order->delivered_status_string;""",
        test_file=TEST,
        filter='test_a_pre_order_is_not_relabelled_as_pending',
    ),
    Mutation(
        name='M4 the envelope inverted -- every answer an error',
        path=CONTROLLER,
        old="""        if (($responce['status'] ?? null) === 'error') {
            return $this->error($responce);
        }""",
        new="""        if (($responce['status'] ?? null) !== 'nothing-is-ever-this') {
            return $this->error($responce);
        }""",
        test_file=TEST,
        filter='test_a_permitted_transition_is_still_reported_as_success',
    ),
    Mutation(
        name='M5 the `! empty($responce)` guard removed (EXPECTED TO SURVIVE -- see the docstring)',
        path=CONTROLLER,
        old='        if (! empty($responce)) {',
        new='        if (true) {',
        test_file=TEST,
        filter='test_every_rung_is_labelled_as_the_model_labels_it',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
