#!/usr/bin/env python3
"""
`P01-LEDGER-OWN-05` -- PROVE THE REPAIRED PHASE 02 PREVIEW FIXTURE CANNOT QUIETLY BECOME A FAKE.

The row named the repair and its one forbidden shortcut in the same sentence: *"Repairing it means
building a real `CaveatedFigure` with its caveats ... a plausible-looking stand-in figure would
invent exactly the caveats that class exists to keep attached to a number."* `dashboard-shared.php`
now builds a real `MetricResult` and folds it through the real `DashboardOrderValueFigure::make()`,
and `DashboardPreviewFigureCarriesTheRealCaveatsTest` is the gate that keeps it honest.

WHY THAT GATE IS MUTATED RATHER THAN TRUSTED. It compares the fixture's caveat list with the list
the SHIPPED metric attaches, and both sides could become empty without the comparison noticing --
which is this project's "the test cannot tell the two readings apart". Each mutation below is a way
the fixture could stop being the metric's answer while the previews still render and the browser
suite still reports 160 passed.

THREE OF THIS SLICE'S FOUR REPAIRS ARE NOT REACHABLE FROM PHPUNIT AT ALL, and they are recorded
here rather than left implied, because each was MEASURED in both directions on 2026-12-13 while the
work was done:

  a. `render-preview.php`'s component expander could not see past `<?php echo e_($attributes); ?>`
     inside an opening tag. BEFORE: `after-en-full-light.html` carried a stray ` />` between the
     Orders and Customers tiles, zero `.ss-stat__hint`, and three "unclosed component" warnings.
     AFTER: one hint, `SYP 1,284,500.00`, no warnings. The browser suite's own
     *"a merchant with Manage Order DOES see the order-value figure"* check is what fails on a
     revert -- it reads `/SYP\\s1,284,500\\.00/` out of the rendered body.
  b. The preview head omitted `assets/css/customizer.css`. BEFORE: 150 passed / 10 FAILED, every
     one of them a sidebar label or zone heading at 360/390/768/1024px reading `#333333` on
     `#1c232f` (1.25:1) -- against a drawer the real app paints `#fff`. AFTER: 160 / 0.
  c. `browser-checks-p02.cjs` took `SS_PREVIEW_BASE` as an origin while `run-browser-checks.sh`
     hands both suites the `/preview/` form. BEFORE: the runner reported
     *"exited 2 having reported only 0 checks (floor 120). That is a crash, not a verdict"*.
     AFTER: `browser checks: all suites passed`.

  None of the three is a single-anchor edit against a PHPUnit filter, so none is in the list below.
  They are falsified by the measurements above, which are the before-and-after of this session's
  own work rather than a claim about it.
"""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

FIXTURE = 'docs/design-system/tools/fixtures/dashboard-shared.php'
TEST = 'tests/Feature/Merchant/DashboardPreviewFigureCarriesTheRealCaveatsTest.php'

MUTATIONS = [
    Mutation(
        name='1. the fixture stops declaring the metric\'s caveat -- the "invented caveats" shape',
        path=FIXTURE,
        old='    [\\App\\Support\\Metrics\\MetricCaveat::FLOAT_PRECISION],',
        new='    [],',
        test_file=TEST,
        filter='test_the_fixtures_caveats_are_exactly_the_ones_the_shipped_metric_attaches',
    ),
    Mutation(
        name='2. the figure is built from a NULL result, which still renders and carries no caveat',
        path=FIXTURE,
        old='    $ssRevenueResult,\n    $ssStoreCurrency,',
        new='    null,\n    $ssStoreCurrency,',
        test_file=TEST,
        filter='test_the_fixtures_caveats_are_exactly_the_ones_the_shipped_metric_attaches',
    ),
    Mutation(
        name='3. a SECOND MetricResult::make() appears, so one caveat list is no longer the whole claim',
        path=FIXTURE,
        old='$ssRevenueResult = \\App\\Support\\Metrics\\MetricResult::make(',
        new=('$ssRevenueSecond = \\App\\Support\\Metrics\\MetricResult::make('
             "'gmv', \\App\\Support\\Metrics\\MetricResult::RECORD_SETTLEMENT, null, [], 0, "
             '\\App\\Support\\Metrics\\MetricScope::store(2), '
             '\\App\\Support\\Metrics\\MetricWindow::allTime(), []);\n'
             '$ssRevenueResult = \\App\\Support\\Metrics\\MetricResult::make('),
        test_file=TEST,
        filter='test_the_fixture_states_that_caveat_list_exactly_once',
    ),
    Mutation(
        name='4. the fixture hands the component no carrier at all -- the state the row recorded',
        path=FIXTURE,
        old='$ssRevenueFigure = \\App\\Support\\Metrics\\DashboardOrderValueFigure::make(',
        new=('$ssRevenueFigure = null;\n'
             '$ssRevenueFigureUnused = \\App\\Support\\Metrics\\DashboardOrderValueFigure::make('),
        test_file=TEST,
        filter='test_the_fixture_hands_the_component_a_real_carrier_and_not_a_stand_in',
    ),
    Mutation(
        name='5. the CONTROL stops seeding an unrecorded currency, so it would compare two equal lists',
        path=TEST,
        old='$this->orderIn(null, 1284500.00);',
        new="$this->orderIn('SYP', 1284500.00);",
        test_file=TEST,
        filter='test_a_store_whose_currency_is_unrecorded_carries_a_caveat_the_fixture_does_not',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
