#!/usr/bin/env python3
"""`PRD-006` -- the mutation roster for the placed collection reaching the storefront.

«وربطها بالثيمات» shipped with a merchant screen, four slot tokens, a placements table and a
tested resolver, and NO storefront: `ProductCollectionResolver` appeared in no file under
`resources/views/` or `themes/` before this slice. This roster covers the slice that rendered it --
the resolver's one storefront entry point and its theme rule, the shared partial's four absence
guards and its two layouts, and the eight include sites across three themes and two pages.

Each mutation restores a shape that was either the pre-slice behaviour or a plausible
simplification of the new code. A survivor means the corresponding case asserts something weaker
than it reads.
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__))))

from mutate import Mutation, run, check  # noqa: E402

RESOLVER = 'app/Services/ProductCollectionResolver.php'
PARTIAL = 'resources/views/front_end/partials/collection-slot.blade.php'

# THE PER-THEME HOME SEQUENCE AND ITS ORDERABLE SUBSET LIVE HERE SINCE 2026-12-06, NOT IN THE
# THEME VIEWS. `P03-B-06` moved both literals out of all three `main_file.blade.php` files into
# this catalogue because the merchant's reorder screen became a second reader of them; each view
# now calls `StorefrontSectionOrder::blocksFor()` / `::orderableFor()`. Mutations 11-14 and 17
# quoted the literals where they used to stand and matched ZERO times from that day until
# 2026-12-16 -- five of this roster's seventeen arms measuring nothing, while the roster's own
# `--check` printed the fact and then exited 0 because its `__main__` discarded the status. The
# claims below are unchanged: a slot removed from `blocks` still leaves that theme's home page
# without it, because the view renders whatever the catalogue hands it. The three
# `themes/<theme>/views/main_file.blade.php` constants went with those arms -- no arm named them
# any more, and a path constant pointing at a file nothing mutates is the same dangling key.
SECTIONS = 'app/Support/Theme/StorefrontSectionOrder.php'
PRODUCT_PAGE = 'resources/views/front_end/pages/product-detail.blade.php'
SHOP_PAGE = 'resources/views/front_end/pages/product-list.blade.php'

TEST = 'tests/Feature/Storefront/ProductCollectionStorefrontSlotTest.php'

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # the resolver's storefront entry point
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='1. the entry point takes the stored theme column, not the rendered theme',
        path=RESOLVER,
        old="""        return self::slotContent($store->id, self::renderedTheme($store), $slot, $limit);""",
        new="""        return self::slotContent($store->id, (string) ($store->theme_id ?? ''), $slot, $limit);""",
        test_file=TEST,
        filter='test_a_themeless_store_renders_the_placement_its_merchant_was_offered',
    ),
    Mutation(
        name='2. the theme rule drops its fallback, so a themeless store resolves nothing',
        path=RESOLVER,
        old="""        return $chosen !== '' ? $chosen : (string) config('theme.active', 'stylique');""",
        new="""        return $chosen;""",
        test_file=TEST,
        filter='test_a_themeless_store_renders_the_placement_its_merchant_was_offered',
    ),
    Mutation(
        name='3. the theme rule ALWAYS answers the default, ignoring the merchant\'s choice',
        path=RESOLVER,
        old="""        return $chosen !== '' ? $chosen : (string) config('theme.active', 'stylique');""",
        new="""        return (string) config('theme.active', 'stylique');""",
        test_file=TEST,
        filter='test_every_theme_renders_a_home_placement',
    ),
    Mutation(
        name='4. the entry point accepts a non-store, so a page with no $store queries anyway',
        path=RESOLVER,
        old="""        if (! is_object($store) || empty($store->id)) {
            return [];
        }""",
        new="""        if (false) {
            return [];
        }""",
        test_file='tests/Unit/Catalogue/ProductCollectionStorefrontEntryTest.php',
        filter='test_a_page_with_no_store_asks_for_nothing',
    ),

    # ---------------------------------------------------------------------------------------------
    # the partial: the four absence guards and the two layouts
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='5. an empty collection prints its heading with nothing under it',
        path=PARTIAL,
        old="""    @continue ($ssSlotRow['products']->isEmpty() || trim($ssSlotRow['heading']) === '')""",
        new="""    @continue (false)""",
        test_file=TEST,
        filter='test_a_collection_that_selects_nothing_renders_no_empty_heading',
    ),
    Mutation(
        name='6. the partial renders a slot it was not asked for',
        path=PARTIAL,
        old="""        (string) ($ssSlot ?? ''),""",
        new="""        \\App\\Support\\Catalogue\\CollectionSlot::HOME_FEATURED,""",
        test_file=TEST,
        filter='test_a_placement_in_one_slot_does_not_render_in_another',
    ),
    Mutation(
        name='7. the sidebar gets the product-card grid instead of the narrow list',
        path=PARTIAL,
        old="""    $ssSlotLayout = ($ssSlotLayout ?? 'row') === 'list' ? 'list' : 'row';""",
        new="""    $ssSlotLayout = 'row';""",
        test_file=TEST,
        filter='test_the_shop_page_renders_its_sidebar_slot_as_a_list',
    ),
    Mutation(
        name="8. the heading ignores the merchant's own wording",
        path=PARTIAL,
        old="""            <h2 class="font-bold text-2xl md:text-3xl lg:mb-8 mb-4">{{ $ssSlotRow['heading'] }}</h2>""",
        new="""            <h2 class="font-bold text-2xl md:text-3xl lg:mb-8 mb-4">{{ $ssSlotRow['placement']->collection->name ?? '' }}</h2>""",
        test_file=TEST,
        filter='test_the_merchants_heading_overrides_the_collection_name_and_is_not_translated',
    ),
    Mutation(
        name="9. the heading is passed through the English lookup",
        path=PARTIAL,
        old="""            <h2 class="font-bold text-2xl md:text-3xl lg:mb-8 mb-4">{{ $ssSlotRow['heading'] }}</h2>""",
        new="""            <h2 class="font-bold text-2xl md:text-3xl lg:mb-8 mb-4">{{ __($ssSlotRow['heading']) }}</h2>""",
        test_file=TEST,
        filter='test_the_merchants_heading_overrides_the_collection_name_and_is_not_translated',
        # A SURVIVOR BY CONSTRUCTION AND DECLARED AS ONE, the same shape as `PRD-004`'s #10: `__()`
        # on a key with no translation returns the key, so an Arabic heading with no `ar.json`
        # entry comes out identical. The case that would catch it cannot exist without adding a
        # translation of a merchant's own words, which is the thing the rule forbids. Declared so
        # the harness reports it if the lookup ever starts transforming its input.
        expected='survives',
    ),
    Mutation(
        name='10. the slot renders every product the collection selects',
        path=PARTIAL,
        old="""        (int) ($ssSlotLimit ?? 8)""",
        new="""        9999""",
        test_file=TEST,
        filter='test_the_limit_caps_the_products_a_slot_renders',
    ),

    # ---------------------------------------------------------------------------------------------
    # the eight include sites
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="11. stylique's home page loses both slots from its sequence",
        path=SECTIONS,
        old="""                    'slider', 'logo', 'collection', 'product', 'category',
                    'bestseller', 'product_list', 'collection_featured', 'collection_secondary',
                    'testimonial', 'blog', 'service',""",
        new="""                    'slider', 'logo', 'collection', 'product', 'category',
                    'bestseller', 'product_list',
                    'testimonial', 'blog', 'service',""",
        test_file=TEST,
        filter='test_a_placed_collection_renders_on_the_home_page',
    ),
    Mutation(
        name="12. greentic's home page loses its featured slot",
        path=SECTIONS,
        old="""                    'featured_product', 'more_offer', 'product_list', 'collection_featured',""",
        new="""                    'featured_product', 'more_offer', 'product_list',""",
        test_file=TEST,
        filter='test_every_theme_renders_a_home_placement',
    ),
    Mutation(
        name="13. techzonix's home page loses its featured slot",
        path=SECTIONS,
        old="""                    'offer', 'service', 'product_list', 'collection_featured', 'collection_secondary',""",
        new="""                    'offer', 'service', 'product_list', 'collection_secondary',""",
        test_file=TEST,
        filter='test_every_theme_renders_a_home_placement',
    ),
    Mutation(
        name="14. stylique's second home slot is dropped",
        path=SECTIONS,
        old="""                    'bestseller', 'product_list', 'collection_featured', 'collection_secondary',""",
        new="""                    'bestseller', 'product_list', 'collection_featured',""",
        test_file=TEST,
        filter='test_the_two_home_slots_are_separate_rows',
    ),
    Mutation(
        name='15. the product page stops rendering its slot',
        path=PRODUCT_PAGE,
        old="""     @include('front_end.partials.collection-slot', ['ssSlot' => \\App\\Support\\Catalogue\\CollectionSlot::PRODUCT_RELATED])""",
        new="""     {{-- removed --}}""",
        test_file=TEST,
        filter='test_the_product_page_renders_its_own_slot',
    ),
    Mutation(
        name='16. the shop page stops rendering its sidebar slot',
        path=SHOP_PAGE,
        old="""                @include('front_end.partials.collection-slot', [
                    'ssSlot' => \\App\\Support\\Catalogue\\CollectionSlot::SHOP_SIDEBAR,
                    'ssSlotLayout' => 'list',
                    'ssSlotLimit' => 6,
                ])""",
        new="""                {{-- removed --}}""",
        test_file=TEST,
        filter='test_the_shop_page_renders_its_sidebar_slot_as_a_list',
    ),
    Mutation(
        name='17. the two home slots become merchant-orderable, so a saved order can move them',
        path=SECTIONS,
        old="""                'orderable' => [
                    'slider', 'logo', 'collection', 'product', 'category',""",
        new="""                'orderable' => [
                    'slider', 'collection_featured', 'collection_secondary', 'logo', 'collection', 'product', 'category',""",
        test_file=TEST,
        filter='test_the_two_home_slots_are_separate_rows',
        # A SURVIVOR, AND THE MEASUREMENT IS WHY THE DECISION IS A SCOPE ONE RATHER THAN A
        # CORRECTNESS ONE. `StorefrontSectionOrder::permute()` moves a block only when a SAVED
        # ordering names it, and no fixture here saves one -- so with no `theme_customize_orders`
        # row the sequence is `$ssBlocks` verbatim and both readings agree. What adding them to the
        # orderable set really costs is the editor screen needing two new labels, which is a
        # merchant-experience change and not this slice's. Declared rather than tested, because a
        # test asserting "a merchant cannot drag these" would be asserting the absence of a feature
        # nobody has asked for.
        expected='survives',
    ),
]

if __name__ == '__main__':
    # `sys.exit`, AND IT IS THE REASON FIVE DEAD ANCHORS SURVIVED IN A REGISTERED ROSTER.
    # `ShopperFavouritesMutationRosterIsLiveTest` asserts `exec(... --check)` exits 0; this block
    # called `check()` for its PRINTED output and threw the status away, so the roster reported
    # five anchors that "prove NOTHING" and the gate read a clean exit. A ratchet keyed on an exit
    # code is only as honest as the code the script returns.
    if '--check' in sys.argv:
        sys.exit(check(MUTATIONS))

    sys.exit(run(MUTATIONS, command=['vendor/bin/phpunit']))
