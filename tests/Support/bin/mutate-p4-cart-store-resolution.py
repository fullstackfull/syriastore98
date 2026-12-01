#!/usr/bin/env python3
"""
P4-F003 / P4-F008 / P4-F013 -- prove each of the three guards is load-bearing.

Six mutations, because a cluster test that asserts a refusal AND the legitimate path has two
ways to pass for the wrong reason, and only one of them is caught by reverting the fix:

  * reverting a guard must make the REFUSAL case fail (3 mutations, one per finding);
  * and a POSITIVE CONTROL on each of the three legitimate cases -- `test_a_shopper_of_this_store_can_still_fill_their_basket`,
    `test_a_legacy_customer_with_no_store_is_not_refused`, `test_the_tax_handler_still_resolves_this_stores_own_product`
    -- because those three assert that NOTHING changed, and an assertion over an unchanged
    surface cannot be killed by reverting the fix that did not change it. Widening the
    predicate to refuse everybody is the mutation that reaches them.

The sixth is the one that found a real overclaim in an earlier package: the legacy
null-`store_id` tolerance in F003. If `$customer->store_id !== null` is load-bearing, dropping
it must break the legacy case and nothing else.
"""

import sys, pathlib
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from mutate import Mutation, run

CART = 'app/Http/Controllers/CartController.php'
WISH = 'app/Http/Controllers/WishlistController.php'
TEST = 'tests/Feature/Security/CartStoreResolutionClusterTest.php'

MUTATIONS = [
    # ---- F003: the cross-store cart write ----
    Mutation(
        name='F003: drop the customer-vs-slug-store comparison entirely',
        path=CART,
        old="""        if (
            $customer
            && $customer->store_id !== null
            && (int) $customer->store_id !== (int) $store->id
        ) {""",
        new="""        if (
            false
        ) {""",
        test_file=TEST,
        filter='test_a_shopper_of_another_store_cannot_write_a_cart_row_into_this_one',
    ),
    Mutation(
        name='F003 POSITIVE CONTROL: refuse every signed-in shopper, own store included',
        path=CART,
        old="""            && $customer->store_id !== null
            && (int) $customer->store_id !== (int) $store->id
        ) {""",
        new="""        ) {""",
        test_file=TEST,
        filter='test_a_shopper_of_this_store_can_still_fill_their_basket',
    ),
    Mutation(
        name='F003: drop the legacy null-store_id tolerance',
        path=CART,
        old="            && $customer->store_id !== null\n",
        new="",
        test_file=TEST,
        filter='test_a_legacy_customer_with_no_store_is_not_refused',
    ),

    # ---- F008: the wishlist null-store dereference ----
    Mutation(
        name='F008: drop both store guards from WishlistController::destroy',
        path=WISH,
        old="""            $storeId = getCurrentStore();

            if (empty($storeId)) {
                return redirect()->back()->with('error', __('Data not found.'));
            }

            $store = Store::find($storeId);

            if (! $store) {
                return redirect()->back()->with('error', __('Data not found.'));
            }

            $wishlists = Wishlist::where('customer_id', $wish_id)""",
        new="""            $store = Store::find(getCurrentStore());

            $wishlists = Wishlist::where('customer_id', $wish_id)""",
        test_file=TEST,
        filter='test_a_storeless_caller_deleting_a_wishlist_is_refused_rather_than_500ed',
    ),

    # ---- F013: the unscoped tax product and the unknown slug ----
    Mutation(
        name='F013a: drop the store predicate from productForTaxLookup',
        path=CART,
        old="""        return Product::where('id', $productId)
            ->where('store_id', $storeId)
            ->first();""",
        new="""        return Product::where('id', $productId)
            ->first();""",
        test_file=TEST,
        filter='test_the_tax_handler_does_not_resolve_another_stores_product',
    ),
    Mutation(
        name='F013a POSITIVE CONTROL: resolve nothing at all',
        path=CART,
        old="""        if (empty($productId) || $storeId <= 0) {
            return null;
        }""",
        new="""        if (true) {
            return null;
        }""",
        test_file=TEST,
        filter='test_the_tax_handler_still_resolves_this_stores_own_product',
    ),
    Mutation(
        name='F013b: drop the unknown-slug guard from get_tax_data',
        path=CART,
        old="""        $store = getStore($slug);

        if (empty($store)) {
            return response()->json([
                'status' => 0,
                'message' => __('Something went wrong'),
            ]);
        }""",
        new="""        $store = getStore($slug);""",
        test_file=TEST,
        filter='test_an_unknown_slug_does_not_crash_the_tax_handler',
    ),

    # ---- P4-F013(b) THE SIBLINGS THE CENSUS FOUND ----
    #
    # The guard block is textually IDENTICAL in both siblings, so each anchor carries the line
    # that FOLLOWS it in that method -- `mutate.py` rejects an anchor that occurs twice, which is
    # the first of the three ways a mutation run lies and the reason these are spelled this way.
    Mutation(
        name='F013b sibling: drop get_shipping_data\'s guard (census must notice)',
        path=CART,
        old="""        if (empty($store)) {
            return response()->json([
                'status' => 0,
                'message' => __('Something went wrong'),
            ]);
        }

        $CURRENCY = \\App\\Support\\Money\\OrderCurrencyStamp::configuredSymbolFor((int) $store->id)""",
        new="""        $CURRENCY = \\App\\Support\\Money\\OrderCurrencyStamp::configuredSymbolFor((int) $store->id)""",
        test_file=TEST,
        filter='test_every_slug_resolving_cart_handler_guards_its_store',
    ),
    Mutation(
        name='F013b sibling: drop get_shipping_data\'s guard (the REQUEST must notice too)',
        path=CART,
        old="""        if (empty($store)) {
            return response()->json([
                'status' => 0,
                'message' => __('Something went wrong'),
            ]);
        }

        $CURRENCY = \\App\\Support\\Money\\OrderCurrencyStamp::configuredSymbolFor((int) $store->id)""",
        new="""        $CURRENCY = \\App\\Support\\Money\\OrderCurrencyStamp::configuredSymbolFor((int) $store->id)""",
        test_file=TEST,
        filter='test_the_shipping_handlers_do_not_crash_on_an_unknown_slug',
    ),
    Mutation(
        name='F013b sibling: drop get_shipping_method\'s guard',
        path=CART,
        old="""        if (empty($store)) {
            return response()->json([
                'status' => 0,
                'message' => __('Something went wrong'),
            ]);
        }

        /*
         * P01-COMMERCE-SEC-01. STORE-SCOPED.""",
        new="""        /*
         * P01-COMMERCE-SEC-01. STORE-SCOPED.""",
        test_file=TEST,
        filter='test_the_shipping_handlers_do_not_crash_on_an_unknown_slug',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
