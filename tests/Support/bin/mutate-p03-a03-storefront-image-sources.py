#!/usr/bin/env python3
"""
`P03-A-03` -- THE STOREFRONT'S BROKEN IMAGE SOURCES. The mutation group for the fix and for the
census that could not see it.

Every mutation reverts one site to exactly what shipped before 2026-12-13 and names the test that
must notice. Two of them exist because of what the ORIGINAL instrument could not see, and those are
the two worth reading:

  * `cart-sidebar-get-file` reverts the cart line image to `get_file($product->image)`. The
    pre-existing census would have stayed GREEN through it -- `cart-list-sidebar.blade.php` was off
    its eleven-view list -- and an empty-src assertion would ALSO have stayed green, because
    `ApiController::cart_list()` falls back to a single SPACE and `get_file(' ')` does not take its
    `empty($path)` early return. Only an instrument that asks whether the URL RESOLVES sees it.

  * `fallback-card-get-file` reverts the FOURTH copy of the product card. Its three theme siblings
    were on the old list; this one carried a literal entry of the census's own `$bare` array and was
    invisible for the one reason a census of that shape is always wrong -- the list of PLACES to
    look was written by hand.

Run:  python3 tests/Support/bin/mutate-p03-a03-storefront-image-sources.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import mutate  # noqa: E402
from mutate import Mutation  # noqa: E402

RENDERED = 'tests/Feature/Storefront/StorefrontEmptyImageSrcTest.php'
CENSUS = 'tests/Feature/Storefront/StorefrontImageFallbackTest.php'
RENDERED_SIZES = 'tests/Feature/Storefront/StorefrontResponsiveImageRendersTest.php'
OBSERVER = 'tests/Feature/Storefront/StorefrontImageVariantObserverTest.php'

MUTATIONS = [
    Mutation(
        name='cart-sidebar-get-file',
        path='resources/views/front_end/pages/cart-list-sidebar.blade.php',
        old='src="{{ storefront_image($product->image) }}" alt="{{ $product->name }}"',
        new='src="{{ get_file($product->image) }}" alt="{{ $product->name }}"',
        test_file=RENDERED,
        filter='test_the_cart_and_checkout_panels_point_every_image_at_a_real_file',
    ),
    Mutation(
        name='checkout-panel-get-file',
        path='resources/views/front_end/pages/checkout-cart-list.blade.php',
        old='src="{{ storefront_image($product->image) }}" alt="cart-image"',
        new='src="{{ get_file($product->image) }}" alt="cart-image"',
        test_file=RENDERED,
        filter='test_the_cart_and_checkout_panels_point_every_image_at_a_real_file',
    ),
    Mutation(
        name='wishlist-get-file',
        path='resources/views/front_end/common/wish_list.blade.php',
        old='src="{{ storefront_image($wishlist->ProductData->cover_image_path ?? null) }}"',
        new="src=\"{{ get_file($wishlist->ProductData->cover_image_path ?? '') }}\"",
        test_file=RENDERED,
        filter='test_the_wishlist_panel_points_every_image_at_a_real_file',
    ),
    Mutation(
        name='article-byline-invented-author',
        path='resources/views/front_end/pages/article.blade.php',
        old='<span>{{ $store->name }}</span>',
        new="<span>{{ ucwords($user->name ?? 'Emma Wilson') }}</span>",
        test_file=RENDERED,
        filter='test_the_article_page_names_no_author_the_data_cannot_supply',
    ),
    Mutation(
        name='article-related-image-dead-default',
        path='resources/views/front_end/pages/article.blade.php',
        old='src="{{ storefront_image($blog->cover_image_path) }}" alt="article-image"',
        new="src=\"{{ get_file($blog->cover_image_path ?? 'assets/images/article-1.png') }}\" alt=\"article-image\"",
        test_file=RENDERED,
        filter='test_the_article_page_points_every_image_at_a_real_file',
    ),
    # The same revert, seen by the OTHER instrument: the literal case reads source, so it catches a
    # fallback that names a file nobody shipped even on a view no test renders.
    Mutation(
        name='article-related-image-dead-default-in-census',
        path='resources/views/front_end/pages/article.blade.php',
        old='src="{{ storefront_image($blog->cover_image_path) }}" alt="article-image"',
        new="src=\"{{ get_file($blog->cover_image_path ?? 'assets/images/article-1.png') }}\" alt=\"article-image\"",
        test_file=CENSUS,
        filter='test_every_literal_image_path_a_storefront_view_names_exists',
    ),
    Mutation(
        name='fallback-card-get-file',
        path='resources/views/components/product-card.blade.php',
        old='<img src="{{ storefront_image($product->cover_image_path) }}"',
        new='<img src="{{ get_file($product->cover_image_path)}}"',
        test_file=CENSUS,
        filter='test_no_merchant_owned_picture_is_rendered_with_a_bare_get_file',
    ),
    Mutation(
        name='complement-rail-get-file',
        path='resources/views/front_end/partials/complement-rail.blade.php',
        old='src="{{ storefront_image($ssSuggestedProduct->cover_image_path ?? null) }}"',
        new="src=\"{{ get_file($ssSuggestedProduct->cover_image_path ?? '') }}\"",
        test_file=CENSUS,
        filter='test_no_merchant_owned_picture_is_rendered_with_a_bare_get_file',
    ),
    Mutation(
        name='greentic-slider-asset-on-a-stored-path',
        path='themes/greentic/views/front_end/common/product_slider.blade.php',
        old='src="{{ storefront_image($product->cover_image_path) }}"',
        new="src=\"{{ asset($product->cover_image_path ?? 'themes/greentic/assets/images/product-01.png') }}\"",
        test_file=CENSUS,
        filter='test_no_merchant_owned_picture_is_rendered_with_a_bare_get_file',
    ),
    Mutation(
        name='techzonix-partner-logo-dead-default',
        path='themes/techzonix/views/main_file.blade.php',
        old="src=\"{{ get_file($logo['image']) }}\"",
        new="src=\"{{ get_file($logo['image']) ?? asset('assets/images/partner-logo-1.png') }}\"",
        test_file=CENSUS,
        filter='test_every_literal_image_path_a_storefront_view_names_exists',
    ),
    Mutation(
        name='stylique-blog-card-dead-default',
        path='themes/stylique/views/components/blog-card.blade.php',
        old='{{ storefront_image($blog->cover_image_path) }}',
        new="{{ storefront_image($blog->cover_image_path) ?? asset('assets/images/blog-image1.png') }}",
        test_file=CENSUS,
        filter='test_every_literal_image_path_a_storefront_view_names_exists',
    ),
    Mutation(
        name='social-icon-strip-dead-default',
        path='resources/views/front_end/sections/order_detail.blade.php',
        old='asset($section->footer->section->footer_link->social_icon->{$i}->image)',
        new="asset($section->footer->section->footer_link->social_icon->{$i}->image ?? 'themes/' . $currentTheme . '/assets/images/youtube.svg')",
        test_file=CENSUS,
        filter='test_every_literal_image_path_a_storefront_view_names_exists',
    ),
    Mutation(
        name='social-icon-strip-dead-default-auction-copy',
        path='resources/views/front_end/pages/auction_order_detail.blade.php',
        old='asset($section->footer->section->footer_link->social_icon->{$i}->image)',
        new="asset($section->footer->section->footer_link->social_icon->{$i}->image ?? 'themes/' . $currentTheme . '/assets/images/youtube.svg')",
        test_file=CENSUS,
        filter='test_every_literal_image_path_a_storefront_view_names_exists',
    ),
    # ---------------------------------------------------------------------------------------
    # GAP-274's SECOND HALF -- the fixed-width thumbnails now delivered through a <picture>.
    # ---------------------------------------------------------------------------------------
    Mutation(
        name='drawer-borrows-the-line-figure',
        path='resources/views/front_end/pages/cart-list-sidebar.blade.php',
        old='StorefrontImageSizes::DRAWER_THUMBNAIL',
        new='StorefrontImageSizes::LINE_THUMBNAIL',
        test_file=RENDERED_SIZES,
        filter='test_every_cart_surface_offers_webp_at_its_own_declared_width',
    ),
    # The same mutation seen by the SOURCE census, which counts how many wraps use each figure. One
    # instrument reads the rendered attribute and the other the declaration; the drawer sharing the
    # line figure is the one mistake that looks right on every surface, so both must see it.
    Mutation(
        name='drawer-borrows-the-line-figure-in-census',
        path='resources/views/front_end/pages/cart-list-sidebar.blade.php',
        old='StorefrontImageSizes::DRAWER_THUMBNAIL',
        new='StorefrontImageSizes::LINE_THUMBNAIL',
        test_file='tests/Unit/Ui/StorefrontPictureSourceTest.php',
        filter='test_every_sizes_argument_is_a_measured_constant',
    ),
    # THIS ONE SURVIVED ITS FIRST TARGET AND THE SURVIVOR WAS THE FINDING.
    # `StorefrontResponsiveImageRendersTest` builds its expectation by READING the constant, so
    # changing `5rem` to `92vw` moved both sides at once and the rendered case stayed green -- a
    # case that takes its expectation from the thing under test cannot see that thing change.
    # `test_the_fixed_width_figures_are_the_boxes_they_claim_to_be` was written in response and
    # names the three values literally; this mutation is pointed at it.
    Mutation(
        name='line-figure-over-declared-as-a-viewport-fraction',
        path='app/Support/Storefront/StorefrontImageSizes.php',
        old="public const LINE_THUMBNAIL = '5rem';",
        new="public const LINE_THUMBNAIL = '92vw';",
        test_file='tests/Unit/Ui/StorefrontPictureSourceTest.php',
        filter='test_the_fixed_width_figures_are_the_boxes_they_claim_to_be',
    ),
    # AND THE BOX ITSELF, the other half of the same pair: a figure is only right while the class it
    # was read off is still there, and no other instrument reads that class.
    Mutation(
        name='cart-line-box-silently-widened',
        path='resources/views/front_end/pages/cart-list.blade.php',
        old='<div class="h-20 w-20 flex-shrink-0 border bg-gray-100 rounded-lg">',
        new='<div class="h-32 w-32 flex-shrink-0 border bg-gray-100 rounded-lg">',
        test_file='tests/Unit/Ui/StorefrontPictureSourceTest.php',
        filter='test_the_fixed_width_figures_are_the_boxes_they_claim_to_be',
    ),
    Mutation(
        name='checkout-panel-loses-its-source',
        path='resources/views/front_end/pages/checkout-cart-list.blade.php',
        old="{!! storefront_webp_source($product->image, \\App\\Support\\Storefront\\StorefrontImageSizes::LINE_THUMBNAIL, $store->id ?? null) !!}",
        new='',
        test_file=RENDERED_SIZES,
        filter='test_every_cart_surface_offers_webp_at_its_own_declared_width',
    ),
    Mutation(
        name='complement-rail-borrows-the-line-figure',
        path='resources/views/front_end/partials/complement-rail.blade.php',
        old='StorefrontImageSizes::COMPLEMENT_THUMBNAIL',
        new='StorefrontImageSizes::LINE_THUMBNAIL',
        test_file='tests/Unit/Ui/StorefrontPictureSourceTest.php',
        filter='test_every_sizes_argument_is_a_measured_constant',
    ),
    # THE ADDITIVE CONTRACT, which is the one a reader is most likely to "simplify" away: a
    # `<source>` must not be offered for an image with no variants, or the browser fetches a 404 and
    # shows nothing where it used to show the original.
    # A DECLARED SURVIVOR, and the equivalence is the point rather than an excuse.
    # `storefront_webp_source()` has TWO independent early returns: this one, and `if ($candidates
    # === []) return ''` after the loop. With no variants the loop adds no candidate, so the second
    # guard answers identically and the mutation changes nothing observable. Kept as a permanent
    # control: if it ever reads CAUGHT, the second guard has gone and the first is now load-bearing
    # on its own, which is worth a reader's attention.
    Mutation(
        name='source-offered-even-with-no-variants',
        path='app/Helper/helper.php',
        old="""        if ($variants === []) {
            return '';
        }""",
        new="""        if ($variants === [] && false) {
            return '';
        }""",
        test_file=RENDERED_SIZES,
        filter='test_a_basket_line_with_no_variants_renders_with_no_source_at_all',
        expected='survives',
    ),
    # SO THE CONTRACT IS GUARDED BY A MUTATION THAT IS NOT EQUIVALENT. Disabling the SECOND guard
    # alone would be equivalent too -- the first short-circuits before the loop -- so the first
    # guard is made to RETURN A SOURCE instead, which is what "the wrap is additive" forbids: a
    # `<source>` with an empty srcset makes the browser fetch the current page as an image and show
    # nothing, where it used to show the merchant's original.
    Mutation(
        name='source-offered-with-an-empty-srcset',
        path='app/Helper/helper.php',
        old="""        if ($variants === []) {
            return '';
        }""",
        new="""        if ($variants === []) {
            return '<source type="image/webp" srcset="" sizes="' . e($sizes) . '">';
        }""",
        test_file=RENDERED_SIZES,
        filter='test_a_basket_line_with_no_variants_renders_with_no_source_at_all',
    ),
    # THE INSTRUMENT'S OWN CALIBRATION. If the resolver stops reading the repository root, every
    # `/avatar.png` and `/themes/<t>/assets/...` in the storefront reads as broken and the whole
    # group starts reporting findings that are not there -- which is the direction that wastes a
    # reader's day rather than the direction that hides a defect.
    # =============================================================================================
    # THE THIRD SLICE: the four NON-PRODUCT tables, whose columns had no generation point at all.
    # =============================================================================================
    #
    # THESE SEVEN EXIST BECAUSE THE FAILURE MODE IS A GREEN PAGE. `storefront_webp_source()` returns
    # an EMPTY STRING when a path has no variants, so a `<picture>` over an ungenerated column
    # renders a perfectly valid page that delivers nothing but the original -- the markup ratchet
    # passes, the generation tests pass (they only ever drove products), and the feature is off.
    # Every one below breaks one link of that chain and names the test that must see it.
    Mutation(
        name='observer-not-registered-for-brands',
        path='app/Providers/AppServiceProvider.php',
        old=r"\App\Models\ProductBrand::observe(\App\Observers\StorefrontImageVariantObserver::class);",
        new=r"// \App\Models\ProductBrand::observe(\App\Observers\StorefrontImageVariantObserver::class);",
        test_file=OBSERVER,
        filter='test_the_observer_is_bound_to_every_model_it_declares_a_column_for',
    ),
    # AND THE SAME DELETION SEEN FROM THE OTHER SIDE. The binding case asks the DISPATCHER; this one
    # asks whether the declaration and the registration still agree. Both must answer, because a
    # registration can be live while the map is empty (generates nothing, silently) and a map can be
    # full while the registration is gone (never runs).
    Mutation(
        name='observer-not-registered-for-brands-seen-from-the-map',
        path='app/Providers/AppServiceProvider.php',
        old=r"\App\Models\ProductBrand::observe(\App\Observers\StorefrontImageVariantObserver::class);",
        new=r"// \App\Models\ProductBrand::observe(\App\Observers\StorefrontImageVariantObserver::class);",
        test_file=OBSERVER,
        filter='test_the_declared_models_are_the_registered_ones',
    ),
    # THE COLUMN MAP IS THE OTHER HALF: a model registered with no entry here loops over an empty
    # list and generates nothing at all, which from a storefront is indistinguishable from a
    # merchant who uploaded no image.
    # THIS ONE SURVIVED FIRST TIME AND THE SURVIVAL IS WHY `test_the_column_map_is_the_measured_one`
    # EXISTS. Every case in that file built its expectation by iterating `COLUMNS`, so dropping a
    # column removed the assertion about it at the same moment: 10 assertions, all green, with the
    # category icon no longer generating anything. Both targets are kept -- the literal pin sees the
    # map change, and the generation case (which now iterates a literal list of its own) sees the
    # consequence.
    Mutation(
        name='category-icon-dropped-from-the-column-map',
        path='app/Observers/StorefrontImageVariantObserver.php',
        old="Category::class => ['image_path', 'icon_path'],",
        new="Category::class => ['image_path'],",
        test_file=OBSERVER,
        filter='test_the_column_map_is_the_measured_one',
    ),
    Mutation(
        name='category-icon-dropped-from-the-column-map-seen-in-the-files',
        path='app/Observers/StorefrontImageVariantObserver.php',
        old="Category::class => ['image_path', 'icon_path'],",
        new="Category::class => ['image_path'],",
        test_file=OBSERVER,
        filter='test_a_new_row_gets_variants_for_every_picture_column_it_declares',
    ),
    # `created` IS NOT REDUNDANT WITH `saved`, and this is the mutation that proves it rather than
    # the docblock that asserts it: `performInsert()` never calls `syncChanges()`, so `wasChanged()`
    # is FALSE for every column of a freshly created row and a `saved`-only observer generates
    # nothing for a new category, brand, blog or testimonial.
    Mutation(
        name='created-hook-removed-so-only-changes-generate',
        path='app/Observers/StorefrontImageVariantObserver.php',
        old="""    public function created(object $model): void
    {
        foreach (self::columnsFor($model) as $column) {
            $this->generateFor($model, $column);
        }
    }""",
        new="""    public function created(object $model): void
    {
        // mutation: rely on `saved` alone
    }""",
        test_file=OBSERVER,
        filter='test_a_new_row_gets_variants_for_every_picture_column_it_declares',
    ),
    # AND THE GUARD IN THE OTHER DIRECTION. Without `wasChanged()` every save of a category -- a
    # rename, a status flip, a merchant reordering the home page -- re-runs up to ten `gd` resizes.
    # Idempotence does not make that free; it makes it silent.
    Mutation(
        name='saved-hook-generates-on-every-save',
        path='app/Observers/StorefrontImageVariantObserver.php',
        old="            if ($model->wasChanged($column)) {",
        new="            if (true) {",
        test_file=OBSERVER,
        filter='test_a_save_that_does_not_touch_the_picture_generates_nothing',
    ),
    # THE STORE COMES FROM THE ROW, AND THE FIRST ATTEMPT AT THIS MUTATION TAUGHT SOMETHING WORTH
    # KEEPING. Handing `generate()` a NULL store id was aimed at the confinement case and SURVIVED
    # it -- correctly: `ImageVariants::generate()` refuses a null store outright
    # (`if ($storeId === null) { return self::existing(...); }`), so nothing is written either way
    # and the two behaviours are identical FOR THAT CASE. The defence against a null owner lives in
    # `ImageVariants`, not in the observer, and a mutation aimed at the wrong layer reads as a gap
    # in the test rather than as a fact about the code. What a null really breaks is generation for
    # EVERY row, which is where this now points.
    Mutation(
        name='store-not-taken-from-the-row',
        path='app/Observers/StorefrontImageVariantObserver.php',
        old="            self::storeOf($model->store_id ?? null)",
        new="            null",
        test_file=OBSERVER,
        filter='test_a_new_row_gets_variants_for_every_picture_column_it_declares',
    ),
    # AND THE SHAPE THAT REALLY DEFEATS THE CONFINEMENT: deriving the owner from the PATH instead of
    # from the row. CLAUDE.md records a tenant predicate built from caller-supplied input as the
    # shape of four separate defects, and this is the one line in the observer where that choice is
    # made for five columns at once -- a path naming another tenant's folder would then "prove" that
    # tenant owns it and the resize would land in their directory.
    Mutation(
        name='store-taken-from-the-path-instead-of-the-row',
        path='app/Observers/StorefrontImageVariantObserver.php',
        old="            self::storeOf($model->store_id ?? null)",
        new="            self::storeOf(explode('/', (string) ($model->{$column} ?? ''))[1] ?? null)",
        test_file=OBSERVER,
        filter='test_a_row_whose_picture_lives_in_another_tenants_folder_gets_nothing',
    ),
    # THE RENDERED END OF THE CHAIN, per theme. There are three `main_file.blade.php` copies and
    # each wraps a different set, so a single-theme assertion proves at most a third of this; the
    # case this names renders all three with the view finder's memo cleared between them.
    Mutation(
        name='techzonix-category-icon-unwrapped',
        path='themes/techzonix/views/main_file.blade.php',
        old="{!! storefront_webp_source($category->icon_path, \\App\\Support\\Storefront\\StorefrontImageSizes::CATEGORY_ICON_INSET, $category->store_id ?? null) !!}",
        new="",
        test_file=OBSERVER,
        filter='test_each_theme_home_page_offers_webp_for_the_elements_it_wraps',
    ),
    # THE PADDING REALLY COMES OUT OF THE BOX. techzonix's icon is `h-16 w-16 ... p-3`, so its
    # content box is 4rem - 1.5rem = 2.5rem, not 4rem -- `box-sizing: border-box` from Tailwind's
    # preflight. Declaring the outer width over-serves by 60%, which is the exact failure the
    # constants' docblock says an invented figure produces, and no rendered assertion can see it
    # because both values are valid CSS.
    Mutation(
        name='inset-icon-declared-as-its-outer-box',
        path='app/Support/Storefront/StorefrontImageSizes.php',
        old="public const CATEGORY_ICON_INSET = '2.5rem';",
        new="public const CATEGORY_ICON_INSET = '4rem';",
        test_file='tests/Unit/Ui/StorefrontPictureSourceTest.php',
        filter='test_the_fixed_width_figures_are_the_boxes_they_claim_to_be',
    ),
    # THE TWO AVATAR FIGURES ARE NOT INTERCHANGEABLE. greentic and stylique draw `w-12`, techzonix
    # `w-16`; giving all three the same constant leaves every structural assertion green while one
    # theme declares a box a third wrong.
    Mutation(
        name='techzonix-avatar-given-the-small-figure',
        path='themes/techzonix/views/main_file.blade.php',
        old='StorefrontImageSizes::REVIEWER_AVATAR_LARGE',
        new='StorefrontImageSizes::REVIEWER_AVATAR',
        test_file='tests/Unit/Ui/StorefrontPictureSourceTest.php',
        filter='test_every_sizes_argument_is_a_measured_constant',
    ),
    # THE SIXTH LINE THUMBNAIL, the customer's own order list. Its `<source>` is the only one in the
    # set whose path comes out of an ORDER's `product_json` rather than off a product row, and it is
    # reached through a JSON-wrapped AJAX fragment -- so it is the one wrap a page-level render would
    # not have seen at all.
    Mutation(
        name='order-list-thumbnail-unwrapped',
        path='resources/views/front_end/pages/order_list_filter.blade.php',
        old="{!! storefront_webp_source($product['image'] ?? null, \\App\\Support\\Storefront\\StorefrontImageSizes::LINE_THUMBNAIL, $store->id ?? null) !!}",
        new="",
        test_file=RENDERED_SIZES,
        filter='test_the_customers_own_order_list_offers_webp_for_its_line_thumbnail',
    ),
    # AND THE STORE REALLY HAS TO REACH IT -- THOUGH NOT FOR THE REASON FIRST WRITTEN, AND THIS
    # MUTATION IS HOW THAT WAS FOUND. Aimed at the ordinary rendered case it SURVIVED, 12 assertions
    # green: `ImageVariants::existing($path, null)` still finds this store's own variants, because
    # with no store id `candidates()` asks only "is this A store folder" rather than "is it THIS
    # store's". For an honest path the two are indistinguishable and no assertion about the store's
    # own thumbnail can separate them. The argument is a TENANCY control, not a lookup detail, so it
    # is driven by the case that puts another tenant's uploads path into the order's `product_json`
    # -- where passing the id returns an empty string and a null would publish a srcset of another
    # merchant's files.
    Mutation(
        name='order-list-thumbnail-store-dropped',
        path='resources/views/front_end/pages/order_list_filter.blade.php',
        old="StorefrontImageSizes::LINE_THUMBNAIL, $store->id ?? null)",
        new="StorefrontImageSizes::LINE_THUMBNAIL, $undefinedStore->id ?? null)",
        test_file=RENDERED_SIZES,
        filter='test_an_order_line_naming_another_tenants_upload_is_offered_no_source',
    ),
    Mutation(
        name='instrument-forgets-the-repository-root',
        path=RENDERED,
        old='if ($path === \'\' || ! (file_exists(base_path($path)) || file_exists(public_path($path)))) {',
        new='if ($path === \'\' || ! file_exists(public_path($path))) {',
        test_file=RENDERED,
        filter='test_the_instrument_sees_each_shape_the_storefront_really_emits',
    ),
]

if __name__ == '__main__':
    sys.exit(mutate.main(MUTATIONS) if hasattr(mutate, 'main') else mutate.run(MUTATIONS))
