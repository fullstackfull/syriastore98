#!/usr/bin/env python3
"""
`P05-11`/`P05-14` -- MUTATIONS OVER THE LOYALTY FIGURE CARRIER.

The carrier was named by no test at all until 2026-12-02, and the reason an INDIRECT test could not
have covered it is the point of this harness: a fixture that logs a movement makes two different
readings of "nothing observed" agree, so the mutant that matters survives every such case.

  L1  `hasObserved()` reads the COUNT instead of the DATE  -> only the zero-with-a-date case can
                                                              see this. L1 run against the OTHER
                                                              two cases is declared below as a
                                                              SURVIVOR for exactly that reason,
                                                              which is the measurement, not a gap.
  L2  a falsey note is dropped from `notes()`              -> the `balance_observable` case. A
                                                              carrier that filtered falsey values
                                                              would send every platform back to
                                                              the movement sentence.
  L3  `hasCaveat()` always answers true                    -> the negative control in the caveat
                                                              case
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Metrics/LoyaltyPointFiguresTest.php'
CARRIER = 'app/Support/Metrics/LoyaltyPointFigures.php'

COUNT_READING_OLD = "        return $this->observedFrom !== null;"
COUNT_READING_NEW = "        return $this->movements > 0;"

MUTATIONS = [
    Mutation(
        name='L1 hasObserved() reads the movement count instead of the observed date',
        path=CARRIER,
        old=COUNT_READING_OLD,
        new=COUNT_READING_NEW,
        test_file=TEST,
        filter='test_a_quiet_period_with_a_date_is_observed_and_its_zeroes_are_facts',
    ),
    Mutation(
        # DECLARED SURVIVOR, and it is the measurement this file exists for. The case that drives a
        # null date and a date-with-movements cannot tell the two readings apart: both answer the
        # same for both inputs. So L1 survives it, which is why the quiet-period case above had to
        # be written, and why no amount of fixture-driven testing of the metric would have covered
        # this class. Weakening the mutation would have hidden exactly that.
        name='L1b the same mutation, against the case that cannot distinguish the two readings',
        path=CARRIER,
        old=COUNT_READING_OLD,
        new=COUNT_READING_NEW,
        test_file=TEST,
        filter='test_nothing_observed_is_decided_by_the_date_and_not_by_the_count',
        expected='survives',
    ),
    Mutation(
        name='L2 a falsey note is filtered out of notes()',
        path=CARRIER,
        old="    /** @return array<string, mixed> */\n    public function notes(): array\n    {\n        return $this->notes;\n    }",
        new="    /** @return array<string, mixed> */\n    public function notes(): array\n    {\n        return array_filter($this->notes);\n    }",
        test_file=TEST,
        filter='test_the_notes_reach_a_surface_unchanged_including_a_false_value',
    ),
    Mutation(
        name='L3 hasCaveat() claims every caveat',
        path=CARRIER,
        old="    public function hasCaveat(string $caveat): bool\n    {\n        return in_array($caveat, $this->caveats, true);",
        new="    public function hasCaveat(string $caveat): bool\n    {\n        return true;",
        test_file=TEST,
        filter='test_a_caveat_is_reported_only_when_it_is_carried',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
