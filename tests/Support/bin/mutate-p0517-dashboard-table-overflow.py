#!/usr/bin/env python3
"""
`P05-17` -- MUTATIONS OVER THE NARROW-WIDTH SOURCE HALF OF THE TWO PHASE 05 DASHBOARDS.

`DashboardTablesCannotOverflowThePageTest` claims one property per screen: every data table sits
inside a horizontally scrollable wrapper, so a rows-shaped figure cannot widen the PAGE at phone
width. Each claim gets a mutant that removes the wrapper from ONE block, which is the only shape
this defect takes in practice -- somebody copies a table and forgets the div.

FOUR MUTANTS, AND WHY EACH SCREEN NEEDS TWO:

  P1  the merchant breakdown LOOP loses its wrapper -- the ONE block behind all four of that
      screen's figure tables; the first draft of this mutation hit a different block and SURVIVED,
      because that table renders only when a schedule has been saved
  P2  the operator screen's loyalty table loses its wrapper  (the block added this session)
  P3  the operator screen's devices table loses its wrapper  (a pre-existing block, so the case is
      not merely guarding its own author's work)
  P4  the control's bare table is given a wrapper -> the instrument case must notice that its
      known-bad input stopped being bad, because an assertion over an always-true reader is
      satisfied by anything

P4 IS THE ONE WORTH KEEPING. CLAUDE.md records a contrast harness reporting four INERT readings
because its walk never visited the element it was handed, and the project skill's fourth lie is a
census whose subject set is empty. A reader that answered `true` unconditionally would pass both
screen cases and pass the control too -- so the control asserts BOTH verdicts, and P4 is what
proves the `false` half is reachable.

THE WRAPPER IS SPELLED IN SEVEN PLACES ACROSS THE TWO FILES, so every anchor below carries enough
surrounding markup to occur exactly once; `mutate.py` refuses an anchor it finds more or fewer
times than once, which is how a mutation run stops being a guess.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

MERCHANT_VIEW = 'resources/views/analytics/index.blade.php'
PLATFORM_VIEW = 'resources/views/platform/analytics.blade.php'
TEST = 'tests/Feature/Analytics/DashboardTablesCannotOverflowThePageTest.php'

MERCHANT_CASE = 'test_every_table_on_the_merchant_dashboard_scrolls_inside_its_own_box'
PLATFORM_CASE = 'test_every_table_on_the_operator_dashboard_scrolls_inside_its_own_box'
READER_CASE = 'test_the_reader_really_can_tell_a_wrapped_table_from_a_bare_one'

MUTATIONS = [
    Mutation(
        name="P1 the merchant breakdown LOOP loses its wrapper",
        path=MERCHANT_VIEW,
        old='''                    <div class="table-responsive">
                        <table class="table">
                            <caption class="ss-visually-hidden">
                                {{ $meta[\'heading\'] }}''',
        new='''                    <div class="not-responsive">
                        <table class="table">
                            <caption class="ss-visually-hidden">
                                {{ $meta[\'heading\'] }}''',
        test_file=TEST,
        filter=MERCHANT_CASE,
    ),
    Mutation(
        name="P2 the operator screen's loyalty table loses its wrapper",
        path=PLATFORM_VIEW,
        old="""                        {{ __('Loyalty point movements across all stores, one row per quantity. Points are not money and no money figure is shown.') }}""",
        new="""                        {{ __('Loyalty point movements across all stores, one row per quantity. Points are not money and no money figure is shown.') }}
                    </caption></table></div><table class="table"><caption>unwrapped loyalty""",
        test_file=TEST,
        filter=PLATFORM_CASE,
    ),
    Mutation(
        name="P3 the operator screen's devices table loses its wrapper",
        path=PLATFORM_VIEW,
        old="""                        {{ __('Page views across all stores, one row per device. It counts requests rather than people.') }}""",
        new="""                        {{ __('Page views across all stores, one row per device. It counts requests rather than people.') }}
                    </caption></table></div><table class="table"><caption>unwrapped devices""",
        test_file=TEST,
        filter=PLATFORM_CASE,
    ),
    Mutation(
        name="P4 the control's bare table is given a wrapper",
        path=TEST,
        old="""            . '<div class="row"><table><caption>bare</caption><tbody><tr><td>2</td></tr></tbody>'""",
        new="""            . '<div class="row table-responsive"><table><caption>bare</caption><tbody><tr><td>2</td></tr></tbody>'""",
        test_file=TEST,
        filter=READER_CASE,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
