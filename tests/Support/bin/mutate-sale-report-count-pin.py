#!/usr/bin/env python3
"""
MUTATION BATTERY FOR `SaleByReportHonestyTest`'s REWRITTEN COUNT PIN.

The pin was `assertStringContainsString('ss-stat__value"> 7 </span>', ...)` and it is now
`assertMatchesRegularExpression('/class="ss-stat__value"[^>]*>\\s*7\\s*<\\/span>/', ...)`. A
loosened assertion has to be shown to still bite, in BOTH the directions the original had:

  - the count must not be printed as MONEY (what the case is named for), and
  - the count must actually RENDER (the premise the pin carries).

So both mutations are on the PRODUCT -- the `Orders` tile in `reports/_sales_stats.blade.php` --
rather than on the test, because a mutation of the test proves nothing about the code.

THE SECOND IS THE ONE THAT MATTERS FOR A LOOSENED PIN. `[^>]*` tolerates any attributes the
component grows, which is the point; it must NOT tolerate the value being absent. Deleting the tile
is the input that separates "indifferent to attributes" from "indifferent to everything".

Run from the repository root:  python3 tests/Support/bin/mutate-sale-report-count-pin.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

PARTIAL = 'resources/views/reports/_sales_stats.blade.php'
TEST = 'tests/Feature/DesignSystem/SaleByReportHonestyTest.php'
FILTER = 'test_the_sales_report_separates_counts_from_money'

MUTATIONS = [
    # The defect the case is NAMED for: a count printed as money.
    Mutation(
        name='the-order-count-is-printed-as-money',
        path=PARTIAL,
        old='               :value="number_format((int) ($TotalOrder ?? 0))"',
        new='               :value="currency_format_with_symbol((int) ($TotalOrder ?? 0))"',
        test_file=TEST,
        filter=FILTER,
    ),
    # And the premise: the loosened regex must still require the digit to BE there.
    Mutation(
        name='the-order-count-stops-rendering',
        path=PARTIAL,
        old='               :value="number_format((int) ($TotalOrder ?? 0))"',
        new='               :value="\'\'"',
        test_file=TEST,
        filter=FILTER,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
