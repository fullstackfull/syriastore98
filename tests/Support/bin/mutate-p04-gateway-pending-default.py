#!/usr/bin/env python3
"""
P4-F047/F050/F052/F053 -- are the two new ratchets load-bearing?

Neither is a fix, so there is no failing-first run to point at: both are MEASUREMENTS, and a
measurement's only evidence is that it would notice the thing changing. That is what these are for.

  M1  the set of verification producers CHANGED (`nmi` becomes `phonepe`). THE change this file
      exists to catch -- it decides when a payment is considered received, and must not arrive as
      an incidental edit.

      M1'S FILTER NAMED A CASE THAT HAD BEEN RENUMBERED, AND THE CLAIM IS THE ONE THING THAT DID
      NOT MOVE. It drove `test_exactly_four_payment_types_have_a_verification_producer`; on
      2026-12-14 `GAP-483` enrolled `paypal` with the capture that makes it true, so the figure
      went four -> five and the method name moved with it (the test file says so in terms). The
      shared driver's clean-source baseline turned the stale filter into a refusal rather than a
      silent survivor (`mutate.py`, way 6). RE-POINTED, not rewritten and not retired: the case
      still asserts the producer SET in both directions against its own `PRODUCERS` constant, which
      is exactly the claim this arm falsifies, so only the filter moved.

      AND THE ARM'S OWN NAME WAS WRONG BEFORE THE RENAME TOUCHED IT, which is worth writing down
      rather than quietly fixing: it said "a fifth producer ADDED" while the mutation SWAPS one
      (`'nmi',` -> `'phonepe',` in `NMIPayController`), leaving the population at five. The case
      catches either, because it compares the set and not its size -- but a reader reconciling the
      arm's name against the method's figure would have been reading two different claims.
  M2  the owner's directive removed from the service that implements it. Four Phase 04 findings
      were raised by readers who could not see that decision; this is the guard against a fifth.
  M3  the amount reconciliation made unconditional, so ENFORCED_PAYMENT_TYPES stops meaning
      anything. The distinction the whole disposition rests on.
  M4  `getPayStatus` defined on CinetPayController -- the P4-F053 pin inverting, which must be
      noticed rather than silently satisfied.
  M5  one of the two env() credential names removed from CinetPayController. Proves the census
      reads the SET and not the one spelling the finding happened to name.

All five are expected to be CAUGHT. None of the mutated files is edited by the fix side of this
task: these are mutations of code this lane deliberately did NOT change, which is the only way to
show a pin is real.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

SERVICE = 'app/Services/PaymentVerificationService.php'
CINETPAY = 'app/Http/Controllers/CinetPayController.php'
POP = 'tests/Unit/Payments/UnverifiedGatewayDefaultIsTheOwnersTest.php'
PIN = 'tests/Unit/Payments/CinetPayNotifyIsDeadCodeTest.php'

MUTATIONS = [
    Mutation(
        name='M1 the verification-producer set is changed (nmi -> phonepe), which is what deciding '
             'when money is received looks like when it arrives as an incidental edit',
        path='app/Http/Controllers/NMIPayController.php',
        old="                'nmi',",
        new="                'phonepe',",
        test_file=POP,
        filter='test_exactly_five_payment_types_have_a_verification_producer',
    ),
    Mutation(
        name="M2 the owner's directive removed from the service that implements it",
        path=SERVICE,
        old='Any unverified gateway payment must remain Pending,',
        new='An unverified gateway payment is handled as follows,',
        test_file=POP,
        filter='test_the_owner_decision_is_recorded_where_the_default_is_implemented',
    ),
    Mutation(
        name='M3 the amount reconciliation made unconditional, so the enrolment list means nothing',
        path=SERVICE,
        old='        if (!in_array($type, self::ENFORCED_PAYMENT_TYPES, true)) {',
        new='        if (false) {',
        test_file=POP,
        filter='test_an_unenrolled_gateway_with_a_matching_record_is_paid_at_once',
    ),
    Mutation(
        name='M4 getPayStatus defined on CinetPayController -- the P4-F053 pin inverting',
        path=CINETPAY,
        old='    public function planPayWithCinetpay(Request $request)',
        new="""    private function getPayStatus($data)
    {
        return [];
    }

    public function planPayWithCinetpay(Request $request)""",
        test_file=PIN,
        filter='test_pin_the_notify_handler_still_calls_a_method_that_does_not_exist',
    ),
    Mutation(
        name='M5 one of the two env() credential names removed',
        path=CINETPAY,
        old='            "site_id" => env("SITE_ID"),',
        new='            "site_id" => \'\',',
        test_file=PIN,
        filter='test_pin_credentials_are_still_read_from_env_in_this_controller',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
