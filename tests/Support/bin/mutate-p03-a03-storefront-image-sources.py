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
