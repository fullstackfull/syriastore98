#!/usr/bin/env python3
r"""
`D2` / `GAP-225` / `ANA-009` — MUTATIONS FOR TREND, ANOMALY AND FORECAST.

The owner's ruling: *"Preserve the original alerting, trend, anomaly and forecasting scope. Build
configurable infrastructure and truthful indicators. Do not invent unsupported forecasts, business
thresholds or default recipients. Keep outbound delivery disabled until approved configuration
exists."*

Twelve one-change mutations. Every single one produces a PLAUSIBLE answer where there is none, which
is the only way this feature can fail: nobody will ship a forecast that reads as obviously wrong.
They will ship a `0.0`, a "normal", a "flat" — each indistinguishable on a screen from a real
measurement, and each the invented figure `D2` forbids.

  THE INVARIANT
   1. a non-computed reading is allowed to carry a value -- the constructor check deleted
   2. a computed reading is allowed to carry none, so a surface prints an empty measurement
   3. the blank-explanation refusal deleted, so a reading can say nothing about what it knows

  1 AND 2 BOTH SURVIVED THE FIRST RUN, and the diagnosis is the most useful thing in this file. The
  four factories each pass a CONSTANT -- `computed()` a value, the other three `null` -- and the
  constructor was private, so no caller could violate the pairing: the invariant was unreachable and
  therefore untestable, which is exactly the "check that cannot fail" the project skill names as a
  trap rather than depth. The fix was not a bigger test but a reachable guard: `of()` is now the one
  named constructor and is public, the factories delegate to it, and
  `test_a_mismatched_state_and_value_is_refused` drives all four hostile pairings plus the two
  legitimate ones as a premise. That also makes it a real control rather than a test hook -- a
  reading reconstructed from stored data arrives as a `(state, value)` pair from outside, which is
  where the two can disagree with nothing else to notice.

  THE TREND
   4. no earlier period reads as ZERO CHANGE rather than as no baseline -- "steady", which is the
      reassuring stand-in this whole class exists to refuse
   5. a ZERO earlier period divides anyway (a PHP error, or an infinity, on a merchant's screen)
   6. the baseline's SIGN is used instead of its magnitude, so a recovery from -100 to -50 prints
      as a fall of fifty per cent

  THE ANOMALY -- the one that must never say "normal"
   7. ONE of the two settings is enough, so a half-configured rule judges figures
   8. a zero deviation is accepted, which makes every figure unusual
   9. the unconfigured reading becomes `computed`, which is "normal" by another name

  THE FORECAST
  10. a forecast with no model answers 0.0
  11. `NOT_SUPPORTED` becomes `NOT_CONFIGURED`, sending a merchant to look for a setting that does
      not exist
  12. a configured model NAME is treated as an implementation

NO EXPECTED SURVIVORS ARE DECLARED.

A `!!` line means the run proved nothing (anchor missed, or the filter matched no test) and is
counted as a survivor, per `mutate.py`'s own three-ways-a-run-lies guard.

Run: `python3 tests/Support/bin/mutate-d2-metric-movement.py` from the repository root.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

MOVE = 'app/Support/Analytics/MetricMovement.php'
READING = 'app/Support/Analytics/MetricMovementReading.php'
TEST = 'tests/Feature/Reports/MetricMovementTest.php'

MUTATIONS = [
    # ---- THE INVARIANT ----------------------------------------------------------------------
    Mutation(
        name='1. a non-computed reading may carry a value',
        path=READING,
        old='        if ($state !== self::COMPUTED && $value !== null) {',
        new='        if (false) {',
        test_file=TEST,
        filter='test_a_mismatched_state_and_value_is_refused',
    ),
    Mutation(
        name='2. a computed reading may carry no value',
        path=READING,
        old='        if ($state === self::COMPUTED && $value === null) {',
        new='        if (false) {',
        test_file=TEST,
        filter='test_a_mismatched_state_and_value_is_refused',
    ),
    Mutation(
        name='3. a reading need not explain itself',
        path=READING,
        old="        if (trim($explanation) === '') {",
        new='        if (false) {',
        test_file=TEST,
        filter='test_a_reading_must_say_what_it_knows',
    ),

    # ---- THE TREND --------------------------------------------------------------------------
    Mutation(
        name='4. no earlier period reads as zero change',
        path=MOVE,
        old="""        if ($previous === null) {
            return MetricMovementReading::noBaseline(__(
                'There is no earlier period of the same length to compare this with, so no change can be shown.'
            ));
        }""",
        new="""        if ($previous === null) {
            return MetricMovementReading::computed(0.0, __(
                'There is no earlier period of the same length to compare this with, so no change can be shown.'
            ));
        }""",
        test_file=TEST,
        filter='test_a_trend_with_no_earlier_period_is_not_zero',
    ),
    Mutation(
        name='5. a zero earlier period divides anyway',
        path=MOVE,
        old='        if ($previous === 0.0) {',
        new='        if (false) {',
        test_file=TEST,
        filter='test_a_trend_from_a_zero_earlier_period_is_not_an_infinite_rise',
    ),
    Mutation(
        name="6. the baseline's sign is used instead of its magnitude",
        path=MOVE,
        old='        $change = (($current - $previous) / abs($previous)) * 100;',
        new='        $change = (($current - $previous) / $previous) * 100;',
        test_file=TEST,
        filter='test_a_negative_earlier_period_uses_its_magnitude',
    ),

    # ---- THE ANOMALY ------------------------------------------------------------------------
    Mutation(
        name='7. one of the two anomaly settings is enough',
        path=MOVE,
        old='        if ($windows === null || $deviation === null) {',
        new='        if ($windows === null && $deviation === null) {',
        test_file=TEST,
        filter='test_one_of_the_two_anomaly_settings_is_not_enough',
    ),
    Mutation(
        name='8. a zero setting is accepted',
        path=MOVE,
        old='        return $number > 0 ? $number : null;',
        new='        return $number >= 0 ? $number : null;',
        test_file=TEST,
        filter='test_a_zero_or_nonsense_setting_is_refused',
    ),
    Mutation(
        name='9. the unconfigured anomaly reading becomes computed ("normal")',
        path=MOVE,
        old="""            return MetricMovementReading::notConfigured(__(
                'Nothing is called unusual here, because how many earlier periods count as normal and how far from normal is unusual have not been set. This is not a statement that the figure is normal.'
            ));""",
        new="""            return MetricMovementReading::computed(0.0, __(
                'Nothing is called unusual here, because how many earlier periods count as normal and how far from normal is unusual have not been set. This is not a statement that the figure is normal.'
            ));""",
        test_file=TEST,
        filter='test_nothing_is_called_unusual_by_default',
    ),

    # ---- THE FORECAST -----------------------------------------------------------------------
    Mutation(
        name='10. a forecast with no model answers 0.0',
        path=MOVE,
        old="""        return MetricMovementReading::notSupported(__(
            'No forecast is shown. Predicting a future figure needs a method that somebody has approved, and this product implements none.'
        ));""",
        new="""        return MetricMovementReading::computed(0.0, __(
            'No forecast is shown. Predicting a future figure needs a method that somebody has approved, and this product implements none.'
        ));""",
        test_file=TEST,
        filter='test_no_forecast_model_is_implemented',
    ),
    Mutation(
        name='11. the forecast reads as merely unconfigured',
        path=MOVE,
        old="""        return MetricMovementReading::notSupported(__(
            'No forecast is shown. Predicting a future figure needs a method that somebody has approved, and this product implements none.'
        ));""",
        new="""        return MetricMovementReading::notConfigured(__(
            'No forecast is shown. Predicting a future figure needs a method that somebody has approved, and this product implements none.'
        ));""",
        test_file=TEST,
        filter='test_the_forecast_is_unsupported_rather_than_unconfigured',
    ),
    Mutation(
        name='12. a configured model name is treated as an implementation',
        path=MOVE,
        old="        if ($requested !== '' && ! array_key_exists($requested, self::MODELS)) {",
        new="        if (false) {",
        test_file=TEST,
        filter='test_a_configured_model_name_produces_no_forecast',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
