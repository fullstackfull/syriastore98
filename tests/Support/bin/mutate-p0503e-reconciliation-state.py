#!/usr/bin/env python3
"""
P05-03(e) / §6 — MUTATIONS FOR THE THREE-WAY RECONCILIATION VERDICT.

The change is a LABEL and not an arithmetic, which is exactly the kind of change whose tests pass
for the wrong reason. Each mutation restores one piece of the old, conflating behaviour:

  1. comparability decided AFTER the amounts, so a two-currency pair is called a divergence again;
  2. the defect caveat attached to a currency mismatch;
  3. a zero-netting bucket counted as a denomination, so an empty bucket makes a store incomparable;
  4. a real divergence losing its caveat.

A fifth was written, run, and is recorded as a DECLARED SURVIVOR with a proof of equivalence rather
than deleted — see the comment where it stood.

Run from the repository root:  python3 tests/Support/bin/mutate-p0503e-reconciliation-state.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

METRIC = 'app/Support/Metrics/NetFinancialReceipts.php'
TEST = 'tests/Feature/Metrics/ReconciliationSeparatesNotComparableFromDivergingTest.php'

MUTATIONS = [
    Mutation(
        name='comparability is decided after the amounts (the old conflation)',
        path=METRIC,
        old="""        if ($this->denominations($movement['byCurrency']) !== $this->denominations($status['byCurrency'])) {
            return self::STATE_NOT_COMPARABLE;
        }

        return $divergence === [] ? self::STATE_AGREES : self::STATE_DIVERGES;""",
        new="""        if ($divergence !== []) {
            return self::STATE_DIVERGES;
        }

        if ($this->denominations($movement['byCurrency']) !== $this->denominations($status['byCurrency'])) {
            return self::STATE_NOT_COMPARABLE;
        }

        return self::STATE_AGREES;""",
        test_file=TEST,
        filter='test_two_legs_in_two_currencies_are_reported_as_not_comparable_rather_than_as_a_defect',
    ),
    # DECLARED SURVIVOR, WITH THE REASON, rather than removed or dressed up.
    #
    #   `agrees` is computed from the divergence map alone again
    #     ('agrees' => $state === self::STATE_AGREES   ->   'agrees' => $divergence === [])
    #
    # It SURVIVES, and it survives because the two formulations are EQUIVALENT in every reachable
    # state rather than because a test is weak. `divergence()` covers the UNION of both legs'
    # currencies, and `denominations()` counts a currency only when its net exceeds EPSILON — so a
    # denomination present on one leg and not the other always produces a per-currency difference
    # above the tolerance. Therefore `not_comparable` implies a non-empty divergence map, and both
    # spellings of `agrees` answer false for it.
    #
    # The intent-bearing spelling is kept anyway: it stays correct if `denominations()`'s
    # zero-tolerance rule is ever changed, which is exactly when the equivalence would break.
    Mutation(
        name='the defect caveat is attached to a currency mismatch',
        path=METRIC,
        old="            self::STATE_NOT_COMPARABLE => [MetricCaveat::RECONCILIATION_NOT_COMPARABLE],",
        new="            self::STATE_NOT_COMPARABLE => [MetricCaveat::RECONCILIATION_DIVERGENCE],",
        test_file=TEST,
        filter='test_a_currency_mismatch_does_not_attach_the_reconciliation_defect_caveat',
    ),
    Mutation(
        name='a bucket that nets to zero is counted as a denomination',
        path=METRIC,
        old="            if (abs((float) $amount) > self::EPSILON) {",
        new="            if (true) {",
        test_file=TEST,
        filter='test_a_currency_bucket_that_nets_to_zero_does_not_make_the_legs_incomparable',
    ),
    Mutation(
        name='a real one-currency divergence stops carrying its caveat',
        path=METRIC,
        old="            self::STATE_DIVERGES => [MetricCaveat::RECONCILIATION_DIVERGENCE],",
        new="            self::STATE_DIVERGES => [],",
        test_file=TEST,
        filter='test_a_difference_within_one_currency_is_still_a_divergence',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
