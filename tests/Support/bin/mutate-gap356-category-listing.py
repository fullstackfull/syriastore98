#!/usr/bin/env python3
"""
GAP-356 — MUTATIONS FOR THE HOME-PAGE CATEGORY BLOCK'S TWO PREDICATES.

Four mutations, one per predicate per call site: drop `status`, drop `store_id`, in the controller
and in the helper. Each should break exactly one assertion in
`Tests\\Feature\\Storefront\\CategoryListingsDoNotOfferUnpublishedProductsTest`.

Run from the repository root:  python3 tests/Support/bin/mutate-gap356-category-listing.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/HomeController.php'
HELPER = 'app/Helper/helper.php'
TEST = 'tests/Feature/Storefront/CategoryListingsDoNotOfferUnpublishedProductsTest.php'

MUTATIONS = [
    Mutation(
        name='HomeController: the status predicate is dropped from the category block',
        path=CONTROLLER,
        old="$query->where('status', 1)->where('store_id', $store->id);",
        new="$query->where('store_id', $store->id);",
        test_file=TEST,
        filter='test_the_home_page_category_block_lists_the_published_product_and_not_the_unpublished_one',
    ),
    Mutation(
        name='HomeController: the store predicate is dropped from the category block',
        path=CONTROLLER,
        old="$query->where('status', 1)->where('store_id', $store->id);",
        new="$query->where('status', 1);",
        test_file=TEST,
        filter='test_the_home_page_category_block_does_not_reach_another_stores_product',
    ),
    Mutation(
        name='helper: the status predicate is dropped from getProductCategory()',
        path=HELPER,
        old="$query->where('status', 1)->where('store_id', $storeId);",
        new="$query->where('store_id', $storeId);",
        test_file=TEST,
        filter='test_the_all_categories_branch_of_the_helper_lists_only_published_products',
    ),
    Mutation(
        name='helper: the store predicate is dropped from getProductCategory()',
        path=HELPER,
        old="$query->where('status', 1)->where('store_id', $storeId);",
        new="$query->where('status', 1);",
        test_file=TEST,
        filter='test_the_helper_does_not_reach_another_stores_product',
    ),
    Mutation(
        name='the predicate is moved ON TO the relation (the shape GAP-356 rejects)',
        path='app/Models/Category.php',
        old="return $this->hasMany(Product::class, 'category_id', 'id');",
        new="return $this->hasMany(Product::class, 'category_id', 'id')->where('status', 1);",
        test_file=TEST,
        filter='test_the_relation_itself_is_unfiltered_so_the_merchants_own_count_is_intact',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
