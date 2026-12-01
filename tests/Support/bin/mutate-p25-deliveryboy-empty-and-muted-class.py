#!/usr/bin/env python3
"""
MUTATION PROOF for the two merchant-admin defects the four-combination Phase 2.5 sweep found:
`/deliveryboy` rendering perfect chrome around an empty content area, and `.ss-text-muted` -- a
design-system class that does not exist -- measuring 1.1:1 in dark mode.

The fixes landed with ad-hoc mutation runs. This file makes them REPRODUCIBLE, which is the point
of the convention: a mutation list written once and thrown away cannot say whether the assertion
still has teeth after the next person edits the view. Ten mutations, each with its own filter, each
naming the METHOD not the Pest display name (see mutate.py's recorded failure #2).

Both directions are mutated for the stylesheet premises: removing `.ss-muted` (which would make
every repair inert) and ADDING `.ss-text-muted` (which would make the repair wrong). A census that
only forbids the bad name passes just as happily when the good name stops existing.

Run from the repository root:  python3 tests/Support/bin/mutate-p25-deliveryboy-empty-and-muted-class.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

VIEW = 'resources/views/deliveryboy/index.blade.php'
CAPTURES = 'resources/views/finance/unreconciled-captures.blade.php'
SLIP = 'resources/views/order/partials/packing-slip.blade.php'
SHEET = 'public/css/store-syria-ds.css'
EMPTY_TEST = 'tests/Unit/Ui/DeliveryBoyEmptyStateTest.php'
MUTED_TEST = 'tests/Unit/Ui/MutedTextClassExistsTest.php'

EMPTY_BLOCK = """            @if ($deliveryboys->isEmpty())
                <div class="col-12">
                    <x-ss.empty
                        icon="truck-delivery"
                        :title="__('No delivery drivers yet')"
                        :body="__('Drivers you add appear here, ready to be assigned to orders.')" />
                </div>
            @endif
"""

EMPTY_COMPONENT = """<x-ss.empty
                        icon="truck-delivery"
                        :title="__('No delivery drivers yet')"
                        :body="__('Drivers you add appear here, ready to be assigned to orders.')" />"""

MUTATIONS = [
    # ---- the blank screen -------------------------------------------------------------------
    Mutation(
        name='empty state never renders for an empty collection (isEmpty -> isNotEmpty)',
        path=VIEW,
        old='@if ($deliveryboys->isEmpty())',
        new='@if ($deliveryboys->isNotEmpty())',
        test_file=EMPTY_TEST,
        filter='test_an_empty_driver_list_without_create_permission_still_says_something',
    ),
    Mutation(
        name='empty state renders BESIDE real rows (isEmpty -> isNotEmpty)',
        path=VIEW,
        old='@if ($deliveryboys->isEmpty())',
        new='@if ($deliveryboys->isNotEmpty())',
        test_file=EMPTY_TEST,
        filter='test_a_populated_list_shows_no_empty_state',
    ),
    Mutation(
        name='the empty state is put back INSIDE @permission (the original defect)',
        path=VIEW,
        old=EMPTY_BLOCK,
        new="            @permission('Create DeliveryBoy')\n" + EMPTY_BLOCK + '            @endpermission\n',
        test_file=EMPTY_TEST,
        filter='test_the_empty_state_is_not_itself_gated_on_the_create_permission',
    ),
    Mutation(
        name='hand-rolled paragraph instead of the design system component',
        path=VIEW,
        old=EMPTY_COMPONENT,
        new="<p>{{ __('No delivery drivers yet') }}</p>",
        test_file=EMPTY_TEST,
        filter='test_the_empty_state_is_the_design_system_component',
    ),
    Mutation(
        name='the Arabic translation of the empty-state title goes blank',
        path='resources/lang/ar.json',
        old='"No delivery drivers yet": "لا يوجد مندوبو توصيل بعد"',
        new='"No delivery drivers yet": ""',
        test_file=EMPTY_TEST,
        filter='test_the_empty_state_strings_are_translated_in_both_catalogues',
    ),

    # ---- the class that does not exist ------------------------------------------------------
    # ONE of unreconciled-captures' TWO sites, deliberately: the first draft of the test asked only
    # whether the file named SOME muted class, and this exact mutation SURVIVED it because the
    # other site satisfied it -- CLAUDE.md's recorded 44px failure, in this file.
    Mutation(
        name='ONE of two sites in unreconciled-captures reverts to the undefined name (census)',
        path=CAPTURES,
        old='class="ss-muted mt-3 mb-0"',
        new='class="ss-text-muted mt-3 mb-0"',
        test_file=MUTED_TEST,
        filter='test_no_merchant_view_uses_the_class_that_does_not_exist',
    ),
    Mutation(
        name='ONE of two sites in unreconciled-captures reverts to the undefined name (per-file count)',
        path=CAPTURES,
        old='class="ss-muted mt-3 mb-0"',
        new='class="ss-text-muted mt-3 mb-0"',
        test_file=MUTED_TEST,
        filter='test_each_repaired_view_names_the_class_that_exists',
    ),
    Mutation(
        name="the packing slip's TOKEN read reverts to the undefined token",
        path=SLIP,
        old='var(--ss-fg-muted, inherit)',
        new='var(--ss-text-muted, inherit)',
        test_file=MUTED_TEST,
        filter='test_each_repaired_view_names_the_class_that_exists',
    ),
    Mutation(
        name='the design system stops defining `.ss-muted`, making every repair inert',
        path=SHEET,
        old='.ss-muted { color: var(--ss-fg-muted); }',
        new='.ss-muted-legacy { color: var(--ss-fg-muted); }',
        test_file=MUTED_TEST,
        filter='test_premise_the_design_system_really_does_define_the_muted_class_and_token',
    ),
    Mutation(
        name='the design system STARTS defining `.ss-text-muted`, making the repair wrong',
        path=SHEET,
        old='.ss-muted { color: var(--ss-fg-muted); }',
        new='.ss-muted, .ss-text-muted { color: var(--ss-fg-muted); }',
        test_file=MUTED_TEST,
        filter='test_premise_the_misspelling_is_genuinely_not_a_design_system_name',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
