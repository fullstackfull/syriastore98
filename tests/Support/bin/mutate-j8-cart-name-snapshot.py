#!/usr/bin/env python3
"""
MUTATIONS FOR OWNER DECISION `J8` (`P04-P1-06`, `GAP-288`) — the cart product-name snapshot.

The ruling: *"Authorize an appropriate cart product-name snapshot where necessary to identify
delisted products. Preserve tenant isolation and authoritative checkout validation. A snapshot is
not permission to purchase an unavailable product."*

This project's TDD rule is stricter than the vendored skill's: after the fix, revert it and confirm
the test fails again. The skill's rule catches a test that never ran; ours catches a test that
passes for the wrong reason. Each entry below is ONE behaviour, reverted one way, with the test
that must notice.

The three the ruling names each get at least one mutation, and so do the two safety properties
nothing else in the file can see — the exact-store write rule and the absent-column fallback.

Run from the repository root:
    python3 tests/Support/bin/mutate-j8-cart-name-snapshot.py
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = "tests/Feature/Commerce/CartDelistedProductSnapshotTest.php"

MUTATIONS = [
    # -----------------------------------------------------------------------------------------
    #  "Where necessary to identify delisted products" — the two writers and the two readers
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J8: the API cart writer stores no snapshot",
        path="app/Http/Controllers/Api/ApiController.php",
        old="""        foreach (\\App\\Support\\Commerce\\CartProductSnapshot::forWrite($product, $store->id) as $ssColumn => $ssValue) {
            $cart->{$ssColumn} = $ssValue;
        }

        $cart->save();

        $cart_count = Cart::where('customer_id', $customer_id)->where('store_id', $store->id)->count();""",
        new="""        $cart->save();

        $cart_count = Cart::where('customer_id', $customer_id)->where('store_id', $store->id)->count();""",
        test_file=TEST,
        filter="test_the_api_cart_writer_stores_the_snapshot",
    ),
    Mutation(
        name="J8: the storefront web cart writer stores no snapshot",
        path="app/Http/Controllers/CartController.php",
        old="""        foreach (\\App\\Support\\Commerce\\CartProductSnapshot::forWrite($product, $store->id) as $ssColumn => $ssValue) {
            $cart->{$ssColumn} = $ssValue;
        }

        $cart->save();""",
        new="""        $cart->save();""",
        test_file=TEST,
        filter="test_the_web_cart_writer_stores_the_snapshot",
    ),
    Mutation(
        name="J8: the signed-in reader never consults the snapshot",
        path="app/Http/Controllers/Api/ApiController.php",
        old="""                    'name' => $ssNameIsOurs ? (string) ($ssLineProduct->name ?? '') : $ssSnapshotName,""",
        new="""                    'name' => $ssNameIsOurs ? (string) ($ssLineProduct->name ?? '') : '',""",
        test_file=TEST,
        filter="test_a_delisted_product_is_named_on_the_signed_in_arm",
    ),
    Mutation(
        name="J8: the guest reader never consults the snapshot (the GAP-281 asymmetry, re-created)",
        path="app/Models/Cart.php",
        old="""                        'name' => $ssNameIsOurs ? (string) ($ssLineProduct->name ?? '') : $ssSnapshotName,""",
        new="""                        'name' => $ssNameIsOurs ? (string) ($ssLineProduct->name ?? '') : '',""",
        test_file=TEST,
        filter="test_a_delisted_product_is_named_on_the_guest_arm",
    ),
    Mutation(
        name="J8: the snapshot takes precedence over the live catalogue name",
        path="app/Http/Controllers/Api/ApiController.php",
        old="""                $ssSnapshotName = empty($ssLineProduct)
                    ? \\App\\Support\\Commerce\\CartProductSnapshot::nameOn($value)
                    : '';""",
        new="""                $ssSnapshotName = \\App\\Support\\Commerce\\CartProductSnapshot::nameOn($value);

                if ($ssSnapshotName !== '') {
                    $ssNameIsOurs = false;
                }""",
        test_file=TEST,
        filter="test_a_live_product_name_wins_over_a_disagreeing_snapshot",
    ),

    # -----------------------------------------------------------------------------------------
    #  "Preserve tenant isolation" — the write rule, and the mass-assignment door
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J8: relax the write rule to the writers' own provable-mismatch test, so a "
             "store-less product's name is snapshotted onto a store's basket",
        path="app/Support/Commerce/CartProductSnapshot.php",
        old="""        if ($productStore === null || $storeId === null) {
            return [];
        }""",
        new="""        if ($productStore === null) {
            $name = self::normalise($product->name ?? null);

            return $name === '' ? [] : [self::COLUMN => $name];
        }

        if ($storeId === null) {
            return [];
        }""",
        test_file=TEST,
        filter="test_a_null_store_product_gets_no_snapshot",
    ),
    Mutation(
        name="J8: make the snapshot mass-assignable, which re-opens the GAP-299 cookie writer's shape",
        path="app/Models/Cart.php",
        old="""        'customer_id', 'product_id', 'variant_id', 'qty', 'price', 'cookie_session_id','store_id'
    ];""",
        new="""        'customer_id', 'product_id', 'variant_id', 'qty', 'price', 'cookie_session_id','store_id',
        'product_name_snapshot',
    ];""",
        test_file=TEST,
        filter="test_the_snapshot_cannot_be_mass_assigned",
    ),

    # -----------------------------------------------------------------------------------------
    #  The stored value's shape — a copy that outlives its product cannot be re-checked
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J8: drop the length bound, so a 400-character product name is carried verbatim",
        path="app/Support/Commerce/CartProductSnapshot.php",
        old="        return mb_substr($clean, 0, self::MAX_LENGTH);",
        new="        return $clean;",
        test_file=TEST,
        filter="test_the_stored_snapshot_is_bounded_and_control_free",
    ),
    Mutation(
        name="J8: keep control characters, including the NUL Flysystem refuses outright",
        path="app/Support/Commerce/CartProductSnapshot.php",
        old="""        $clean = (string) preg_replace('~\\p{C}~u', '', $value);
        $clean = (string) preg_replace('~\\s+~u', ' ', $clean);""",
        new="""        $clean = (string) preg_replace('~\\s+~u', ' ', $value);""",
        test_file=TEST,
        filter="test_the_stored_snapshot_is_bounded_and_control_free",
    ),

    # -----------------------------------------------------------------------------------------
    #  Absent-safe — the property that makes a development-and-test-only migration honest
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J8: the writer stops asking whether the column exists, so production 500s",
        path="app/Support/Commerce/CartProductSnapshot.php",
        old="""        if (! self::available()) {
            return [];
        }

        if (! is_object($product)) {
            return [];
        }""",
        new="""        if (! is_object($product)) {
            return [];
        }""",
        test_file=TEST,
        filter="test_everything_still_works_with_the_column_absent",
    ),
    Mutation(
        name="J8: the reader stops asking whether the column exists",
        path="app/Support/Commerce/CartProductSnapshot.php",
        old="""        if (! self::available()) {
            return '';
        }

        $value = null;""",
        new="""        $value = null;""",
        test_file=TEST,
        filter="test_everything_still_works_with_the_column_absent",
        # DECLARED SURVIVOR, WITH THE EQUIVALENCE ARGUMENT, because the harness checks this set in
        # BOTH directions and a declared survivor that becomes CAUGHT means the argument no longer
        # holds and should be re-read.
        #
        # The guard in `nameOn()` is genuinely redundant and is kept as insurance rather than as a
        # control. Measured: with the column dropped, the reader's own access is
        # `$cartRow->{COLUMN} ?? null` — for an Eloquent `Cart` (both arms pass one) an undefined
        # attribute resolves to null through `getAttribute()`, and for a `stdClass` from
        # `DB::table()` the `??` answers the same. So the two behaviours cannot be made to
        # disagree by any input: `''` either way.
        #
        # It is NOT removed, for two reasons. It states the intent at the public read API, where a
        # future caller passing something that does NOT degrade quietly would otherwise be the
        # first to find out; and the WRITER's identical guard is load-bearing (that mutation is
        # CAUGHT), so a reader without one would read as an inconsistency and invite somebody to
        # delete the wrong half.
        expected='survives',
    ),

    # -----------------------------------------------------------------------------------------
    #  "A snapshot is not permission to purchase an unavailable product"
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J8: keep the named stale line in the priced basket, which is the one thing the "
             "ruling forbids in terms",
        path="app/Http/Controllers/Api/ApiController.php",
        old="""                    'reason' => empty($ssLineProduct) ? 'product_unavailable' : 'variant_unavailable',
                ];

                continue;
            }

            $cart_product_data = $ssLineProduct;""",
        new="""                    'reason' => empty($ssLineProduct) ? 'product_unavailable' : 'variant_unavailable',
                ];

                if (! empty($ssLineProduct)) {
                    continue;
                }
            }

            $cart_product_data = $ssLineProduct;""",
        test_file=TEST,
        filter="test_a_named_stale_line_is_still_dropped_and_still_unpriced",
    ),

    # -----------------------------------------------------------------------------------------
    #  The censuses
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J8: a pricing service reads the snapshot",
        path="app/Services/ProductStockService.php",
        old="    private function refreshStock($model, string $modelClass, string $column): ?int\n    {",
        new="    private function refreshStock($model, string $modelClass, string $column): ?int\n    {\n"
            "        $ignored = \\App\\Support\\Commerce\\CartProductSnapshot::COLUMN;\n",
        test_file=TEST,
        filter="test_no_pricing_or_stock_decider_reads_the_snapshot",
    ),
]

if __name__ == "__main__":
    sys.exit(run(MUTATIONS))
