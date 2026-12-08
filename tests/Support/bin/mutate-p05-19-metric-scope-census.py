#!/usr/bin/env python3
"""
MUTATION PROOF for `P05-19`'s one-pass metric review — `EveryMetricProducerTakesItsScopeTest`.

The property is "every metric producer takes its tenant scope, by signature". `Order` is not in
`config/tenancy.php`'s `scoped_models`, so no global scope adds `store_id` for any principal,
operator included: the scope parameter is the only thing between a figure and another tenant's
money. A census asserting that must fail when a producer loses it, and must not pass by failing to
look.

THE MUTANTS WORK BOTH AXES, because that is where the row's own figure went wrong -- it counted
entry points named `for()` and `all()` and so missed an entire class with six producers of its own.

Run from the repository root:
  python3 tests/Support/bin/mutate-p05-19-metric-scope-census.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Metrics/EveryMetricProducerTakesItsScopeTest.php'
CENSUS = 'tests/Support/bin/census-metric-scope-entry-points.php'
GMV = 'app/Support/Metrics/GrossMerchandiseValue.php'
LEDGER = 'app/Support/Metrics/CustomerLedgerMoney.php'

FINDINGS = 'test_every_producing_method_requires_a_metric_scope'
PREMISE = 'test_premise_the_census_still_finds_the_metric_layer'
LEDGER_T = 'test_the_producer_with_neither_standard_entry_point_is_still_covered'

MUTATIONS = [
    # ---- a producer loses its scope -----------------------------------------------------------
    # The signature is declared across lines, so the single-line anchor the first draft used
    # applied to nothing and proved nothing.
    Mutation(
        name='A PRODUCER LOSES ITS SCOPE: GrossMerchandiseValue::perStore takes none',
        path=GMV,
        old='    public function perStore(\n        MetricScope $scope,\n',
        new='    public function perStore(\n',
        test_file=TEST,
        filter=FINDINGS,
    ),
    Mutation(
        name="the class the row's count missed loses one: CustomerLedgerMoney::collectedForOrders",
        path=LEDGER,
        old='public function collectedForOrders(MetricScope $scope',
        new='public function collectedForOrders(',
        test_file=TEST,
        filter=FINDINGS,
    ),
    # ---- the census stops recognising things --------------------------------------------------
    # THE FIRST DRAFT ADDED ONE NAME (`perStore`) TO THE SAFE SET AND SURVIVED, correctly: that
    # method still takes the scope, so reclassifying it as metadata changes no verdict. A
    # single-name widening is only visible in COMBINATION with that method losing its scope, which
    # is two edits in two files and not a mutant. What IS testable with one edit is a widening that
    # swallows the population, and the premise test's floor of 24 producing methods is what sees it.
    Mutation(
        name='THE SAFE SET SWALLOWS THE POPULATION: every public method reads as metadata',
        path=CENSUS,
        old='            if (in_array($method, METADATA, true)) {',
        new='            if (true) {',
        test_file=TEST,
        filter=PREMISE,
    ),
    Mutation(
        name='THE CENSUS GOES BLIND on the second axis: only `for()` classes are recognised',
        path=CENSUS,
        old="if (! preg_match('/\\bclass\\s+(\\w+)\\s+extends\\s+(Metric|SingleFigureMetric)\\b/', $code, $m)) {",
        new="if (! preg_match('/\\bclass\\s+(\\w+)\\s+extends\\s+(MetricNothing)\\b/', $code, $m)) {",
        test_file=TEST,
        filter=PREMISE,
    ),
    # REMOVED, AND THE REASON IS A MEASUREMENT. A mutant disabling the comment stripper SURVIVED,
    # and it should: measured across all twelve metric files, NO docblock contains a
    # `function ...(MetricScope $scope` shape, so there is nothing for the stripper to remove today
    # and it changes no verdict. It is KEPT in the census rather than deleted -- unlike the
    # arithmetically-inert `$was > 0` guard removed from CaptureAssertionVerdict, a docblock that
    # shows a signature is an ordinary thing to write (one was added to a Blade component earlier
    # today and reddened a different census for exactly this reason), so the defence is cheap and
    # plausible rather than dead. Recorded as CURRENTLY INERT so nobody believes it is what makes
    # this census correct.
    # ---- the class-specific pin ---------------------------------------------------------------
    Mutation(
        name='CustomerLedgerMoney gains a standard entry point, so the recorded reasoning is stale',
        path=LEDGER,
        old='    public function collected(MetricScope $scope',
        new='    public function for(MetricScope $scope, MetricWindow $window): MetricResult { return $this->collected($scope, $window, 1); }\n\n    public function collected(MetricScope $scope',
        test_file=TEST,
        filter=LEDGER_T,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
