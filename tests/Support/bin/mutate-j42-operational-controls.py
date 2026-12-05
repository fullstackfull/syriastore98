#!/usr/bin/env python3
r"""
`J42` / `OPS-003` — MUTATIONS FOR THE FIVE OPERATIONAL CONTROLS.

The owner's ruling: *"Implement configurable thresholds, recipients, response targets, merchant
visibility and retention controls. Do not invent operational or contractual SLA values. Preserve
conservative defaults until configured."*

Thirteen one-change mutations. Almost every claim in this slice is of the shape *"an unreadable
setting is an UNSET setting"*, and that shape is exactly the kind that passes vacuously: a reader
that refused everything would satisfy every "not configured" assertion, and a reader that accepted
everything would satisfy every "read back" one. The mutations attack the DIRECTION of each refusal,
which is the part that decides whether a typo can widen what the platform does.

  THE CONSERVATIVE DIRECTION, CONTROL BY CONTROL
   1. an unrecognised merchant-visibility value is kept instead of narrowing to `none` -- a typo,
      or a value from a newer branch, then publishes an incident to merchants
   2. the visibility fallback becomes the WIDEST member rather than the narrowest
   3. a retention of `0` is accepted, which reads as "delete the whole history" and is irreversible
   4. a negative threshold is accepted
   5. a response target of `0` is accepted -- "respond immediately", which is far likelier to be an
      unset field read through an `empty()` than a commitment anybody made. THIS SURVIVED THE FIRST
      RUN: no case configured a zero target for a DECLARED severity, so
      `test_a_nonsense_response_target_is_refused` was written for it
   6. a non-numeric threshold is coerced instead of refused, so `'ninety'` becomes a threshold of
      nothing

  THE VOCABULARY GATES, WHICH STOP A SETTING NOBODY READS
   7. a threshold is accepted for a figure this platform does not measure
   8. a response target is accepted for a severity that does not exist
   9. a retention period is accepted for a subject nothing stores. THIS SURVIVED THE FIRST RUN
      too, for the same reason one step out -- no case asked about an unknown subject --
      and `test_a_retention_period_for_an_unknown_subject_is_refused` was written for it

  "CONFIGURED" MUST MEAN WHAT IT SAYS
  10. `merchant_visibility` counts as configured because its shipped value is a non-empty string --
      which would report the conservative default as a decision somebody took. This is the one
      asymmetry in the five and the easiest to get wrong
  11. a recipient that is not an address is kept, so an operator reads a line that could never
      receive anything as somebody who will be told

  THE TWO TRIPWIRES
  12. `deliveryIsWired()` starts reading configuration, so setting a recipient makes the platform
      report itself as alerting while no transport exists
  13. the operator notice goes back to a constant string, so configuring a threshold leaves three
      screens saying "No threshold is applied to any figure here"

NO EXPECTED SURVIVORS ARE DECLARED.

A `!!` line means the run proved nothing (anchor missed, or the filter matched no test) and is
counted as a survivor, per `mutate.py`'s own three-ways-a-run-lies guard.

Run: `python3 tests/Support/bin/mutate-j42-operational-controls.py` from the repository root.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

CONTROLS = 'app/Support/Operations/PlatformOperationsControls.php'
POLICY = 'app/Support/Operations/PlatformIncidentPolicy.php'
TEST = 'tests/Unit/Operations/PlatformOperationsControlsTest.php'
NOTICE = 'tests/Unit/Operations/PlatformIncidentPolicyNoticeTest.php'

MUTATIONS = [
    # ---- THE CONSERVATIVE DIRECTION ---------------------------------------------------------
    Mutation(
        name='1. an unrecognised visibility is kept instead of narrowing',
        path=CONTROLS,
        old="""        return in_array($configured, self::VISIBILITIES, true)
            ? $configured
            : self::VISIBILITY_NONE;""",
        new="        return $configured;",
        test_file=TEST,
        filter='test_an_unrecognised_visibility_falls_back_to_none',
    ),
    Mutation(
        name='2. the visibility fallback is the WIDEST member',
        path=CONTROLS,
        old="            : self::VISIBILITY_NONE;",
        new="            : self::VISIBILITY_STATUS_PAGE;",
        test_file=TEST,
        filter='test_an_unrecognised_visibility_falls_back_to_none',
    ),
    Mutation(
        name='3. a retention of zero days is accepted (delete the whole history)',
        path=CONTROLS,
        old='        if (! is_int($days) || $days < 1) {',
        new='        if (! is_int($days) || $days < 0) {',
        test_file=TEST,
        filter='test_a_configured_retention_period_is_read_back_and_nonsense_is_refused',
    ),
    Mutation(
        name='4. a negative threshold is accepted',
        path=CONTROLS,
        old='        return $value < 0 ? null : (float) $value;',
        new='        return (float) $value;',
        test_file=TEST,
        filter='test_a_nonsense_threshold_is_refused',
    ),
    Mutation(
        name='5. a response target of zero minutes is accepted',
        path=CONTROLS,
        old='        if (! is_int($minutes) || $minutes < 1) {',
        new='        if (! is_int($minutes)) {',
        test_file=TEST,
        filter='test_a_nonsense_response_target_is_refused',
    ),
    Mutation(
        name='6. a non-numeric threshold is coerced instead of refused',
        path=CONTROLS,
        old='        if (! is_int($value) && ! is_float($value)) {\n            return null;\n        }',
        new='        if (! is_scalar($value)) {\n            return null;\n        }',
        test_file=TEST,
        filter='test_a_nonsense_threshold_is_refused',
    ),

    # ---- THE VOCABULARY GATES ---------------------------------------------------------------
    Mutation(
        name='7. a threshold is accepted for a figure nobody measures',
        path=CONTROLS,
        old='        if (! in_array($figure, self::THRESHOLD_FIGURES, true)) {\n            return null;\n        }',
        new='        if (false) {\n            return null;\n        }',
        test_file=TEST,
        filter='test_a_threshold_for_an_unknown_figure_is_refused',
    ),
    Mutation(
        name='8. a response target is accepted for an undeclared severity',
        path=CONTROLS,
        old='        if (! IncidentSeverity::exists($severity)) {\n            return null;\n        }',
        new='        if (false) {\n            return null;\n        }',
        test_file=TEST,
        filter='test_a_configured_response_target_is_read_back',
    ),
    Mutation(
        name='9. a retention period is accepted for a subject nothing stores',
        path=CONTROLS,
        old='        if (! in_array($subject, self::RETENTION_SUBJECTS, true)) {\n            return null;\n        }',
        new='        if (false) {\n            return null;\n        }',
        test_file=TEST,
        filter='test_a_retention_period_for_an_unknown_subject_is_refused',
    ),

    # ---- "CONFIGURED" MUST MEAN WHAT IT SAYS ------------------------------------------------
    Mutation(
        name='10. the shipped visibility default counts as configured',
        path=CONTROLS,
        old="            'merchant_visibility' => self::merchantsMaySee(),",
        new="            'merchant_visibility' => self::merchantVisibility() !== '',",
        test_file=TEST,
        filter='test_all_five_controls_exist_and_none_is_configured',
    ),
    Mutation(
        name='11. a recipient that is not an address is kept',
        path=CONTROLS,
        old="            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {",
        new="            if ($address !== '') {",
        test_file=TEST,
        filter='test_a_recipient_that_is_not_an_address_is_refused',
    ),

    # ---- THE TWO TRIPWIRES ------------------------------------------------------------------
    Mutation(
        name='12. deliveryIsWired() starts reading configuration',
        path=CONTROLS,
        old='    public static function deliveryIsWired(): bool\n    {\n        return false;\n    }',
        new='    public static function deliveryIsWired(): bool\n    {\n        return self::recipients() !== [] && self::deliveryChannel() !== null;\n    }',
        test_file=TEST,
        filter='test_a_configured_recipient_is_read_back_and_delivery_stays_off',
    ),
    Mutation(
        name='13. the operator notice goes back to a constant string',
        path=POLICY,
        old="        if (PlatformOperationsControls::isConfigured('thresholds')) {",
        new='        if (false) {',
        test_file=NOTICE,
        filter='test_with_a_threshold_configured_the_notice_stops_claiming_none_is_applied',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
