#!/usr/bin/env python3
"""
`J330` -- THE EXCHANGE COLLECTION STATE'S LEGIBILITY ASSERTIONS CAN EACH BITE.

`ExchangeCollectionStateLegibilityTest` moved four host utilities off the merchant's
exchange-collection cell onto design-system tones. A whole-file revert already reddens seven of its
eight cases, which proves the FILE notices the change; it does not prove each assertion notices the
thing IT names. These arms do, one at a time.

THE EIGHTH CASE IS DELIBERATELY NOT MOVED BY ANY MARKUP ARM, and that is the point of arms 5 and 6:
`test_the_tones_this_cell_now_uses_clear_aa_and_the_ones_it_left_did_not` measures TOKENS and the
VENDORED SHEETS, not the view, so it stays green under every markup mutation and is driven by
mutating the colour values instead. A reader comparing a revert run (7 red) with this roster would
otherwise conclude that case asserts nothing.

ARM 7 SURVIVED ITS FIRST RUN AND THAT IS WHY IT IS WORTH READING. The assertion it attacks claimed
to re-measure the host's `.bg-warning` and in fact hard-coded `#f4b41a` and `#f4b41a26` in the test
body -- arithmetic over two literals that agreed with each other by construction, so repainting the
vendored sheet changed nothing the test read. `CLAUDE.md`'s *"a duplicated figure is only safe if
something checks it"*, arriving inside the assertion written to check one. Both colours are now
parsed out of the sheet the browser really loads and the arm is CAUGHT.

ONE ARM IS DECLARED `survives`, WITH ITS EQUIVALENCE ARGUMENT, rather than quietly left out: the
`exchange-collection-state` hook class is a test SELECTOR used by the sibling visibility test, and
nothing in this file reads it, so removing it from one badge changes no assertion here. It is kept
so that the day something does read it, the declared survivor goes CAUGHT and the harness says so.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

VIEW = 'resources/views/order/partials/exchange-record.blade.php'
DS = 'public/css/store-syria-ds.css'
HOST = 'public/assets/css/style.css'
CUSTOM = 'public/css/custom.css'
TEST = 'tests/Feature/Merchant/ExchangeCollectionStateLegibilityTest.php'

WARNING = 'test_the_payment_requested_state_does_not_wear_the_host_warning_utility'
INFO = 'test_the_awaiting_payment_state_does_not_wear_the_host_info_utility'
SUCCESS = 'test_the_difference_paid_state_does_not_wear_the_host_success_utility'
DANGER = 'test_the_handover_hold_warning_does_not_wear_the_host_danger_utility'
LABEL = 'test_every_state_badge_in_the_cell_carries_visible_text'
TONES = 'test_the_tones_this_cell_now_uses_clear_aa_and_the_ones_it_left_did_not'

MUTATIONS = [
    Mutation(
        name='1. the requested badge goes back to the host .bg-warning (1.68:1 in light)',
        path=VIEW,
        old="""<x-ss.status-badge tone="warning" :label="__('Payment requested')" class="exchange-collection-state" />""",
        new="""<span class="badge bg-warning exchange-collection-state">{{ __('Payment requested') }}</span>""",
        test_file=TEST,
        filter=WARNING,
    ),
    Mutation(
        name='2. the accepted badge goes back to the host .bg-info',
        path=VIEW,
        old="""<x-ss.status-badge tone="info" :label="__('Awaiting payment')" class="exchange-collection-state" />""",
        new="""<span class="badge bg-info exchange-collection-state">{{ __('Awaiting payment') }}</span>""",
        test_file=TEST,
        filter=INFO,
    ),
    Mutation(
        name='3. the settled badge goes back to the host .bg-success (white on the merchant brand)',
        path=VIEW,
        old="""<x-ss.status-badge tone="success" :label="__('Difference paid')" class="exchange-collection-state" />""",
        new="""<span class="badge bg-success exchange-collection-state">{{ __('Difference paid') }}</span>""",
        test_file=TEST,
        filter=SUCCESS,
    ),
    Mutation(
        name='4. the hold warning goes back to the host .text-danger (3.45:1 light, 4.12:1 dark)',
        path=VIEW,
        old='<span class="d-block mt-2 ss-text-danger exchange-collection-hold">',
        new='<span class="d-block mt-2 text-danger exchange-collection-hold">',
        test_file=TEST,
        filter=DANGER,
    ),
    Mutation(
        name='5. THE SLOT-VS-PROP TRAP: the label is passed as content, so the badge is an empty dot',
        path=VIEW,
        old="""<x-ss.status-badge tone="warning" :label="__('Payment requested')" class="exchange-collection-state" />""",
        new="""<x-ss.status-badge tone="warning" class="exchange-collection-state">{{ __('Payment requested') }}</x-ss.status-badge>""",
        test_file=TEST,
        filter=LABEL,
    ),
    Mutation(
        name='6. the design system\'s own warning tone stops clearing AA',
        path=DS,
        old='    --ss-warning-fg: var(--ss-amber-900);',
        new='    --ss-warning-fg: #f4b41a;',
        test_file=TEST,
        filter=TONES,
    ),
    Mutation(
        name='7. the vendored theme stops painting .bg-warning the way this migration was made for',
        path=HOST,
        old='.bg-warning {\n    --bs-bg-opacity: 1;\n    background-color: #f4b41a26 !important;\n    color: #f4b41a !important;\n}',
        new='.bg-warning {\n    --bs-bg-opacity: 1;\n    background-color: #f4b41a26 !important;\n    color: #5d3f04 !important;\n}',
        test_file=TEST,
        filter=TONES,
    ),
    Mutation(
        name='9. the LATER sheet stops overriding .text-danger with plain `red` (the declaration '
             'that actually paints, loading after #main-style-link)',
        path=CUSTOM,
        old='.text-danger {\n    color: red !important;\n}',
        new='.text-danger {\n    color: #8c1d17 !important;\n}',
        test_file=TEST,
        filter=TONES,
    ),
    Mutation(
        name='8. the `exchange-collection-state` hook leaves one badge (EXPECTED SURVIVOR: this file '
             'asserts the TONE and the LABEL, never the hook; the hook is the sibling visibility '
             "test's selector. If this ever reads CAUGHT, something here has started depending on "
             'it and the dependency should be read rather than inherited)',
        path=VIEW,
        old="""<x-ss.status-badge tone="warning" :label="__('Payment requested')" class="exchange-collection-state" />""",
        new="""<x-ss.status-badge tone="warning" :label="__('Payment requested')" />""",
        test_file=TEST,
        filter=WARNING,
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
