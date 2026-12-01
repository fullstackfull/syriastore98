#!/usr/bin/env python3
"""
P05-02 (1) — MUTATIONS FOR THE INLINE-MONEY CENSUS.

The census asserts three structural facts the MySQL evidence script rests on. Each mutation breaks
exactly one of them:

  1. a money accumulation added to a THIRD handler (the thing that would silently put money
     computation on a surface no evidence covers);
  2. a chart handler losing its MySQL-only construct (which would mean the suite can now reach it,
     so its evidence should move out of a standalone script);
  3. the P05-02 row's figure drifting away from the code.

Run from the repository root:  python3 tests/Support/bin/mutate-p0502-inline-money-census.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/ReportController.php'
DOC = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md'
TEST = 'tests/Unit/Metrics/InlineMoneyAccumulationCensusTest.php'

MUTATIONS = [
    Mutation(
        name='a money accumulation appears in a third handler',
        path=CONTROLLER,
        old='    public function showOrderStatusReport(Request $request)\n    {',
        new='    public function showOrderStatusReport(Request $request)\n    {\n        $smuggled = 0; $smuggled += (float) 1;',
        test_file=TEST,
        filter='test_no_handler_outside_the_two_chart_handlers_accumulates_money_inline',
    ),
    Mutation(
        name='a suite-reachable handler acquires a MySQL-only construct',
        path=CONTROLLER,
        old="    public function order_category_reports(Request $request)\n    {",
        new="    public function order_category_reports(Request $request)\n    {\n        $smuggled = \\App\\Models\\Order::selectRaw('MONTH(order_date) as m');",
        test_file=TEST,
        filter='test_the_two_suite_reachable_handlers_hold_neither_an_accumulation_nor_a_mysql_only_construct',
    ),
    Mutation(
        name='a suite-reachable handler acquires an inline accumulation',
        path=CONTROLLER,
        old="    public function order_brand_reports(Request $request)\n    {",
        new="    public function order_brand_reports(Request $request)\n    {\n        $smuggled = 0; $smuggled += (float) 1;",
        test_file=TEST,
        filter='test_the_two_suite_reachable_handlers_hold_neither_an_accumulation_nor_a_mysql_only_construct',
    ),
    Mutation(
        name='a chart handler is renamed, so the premise the script names is gone',
        path=CONTROLLER,
        old='public function order_reports_chart_data(Request $request)',
        new='public function order_reports_chart_data_renamed(Request $request)',
        test_file=TEST,
        filter='test_the_premise_that_the_census_read_the_controller_at_all',
    ),
    Mutation(
        name="the P05-02 row's accumulation figure drifts from the code",
        path=DOC,
        old='**32** inline `+= (float)` accumulations',
        new='**31** inline `+= (float)` accumulations',
        test_file=TEST,
        filter='test_the_traceability_row_states_the_number_this_census_measures',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
