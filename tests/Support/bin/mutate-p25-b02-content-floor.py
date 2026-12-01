#!/usr/bin/env python3
"""
MUTATION PROOF for `P2.5-B-02`'s per-surface content floor — `CaptureAssertionVerdict`'s
`content-shrank` rule.

WHY THIS RULE NEEDS AN UNUSUALLY CAREFUL PROOF. Every other rule in that comparator refuses an
obviously broken capture: a 500, a missing landmark, a theme that disagrees with its own claim. This
one refuses a capture where **everything else is right** -- right route, right title, right theme,
right direction, landmark found, text present -- and the only thing wrong is that there is less of
it than there should be. A rule like that fails in two directions and both are silent:

  TOO LOOSE and it admits the case it was built for: `/customer` at 288 characters against a settled
  576, which the gate passed 8-of-8 before this existed.
  TOO TIGHT and it reddens ordinary work, which is worse than useless because somebody then widens
  the tolerance to get a green run and the rule is gone.

So the mutants move the two thresholds in BOTH directions, invert the asymmetry, and attack the two
ways the rule can go quietly inert: never running at all, and keying the baseline on something that
does not identify the cell.

Run from the repository root:
  python3 tests/Support/bin/mutate-p25-b02-content-floor.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Ui/CaptureAssertionVerdictTest.php'
VERDICT = 'tests/Support/Evidence/CaptureAssertionVerdict.php'

CUSTOMER = 'test_the_under_populated_customer_capture_that_used_to_pass_is_now_refused'
SMALLEST = 'test_the_smallest_observed_shortfall_is_still_caught'
SETTLED = 'test_every_settled_reading_passes_the_floor_it_seeded'
LONGER = 'test_a_capture_longer_than_its_baseline_is_never_a_finding'
SHORT_SURFACE = 'test_a_tiny_drop_on_a_short_surface_is_not_a_finding_but_a_real_one_is'
ABSENT = 'test_a_cell_with_no_baseline_entry_is_neither_passed_nor_failed_by_this_rule'
ZERO = 'test_a_baseline_of_zero_is_not_treated_as_an_expectation'
REACHABLE = 'test_every_rule_the_comparator_applies_is_reachable'

# TWO OF THESE SURVIVED THE FIRST RUN AND THE TEST WAS AT FAULT, NOT THE MUTANT. The
# short-surface case used a 170 -> 162 drop, which is below BOTH thresholds, so the fraction arm
# refused it alone and the absolute floor was never exercised: setting the absolute floor to one
# character, and turning the `&&` into an `||`, both passed. 170 -> 159 is the discriminating case
# (11 lost clears 5% of 170 but not 16 characters) and both are caught. The lesson is the one
# CLAUDE.md states for censuses, reached from the other side: an assertion that is satisfied by the
# WRONG arm tells you nothing about the arm you meant to test.
MUTATIONS = [
    # ---- the rule goes inert ------------------------------------------------------------------
    Mutation(
        name='THE RULE NEVER RUNS: the baseline is ignored outright',
        path=VERDICT,
        old='        if (is_array($baseline)) {',
        new='        if (false) {',
        test_file=TEST,
        filter=CUSTOMER,
    ),
    Mutation(
        name='the baseline is keyed on the SURFACE, which does not identify the combination',
        path=VERDICT,
        old="            $name = (string) ($sidecar['capture'] ?? '');",
        new="            $name = (string) ($claimed['surface'] ?? '');",
        test_file=TEST,
        filter=CUSTOMER,
    ),
    Mutation(
        name='`content-shrank` is dropped from the closed set of reasons',
        path=VERDICT,
        old="            'content-shrank',\n",
        new='',
        test_file=TEST,
        filter=REACHABLE,
    ),
    # ---- TOO LOOSE: it admits the case it exists for ------------------------------------------
    Mutation(
        name='TOO LOOSE: the fraction is widened past the 50% defect it was built for',
        path=VERDICT,
        old='    private const SHRINK_FRACTION = 0.05;',
        new='    private const SHRINK_FRACTION = 0.60;',
        test_file=TEST,
        filter=CUSTOMER,
    ),
    Mutation(
        name='TOO LOOSE: the fraction is widened past the SMALLEST observed defect (8.95%)',
        path=VERDICT,
        old='    private const SHRINK_FRACTION = 0.05;',
        new='    private const SHRINK_FRACTION = 0.10;',
        test_file=TEST,
        filter=SMALLEST,
    ),
    Mutation(
        name='TOO LOOSE: the absolute floor is raised above the 288-character loss',
        path=VERDICT,
        old='    private const SHRINK_ABSOLUTE = 16;',
        new='    private const SHRINK_ABSOLUTE = 400;',
        test_file=TEST,
        filter=CUSTOMER,
    ),
    # ---- TOO TIGHT: it reddens ordinary work -------------------------------------------------
    Mutation(
        name='TOO TIGHT: the absolute floor goes to one character, so a digit change is a finding',
        path=VERDICT,
        old='    private const SHRINK_ABSOLUTE = 16;',
        new='    private const SHRINK_ABSOLUTE = 1;',
        test_file=TEST,
        filter=SHORT_SURFACE,
    ),
    Mutation(
        name='TOO TIGHT: the thresholds become alternatives, so either alone refuses',
        path=VERDICT,
        old='if ($lost >= self::SHRINK_ABSOLUTE && $lost >= (int) ceil($was * self::SHRINK_FRACTION)) {',
        new='if ($lost >= self::SHRINK_ABSOLUTE || $lost >= (int) ceil($was * self::SHRINK_FRACTION)) {',
        test_file=TEST,
        filter=SHORT_SURFACE,
    ),
    # ---- the asymmetry, and the two absences --------------------------------------------------
    Mutation(
        name='THE ASYMMETRY IS LOST: content being ADDED becomes a finding too',
        path=VERDICT,
        old='                $lost = $was - $now;',
        new='                $lost = abs($was - $now);',
        test_file=TEST,
        filter=LONGER,
    ),
    # REPLACES a mutant that SURVIVED and deserved to. The first draft guarded the rule with
    # `$was > 0` and removing it changed nothing, because with a baseline of zero `$lost` is
    # `$was - $now` and `$now` is never negative, so the rule cannot fire. The guard was
    # arithmetically inert, so it was DELETED rather than kept with a mutant that cannot catch it --
    # and this mutant takes its place, because inverting the subtraction IS visible on the zero
    # case: 0 - 400 is a pass, 400 - 0 is a 100% shortfall against an expectation of nothing.
    Mutation(
        name='the rule measures the DIFFERENCE instead of the shortfall',
        path=VERDICT,
        old='                $lost = $was - $now;',
        new='                $lost = $now - $was;',
        test_file=TEST,
        filter=ZERO,
    ),
    Mutation(
        name='AN UNKNOWN CELL IS REFUSED, so every new surface reddens on the day it is added',
        path=VERDICT,
        old="            $was = $baseline[$name] ?? null;",
        new="            $was = $baseline[$name] ?? 1000000;",
        test_file=TEST,
        filter=ABSENT,
    ),
    # ---- and the settled set must keep passing ------------------------------------------------
    Mutation(
        name='the comparison is off by one so a cell equal to its own baseline is refused',
        path=VERDICT,
        old='                $lost = $was - $now;',
        new='                $lost = $was - $now + 16;',
        test_file=TEST,
        filter=SETTLED,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
