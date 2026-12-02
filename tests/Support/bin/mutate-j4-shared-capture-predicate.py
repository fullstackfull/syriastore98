#!/usr/bin/env python3
"""
MUTATION PROOF FOR OWNER DECISION `J4` — one shared capture predicate for every tap-backed rail.

This project's rule is stricter than the vendored TDD skill's: after the fix, revert it and confirm
the test fails again. `SharedCapturePredicateTest` has two halves that can each pass for the wrong
reason, so both are mutated:

  * the PREDICATE (does a non-capture refuse?) -- mutated at the decision and at the state name;
  * the ADOPTION (does each rail call it?) -- mutated by taking the call out of each of the three
    rails in turn, which is exactly what a later "tidy-up" would do by accident.

`PaymentController`'s mutation is the one worth reading. Its wiring is a single-line swap chosen so
the file's LINE COUNT does not change -- four inventories in this repository are keyed on
`file:line` in that controller, plus its own `(Measured anchors: ...)` docblock -- so the mutation
is also a single line and the restore puts the mtime back.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Payments/SharedCapturePredicateTest.php'
PREDICATE = 'app/Support/Payments/TapChargeCapture.php'

MUTATIONS = [
    # ---- the predicate itself -------------------------------------------------------------------
    Mutation(
        name='the capture decision accepts any non-empty status',
        path=PREDICATE,
        old="return is_string($status) && $status === self::CAPTURED;",
        new="return is_string($status) && $status !== '';",
        test_file=TEST,
        filter='test_everything_that_is_not_a_capture_refuses',
    ),
    Mutation(
        name='the shared state name becomes the authorisation state',
        path=PREDICATE,
        old="public const CAPTURED = 'CAPTURED';",
        new="public const CAPTURED = 'AUTHORIZED';",
        test_file=TEST,
        filter='test_a_captured_charge_is_the_only_shape_that_passes',
    ),
    Mutation(
        name='statusOf stops guarding the object, so a false charge raises instead of refusing',
        path=PREDICATE,
        old="if (! is_object($charge) || ! isset($charge->status)) {",
        new="if (! isset($charge->status)) {",
        test_file=TEST,
        filter='test_the_status_can_be_read_for_an_operator_log_without_raising',
        # DECLARED SURVIVOR, and the reasoning is the same one `PaymentController`'s docblock
        # records for its own `is_object`/`isset` pair: the two forms CANNOT DISAGREE. `isset()` on
        # a property of a non-object is false in PHP 8 without a warning, so both spellings answer
        # null for `false`, for null and for a string. The guard is kept because depending on that
        # for a money decision is a worse thing to rely on than one cheap predicate -- not because
        # it changes an answer. Declaring it is how this file states that honestly instead of
        # shipping a mutation that silently proves nothing.
        expected='survives',
    ),

    # ---- the adoption, one rail at a time ------------------------------------------------------
    Mutation(
        name='the Benefit PLAN rail goes back to the acquirer approval code',
        path='app/Http/Controllers/BenefitPaymentController.php',
        old="$benefitChargeStatus = \\App\\Support\\Payments\\TapChargeCapture::statusOf($data);\n\n            if (\\App\\Support\\Payments\\TapChargeCapture::isCapturedStatus($benefitChargeStatus)) {",
        new="$benefitChargeStatus = $data->gateway->response->code ?? null;\n\n            if ($benefitChargeStatus == '00') {",
        test_file=TEST,
        filter='test_the_acquirer_response_code_no_longer_decides_a_benefit_plan_activation',
    ),
    Mutation(
        name='the Tap PLAN rail decides the capture itself again',
        path='app/Http/Controllers/TapPaymnetController.php',
        old='if (\\App\\Support\\Payments\\TapChargeCapture::isCaptured($tapPayStatus)) {',
        new='if (is_object($tapPayStatus) && isset($tapPayStatus->status) && $tapPayStatus->status == "CAPTURED") {',
        test_file=TEST,
        filter='test_every_tap_backed_rail_resolves_its_capture_through_the_shared_predicate',
    ),
    Mutation(
        name='the Benefit STOREFRONT rail decides the capture itself again',
        path='app/Http/Controllers/PaymentController.php',
        old="if (! \\App\\Support\\Payments\\TapChargeCapture::isCapturedStatus($benefitStatus)) {",
        new="if ($benefitStatus !== 'CAPTURED') {",
        test_file=TEST,
        filter='test_every_tap_backed_rail_resolves_its_capture_through_the_shared_predicate',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
