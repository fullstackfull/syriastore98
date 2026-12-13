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
