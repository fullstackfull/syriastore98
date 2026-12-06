#!/usr/bin/env python3
"""`CUST-005` -- the mutation roster for the abandoned-favourites mail section.

`Utility::replaceVariables()`'s `{wishlist_table}` block. Three defects, one tenancy and two
correctness, all only reachable once a real customer id is passed -- which is why the roster also
has to prove the latency premise can fail.
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__))))

from mutate import Mutation, run, check  # noqa: E402

UTILITY = 'app/Models/Utility.php'
TEST = 'tests/Feature/Security/AbandonedFavouritesMailerIsStoreScopedTest.php'

MUTATIONS = [
    Mutation(
        name='1. the favourites read loses its tenant predicate',
        path=UTILITY,
        old="""        $Wishlist = Wishlist::where('customer_id', $user_id)
            ->where('store_id', $store->id)
            ->get();""",
        new="""        $Wishlist = Wishlist::where('customer_id', $user_id)->get();""",
        test_file=TEST,
        filter='test_a_row_recorded_against_another_storefront_is_not_listed_here',
    ),
    Mutation(
        name="2. the product read loses its tenant predicate, so a foreign row names a foreign product",
        path=UTILITY,
        old="""                $product = Product::where('id', $item->product_id)
                    ->where('store_id', $store->id)
                    ->first();""",
        new="""                $product = Product::where('id', $item->product_id)->first();""",
        test_file=TEST,
        filter='test_a_row_naming_another_stores_product_is_not_listed',
    ),
    Mutation(
        name='3. the loop reads the payload again instead of the rows the gate counted',
        path=UTILITY,
        old="""            foreach ($Wishlist as $item) {""",
        new="""            foreach ($obj as $item) {""",
        test_file=TEST,
        filter='test_the_table_is_the_favourites_and_not_the_basket_payload',
    ),
    Mutation(
        name='4. a deleted product is dereferenced again',
        path=UTILITY,
        old="""                if (empty($product)) {
                    continue;
                }""",
        new="""                if (false) {
                    continue;
                }""",
        test_file=TEST,
        filter='test_a_favourite_whose_product_is_gone_is_skipped',
    ),
    Mutation(
        name='5. the whole table is the plain customer read again -- BOTH predicates gone',
        path=UTILITY,
        old="""        $Wishlist = Wishlist::where('customer_id', $user_id)
            ->where('store_id', $store->id)
            ->get();""",
        new="""        $Wishlist = Wishlist::where('customer_id', $user_id)->get();""",
        test_file=TEST,
        filter='test_the_table_holds_exactly_the_rows_it_should',
    ),
    Mutation(
        name='6. THE LATENCY PREMISE ITSELF -- a default customer id would make the hole live',
        path=UTILITY,
        old="""    public static function replaceVariables($content, $obj, $store, $order, $user_id = 0)""",
        new="""    public static function replaceVariables($content, $obj, $store, $order, $user_id = 1)""",
        test_file=TEST,
        filter='test_the_live_call_shape_renders_no_favourites_at_all',
    ),
]

if __name__ == '__main__':
    if '--check' in sys.argv:
        check(MUTATIONS)
    else:
        run(MUTATIONS, command=['vendor/bin/phpunit'])
