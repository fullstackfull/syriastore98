#!/usr/bin/env python3
"""
`GAP-274`'s LAST ENGINEERING HALF -- the viewport-fraction `sizes` hints. Mutation group.

Each mutation breaks one thing this slice decided and names the test that must notice. The group is
small on purpose: the slice is five `<picture>` wraps and three constants, and a battery larger than
the change is a battery most of whose mutants are equivalent.

TWO OF THEM EXIST BECAUSE OF WHAT A SOURCE CENSUS CANNOT SEE, and those are the ones worth reading:

  * `swap-the-two-collection-constants` gives the featured grid the all-collections figure and vice
    versa. `StorefrontPictureSourceTest` stays GREEN through it -- both names are on its allowlist,
    both views are in its WRAPPED map, both counts are still 1 -- because a source census reads which
    constant is named, not which box it is named beside. Only the RENDERED case, which fetches the
    page and matches each `sizes` against the grid it came out of, can tell. At 1024 the two boxes
    are 480px and 307px, so the swap over-declares one by 56%.

  * `sort-the-ladder-into-order` raises `COLLECTION_TILE`'s 1024 figure above its 768 one, which is
    what a reader "tidying" a descending list would do. Every shape assertion stays green: it is
    still `(min-width: Npx) Mpx`, still four queries and the two calcs, still Tailwind's
    breakpoints. The box really is narrower at 1024 than at 768 -- `lg:grid-cols-3` arrives before
    the container grows -- so the only thing that catches it is an assertion about the inversion
    itself.

Run:  python3 tests/Support/bin/mutate-gap274-viewport-boxes.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import mutate  # noqa: E402
from mutate import Mutation  # noqa: E402

SOURCE_CENSUS = 'tests/Unit/Ui/StorefrontPictureSourceTest.php'
RENDERED = 'tests/Feature/Storefront/StorefrontResponsiveImageRendersTest.php'
SIZES = 'app/Support/Storefront/StorefrontImageSizes.php'
COLLECTIONS = 'resources/views/front_end/pages/collection-list.blade.php'

MUTATIONS = [
    Mutation(
        name='swap-the-two-collection-constants',
        path=COLLECTIONS,
        old='StorefrontImageSizes::COLLECTION_FEATURE_TILE',
        new='StorefrontImageSizes::COLLECTION_TILE',
        test_file=RENDERED,
        filter='test_the_collection_page_offers_webp_for_both_of_its_grids',
    ),
    Mutation(
        name='sort-the-ladder-into-order',
        path=SIZES,
        old="(min-width: 1024px) 307px, (min-width: 768px) 350px",
        new="(min-width: 1024px) 360px, (min-width: 768px) 350px",
        test_file=SOURCE_CENSUS,
        filter='test_the_viewport_fraction_sizes_end_in_an_exact_calc_and_are_not_tidied_into_order',
    ),
    Mutation(
        name='round-the-exact-calc-into-a-vw',
        path=SIZES,
        old="(min-width: 768px) 352px, calc(100vw - 2rem)",
        new="(min-width: 768px) 352px, 95vw",
        test_file=SOURCE_CENSUS,
        filter='test_the_viewport_fraction_sizes_end_in_an_exact_calc_and_are_not_tidied_into_order',
    ),
    Mutation(
        name='fix-the-sm-band-at-a-single-width',
        path=SIZES,
        old="(min-width: 640px) calc((100vw - 3.5rem) / 2), calc(100vw - 2rem)';\n\n    /** A blog card",
        new="(min-width: 640px) 292px, calc(100vw - 2rem)';\n\n    /** A blog card",
        test_file=SOURCE_CENSUS,
        filter='test_the_viewport_fraction_sizes_end_in_an_exact_calc_and_are_not_tidied_into_order',
    ),
    Mutation(
        name='drop-the-store-id-from-a-collection-wrap',
        path=COLLECTIONS,
        old='StorefrontImageSizes::COLLECTION_TILE, $store->id ?? null',
        new='StorefrontImageSizes::COLLECTION_TILE, null',
        test_file=RENDERED,
        filter='test_a_collection_image_naming_another_tenants_upload_is_offered_no_source',
    ),
    Mutation(
        name='unwrap-the-greentic-blog-card',
        path='themes/greentic/views/components/blog-card.blade.php',
        old='{!! storefront_webp_source($blog->cover_image_path, \\App\\Support\\Storefront\\StorefrontImageSizes::BLOG_CARD, $store->id ?? null) !!}\n',
        new='',
        test_file=SOURCE_CENSUS,
        filter='test_no_storefront_picture_is_without_the_source_it_exists_for',
    ),
    Mutation(
        name='give-one-card-a-hand-written-sizes',
        path='themes/stylique/views/components/blog-card.blade.php',
        old='\\App\\Support\\Storefront\\StorefrontImageSizes::BLOG_CARD',
        new="'485px'",
        test_file=SOURCE_CENSUS,
        filter='test_every_sizes_argument_is_a_measured_constant',
    ),
]

if __name__ == '__main__':
    sys.exit(mutate.run(MUTATIONS))
