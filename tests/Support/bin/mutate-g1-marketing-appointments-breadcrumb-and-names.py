#!/usr/bin/env python3
"""
MUTATION PROOF for the two design-system defects on the marketing appointments screen, and for the
verbatim pin that now has to carry them.

WHY THIS SCREEN NEEDED ITS OWN MUTATION LIST. The file is not an ordinary first-party view: it is
the P1-SEC-75 override of a vendored module's screen, pinned byte-for-byte against
`packages/workdo/Marketing/src/resources/views/appointments/index.blade.php` by
`MarketingAppointmentListCellEscapingTest`. So THREE instruments have to agree about it, and a
mutation that reddens one of them says nothing about the other two:

  - `BreadcrumbContractTest` — the screen renders through the host layout's `<x-ss.breadcrumb>`,
    so Bootstrap's `breadcrumb-item` gave it two `/` separators and a 3.35:1 dark-mode colour.
  - `IconOnlyControlNameTest` — `#applyfilter` and `#clearfilter` are icon-only, and Bootstrap's
    Tooltip empties the `title` they named themselves with.
  - the verbatim pin — which previously allowed ONE substitution and asserted only that the result
    differed from the vendored source at all. It now names four expressions and requires each to
    occur exactly once, so the last two mutations here exist to prove that extension is not
    decoration: a drift of a named expression and an undeclared change both have to be caught.

EACH CONTROL IS MUTATED SEPARATELY, for the reason `mutate-p25-admin-accessible-names.py` gives
about the two order-product rows: a repair to one icon-only control is invisible in the other, so a
list that reverts only `#applyfilter` would prove the test notices one anchor and say nothing about
the second. The translated-label case is mutated on its own axis too, because an `aria-label` that
is PRESENT but bare English passes the name test and fails only the translator one -- two different
defects wearing the same fix.

Run from the repository root:
  python3 tests/Support/bin/mutate-g1-marketing-appointments-breadcrumb-and-names.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

VIEW = 'resources/views/vendor/marketing/appointments/index.blade.php'

BREADCRUMB_TEST = 'tests/Unit/Ui/BreadcrumbContractTest.php'
NAMES_TEST = 'tests/Unit/Ui/IconOnlyControlNameTest.php'
PIN_TEST = 'tests/Feature/Security/MarketingAppointmentListCellEscapingTest.php'

BREADCRUMB = 'test_no_merchant_screen_still_uses_the_host_themes_breadcrumb_item_class'
ARIA = 'test_every_icon_only_tooltip_control_carries_an_aria_label'
TRANSLATED = 'test_each_aria_label_goes_through_the_translator'
PIN = 'test_the_override_view_differs_from_the_vendored_one_only_in_the_named_expressions'

MUTATIONS = [
    # ---- F151: the host theme's breadcrumb item comes back --------------------------------------
    Mutation(
        name="the breadcrumb leaf goes back to Bootstrap's `breadcrumb-item`",
        path=VIEW,
        old="""<li aria-current="page" class="ss-breadcrumb__item">{{ __('Appointments') }}</li>""",
        new="""<li class="breadcrumb-item active" aria-current="page">{{ __('Appointments') }}</li>""",
        test_file=BREADCRUMB_TEST,
        filter=BREADCRUMB,
    ),

    # ---- P2.5-DESIGN-J: each icon-only control loses its name, one at a time --------------------
    Mutation(
        name='#applyfilter loses its aria-label (named by `title` alone again)',
        path=VIEW,
        old="""title="{{ __('Apply') }}" aria-label="{{ __('Apply') }}" id="applyfilter\"""",
        new="""title="{{ __('Apply') }}" id="applyfilter\"""",
        test_file=NAMES_TEST,
        filter=ARIA,
    ),
    Mutation(
        name='#clearfilter loses its aria-label (named by `title` alone again)',
        path=VIEW,
        old="""title="{{ __('Reset') }}" aria-label="{{ __('Reset') }}" id="clearfilter\"""",
        new="""title="{{ __('Reset') }}" id="clearfilter\"""",
        test_file=NAMES_TEST,
        filter=ARIA,
    ),

    # ---- the SECOND defect the same fix can carry: a name in one language only ------------------
    Mutation(
        name="#applyfilter's aria-label becomes a bare English literal",
        path=VIEW,
        old="""aria-label="{{ __('Apply') }}" id="applyfilter\"""",
        new="""aria-label="Apply" id="applyfilter\"""",
        test_file=NAMES_TEST,
        filter=TRANSLATED,
    ),

    # ---- the verbatim pin, in BOTH of the directions the extension was written for -------------
    # A named expression drifting back to the vendored spelling: the pin must say so, because the
    # design-system change is now part of what the override IS, not an incidental difference.
    Mutation(
        name='the pin notices a NAMED expression drifting back (breadcrumb leaf reverted)',
        path=VIEW,
        old="""<li aria-current="page" class="ss-breadcrumb__item">{{ __('Appointments') }}</li>""",
        new="""<li class="breadcrumb-item active" aria-current="page">{{ __('Appointments') }}</li>""",
        test_file=PIN_TEST,
        filter=PIN,
    ),
    # And an UNDECLARED change -- the property the pin existed for in the first place, which the
    # extension must not have loosened.
    Mutation(
        name='the pin notices an UNDECLARED change to the override',
        path=VIEW,
        old="""<div id='calendar' class='calendar'></div>""",
        new="""<div id='calendar' class='calendar mt-3'></div>""",
        test_file=PIN_TEST,
        filter=PIN,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
