#!/usr/bin/env python3
"""
MUTATION PROOF for the two dark-mode contrast defects the UNFILTERED fragment run found: the order
status button at 1.8:1 (two Phase-2.5 repairs colliding, the `!important` one winning) and the
order-view modal's "Edit Order" at 2.5:1 (a `.btn-success` with no fill, on a white modal).

BOTH DIRECTIONS ON THE SCOPE. Removing `:not(.ss-badge)` from any ONE of the four selectors has to
be caught, because the override covers two themes and a `:not(:hover)` arm and a repair applied to
three of four selectors is live in one theme only. And the premises are mutated too: the badge's
token pair, and the host sheet's sunken-surface rule whose background the override was colliding
with -- including the RTL COPY, since a fix applied to one of a duplicated pair of stylesheets is
live in one direction only.

Run from the repository root:  python3 tests/Support/bin/mutate-p25-order-status-colour-pair.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Ui/OrderStatusBadgeOwnsItsColourPairTest.php'
DS = 'public/css/store-syria-ds.css'
CUSTOM = 'public/css/custom.css'
RTL = 'public/css/rtl-custom.css'
ORDER_SHOW = 'resources/views/order/order_show.blade.php'

SCOPE = 'test_the_host_info_chip_override_yields_to_the_design_system_badge'
PREMISE = 'test_premise_the_badge_pairs_its_own_foreground_and_fill'
BUTTON = 'test_the_order_modal_primary_action_uses_a_paired_button'

MUTATIONS = [
    Mutation(
        name='the DARK selector loses the scope (the theme the defect was measured in)',
        path=DS,
        old='[data-ss-theme="dark"] .btn-info:not(.ss-badge),\n',
        new='[data-ss-theme="dark"] .btn-info,\n',
        test_file=TEST,
        filter=SCOPE,
    ),
    Mutation(
        name='the LIGHT selector loses the scope (live in one theme only)',
        path=DS,
        old='[data-ss-theme="light"] .btn-info:not(.ss-badge) {',
        new='[data-ss-theme="light"] .btn-info {',
        test_file=TEST,
        filter=SCOPE,
    ),
    Mutation(
        name='the :root light arm loses the scope',
        path=DS,
        old=':root:not([data-ss-theme="dark"]) .btn-info:not(.ss-badge),',
        new=':root:not([data-ss-theme="dark"]) .btn-info,',
        test_file=TEST,
        filter=SCOPE,
    ),
    Mutation(
        name='the :not(:hover) arm loses the scope',
        path=DS,
        old='[data-ss-theme="dark"] .btn-info:not(.ss-badge):not(:hover):not(:focus):not(:active),',
        new='[data-ss-theme="dark"] .btn-info:not(:hover):not(:focus):not(:active),',
        test_file=TEST,
        filter=SCOPE,
    ),
    Mutation(
        name='the badge tone stops pairing its own fill (nothing left to yield to)',
        path=DS,
        old='.ss-badge--warning { background: var(--ss-warning-bg); color: var(--ss-warning-fg); }',
        new='.ss-badge--warning { color: var(--ss-warning-fg); }',
        test_file=TEST,
        filter=PREMISE,
    ),
    Mutation(
        name='the LTR host sheet loses the sunken-surface repair',
        path=CUSTOM,
        old='background: var(--ss-surface-sunken, #1f2a28);',
        new='background: var(--ss-surface-sunken-removed, #1f2a28);',
        test_file=TEST,
        filter=PREMISE,
    ),
    Mutation(
        name='the RTL COPY of the host sheet loses it (live in one direction only)',
        path=RTL,
        old='background: var(--ss-surface-sunken, #1f2a28);',
        new='background: var(--ss-surface-sunken-removed, #1f2a28);',
        test_file=TEST,
        filter=PREMISE,
    ),
    Mutation(
        name='"Edit Order" goes back to the fill-less `.btn-success`',
        path=ORDER_SHOW,
        old='class="ss-btn ss-btn--primary ss-btn--sm me-2"',
        new='class="btn btn-sm btn-success me-2"',
        test_file=TEST,
        filter=BUTTON,
    ),
    Mutation(
        name='"Edit Order" takes a ghost button, which carries no fill either',
        path=ORDER_SHOW,
        old='class="ss-btn ss-btn--primary ss-btn--sm me-2"',
        new='class="ss-btn ss-btn--ghost ss-btn--sm me-2"',
        test_file=TEST,
        filter=BUTTON,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
