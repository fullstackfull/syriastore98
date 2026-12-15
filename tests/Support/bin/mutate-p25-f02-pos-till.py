#!/usr/bin/env python3
"""
PROVE THE POS TILL'S COMPOSITION AND ITS THREE REPAIRS ARE ASSERTED, NOT MERELY DESCRIBED
(P2.5-F-02).

Every claim the slice makes is reverted on purpose, and each revert is a shape the till really had
before it -- none is invented. Two of them are reverts of a STYLESHEET rather than a view, which is
where the stepper repair had to live, and one is a revert of a CITATION anchor.

  1-2. THE STEPPER. Mutation 1 puts `bg-primary` back on the decrement button, whose
     `background-color` never painted anything and whose `color: var(--bs-white)` is what made the
     glyph white on a 15% brand tint -- 1.12:1 to 1.28:1 across all ten presets in light mode.
     Mutation 2 drops `ss-pos-cart` from the cart container, which silently un-applies the repair
     for BOTH row builders while leaving the stylesheet looking correct.

  3. THE SPECIFICITY. Mutation 3 shortens the design-system selector to the host's own five
     classes. The repair then wins only by link order rather than outright, which is the cascade
     arithmetic this project has already been bitten by -- and nothing VISIBLE changes, so a look
     cannot catch it.

  4. THE TAX CHIP. Mutation 4 restores `badge badge-primary`: hard-coded #10B77F on #E9FFDF in both
     schemes, 2.45:1.

  5. THE HEADING OUTLINE. Mutation 5 puts a section title back to `<h3>`, one level below the page
     `<h1>` the layout emits.

  6. THE BARE ENGLISH STRING. Mutation 6 restores `<th>Action</th>`, untranslatable in an Arabic
     store.

  7. THE STEPPER'S NAME. Mutation 7 drops the decrement button's `aria-label`, leaving an input
     whose accessible name is the single character `-`.

  8. THE NAMELESS REQUIRED FIELD. Mutation 8 puts the discount field's `<span>` back in place of
     its `<label for>`, which is the state in which a `required` input had no accessible name.

  9. THE FAIL-OPEN ORDERING. Mutation 9 moves the store guard back BELOW the accumulation, so a
     line the guard rejects moves the displayed Sub Total and Total. This is the one that is
     invisible on a correct basket and only shows with a foreign line in the session, which is why
     the HTTP case seeds exactly that.

 10. THE EMPTY STATE'S QUESTION. Mutation 10 keys it on the session again, so a basket of nothing
     but foreign lines draws an empty table with no message.

 11. THE DEAD CLASS. Mutation 11 puts `catgory-pad` back. It matches zero declarations in any of
     the 25 stylesheets the layout loads, so NOTHING about the page changes -- which is exactly why
     a census has to be the instrument rather than a look.

 12. THE SWEEP THAT GOES TOO FAR. Mutation 12 removes `no-found`, which has zero declarations too
     and is therefore indistinguishable from mutation 11 by any CSS census -- but the view's own
     script block binds to it, so removing it breaks the till's empty state. The two mutations
     together are the point: "no declarations" is not a licence to delete.

 13. THE THUMBNAIL'S ALT. Mutation 13 restores `alt="Image placeholder"`, announced beside the name
     cell that already carries the product.

 14. THE HOST VEHICLE, REMOVED AS AN IMPROVEMENT. Mutation 14 takes `card` off the billing panel --
     which looks like exactly the cleanup every other merchant redesign on this branch performs,
     and here drops the cart table's first-column padding and the mobile padding. The assertion
     that keeps it is the inverse of the usual one and this is what proves it bites.

 15. THE CITATION ANCHOR. Mutation 15 renames the `.payment-done-btn` handler. Four `PosController`
     docblocks, two in `PosSaleIdempotencyTest` and a Phase 02 ledger row now cite it BY NAME
     instead of by line, and this is the guard the line numbers never had.

 16. THE BIDI ISOLATION. Mutation 16 drops `<bdi>` from the product name, so a Latin product name
     inside an Arabic page is reordered around the surrounding text.

 17. A CLASS THAT DOES NOT EXIST. Mutation 17 renames the cart container's DS hook to a
     plausible-looking class the design system does not declare -- the failure that is invisible
     because the page still renders, just with none of the styling the markup claims.

    python3 tests/Support/bin/mutate-p25-f02-pos-till.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run   # noqa: E402

UNIT = 'tests/Unit/Ui/PosTillScreenCompositionTest.php'
HTTP = 'tests/Feature/Merchant/PosTillScreenRendersTest.php'
VIEW = 'resources/views/pos/index.blade.php'
SHEET = 'public/css/store-syria-ds.css'

FOUR_WAY = 'test_the_till_renders_its_composed_parts_in_both_directions_and_schemes'

MUTATIONS = [
    Mutation(
        name='1. bg-primary goes back on the decrement button',
        path=VIEW,
        old='<input type="button" value="-" class="minus"',
        new='<input type="button" value="-" class="minus bg-primary"',
        test_file=HTTP,
        filter=FOUR_WAY,
    ),
    Mutation(
        name='2. the cart container loses the hook the stylesheet repair is keyed on',
        path=VIEW,
        old='class="card-body carttable ss-pos-cart cart-product-list',
        new='class="card-body carttable cart-product-list',
        test_file=HTTP,
        filter=FOUR_WAY,
    ),
    Mutation(
        name='3. the design-system selector drops to the host chain, winning only by link order',
        path=SHEET,
        old='.product-tab-wrp .carttable.ss-pos-cart .quantity.buttons_added .minus,\n.product-tab-wrp .carttable.ss-pos-cart .quantity.buttons_added .plus {',
        new='.product-tab-wrp .carttable .quantity.buttons_added .minus,\n.product-tab-wrp .carttable .quantity.buttons_added .plus {',
        test_file=UNIT,
        filter='test_the_stepper_is_repaired_in_the_stylesheet_so_both_row_builders_are_covered',
    ),
    Mutation(
        name='4. the tax chip goes back to the host badge at 2.45:1',
        path=VIEW,
        old='<x-ss.status-badge tone="brand"\n                                                            :label="trim($value1->name . \' \' . implode(\' \', $ssRates))" />',
        new='<span class="badge badge-primary">{{ trim($value1->name . \' \' . implode(\' \', $ssRates)) }}</span>',
        test_file=HTTP,
        filter=FOUR_WAY,
    ),
    Mutation(
        name='5. the billing section title goes back to an h3',
        path=VIEW,
        old='<h2 class="ss-card__title mb-0 p-2">{{ __(\'Billing Section\') }}</h2>',
        new='<h3 class="mb-0 p-2">{{ __(\'Billing Section\') }}</h3>',
        test_file=HTTP,
        filter=FOUR_WAY,
    ),
    Mutation(
        name='6. the Action column header goes back to bare English',
        path=VIEW,
        old="<th>{{ __('Action') }}</th>",
        new='<th>Action</th>',
        test_file=UNIT,
        filter='test_no_user_facing_string_is_bare_english_and_every_key_already_existed',
    ),
    Mutation(
        name="7. the decrement button loses its accessible name",
        path=VIEW,
        old='class="minus"\n                                                        aria-label="{{ __(\'Decrease quantity\') }}"',
        new='class="minus"',
        test_file=UNIT,
        filter='test_every_control_has_an_accessible_name',
    ),
    Mutation(
        name='8. the required discount field goes back to a span that names nothing',
        path=VIEW,
        old='<span class="ss-label-line"><label for="discount"\n'
            '                                                class="ss-label">{{ __(\'Discount\') }}</label><span\n'
            '                                                class="ss-label__required" aria-hidden="true">*</span></span>',
        new='<span>Discount in our product</span>',
        test_file=UNIT,
        filter='test_every_control_has_an_accessible_name',
    ),
    Mutation(
        name='8b. the required marker becomes a bare sibling that drops to its own row',
        path=VIEW,
        old='<span class="ss-label-line"><label for="customer"\n'
            '                                        class="ss-label">{{ __(\'Customer\') }}</label><span\n'
            '                                        class="ss-label__required" aria-hidden="true">*</span></span>',
        new='<label for="customer" class="ss-label">{{ __(\'Customer\') }}</label><span'
            ' class="ss-label__required" aria-hidden="true">*</span>',
        test_file=UNIT,
        filter='test_every_control_has_an_accessible_name',
    ),
    Mutation(
        name='8c. the customer label goes back to visually hidden, orphaning its marker',
        path=VIEW,
        old='<span class="ss-label-line"><label for="customer"\n'
            '                                        class="ss-label">{{ __(\'Customer\') }}</label><span',
        new='<span class="ss-label-line"><label for="customer"\n'
            '                                        class="ss-visually-hidden">{{ __(\'Customer\') }}</label><span',
        test_file=UNIT,
        filter='test_every_control_has_an_accessible_name',
    ),
    Mutation(
        name='9. the store guard moves back below the accumulation',
        path=VIEW,
        old='@continue(!$product || getCurrentStore() != $product->store_id)',
        new='@continue(!$product)',
        test_file=HTTP,
        filter='test_a_basket_whose_only_line_belongs_to_another_store_shows_the_empty_state',
    ),
    Mutation(
        name='10. the empty state is keyed on the session again',
        path=VIEW,
        old='@if ($ssDrawnLines === 0)',
        new='@if ($ssCartLines === [])',
        test_file=HTTP,
        filter='test_a_basket_whose_only_line_belongs_to_another_store_shows_the_empty_state',
    ),
    Mutation(
        name='11. a dead class that changes nothing visible comes back',
        path=VIEW,
        old='<div class="mb-4">',
        new='<div class="button-list b-bottom catgory-pad mb-4">',
        test_file=UNIT,
        filter='test_the_nine_dead_classes_are_gone_and_were_dead_in_every_loaded_sheet',
    ),
    Mutation(
        name='12. a dead class the script block binds to is swept away with the rest',
        path=VIEW,
        old='<tr class="text-center no-found">',
        new='<tr class="text-center">',
        test_file=UNIT,
        filter='test_four_classes_dead_in_css_were_kept_because_the_script_block_binds_them',
    ),
    Mutation(
        name='13. the cart thumbnail announces "Image placeholder" again',
        path=VIEW,
        old='<img alt="" src="{{ get_file($image_url) }}"',
        new='<img alt="Image placeholder" src="{{ get_file($image_url) }}"',
        test_file=HTTP,
        filter=FOUR_WAY,
    ),
    Mutation(
        name='14. the billing panel loses the host card vehicle, as a cleanup',
        path=VIEW,
        old='<div class="sop-card billing-table card m-0 h-100">',
        new='<div class="sop-card billing-table m-0 h-100">',
        test_file=UNIT,
        filter='test_the_host_card_vehicle_is_kept_and_the_rules_that_require_it_still_exist',
    ),
    Mutation(
        name='15. the handler seven citations now name by name is renamed',
        path=VIEW,
        old="$(document).on('click', '.payment-done-btn', function(e) {",
        new="$(document).on('click', '.pos-pay-btn', function(e) {",
        test_file=UNIT,
        filter='test_the_two_handlers_other_files_cite_by_name_are_still_named_that',
    ),
    Mutation(
        name='16. the product name loses its direction isolation',
        path=VIEW,
        old='<td class="name"><bdi>{{ $details[\'name\'] }}</bdi></td>',
        new='<td class="name">{{ $details[\'name\'] }}</td>',
        test_file=HTTP,
        filter=FOUR_WAY,
    ),
    Mutation(
        name='17. the cart hook becomes a plausible class the design system never declares',
        path=VIEW,
        old='carttable ss-pos-cart cart-product-list',
        new='carttable ss-pos-till cart-product-list',
        test_file=UNIT,
        filter='test_every_design_system_class_the_till_names_is_one_that_exists',
    ),
]

if __name__ == '__main__':
    raise SystemExit(run(MUTATIONS))
