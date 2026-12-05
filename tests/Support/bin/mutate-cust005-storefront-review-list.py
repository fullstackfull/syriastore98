#!/usr/bin/env python3
"""
MUTATION PROOF for `CUST-005` half one -- the shopper's per-review list on the product page.

This project's TDD rule is stricter than the vendored skill's: after the fix, revert it and confirm
the test fails again. A green test over a surface that did not exist an hour ago proves only that
something rendered; these mutations prove WHICH assertion is load-bearing for WHICH line of code.

FOUR SEPARATE LAYERS ARE MUTATED, because the feature is spread across four files and a test that
only notices the view would pass against a controller that fetched nothing:

  1. `ProductReviews` -- the store predicate, the moderation predicate, the badge's three-state
     collapse, the author resolution and its own store predicate.
  2. `HomeController::product_detail()` -- the controller that supplies `$reviews` at all.
  3. `theme_common_table.blade.php` -- the include, and the `@isset` guard protecting the vendored
     AuctionProduct page.
  4. `reviews.blade.php` -- the escaping, which is the one mutation whose survival would be a
     security defect rather than a missing feature.

THE AUTHOR MUTATION IS THE POINT OF THE WHOLE FILE. `Testimonial::UserData()` is
`hasOne(User::class, 'id', 'user_id')` over a column the storefront writers fill with a
`customers.id`; the admin API already serves `UserData->name` and `->email` off it (`GAP-335`).
Swapping the resolution to that relation is a one-line change that any reviewer might make
"to use the model's own relation", and it publishes a rival merchant's name on a public page.
`test_the_author_is_never_read_out_of_the_users_table` must notice, and this proves it does.

NO BLADE MUTATION IS SAFE WITHOUT THE HARNESS. Blade recompiles only when the source's mtime is
NEWER than the compiled file, and a copy-then-restore gives the restored file an earlier mtime --
so a hand-run revert serves the MUTATED view on the next run. `mutate.py` restores the mtime and
runs `view:clear` after any `.blade.php` mutation; see its module docstring, way 3.

Run from the repository root:
    python3 tests/Support/bin/mutate-cust005-storefront-review-list.py
    python3 tests/Support/bin/mutate-cust005-storefront-review-list.py --check
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

TEST = 'tests/Feature/Storefront/StorefrontProductReviewsRenderTest.php'

READER = 'app/Support/Commerce/ProductReviews.php'
CONTROLLER = 'app/Http/Controllers/HomeController.php'
TABS = 'resources/views/front_end/theme_common_table.blade.php'
PARTIAL = 'resources/views/front_end/common/product/reviews.blade.php'

RENDERS = 'test_a_published_review_renders_with_its_text_author_and_date'
LIST_IS_A_LIST = 'test_every_published_review_of_the_product_renders_not_only_the_first'
EMPTY = 'test_a_product_with_no_reviews_renders_an_empty_state'
BADGE = 'test_the_verified_marker_shows_for_an_attested_purchase_and_for_nothing_else'
TENANCY = 'test_a_review_of_another_stores_product_row_is_never_rendered'
AUTHOR_USERS = 'test_the_author_is_never_read_out_of_the_users_table'
AUTHOR_STORE = 'test_a_customer_of_another_store_is_not_named_as_the_author'
MODERATION = 'test_a_deactivated_review_is_not_rendered'
ESCAPING = 'test_reviewer_supplied_text_is_escaped'
ARABIC = 'test_the_review_list_renders_for_an_arabic_store'
ONE_COPY = 'test_no_theme_ships_its_own_copy_of_the_product_detail_view_or_its_tab_table'

MUTATIONS = [
    # ---- 1. the reader's predicates ------------------------------------------------------------
    Mutation(
        name='the review read loses its store predicate (Testimonial has NO global scope)',
        path=READER,
        old="""        $rows = Testimonial::query()
            ->where('store_id', $storeId)
            ->where('product_id', $productId)""",
        new="""        $rows = Testimonial::query()
            ->where('product_id', $productId)""",
        test_file=TEST,
        filter=TENANCY,
    ),
    Mutation(
        name='the review read loses its status predicate (a deactivated review goes back on sale)',
        path=READER,
        old="""            ->where('product_id', $productId)
            ->where('status', 1)
            ->orderByDesc('created_at')""",
        new="""            ->where('product_id', $productId)
            ->orderByDesc('created_at')""",
        test_file=TEST,
        filter=MODERATION,
    ),
    Mutation(
        name='only the first review is read (the shape of the dead Testimonial::ProductReview helper)',
        path=READER,
        old='            ->limit(self::MAX_RENDERED)',
        new='            ->limit(1)',
        test_file=TEST,
        filter=LIST_IS_A_LIST,
    ),

    # ---- 2. the badge's three-state collapse ---------------------------------------------------
    Mutation(
        name='the badge reads NULL as verified (nobody looked becomes an attested purchase)',
        path=READER,
        old="                'verified' => ((int) $row->verified_purchase) === 1,",
        new="                'verified' => $row->verified_purchase === null ? true : ((int) $row->verified_purchase) === 1,",
        test_file=TEST,
        filter=BADGE,
    ),
    Mutation(
        name='the badge reads 0 as verified (assessed and found wanting earns a badge)',
        path=READER,
        old="                'verified' => ((int) $row->verified_purchase) === 1,",
        new="                'verified' => true,",
        test_file=TEST,
        filter=BADGE,
    ),
    Mutation(
        name='the badge is never shown at all (the requirement reduced to a hidden column)',
        path=READER,
        old="                'verified' => ((int) $row->verified_purchase) === 1,",
        new="                'verified' => false,",
        test_file=TEST,
        filter=BADGE,
    ),

    # ---- 3. the author, which is the GAP-335 edge ----------------------------------------------
    Mutation(
        name='THE AUTHOR IS READ THROUGH Testimonial::UserData() -- a users row on a public page',
        path=READER,
        old="""        $customers = Customer::withoutGlobalScope(StoreScope::class)
            ->where('store_id', $storeId)
            ->whereIn('id', array_values($clean))
            ->get(['id', 'first_name']);

        foreach ($customers as $customer) {
            $name = trim((string) $customer->first_name);

            if ($name !== '') {
                $names[(int) $customer->id] = $name;
            }
        }""",
        new="""        $users = \\App\\Models\\User::query()
            ->whereIn('id', array_values($clean))
            ->get(['id', 'name']);

        foreach ($users as $user) {
            $name = trim((string) $user->name);

            if ($name !== '') {
                $names[(int) $user->id] = $name;
            }
        }""",
        test_file=TEST,
        filter=AUTHOR_USERS,
    ),
    Mutation(
        name="the author lookup loses its store predicate (another store's customer is named)",
        path=READER,
        old="""        $customers = Customer::withoutGlobalScope(StoreScope::class)
            ->where('store_id', $storeId)
            ->whereIn('id', array_values($clean))""",
        new="""        $customers = Customer::withoutGlobalScope(StoreScope::class)
            ->whereIn('id', array_values($clean))""",
        test_file=TEST,
        filter=AUTHOR_STORE,
    ),

    # ---- 4. the controller that supplies the data ----------------------------------------------
    Mutation(
        name='the controller hands the view an empty collection (a tab that renders nothing)',
        path=CONTROLLER,
        old="        $reviews = \\App\\Support\\Commerce\\ProductReviews::forProduct($product->id, $store->id);",
        new="        $reviews = collect();",
        test_file=TEST,
        filter=RENDERS,
    ),
    Mutation(
        name="the controller takes the store from getCurrentStore() -- null for a shopper",
        path=CONTROLLER,
        old="        $reviews = \\App\\Support\\Commerce\\ProductReviews::forProduct($product->id, $store->id);",
        new="        $reviews = \\App\\Support\\Commerce\\ProductReviews::forProduct($product->id, getCurrentStore());",
        test_file=TEST,
        filter=RENDERS,
    ),

    # ---- 5. the view wiring --------------------------------------------------------------------
    Mutation(
        name='the tab content is not included (perfect chrome, empty content area -- CLAUDE.md §6)',
        path=TABS,
        old="                @include('front_end.common.product.reviews')",
        new="                {{-- mutation: the include is gone --}}",
        test_file=TEST,
        filter=RENDERS,
    ),
    Mutation(
        name='the empty state is dropped (an empty tab is indistinguishable from a broken one)',
        path=PARTIAL,
        old='        <p class="storefront-review-empty text-gray-600">',
        new='        <p class="text-gray-600">',
        test_file=TEST,
        filter=EMPTY,
    ),

    # ---- 6. escaping. A survivor here is a stored-XSS defect, not a missing feature. ------------
    Mutation(
        name='THE REVIEW TITLE IS PRINTED RAW (stored XSS on a public page)',
        path=PARTIAL,
        old='<h5 class="storefront-review-title font-semibold mb-1">{{ $review[\'title\'] }}</h5>',
        new='<h5 class="storefront-review-title font-semibold mb-1">{!! $review[\'title\'] !!}</h5>',
        test_file=TEST,
        filter=ESCAPING,
    ),
    Mutation(
        name='THE REVIEW PROSE IS PRINTED RAW',
        path=PARTIAL,
        old='<p class="storefront-review-body text-gray-700 mb-2">{{ $review[\'body\'] }}</p>',
        new='<p class="storefront-review-body text-gray-700 mb-2">{!! $review[\'body\'] !!}</p>',
        test_file=TEST,
        filter=ESCAPING,
    ),
    Mutation(
        name='THE AUTHOR NAME IS PRINTED RAW (reviewer-supplied, via the customer record)',
        path=PARTIAL,
        old="{{ $review['author'] ?? __('Anonymous') }}",
        new="{!! $review['author'] ?? __('Anonymous') !!}",
        test_file=TEST,
        filter=ESCAPING,
    ),

    # ---- 7. the single-copy premise ------------------------------------------------------------
    Mutation(
        name='the one-copy premise is asked of a directory that holds no themes',
        path=TEST,
        old="        $themes = array_map('basename', array_filter(glob(base_path('themes/*')), 'is_dir'));",
        new="        $themes = array_map('basename', array_filter(glob(base_path('no-such-directory/*')), 'is_dir'));",
        test_file=TEST,
        filter=ONE_COPY,
    ),

    # ---- 8. bilingual --------------------------------------------------------------------------
    Mutation(
        name='the Arabic store renders no review list (the direction nobody checks)',
        path=READER,
        old="""        if ($productId === null || $storeId === null) {
            return collect();
        }""",
        new="""        if ($productId === null || $storeId === null || app()->getLocale() === 'ar') {
            return collect();
        }""",
        test_file=TEST,
        filter=ARABIC,
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
