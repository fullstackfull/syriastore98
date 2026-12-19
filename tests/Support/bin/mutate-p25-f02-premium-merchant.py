#!/usr/bin/env python3
"""
`P2.5-F-02` -- THE MUTATION ROSTER FOR THE PREMIUM MERCHANT COMPOSITION PASS.

WHY THIS FILE EXISTS, AND IT IS NOT THE USUAL REASON. The project's stricter TDD rule says: after
the fix, revert it and confirm the test fails again. That was run for
`ProductCatalogueTileCompositionTest` -- the whole view reverted to its pre-redesign source -- and
ALL EIGHT cases went red. Which proved nothing. Every one of them failed on the same line, the
`ssp-tiles` PREMISE guard in the shared `markup()` helper, so the run established that the premise
guard works and said nothing whatever about whether any individual assertion bites. That is the
"a test passes for the wrong reason" hazard arriving in the OTHER direction: a test that fails for
the wrong reason reads as evidence and is not.

So each entry below changes ONE thing, and the harness checks that exactly the case named notices.
`mutate.py`'s own docstring records the five ways a mutation run lies; the fifth -- an anchor that
quietly stops matching -- is why `PremiumMerchantMutationRosterIsLiveTest` calls `check()` on this
list in CI.

EVERY ENTRY IS CAUGHT, AND ONE OF THEM ONLY AFTER THE HARNESS REFUSED A WRONG CLAIM I MADE ABOUT
MY OWN TEST. The fallback entry below was filed as `expected='survives'` with an equivalence
argument reasoning that the assertion was keyed on *the resolution being written once* rather than
on the default's value. It is not: the assertion counts the whole statement, literal included, so
the mutation is caught. The harness reported `WRONGLY-CAUGHT` and refused the run -- which is the
fourth way `mutate.py` records that a mutation run lies, firing on a claim in a COMMENT rather
than in code. That is the same failure as a stylesheet comment stating a colour the browser does
not paint, and this pass produced one of those too, found the same way: by measuring instead of
believing. The flag was not flipped on its own; the reasoning was deleted because it was false.
"""

from __future__ import annotations

import sys

sys.path.insert(0, 'tests/Support/bin')

from mutate import Mutation, main  # noqa: E402

LIST_VIEW = 'resources/views/product/list.blade.php'
STOCK_VIEW = 'resources/views/reports/stock_report.blade.php'
WAREHOUSE_VIEW = 'resources/views/warehouses/index.blade.php'
SHEET = 'public/css/store-syria-premium-merchant.css'
INCLUDE_VIEW = 'resources/views/layouts/includes/store-syria-premium.blade.php'

TILE_TEST = 'tests/Unit/Ui/ProductCatalogueTileCompositionTest.php'
STOCK_TEST = 'tests/Unit/Ui/StockReportCompositionTest.php'
WAREHOUSE_TEST = 'tests/Unit/Ui/WarehouseIndexCompositionTest.php'
SHEET_TEST = 'tests/Unit/Ui/PremiumMerchantStylesheetScopeTest.php'

MUTATIONS = [
    # ---- the catalogue tile -------------------------------------------------------------------
    Mutation(
        name='the product name loses its destination again (the measured defect: an anchor that went nowhere)',
        path=LIST_VIEW,
        old='<a class="ssp-tile__link" href="{{ route(\'product.edit\', $product->id) }}">',
        new='<a class="ssp-tile__link" title="{{ $product->name }}">',
        test_file=TILE_TEST,
        filter='test_the_card_heading_is_the_product_name_and_it_is_a_real_link',
    ),
    Mutation(
        name='the card heading drops back to an h6',
        path=LIST_VIEW,
        old='<h2 class="ss-card__title h6 mb-0 ssp-tile__name">',
        new='<h6 class="ss-card__title mb-0 ssp-tile__name">',
        test_file=TILE_TEST,
        filter='test_the_card_heading_is_the_product_name_and_it_is_a_real_link',
    ),
    Mutation(
        name='the cover image loses its else arm, so a product with no image renders no frame',
        path=LIST_VIEW,
        old="""                    @else
                        <span class="ssp-media ssp-media--empty" aria-hidden="true">
                            <i class="ti ti-photo"></i>
                        </span>
                    @endif""",
        new='                    @endif',
        test_file=TILE_TEST,
        filter='test_every_tile_carries_a_media_frame_whether_or_not_there_is_an_image',
    ),
    Mutation(
        name='the tile image loses its empty alt, so the product name is announced twice per card',
        path=LIST_VIEW,
        old='<img class="ssp-media__img" src="{{ get_file($ssCover) }}" alt="" loading="lazy"',
        new='<img class="ssp-media__img" src="{{ get_file($ssCover) }}" loading="lazy"',
        test_file=TILE_TEST,
        filter='test_every_tile_carries_a_media_frame_whether_or_not_there_is_an_image',
    ),
    Mutation(
        name='the price row puts its value before its label again',
        path=LIST_VIEW,
        old='<dt class="ss-deflist__key">{{ __(\'Price\') }}</dt>',
        new='<dd class="ss-deflist__val">{{ __(\'Price\') }}</dd>',
        test_file=TILE_TEST,
        filter='test_the_facts_are_a_definition_list_with_the_key_before_the_value',
    ),
    Mutation(
        name='the money class goes, taking tabular figures and bidi isolation with it',
        path=LIST_VIEW,
        old='<span class="ss-money">{{ currency_format_with_sym',
        new='<span>{{ currency_format_with_sym',
        test_file=TILE_TEST,
        filter='test_the_facts_are_a_definition_list_with_the_key_before_the_value',
    ),
    Mutation(
        name='a host card shell returns around the tile',
        path=LIST_VIEW,
        old='<article class="ss-card ssp-tile">',
        new='<div class="card"><article class="ss-card ssp-tile">',
        test_file=TILE_TEST,
        filter='test_one_card_shell_per_product',
    ),
    Mutation(
        name='the empty catalogue renders nothing again',
        path=LIST_VIEW,
        old="""    @if (isset($products) && $products->isEmpty())
        <x-ss.empty""",
        new="""    @if (false)
        <x-ss.nothing""",
        test_file=TILE_TEST,
        filter='test_an_empty_catalogue_says_what_to_do',
    ),
    Mutation(
        name='Edit goes back behind the kebab, leaving no visible action on the card',
        path=LIST_VIEW,
        old='<a href="{{ route(\'product.edit\', $product->id) }}" class="ss-btn ss-btn--secondary ss-btn--sm">',
        new='<a href="{{ route(\'product.edit\', $product->id) }}" class="dropdown-item">',
        test_file=TILE_TEST,
        filter='test_the_primary_action_is_visible_and_only_deletion_is_behind_the_menu',
    ),
    Mutation(
        name='the kebab stops naming which product it acts on',
        path=LIST_VIEW,
        old='aria-label="{{ __(\'More actions\') }}: {{ $product->name }}"',
        new='aria-label="{{ __(\'More actions\') }}"',
        test_file=TILE_TEST,
        filter='test_the_primary_action_is_visible_and_only_deletion_is_behind_the_menu',
    ),
    Mutation(
        name='the add tile leaves its permission, so a merchant without it gets an empty grid cell',
        path=LIST_VIEW,
        old="""        @permission('Create Product')
        <a class="ssp-new" href="{{ route('product.create') }}">""",
        new="""        <a class="ssp-new" href="{{ route('product.create') }}">
        @permission('Create Product')""",
        test_file=TILE_TEST,
        filter='test_the_add_tile_and_its_grid_cell_are_both_inside_the_permission',
    ),
    Mutation(
        name='a gate is widened under cover of the redesign',
        path=LIST_VIEW,
        old="@permission('product export')",
        new="@permission('product import')",
        test_file=TILE_TEST,
        filter='test_the_redesign_moved_no_authorisation',
    ),

    # ---- the stock report ---------------------------------------------------------------------
    Mutation(
        name='the quarter-page vertical pill rail returns, clipping 102px of the action column',
        path=STOCK_VIEW,
        old='<ul class="ssp-segmented" id="pills-tab" role="tablist">',
        new='<ul class="nav nav-pills flex-column w-100 gap-2 ss-tabrail" id="pills-tab" role="tablist">',
        test_file=STOCK_TEST,
        filter='test_the_rail_is_a_horizontal_segmented_control_not_a_quarter_page_column',
    ),
    Mutation(
        name='the pane card goes back to a host Bootstrap shell',
        path=STOCK_VIEW,
        old='<article class="ss-card">',
        new='<div class="card mb-3">',
        test_file=STOCK_TEST,
        filter='test_the_three_panes_are_one_loop_and_cannot_drift_apart',
    ),
    # Both anchors below name the pane body, which carried the host Bootstrap `card-body` class
    # inside an `.ss-card` frame until 2026-12-16. That class is DEAD there -- Bootstrap declares
    # `--bs-card-spacer-y/x` on `.card`, never `:root`, so with no `.card` ancestor the padding
    # resolved to nothing and the panes rendered flush against the frame. It is now the design
    # system's own `ss-card__body`. The mutated PROPERTY is unchanged in both cases; only the
    # class name the anchor matches moved, and PremiumMerchantMutationRosterIsLiveTest reported
    # both as measuring NOTHING until it did.
    Mutation(
        name='the stray grid row returns around a pane body',
        path=STOCK_VIEW,
        old='                            <div class="ss-card__body table-border-style ss-dt-card-body">',
        new='                            <div class="row mt-3 g-0">\n                            <div class="ss-card__body table-border-style ss-dt-card-body">',
        test_file=STOCK_TEST,
        filter='test_the_three_panes_are_one_loop_and_cannot_drift_apart',
    ),
    Mutation(
        name='a pane stops stating the rule that puts a product in it',
        path=STOCK_VIEW,
        old='<p class="ss-card__meta mb-0">{{ $ssTab[\'rule\'] }}</p>',
        new='',
        test_file=STOCK_TEST,
        filter='test_every_pane_states_the_rule_that_puts_a_product_in_it',
    ),
    Mutation(
        name='the out-of-stock rule is reworded into the defect it exists to prevent',
        path=STOCK_VIEW,
        old='Tracked products whose quantity has reached zero.',
        new='Tracked products at or below the out-of-stock level.',
        test_file=STOCK_TEST,
        filter='test_every_pane_states_the_rule_that_puts_a_product_in_it',
    ),
    Mutation(
        name='the rail and the panes default differently again, so one tab is selected with no table',
        path=STOCK_VIEW,
        old="        $ssActiveTab = $stock_active_tab ?? 'pills-low-stock-tab';",
        new="        $ssActiveTab = $stock_active_tab ?? null;",
        test_file=STOCK_TEST,
        filter='test_the_active_tab_is_resolved_once_for_both_the_rail_and_the_panes',
        # This entry was filed as a declared survivor on a false premise -- see the module
        # docstring. The assertion counts the whole statement, so the fallback's value is part of
        # what it pins, and the mutation IS caught. Keeping the entry is still worth it: the state
        # it produces (the rail announcing a selected tab while no pane shows) is the latent defect
        # the single resolution point removed, and it was unreachable through the product, so
        # nothing that drives the rendered page could ever have found it.
    ),
    Mutation(
        name='a tab hard-codes its selected state, so the painted and announced states can diverge',
        path=STOCK_VIEW,
        old='aria-selected="{{ $ssActive ? \'true\' : \'false\' }}"',
        new='aria-selected="true"',
        test_file=STOCK_TEST,
        filter='test_the_active_tab_is_resolved_once_for_both_the_rail_and_the_panes',
    ),
    Mutation(
        name='the misspelt quantity header comes back',
        path=STOCK_VIEW,
        old="__('Stock Quantity')",
        new="__('Stock Quntity')",
        test_file=STOCK_TEST,
        filter='test_the_quantity_column_is_spelled_correctly_in_all_three_headers',
    ),
    Mutation(
        name='the three exports collapse to one accessible name for three different files',
        path=STOCK_VIEW,
        old="__('Export :report to CSV', ['report' => $ssTab['heading']])",
        new="__('Export to CSV')",
        test_file=STOCK_TEST,
        filter='test_the_three_exports_keep_their_own_accessible_names_and_their_routes',
    ),
    Mutation(
        name='one tab is pointed at another tab\'s export rows',
        path=STOCK_VIEW,
        old="'export' => 'out-of-stock',",
        new="'export' => 'low-stock',",
        test_file=STOCK_TEST,
        filter='test_the_three_exports_keep_their_own_accessible_names_and_their_routes',
    ),

    Mutation(
        name='the tile meta row stops reserving its slot, so one card per row sits 30px low',
        path=SHEET,
        old='        min-block-size: 3.75rem;',
        new='        min-inline-size: 3.75rem;',
        test_file=TILE_TEST,
        filter='test_the_meta_row_reserves_its_slot_so_the_tiles_interiors_align',
    ),

    # ---- the two guards this pass RE-POINTED rather than deleted ------------------------------
    # Both were written for an earlier slice, both fired on this redesign, and both were moved to
    # the property they were really about. A re-pointed assertion that no longer bites is a guard
    # deleted with extra steps, so each is mutated here.
    # (The pane body's class moved with the padding fix -- see the note on the stray-grid-row
    # mutation above. `ss-dt-card-body`, the class THIS mutation strips, did not move.)
    Mutation(
        name='the looped stock card body loses the class the pinned-column CSS keys on',
        path=STOCK_VIEW,
        old='<div class="ss-card__body table-border-style ss-dt-card-body">',
        new='<div class="ss-card__body table-border-style">',
        test_file='tests/Feature/Merchant/StockReportPredicateTest.php',
        filter='test_every_stock_tab_pins_its_action_column_to_the_visible_edge',
    ),
    Mutation(
        name='the add tile\'s icon mark stops being hidden from assistive technology',
        path=LIST_VIEW,
        old='<span class="ssp-new__mark" aria-hidden="true"><i class="ti ti-plus"></i></span>',
        new='<span class="ssp-new__mark"><i class="ti ti-plus"></i></span>',
        test_file='tests/Feature/Merchant/ProductGridBadgeContrastTest.php',
        filter='test_the_decorative_add_product_icon_chip_was_left_alone',
    ),
    Mutation(
        name='the host add-product chip returns beside the design-system tile',
        path=LIST_VIEW,
        old='<a class="ssp-new" href="{{ route(\'product.create\') }}">',
        new='<a class="ssp-new" href="{{ route(\'product.create\') }}"><div class="bg-primary proj-add-icon"></div>',
        test_file='tests/Feature/Merchant/ProductGridBadgeContrastTest.php',
        filter='test_the_decorative_add_product_icon_chip_was_left_alone',
    ),
    Mutation(
        name='the threshold expression is "tidied" into a variable, breaking the Flutter citation',
        path=LIST_VIEW,
        old="@if ($product->product_stock <= (isset($settings['out_of_stock_threshold']) ? $settings['out_of_stock_threshold'] : 0))",
        new='@if ($product->product_stock <= $ssThreshold)',
        test_file='tests/Feature/Merchant/ProductGridBadgeContrastTest.php',
        filter='test_the_stock_rule_in_the_view_is_byte_identical',
    ),

    # ---- the stylesheet -------------------------------------------------------------------------
    Mutation(
        name='a literal colour is introduced, which the dark theme\'s token flip cannot reach',
        path=SHEET,
        old='.ssp-media__img {',
        new='.ssp-media__img {\n    border-color: #1a1d23;',
        test_file=SHEET_TEST,
        filter='test_the_sheet_invents_no_colour_of_its_own',
    ),
    Mutation(
        name='a bare element selector escapes the stylesheet\'s own components',
        path=SHEET,
        old='.ssp-media__img {',
        new='a:hover { color: inherit; }\n.ssp-media__img {',
        test_file=SHEET_TEST,
        filter='test_every_selector_is_confined_to_this_stylesheets_own_components',
    ),
    Mutation(
        name='the stylesheet loses its content fingerprint, so a cached copy outlives its markup',
        path=INCLUDE_VIEW,
        old="?v={{ \\App\\Support\\DesignSystemAssets::version('css/store-syria-premium-merchant.css') }}",
        new='',
        test_file=SHEET_TEST,
        filter='test_the_sheet_is_opted_into_per_screen_and_is_fingerprinted',
    ),
    Mutation(
        name='the stock report stops pushing the stylesheet and renders unstyled markup at HTTP 200',
        path=STOCK_VIEW,
        old="   @include('layouts.includes.store-syria-premium')\n",
        new='',
        test_file=SHEET_TEST,
        filter='test_the_screens_that_need_the_sheet_push_the_include',
    ),

    # ---- the warehouse index (the third premium surface) --------------------------------------
    # The merchant's stock LOCATIONS, laid out as the catalogue-tile grid rather than a five-column
    # table. Nothing about the data, the add form, the destroy contract or the not-installed notice
    # moved -- only the list's chrome -- so every mutation here is about COMPOSITION, and each is
    # caught by WarehouseIndexCompositionTest (or, for the opt-in, the stylesheet scope test).
    Mutation(
        name='the warehouse list reverts to a host data table beside the tile grid',
        path=WAREHOUSE_VIEW,
        old='<div class="ssp-tiles">',
        new='<table class="table ss-table"><div class="ssp-tiles">',
        test_file=WAREHOUSE_TEST,
        filter='test_the_places_are_a_tile_grid_not_a_table',
    ),
    Mutation(
        name='a host Bootstrap card shell returns around each warehouse tile',
        path=WAREHOUSE_VIEW,
        old='<article class="ss-card ssp-tile">',
        new='<div class="card"><article class="ss-card ssp-tile">',
        test_file=WAREHOUSE_TEST,
        filter='test_one_card_shell_and_one_media_frame_per_place',
    ),
    Mutation(
        name='the media frame is written twice, so one loop produces two frames per place',
        path=WAREHOUSE_VIEW,
        old='<span class="ssp-media ssp-media--empty" aria-hidden="true">',
        new='<span class="ssp-media ssp-media--empty" aria-hidden="true"></span>\n                            <span class="ssp-media ssp-media--empty" aria-hidden="true">',
        test_file=WAREHOUSE_TEST,
        filter='test_one_card_shell_and_one_media_frame_per_place',
    ),
    Mutation(
        name='the warehouse name loses its destination, becoming a dead link again',
        path=WAREHOUSE_VIEW,
        old="<a class=\"ssp-tile__link\" href=\"{{ route('warehouses.edit', $warehouse['id']) }}\">",
        new='<a class="ssp-tile__link" title="{{ $warehouse[\'name\'] }}">',
        test_file=WAREHOUSE_TEST,
        filter='test_the_name_is_the_product_name_and_a_real_link_to_edit',
    ),
    Mutation(
        name='the tile heading drops back to an h6 element',
        path=WAREHOUSE_VIEW,
        old='<h2 class="ss-card__title h6 mb-0 ssp-tile__name">',
        new='<h6 class="ss-card__title mb-0 ssp-tile__name">',
        test_file=WAREHOUSE_TEST,
        filter='test_the_name_is_the_product_name_and_a_real_link_to_edit',
    ),
    Mutation(
        name='the Code fact puts its value before its key again',
        path=WAREHOUSE_VIEW,
        old="<dt class=\"ss-deflist__key\">{{ __('Code') }}</dt>",
        new="<dd class=\"ss-deflist__val\">{{ __('Code') }}</dd>",
        test_file=WAREHOUSE_TEST,
        filter='test_the_facts_are_a_definition_list_with_the_key_before_the_value',
    ),
    Mutation(
        name='the order-of-use figure loses ss-num, so an Arabic page reorders it',
        path=WAREHOUSE_VIEW,
        old='<dd class="ss-deflist__val"><span class="ss-num">{{ $warehouse[\'priority\'] }}</span></dd>',
        new='<dd class="ss-deflist__val">{{ $warehouse[\'priority\'] }}</dd>',
        test_file=WAREHOUSE_TEST,
        filter='test_the_order_of_use_figure_stays_left_to_right',
    ),
    Mutation(
        name='the in-use badge hard-codes its tone, so the painted and stated states can diverge',
        path=WAREHOUSE_VIEW,
        old=':tone="$warehouse[\'is_active\'] ? \'success\' : \'neutral\'"',
        new=':tone="\'success\'"',
        test_file=WAREHOUSE_TEST,
        filter='test_the_in_use_state_is_a_badge_keyed_on_is_active',
    ),
    Mutation(
        name='the empty catalogue renders an empty grid with no sentence',
        path=WAREHOUSE_VIEW,
        old='@if (count($warehouses) === 0)',
        new='@if (false)',
        test_file=WAREHOUSE_TEST,
        filter='test_an_empty_screen_says_what_to_do',
    ),
    Mutation(
        name='the warehouse index stops pushing the stylesheet and renders unstyled .ssp- markup',
        path=WAREHOUSE_VIEW,
        old="    @include('layouts.includes.store-syria-premium')\n",
        new='',
        test_file=SHEET_TEST,
        filter='test_the_screens_that_need_the_sheet_push_the_include',
    ),
]


if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
