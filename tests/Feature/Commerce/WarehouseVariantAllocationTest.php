<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\ProductStockService;
use App\Services\WarehouseInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-P4-02` GAP (c) — A VARIANT'S UNITS HAVE A PLACE, AND THE MERCHANT CAN NOW SEE AND SET IT.
 * =================================================================================================
 *
 * WHAT WAS MEASURED BEFORE ANY OF THIS WAS WRITTEN, because the gap is not that a feature is
 * missing — it is that the ENGINE ALREADY KEEPS RECORDS THE MERCHANT COULD NOT REACH.
 *
 *   * `ProductStockService::sourceFromWarehouse()` takes `$variantId = $isVariant ? $model->id :
 *     NO_VARIANT`, so **a variant sale sources from a variant-keyed `product_warehouse_stock`
 *     row** — driven by `WarehouseStockSourcingTest::test_a_variant_decrement_sources_the_variants_
 *     own_allocation` since the engine landed, and driven again here as this file's own premise.
 *   * `WarehouseController::stock()` asked for `breakdownFor($store, $product)` only — the
 *     product-level dimension — and `WarehouseController::allocate()` passed the literal
 *     `WarehouseInventory::NO_VARIANT`.
 *   * `resources/views/warehouses/stock.blade.php` printed *“Not on this screen”* in the Action
 *     column for any `variant_product`.
 *
 * So for a variant product the screen showed a breakdown of `products.product_stock` — a column no
 * variant line sells from — beside a sentence saying the variants hold their own stock, and offered
 * no way to say where those units were. A sale then moved a figure nobody had set and nobody could
 * read. `P04-P4-02`'s own Gap line names this as (c).
 *
 * WHAT THIS DOES NOT CHANGE, and each is asserted rather than asserted in prose:
 *
 *   * **No total moves.** `products.product_stock` and `product_variants.stock` are read and never
 *     written by this screen — which is what keeps the whole surface bookkeeping rather than a
 *     stock edit, and keeps `ProductStockService`'s conditional `UPDATE` the only sale gate.
 *   * **No service change.** `WarehouseInventory::allocate()`, `breakdownFor()`, `totalFor()` and
 *     `allocationsFor()` have taken a `$variantId` since the engine landed (2026-11-27). This is a
 *     controller and a view reaching a dimension that was already there, so the arithmetic, the
 *     invariant and the five refusal outcomes are unchanged.
 *   * **No new route.** `POST warehouses/stock/{product}` carries the variant in its BODY, so the
 *     seven-route premise in `WarehouseScreenTest` still measures seven.
 *
 * THE DISCRIMINATING ASSERTION, and the reason this file exists rather than two more cases in
 * `WarehouseScreenTest`: the variant's authoritative total is `product_variants.stock`, NOT
 * `products.product_stock`. Every fixture here therefore gives the two columns DIFFERENT values, so
 * an implementation that reached the variant dimension while still reconciling against the
 * product's total would be caught — that is the single most likely wrong version of this change,
 * and it would look right on any fixture where the two numbers agree.
 */
final class WarehouseVariantAllocationTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/warehouses';

    private const PERMISSION = 'Manage Products';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /** PREMISE: without the two tables every assertion below is vacuous. */
    public function test_the_premise_that_the_dimension_is_installed(): void
    {
        $this->assertTrue(
            WarehouseInventory::available(),
            'PREMISE: `warehouses` and `product_warehouse_stock` must exist under the suite.'
        );
    }

    /**
     * PREMISE: A VARIANT SALE REALLY SOURCES A VARIANT-KEYED ROW.
     *
     * This is the fact that makes the screen's omission a defect rather than a missing nicety. If
     * the order path only ever moved product-keyed rows, a variant surface would be decoration.
     * Driven through the shipped mutator rather than read off its signature.
     */
    public function test_the_premise_that_a_variant_sale_sources_a_variant_keyed_allocation(): void
    {
        [, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $depot = WarehouseInventory::createWarehouse($store->id, ['name' => 'Second depot', 'priority' => 1]);

        $product = $this->variantProduct($store, 'Aleppo soap', 100);
        $variant = $this->variant($store, (int) $product->id, 'S-Red', 10);

        $this->assertSame(
            WarehouseInventory::ALLOCATED,
            WarehouseInventory::allocate($store->id, $depot, (int) $product->id, (int) $variant->id, 6),
            'premise: the variant allocation this case is about was refused'
        );
        $this->assertSame(
            WarehouseInventory::ALLOCATED,
            WarehouseInventory::allocate($store->id, $depot, (int) $product->id, WarehouseInventory::NO_VARIANT, 40),
            'premise: the product-level allocation used as the oracle was refused'
        );

        (new ProductStockService())->decrementVariantStock($variant, 4, false, false, [
            'store_id' => $store->id,
            'order_id' => 4102,
        ]);

        $this->assertSame(
            [$depot => 2],
            WarehouseInventory::allocationsFor($store->id, (int) $product->id, (int) $variant->id),
            'PREMISE FAILED: a variant sale did not move the VARIANT-keyed allocation, so the screen '
            . 'having no variant surface would cost nothing and this whole file measures nothing.'
        );
        $this->assertSame(
            [$depot => 40],
            WarehouseInventory::allocationsFor($store->id, (int) $product->id, WarehouseInventory::NO_VARIANT),
            'the parent product-keyed row moved on a variant sale, which would mean the two '
            . 'dimensions are not separate after all'
        );
    }

    /**
     * THE SCREEN SHOWS EACH VARIANT'S OWN BREAKDOWN, AND THE FIGURES ARE THE VARIANT'S.
     *
     * The seam is `data-ss-variant-quantity="<variant id>-<warehouse id>"`, keyed on BOTH ids for
     * the reason the product-level seam is keyed on one: a page that prints totals, prices, several
     * variants and a paginator has the same small integers all over it, and an assertion on a bare
     * number is satisfied by any of them.
     *
     * The fixture gives the product 100 and the variant 10 on purpose — see the class docblock.
     */
    public function test_the_breakdown_screen_shows_each_variants_own_allocation(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $home = WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $depot = WarehouseInventory::createWarehouse($store->id, ['name' => 'Second depot']);

        $product = $this->variantProduct($store, 'Laurel soap', 100);
        $small = $this->variant($store, (int) $product->id, 'S-Red', 10);
        $large = $this->variant($store, (int) $product->id, 'L-Blue', 7);

        /*
         * A SECOND PRODUCT OF THE SAME MERCHANT, WITH ITS OWN VARIANT — and it is here for one
         * reason, found by an independent review of this slice: without it, deleting
         * `->where('product_id', $productId)` from `variantBreakdowns()` SURVIVED every case in
         * this file. The store predicate alone still refused the foreign row that
         * `test_a_variant_row_belonging_to_another_store_is_not_listed` plants, so the remaining
         * predicate's job — that a product's section lists ITS OWN variants and not every variant
         * this merchant owns — was asserted by nothing. One more product closes it, because the
         * allocation box's id is keyed on BOTH ids and so can say which section a row was printed
         * in; `data-ss-variant-quantity` carries the variant and the warehouse only, so it cannot.
         *
         * The name sorts BEFORE 'Laurel soap' deliberately: `stock()` orders by name, so this also
         * puts the foreign-to-this-section variant EARLIER on the page than the one under test.
         */
        $other = $this->variantProduct($store, 'Aleppo olive oil', 55);
        $otherVariant = $this->variant($store, (int) $other->id, 'XL-Green', 3);

        WarehouseInventory::allocate($store->id, $depot, (int) $product->id, (int) $small->id, 6);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get(self::URI . '/stock');

        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringContainsString('S-Red', $html, 'the variant is not named on the screen');
        $this->assertStringContainsString('L-Blue', $html, 'the second variant is not named on the screen');

        /* THE VARIANT'S OWN INVARIANT: 6 at the named depot and 4 left over at the default, which
           comes to `product_variants.stock` = 10 and NOT to `products.product_stock` = 100. An
           implementation reconciling against the product's total would print 94 here. */
        $this->assertStringContainsString(
            'data-ss-variant-quantity="' . $small->id . '-' . $depot . '">6<',
            $html,
            "the variant's allocation at the named warehouse is not printed as 6"
        );
        $this->assertStringContainsString(
            'data-ss-variant-quantity="' . $small->id . '-' . $home . '">4<',
            $html,
            "the variant's derived remainder at the default is not printed as 4 — if it reads 94 the "
            . 'screen is reconciling the variant against `products.product_stock` instead of against '
            . '`product_variants.stock`'
        );

        /* AND THE SECOND VARIANT IS NOT THE FIRST ONE'S FIGURES. Nothing is allocated to it, so all
           7 of its own units are at the default. A screen that rendered one breakdown per PRODUCT
           and repeated it per variant row would print 4 here. */
        $this->assertStringContainsString(
            'data-ss-variant-quantity="' . $large->id . '-' . $home . '">7<',
            $html,
            'the second variant does not show its own stock at the default warehouse'
        );

        /*
         * AND THE BOX IS NOT WIDER THAN WHAT WILL BE ACCEPTED. The service refuses a figure above
         * the variant's own stock, so a `max` taken from `products.product_stock` (100 here) would
         * invite the merchant to type a number the server then rejects — the client hint and the
         * server rule disagreeing, which is the shape that makes a refusal look like a bug.
         */
        $this->assertStringContainsString(
            'id="allocate-quantity-' . $product->id . '-' . $small->id . '"',
            $html,
            "the variant's own allocation box is absent"
        );
        $this->assertMatchesRegularExpression(
            '/id="allocate-quantity-' . $product->id . '-' . $small->id . '"[^>]*\bmax="10"/s',
            $html,
            "the variant's quantity box offers a ceiling that is not the variant's own stock (10). "
            . 'If it reads 100 it is the PRODUCT\'s total, which the service will refuse.'
        );

        /*
         * PREMISE FOR THE FOUR REFUSALS BELOW: both products really are on this page. `stock()`
         * paginates at 20 and orders by name, so two are one page — but if that ever stopped being
         * true the four `assertStringNotContainsString`s would all pass vacuously, which is the
         * shape CLAUDE.md records as a test passing for the wrong reason.
         */
        $this->assertStringContainsString(
            'id="allocate-quantity-' . $other->id . '-' . $otherVariant->id . '"',
            $html,
            "the second product's own variant box is absent, so the four refusals below prove nothing"
        );

        /*
         * EACH PRODUCT'S SECTION LISTS ITS OWN VARIANTS. This is `variantBreakdowns()`'s
         * `->where('product_id', $productId)`, and it is the predicate nothing in this file
         * asserted before: `->where('store_id', $storeId)` alone keeps the OTHER STORE's rows out
         * but lets every one of THIS merchant's variants onto every one of their products'
         * sections. Both directions are asserted, because a mutation that swapped the two ids
         * rather than dropping one would pass a single-direction check.
         */
        $this->assertStringNotContainsString(
            'id="allocate-quantity-' . $product->id . '-' . $otherVariant->id . '"',
            $html,
            "another of this merchant's own products' variants is listed under this product — "
            . '`variantBreakdowns()` has lost its `product_id` predicate, so a figure typed here '
            . 'would be saved against a product the merchant is not looking at'
        );
        $this->assertStringNotContainsString(
            'id="allocate-quantity-' . $other->id . '-' . $small->id . '"',
            $html,
            "this product's variant is listed under another of the merchant's own products"
        );
        $this->assertStringNotContainsString(
            'id="allocate-quantity-' . $other->id . '-' . $large->id . '"',
            $html,
            "this product's second variant is listed under another of the merchant's own products"
        );

        /*
         * AND THE LABEL IS NOT REPEATED. The box id is the discriminating seam, but a reader of a
         * failure wants to know whether the row was RENDERED at all, so the label is counted too:
         * 'XL-Green' belongs to exactly one section, so it occurs once in the two places that name
         * it (its own `data-ss-variant-quantity` block and its own form) and never under 'Laurel
         * soap'. Keyed on the id-bearing form field rather than the bare label for the reason the
         * block above gives.
         */
        $this->assertSame(
            1,
            substr_count($html, 'id="allocate-quantity-' . $other->id . '-' . $otherVariant->id . '"'),
            "the second product's variant box is rendered more than once"
        );
    }

    /**
     * A NEGATIVE `variant_id` IS REFUSED RATHER THAN SILENTLY BECOMING THE PRODUCT.
     *
     * `WarehouseInventory::allocate()` does `max(0, $variantId)`, so a negative would be COERCED to
     * `NO_VARIANT` and the figure would land on the PRODUCT's dimension while the merchant was told
     * it saved. That is the one judgement the handler makes rather than delegating, and it is the
     * only reason an extra check there is not a second copy of a rule — so it is asserted.
     */
    public function test_a_negative_variant_id_is_refused_rather_than_silently_becoming_the_product(): void
    {
        [$merchant, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $depot = WarehouseInventory::createWarehouse($store->id, ['name' => 'Second depot']);

        $product = $this->variantProduct($store, 'Cumin soap', 100);
        $this->variant($store, (int) $product->id, 'S-Red', 10);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->post(
            self::URI . '/stock/' . $product->id,
            ['warehouse_id' => $depot, 'variant_id' => -1, 'quantity' => 5]
        );

        $this->assertTrue($this->refused($response), 'a negative variant id was accepted');
        $this->assertSame(
            0,
            DB::table('product_warehouse_stock')->count(),
            'a negative variant id was coerced to NO_VARIANT and the figure landed on the PRODUCT, '
            . 'which is a write the merchant did not ask for reported to them as a success'
        );
    }

    /**
     * A VARIANT ROW WHOSE `store_id` IS ANOTHER STORE'S IS NOT LISTED FOR THIS PRODUCT.
     *
     * `product_variants` is in no `scoped_models` list, so the listing's `where('store_id', …)` is
     * the whole control — dropping it would still match on `product_id`, which is why this case
     * plants a row carrying THIS merchant's `product_id` and ANOTHER store's `store_id`. Such rows
     * are real: `ChoiceVariantCarriesItsStoreTest` records the writer that produced NULL and
     * drifted ones.
     *
     * AND NOT LISTING IT IS THE HONEST ANSWER, not merely the safe one. `WarehouseInventory::
     * totalFor()` answers null for it under this store, so the engine can neither allocate to it
     * nor source from it; a figure printed beside it would describe a place no sale will ever debit.
     */
    public function test_a_variant_row_belonging_to_another_store_is_not_listed(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        WarehouseInventory::createWarehouse($mine->id, ['name' => 'My default']);

        $product = $this->variantProduct($mine, 'Mastic soap', 100);
        $mineVariant = $this->variant($mine, (int) $product->id, 'MINE-Red', 10);

        /* Same product, another tenant's store id — the drifted shape. */
        $drifted = $this->variant($theirs, (int) $product->id, 'DRIFTED-Blue', 10);

        $response = $this->actingAs($this->merchantOn($mine, $merchant))->get(self::URI . '/stock');

        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringContainsString('MINE-Red', $html, 'premise: the merchant\'s own variant is not listed, so an absence below proves nothing');
        $this->assertStringNotContainsString(
            'DRIFTED-Blue',
            $html,
            'a product_variants row carrying another store\'s store_id was listed on this '
            . 'merchant\'s breakdown screen, so the listing query has no store predicate'
        );
        $this->assertStringNotContainsString(
            'data-ss-variant-quantity="' . $drifted->id . '-',
            $html,
            'a figure was printed for a variant row this store does not own'
        );
        $this->assertNotSame((int) $mineVariant->id, (int) $drifted->id, 'premise: the two fixtures are distinct rows');
    }

    /**
     * THE MERCHANT SETS A VARIANT'S FIGURE, AND IT LANDS ON THE VARIANT AND NOT ON THE PRODUCT.
     *
     * The second assertion is the one that matters. Before this change the handler passed the
     * literal `NO_VARIANT`, so a posted `variant_id` was IGNORED and the figure landed on the
     * PRODUCT-keyed row — a write to a different dimension, reported as success. "A row was
     * written" is therefore not the assertion; "a row was written against the variant AND none
     * against the product" is.
     */
    public function test_a_merchant_allocates_units_to_a_variant_at_a_named_warehouse(): void
    {
        [$merchant, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $depot = WarehouseInventory::createWarehouse($store->id, ['name' => 'Second depot']);

        $product = $this->variantProduct($store, 'Pistachio soap', 100);
        $variant = $this->variant($store, (int) $product->id, 'S-Red', 10);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->post(
            self::URI . '/stock/' . $product->id,
            ['warehouse_id' => $depot, 'variant_id' => $variant->id, 'quantity' => 8]
        );

        $this->assertTrue($response->isRedirect());
        $this->assertNull(session('error'), 'the save was refused: ' . (string) session('error'));

        $this->assertSame(
            8,
            (int) DB::table('product_warehouse_stock')
                ->where('warehouse_id', $depot)
                ->where('product_id', $product->id)
                ->where('variant_id', $variant->id)
                ->value('quantity'),
            "the variant's allocation was not written"
        );
        $this->assertSame(
            0,
            DB::table('product_warehouse_stock')
                ->where('product_id', $product->id)
                ->where('variant_id', WarehouseInventory::NO_VARIANT)
                ->count(),
            'THE FIGURE LANDED ON THE PRODUCT-KEYED ROW INSTEAD OF THE VARIANT. That is what the '
            . 'handler did before this change, because it passed the literal NO_VARIANT and ignored '
            . 'the posted variant — a write to the wrong dimension, reported to the merchant as a '
            . 'success.'
        );

        /* NEITHER TOTAL MOVED. This screen is bookkeeping; `products.product_stock` is the only
           column the oversell predicate names and `product_variants.stock` is the variant's. */
        $this->assertSame(
            100,
            (int) DB::table('products')->where('id', $product->id)->value('product_stock'),
            "allocating a variant's units changed the product's authoritative total"
        );
        $this->assertSame(
            10,
            (int) DB::table('product_variants')->where('id', $variant->id)->value('stock'),
            "allocating a variant's units changed the variant's authoritative total"
        );
    }

    /**
     * THE VARIANT'S TOTAL IS THE VARIANT'S, AND GOING OVER IT IS REFUSED WITH ITS OWN REASON.
     *
     * THE SINGLE MOST LIKELY WRONG IMPLEMENTATION of this slice reaches the variant dimension for
     * the WRITE while leaving the ceiling at `products.product_stock`. On a fixture where the two
     * agree it is invisible. Here the product holds 100 and the variant 10, and 50 is asked for:
     * the right answer refuses, the wrong one accepts and the merchant's breakdown stops summing.
     *
     * The reason is asserted, not merely the refusal — a refusal without its reason is satisfied by
     * any refusal, including a validator firing first or a crash.
     */
    public function test_allocating_beyond_the_variants_own_stock_is_refused_with_its_reason(): void
    {
        [$merchant, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $depot = WarehouseInventory::createWarehouse($store->id, ['name' => 'Second depot']);

        $product = $this->variantProduct($store, 'Olive soap', 100);
        $variant = $this->variant($store, (int) $product->id, 'S-Red', 10);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->post(
            self::URI . '/stock/' . $product->id,
            ['warehouse_id' => $depot, 'variant_id' => $variant->id, 'quantity' => 50]
        );

        $this->assertTrue($this->refused($response), 'a figure above the variant\'s own stock was accepted');
        $this->assertStringContainsString(
            'more units',
            strtolower((string) session('error')),
            'the refusal did not say the figure was above what is held. Any other reason means a '
            . 'different rule fired, and the ceiling may still be the PRODUCT\'s total. Got: '
            . (string) session('error')
        );
        $this->assertSame(
            0,
            DB::table('product_warehouse_stock')->where('product_id', $product->id)->count(),
            'a row was written for a figure above the variant\'s own stock'
        );
    }

    /**
     * ANOTHER STORE'S VARIANT CANNOT BE ALLOCATED, EVEN WITH THE CALLER'S OWN PRODUCT IN THE URL.
     *
     * `product_warehouse_stock` is in no `scoped_models` list and `ProductVariant` carries no
     * working scope, so the predicate here is `WarehouseInventory::totalFor()`'s joint
     * `store_id` + `product_id` + `id` lookup and nothing else. The hostile request sends the
     * foreign variant id against a product the merchant really owns, so a handler that checked only
     * the PRODUCT would pass it through.
     */
    public function test_another_stores_variant_cannot_be_allocated(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        WarehouseInventory::createWarehouse($mine->id, ['name' => 'My default']);
        $depot = WarehouseInventory::createWarehouse($mine->id, ['name' => 'My depot']);

        $myProduct = $this->variantProduct($mine, 'My soap', 100);
        $theirProduct = $this->variantProduct($theirs, 'Their soap', 100);
        $theirVariant = $this->variant($theirs, (int) $theirProduct->id, 'S-Red', 10);

        $response = $this->actingAs($this->merchantOn($mine, $merchant))->post(
            self::URI . '/stock/' . $myProduct->id,
            ['warehouse_id' => $depot, 'variant_id' => $theirVariant->id, 'quantity' => 3]
        );

        $this->assertTrue($this->refused($response), "another tenant's variant was allocated");

        /*
         * THE REASON, NOT JUST THE REFUSAL. A refusal asserted without its reason is satisfied by
         * any refusal — the permission gate, the figure parser, a crash — and here one of those
         * would mean the variant predicate never ran. The sentence is also the one that names
         * neither the product nor the variant as the limb that disagreed, because saying which
         * would tell a caller whether another tenant's row exists.
         */
        $this->assertStringContainsString(
            'could not be found',
            strtolower((string) session('error')),
            'the refusal did not say the product-or-variant was not found; the warehouse and the '
            . 'product here are the merchant\'s own, so any other reason means a different rule '
            . 'fired. Got: ' . (string) session('error')
        );
        $this->assertSame(
            0,
            DB::table('product_warehouse_stock')->where('variant_id', $theirVariant->id)->count(),
            "an allocation row names another tenant's variant"
        );
        $this->assertSame(
            0,
            DB::table('product_warehouse_stock')->where('product_id', $myProduct->id)->count(),
            'the refused request wrote a row against the caller\'s own product instead, which is the '
            . 'NO_VARIANT fallback doing the write the refusal was supposed to stop'
        );
    }

    /**
     * AND A VARIANT OF THE CALLER'S *OTHER* PRODUCT IS REFUSED TOO — THE PREDICATE IS JOINT.
     *
     * Same store, same merchant, same permission: only the `product_id` disagrees. This is the case
     * a store-only check passes and a variant-exists check passes, and it is the one that proves
     * the lookup is `(store, product, variant)` rather than any two of the three. Nothing
     * cross-tenant happens here; what it would produce is a row attributing one of the merchant's
     * products' units to another of them, which is a bookkeeping lie the merchant cannot see.
     */
    public function test_a_variant_belonging_to_another_of_the_merchants_own_products_is_refused(): void
    {
        [$merchant, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $depot = WarehouseInventory::createWarehouse($store->id, ['name' => 'Second depot']);

        $first = $this->variantProduct($store, 'First soap', 100);
        $second = $this->variantProduct($store, 'Second soap', 100);
        $variantOfSecond = $this->variant($store, (int) $second->id, 'S-Red', 10);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->post(
            self::URI . '/stock/' . $first->id,
            ['warehouse_id' => $depot, 'variant_id' => $variantOfSecond->id, 'quantity' => 3]
        );

        $this->assertTrue(
            $this->refused($response),
            'a variant of a DIFFERENT product was allocated against this one, so the lookup is not '
            . 'joint on (store, product, variant)'
        );
        $this->assertStringContainsString(
            'could not be found',
            strtolower((string) session('error')),
            'the refusal did not name the product-or-variant as the thing that was not found. Both '
            . 'the warehouse and both products here are the merchant\'s own, so any other reason '
            . 'means a different rule fired. Got: ' . (string) session('error')
        );
        $this->assertSame(
            0,
            DB::table('product_warehouse_stock')->count(),
            'a row was written for a variant that does not belong to the product in the URL'
        );
    }

    /**
     * A SIMPLE PRODUCT IS UNCHANGED BY ALL OF THIS — the control, in the other direction.
     *
     * The product-level path is what every existing case in `WarehouseScreenTest` drives, and this
     * change must not alter it. Posting no `variant_id` must still write the product-keyed row, and
     * the absent key must not be read as some variant id.
     */
    public function test_a_simple_product_still_allocates_at_the_product_level(): void
    {
        [$merchant, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $depot = WarehouseInventory::createWarehouse($store->id, ['name' => 'Second depot']);

        $product = $this->simpleProduct($store, 'Plain soap', 40);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->post(
            self::URI . '/stock/' . $product->id,
            ['warehouse_id' => $depot, 'quantity' => 12]
        );

        $this->assertTrue($response->isRedirect());
        $this->assertNull(session('error'), 'the simple-product save was refused: ' . (string) session('error'));

        $this->assertSame(
            12,
            (int) DB::table('product_warehouse_stock')
                ->where('warehouse_id', $depot)
                ->where('product_id', $product->id)
                ->where('variant_id', WarehouseInventory::NO_VARIANT)
                ->value('quantity'),
            'the product-level allocation path stopped working'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Fixtures
     * ---------------------------------------------------------------------------------------------
     */

    private function refused($response): bool
    {
        return $response->status() === 403 || ($response->isRedirect() && session()->has('error'));
    }

    private function merchantOn($store, $merchant)
    {
        $merchant->current_store = $store->id;
        $merchant->save();

        return $merchant->fresh();
    }

    private function simpleProduct($store, string $name, int $stock): Product
    {
        return $this->makeProduct($store, $name, $stock, 0);
    }

    private function variantProduct($store, string $name, int $stock): Product
    {
        return $this->makeProduct($store, $name, $stock, 1);
    }

    /**
     * Written through Eloquent: `Product` is `Cachable`, and CLAUDE.md records three measured false
     * readings from a raw insert followed by an Eloquent read under `CACHE_STORE=array`.
     */
    private function makeProduct($store, string $name, int $stock, int $isVariantProduct): Product
    {
        $product = new Product();
        $product->name = $name;
        $product->slug = \Illuminate\Support\Str::slug($name) . '-' . $store->id . '-' . uniqid();
        $product->track_stock = 1;
        $product->stock_order_status = 'not_allow';
        $product->product_stock = $stock;
        $product->low_stock_threshold = 0;
        $product->price = 10;
        $product->sale_price = 0;
        $product->variant_product = $isVariantProduct;
        $product->status = 1;
        $product->store_id = $store->id;
        $product->created_by = $store->created_by;
        $product->save();

        return $product->fresh();
    }

    private function variant($store, int $productId, string $label, int $stock): ProductVariant
    {
        $variant = new ProductVariant();
        $variant->product_id = $productId;
        $variant->variant = $label;
        $variant->sku = 'WVA-' . $productId . '-' . $label;
        $variant->price = 10;
        $variant->stock = $stock;
        $variant->stock_order_status = 'not_allow';
        $variant->variation_option = 'manage_stock';
        $variant->store_id = $store->id;
        $variant->save();

        return $variant->fresh();
    }
}
