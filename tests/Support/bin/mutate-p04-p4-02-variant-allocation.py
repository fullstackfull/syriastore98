#!/usr/bin/env python3
r"""
THE MUTATION GROUP for `P04-P4-02` GAP (c) — a variant's units have a place the merchant can reach.

WHAT WAS MEASURED FIRST, because a mutation group is only evidence about a defect that was real.
Before any of this was written, on this worktree:

    php artisan test tests/Feature/Commerce/WarehouseVariantAllocationTest.php
    -> 5 failed, 3 passed (16 assertions)

and the two that PASSED are the premises, which is what makes the five a defect rather than a
missing nicety:

  * `test_the_premise_that_a_variant_sale_sources_a_variant_keyed_allocation` passed, so
    `ProductStockService` really does move `variant_id`-keyed `product_warehouse_stock` rows on a
    variant sale -- records the merchant could not see or set;
  * `test_a_simple_product_still_allocates_at_the_product_level` passed, so the product-level path
    this change must not disturb already worked.

Every row below is a revert of something this change added, or an inversion of a premise it depends
on -- never an invented defect. NOTHING IN `app/Services/WarehouseInventory.php` is mutated and
nothing in it changed: `allocate()`, `breakdownFor()`, `totalFor()` and `allocationsFor()` have
taken a `$variantId` since the engine landed on 2026-11-27. This is a controller and a view reaching
a dimension that was already there.

 1. THE WRITE DIMENSION, REVERTED -- `WarehouseController::allocate()` passes the literal
    `NO_VARIANT` again, which is what it did before. FOUR rows, because the four cases that must
    notice ask different questions and a group that drove only the first would not know whether the
    other three were decoration: the figure landing on the variant rather than the product, the
    ceiling being the VARIANT's stock rather than the product's, another tenant's variant being
    refused, and another of the merchant's OWN products' variants being refused. The last is the one
    a store-only or variant-exists-only check would pass.
 2. THE READ DIMENSION, REVERTED -- `variantBreakdowns()` asks `breakdownFor()` for the product
    rather than the variant. This is the single most likely WRONG version of this change: it reaches
    the variant for the write while reconciling the read against `products.product_stock`. On a
    fixture where the two totals agree it is invisible, which is why every fixture here gives them
    different values (100 and 10).
 3. THE LISTING'S TENANCY, REMOVED -- the `where('store_id', …)` on the `product_variants` query.
    `product_variants` is in no `scoped_models` list, so that predicate is the whole control, and
    dropping it still matches on `product_id` -- hence the planted row carrying this merchant's
    `product_id` and another store's `store_id`, the drifted shape
    `ChoiceVariantCarriesItsStoreTest` records a writer for.
 3b. THE LISTING'S OTHER PREDICATE, REMOVED -- `where('product_id', …)` on the same query. ADDED
    2026-12-02, after an independent review of this slice found that deleting it SURVIVED every
    case in this group. The reason is worth keeping, because it is how a two-predicate query comes
    to be half-asserted: the hostile row that case 3 plants belongs to ANOTHER STORE, so the
    `store_id` predicate alone still refuses it and the file read as though both predicates were
    covered. Nothing in it owned a SECOND PRODUCT OF THE SAME MERCHANT, which is the only fixture
    that can tell the two predicates apart. One more product in
    `test_the_breakdown_screen_shows_each_variants_own_allocation` closes it, keyed on
    `allocate-quantity-<product>-<variant>` -- the only seam on the page carrying BOTH ids, so the
    only one that can say which product's section a variant row was printed in. Dropping the
    predicate is not a cross-tenant leak; it offers the merchant a box that saves a figure against
    a product they are not looking at, which the service then accepts, because
    `(store, product, variant)` is satisfied by the pair the FORM names and the form would be
    naming the wrong product.
 4. THE NEGATIVE-VARIANT REFUSAL, REMOVED -- the handler's `$variantId < 0` arm. The service does
    `max(0, $variantId)`, so without this arm a posted `-1` is COERCED to `NO_VARIANT` and the
    figure lands on the PRODUCT's dimension while the merchant is told it saved. This is the one
    judgement the handler makes rather than delegating, which is the only reason it is not a second
    copy of a rule -- so it gets a mutant.
 5. THE TEST SEAM, NARROWED -- `data-ss-variant-quantity` carries the warehouse id alone instead of
    `<variant>-<warehouse>`. A page with several variants, a product total, prices and a paginator
    has the same small integers all over it; the pair is what stops an assertion being satisfied by
    the wrong one.
 6. THE CLIENT CEILING, WIDENED -- the quantity box's `max` becomes the PRODUCT's total. The server
    still refuses, so this is not a hole; it is the client hint disagreeing with the server rule,
    which is how a correct refusal comes to look like a bug.
 8. THE REFUSAL STOPS SAYING WHAT WAS ASKED ABOUT -- the `$variantId > 0` arm of
    `allocationRefusal()`, so a merchant who asked about a variant of a product they can see on the
    screen is told *"Product not found."* Two rows, because the two hostile cases must each assert
    the REASON and not merely the refusal: a refusal without its reason is satisfied by the
    permission gate, by the figure parser, or by a crash, and any of those would mean the variant
    predicate never ran. The sentence still names neither limb, because saying which disagreed would
    tell a caller whether another tenant's row exists.
 7. THE FORM'S DIMENSION, REMOVED -- the hidden `variant_id` input. Driven by the BILINGUAL file,
    because that is the one that reads the rendered form rather than posting to the route directly:
    a case that posts its own body cannot notice a field missing from the page.

NOT COVERED, stated rather than implied:

  * A real concurrent save of two variants of one product. `allocate()`'s `upsert()` resolves that
    at the engine level and `verify-warehouse-allocation-on-mysql.php` §F measures it on MariaDB;
    SQLite serialises writers, so no case here could distinguish the two.
  * Whether the Arabic reads like Arabic. `WarehouseStringsAreTranslatedTest` is a key census and
    `WarehouseScreensRenderBilinguallyTest` asserts the Arabic sentence is on the page rather than
    the English fallback; neither is human review, and neither claims to be.
"""

from __future__ import annotations

import sys

sys.path.insert(0, __import__('os').path.dirname(__file__))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/WarehouseController.php'
VIEW = 'resources/views/warehouses/stock.blade.php'
TEST = 'tests/Feature/Commerce/WarehouseVariantAllocationTest.php'
BILINGUAL = 'tests/Feature/Commerce/WarehouseScreensRenderBilinguallyTest.php'

PASS_VARIANT = '        $outcome = WarehouseInventory::allocate($resolved, $warehouseId, $productId, $variantId, $quantity);'
PASS_NONE = '        $outcome = WarehouseInventory::allocate($resolved, $warehouseId, $productId, WarehouseInventory::NO_VARIANT, $quantity);'

MUTATIONS = [
    Mutation(
        name='1a the write ignores the variant -- the figure lands on the product',
        path=CONTROLLER, old=PASS_VARIANT, new=PASS_NONE,
        test_file=TEST,
        filter='test_a_merchant_allocates_units_to_a_variant_at_a_named_warehouse',
    ),
    Mutation(
        name="1b the write ignores the variant -- the ceiling becomes the product's total",
        path=CONTROLLER, old=PASS_VARIANT, new=PASS_NONE,
        test_file=TEST,
        filter='test_allocating_beyond_the_variants_own_stock_is_refused_with_its_reason',
    ),
    Mutation(
        name="1c the write ignores the variant -- another tenant's variant",
        path=CONTROLLER, old=PASS_VARIANT, new=PASS_NONE,
        test_file=TEST,
        filter='test_another_stores_variant_cannot_be_allocated',
    ),
    Mutation(
        name="1d the write ignores the variant -- another of the merchant's own products",
        path=CONTROLLER, old=PASS_VARIANT, new=PASS_NONE,
        test_file=TEST,
        filter='test_a_variant_belonging_to_another_of_the_merchants_own_products_is_refused',
    ),
    Mutation(
        name="2 the read reconciles the variant against the PRODUCT's total",
        path=CONTROLLER,
        old="                'breakdown' => WarehouseInventory::breakdownFor($storeId, $productId, $variantId),",
        new="                'breakdown' => WarehouseInventory::breakdownFor($storeId, $productId),",
        test_file=TEST,
        filter='test_the_breakdown_screen_shows_each_variants_own_allocation',
    ),
    Mutation(
        name='3 the variant listing loses its store predicate',
        path=CONTROLLER,
        old="            ->where('store_id', $storeId)\n            ->where('product_id', $productId)\n            ->orderBy('id')",
        new="            ->where('product_id', $productId)\n            ->orderBy('id')",
        test_file=TEST,
        filter='test_a_variant_row_belonging_to_another_store_is_not_listed',
    ),
    Mutation(
        name="3b the variant listing loses its PRODUCT predicate -- every variant on every section",
        path=CONTROLLER,
        old="            ->where('store_id', $storeId)\n            ->where('product_id', $productId)\n            ->orderBy('id')",
        new="            ->where('store_id', $storeId)\n            ->orderBy('id')",
        test_file=TEST,
        filter='test_the_breakdown_screen_shows_each_variants_own_allocation',
    ),
    Mutation(
        name='4 the negative-variant refusal is removed, so -1 becomes the product',
        path=CONTROLLER,
        old='        if ($variantId === false || $variantId < 0) {',
        new='        if ($variantId === false) {',
        test_file=TEST,
        filter='test_a_negative_variant_id_is_refused_rather_than_silently_becoming_the_product',
    ),
    Mutation(
        name='8a the refusal stops naming the variant -- the foreign-tenant case',
        path=CONTROLLER,
        old="        if ($outcome === WarehouseInventory::REFUSED_FOREIGN_PRODUCT && $variantId > 0) {",
        new="        if (false && $outcome === WarehouseInventory::REFUSED_FOREIGN_PRODUCT && $variantId > 0) {",
        test_file=TEST,
        filter='test_another_stores_variant_cannot_be_allocated',
    ),
    Mutation(
        name="8b the refusal stops naming the variant -- the merchant's other product",
        path=CONTROLLER,
        old="        if ($outcome === WarehouseInventory::REFUSED_FOREIGN_PRODUCT && $variantId > 0) {",
        new="        if (false && $outcome === WarehouseInventory::REFUSED_FOREIGN_PRODUCT && $variantId > 0) {",
        test_file=TEST,
        filter='test_a_variant_belonging_to_another_of_the_merchants_own_products_is_refused',
    ),
    Mutation(
        name='5 the test seam drops the variant id',
        path=VIEW,
        old='data-ss-variant-quantity="{{ $variant[\'id\'] }}-{{ $line[\'warehouse_id\'] }}"',
        new='data-ss-variant-quantity="{{ $line[\'warehouse_id\'] }}"',
        test_file=TEST,
        filter='test_the_breakdown_screen_shows_each_variants_own_allocation',
    ),
    Mutation(
        name="6 the quantity box offers the PRODUCT's total as its ceiling",
        path=VIEW,
        old='max="{{ $variant[\'stock\'] }}" step="1">',
        new='max="{{ (int) $product->product_stock }}" step="1">',
        test_file=TEST,
        filter='test_the_breakdown_screen_shows_each_variants_own_allocation',
    ),
    Mutation(
        name='7 the form loses its hidden variant_id, so the page cannot say which dimension',
        path=VIEW,
        old='<input type="hidden" name="variant_id" value="{{ $variant[\'id\'] }}">',
        new='{{-- mutation 7 --}}',
        test_file=BILINGUAL,
        filter='test_the_variant_breakdown_renders_in_both_directions',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
