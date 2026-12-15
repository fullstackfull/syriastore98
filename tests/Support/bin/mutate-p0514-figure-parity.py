#!/usr/bin/env python3
"""
MUTATION PROOF FOR `P05-14`'s FIGURE-GROUP PARITY RATCHET.

Run from the repository root:
  python3 tests/Support/bin/mutate-p0514-figure-parity.py

THIS RATCHET IS GREEN ON THE CURRENT TREE, which is the whole reason it needs mutating: the parity
it asserts HOLDS today, so nothing about a passing run distinguishes "the two screens agree" from
"this file asserts nothing". Each mutation below stages one of the four omissions `P05-14`'s own
Gap records really happening, plus the two ways the DECLARATION itself can go wrong.

  M1  a figure group leaves the operator screen       -> instance five; the counterpart case must red
  M2  a NEW merchant figure group appears undeclared  -> the same case must red, naming the key
  M3  a BLOCKED figure gains an operator counterpart  -> the stale-declaration case must red
  M4  an operator key is renamed                      -> the platform-only case must red
  M5  a blocker names an unregistered decision        -> the registered-decision case must red

M1 AND M2 ARE THE SAME DEFECT FROM OPPOSITE ENDS and both are needed. M1 is `loyalty` being
dropped from `forPlatform()` -- the fourth measured instance, replayed. M2 renames a MERCHANT key,
which is what a newly shipped figure group looks like to this file: `loyalty` itself arrived under
`P05-11` after the blocked/buildable split had been measured, so it was in neither declared class
and nothing noticed for two days.

M3 is the direction a ratchet usually lacks. Three of the four blocked figures wait on an owner
decision, and a declaration that outlives its reason is how "every one is blocked" stays written
on a row after one of them has been built.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

PLATFORM = 'app/Support/Metrics/PlatformAnalyticsFigures.php'
MERCHANT = 'app/Support/Metrics/MerchantAnalyticsFigures.php'
TEST = 'tests/Feature/Analytics/MerchantAndPlatformFigureParityTest.php'

MUTATIONS = [
    Mutation(
        name='P0514/M1 loyalty leaves the operator screen',
        path=PLATFORM,
        old="            'loyalty' => self::loyalty($storeIds, $now),\n",
        new='',
        test_file=TEST,
        filter='test_every_merchant_figure_group_has_an_operator_counterpart_or_a_named_blocker',
    ),
    Mutation(
        name='P0514/M2 a new merchant figure group appears undeclared',
        path=MERCHANT,
        old="            'devices' => self::devices($storeId, $from, $to, $period),",
        new="            'device_mix' => self::devices($storeId, $from, $to, $period),",
        test_file=TEST,
        filter='test_every_merchant_figure_group_has_an_operator_counterpart_or_a_named_blocker',
    ),
    Mutation(
        name='P0514/M3 a blocked figure gains an operator counterpart',
        path=PLATFORM,
        old="            'loyalty' => self::loyalty($storeIds, $now),",
        new=("            'loyalty' => self::loyalty($storeIds, $now),\n"
             "            'conversion' => self::orders($storeIds, $now),"),
        test_file=TEST,
        filter='test_a_blocked_figure_that_gains_a_counterpart_fails_rather_than_staying_declared',
    ),
    Mutation(
        name='P0514/M4 an operator key is renamed',
        path=PLATFORM,
        old="            'buyers' => self::buyers($storeIds, $now),",
        new="            'buyer' => self::buyers($storeIds, $now),",
        test_file=TEST,
        filter='test_every_operator_figure_is_a_counterpart_or_a_declared_platform_only_figure',
    ),
    Mutation(
        name='P0514/M5 a blocker names an unregistered decision',
        path=TEST,
        old="        'conversion' => 'D-N32',",
        new="        'conversion' => 'D-N99',",
        test_file=TEST,
        filter='test_each_blocker_names_a_registered_owner_decision_or_a_measurable_data_gate',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
