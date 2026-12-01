<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P4-F060` — `ProductController::update()`'s `choice_no` VARIANT WRITER CREATED ROWS WITH NO
 * `store_id`, WHILE THE OTHER TWO WRITERS IN THE SAME CONTROLLER BOTH STAMP ONE.
 * =================================================================================================
 *
 * Three places in `ProductController` call `new ProductVariant`. Measured at HEAD:
 *
 *   | writer | stamps `store_id`? | from |
 *   |---|---|---|
 *   | `store()`'s combination loop | **yes** | `getCurrentStore()` |
 *   | `update()`'s ATTRIBUTE loop | **yes** | `$product->store_id` |
 *   | `update()`'s `choice_no` loop | **NO** | — |
 *
 * So the defect is an ASYMMETRY and not a platform-wide absence, which is what makes it a defect
 * rather than a design: the same controller already knows the answer, twice, and this one path
 * skips it. `product_variants.store_id` is nullable, so the insert succeeds silently and the row
 * is only wrong later.
 *
 * **WHY IT MATTERS, measured rather than asserted.** A variant with a NULL `store_id` has no tenant
 * to attribute anything to, and this repository already records three consequences of that state:
 *
 *  - `ProductStockService::sourceFromWarehouse()` reads the DECREMENTED ROW's own `store_id` and
 *    returns early when it is absent, so **`INV-001`/`INV-007` warehouse sourcing silently never
 *    records a movement for such a variant** — the units leave and no depot is debited.
 *  - `WarehouseInventory::allocate()` refuses a row with no store, so the allocation side is
 *    unreachable for it too.
 *  - a store-scoped reader stops seeing the row at all;
 *    `StorefrontGuestCartStockTenancyTest::test_a_variant_whose_own_store_id_is_null_or_drifted_is_still_served`
 *    exists precisely because a pre-checkout stock gate keyed on that column would tell a shopper
 *    "product not found" about a product their own merchant sells.
 *
 * **IT IS NOT A CROSS-TENANT HOLE and this file does not claim one.** `update()` establishes
 * ownership of `$product` before reaching either loop, so a merchant can only do this to their own
 * product. What it produces is a row that no tenant owns, which is a correctness and
 * inventory-accounting defect rather than an isolation one. Saying which it is, is the difference
 * the reviewer checklist asks for.
 *
 * **REACHABILITY, stated honestly.** `edit.blade.php` posts no `choice_no`, so no browser takes
 * this path — the same reachability note the refusal guard a few lines above it carries. Nothing
 * validates the fields away, so a merchant holding `Edit Products` reaches it by hand-posting, and
 * the Flutter admin app's product writer is a separate surface. It is **latent through the UI and
 * live through the endpoint**, which is why it is fixed and not merely recorded.
 *
 * **THE VALUE WRITTEN IS `$product->store_id`, NOT `getCurrentStore()`** — copied from the
 * attribute path two loops away, which records the reason: the product's own store is
 * authoritative, it self-heals a row whose column has drifted, and `getCurrentStore()` reads the
 * DEFAULT `web` guard and answers null for a user with no `current_store`, which is how the NULL
 * rows that reader test exists for were produced in the first place.
 *
 * ASSERTIONS GO THROUGH `DB::table`. `ProductVariant` is not in `scoped_models`, so the scope adds
 * no predicate — but a raw read is also immune to the model cache, and this file's whole subject is
 * the value of one column on a freshly written row.
 */
final class ChoiceVariantCarriesItsStoreTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function makeCategory(int $storeId): int
    {
        return (int) \DB::table('categories')->insertGetId([
            'name' => 'Textiles',
            'slug' => 'f060-textiles-' . $this->uniqueFixtureRef(),
            'trending' => 0,
            'status' => 1,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array{0:\App\Models\User,1:\App\Models\Store,2:Product,3:int} */
    private function arrange(): array
    {
        /* A decoy store first, so the store under test is not store 1 and "the product's store",
           "store 1" and "the merchant's user id" are three different numbers. */
        [$decoy] = $this->makeTenant();
        $this->makeStore($decoy, ['slug' => 'f060-decoy-' . $this->uniqueFixtureRef()]);

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Edit Products');
        $categoryId = $this->makeCategory($store->id);

        $product = Product::forceCreate([
            'name' => 'Scarf',
            'slug' => 'f060-scarf-' . $this->uniqueFixtureRef(),
            'description' => 'x',
            'price' => 10,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 7,
            'status' => 1,
            'variant_product' => 1,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        $this->assertNotSame(1, (int) $store->id,
            'premise: the store under test must not be store 1, or a writer that resolves the '
            . 'wrong store still produces the right number.');

        return [$merchant, $store, $product, $categoryId];
    }

    /**
     * The `choice_no` payload, as the handler reads it: a numbered choice, its options, and one
     * `sku_`/`stock_`/`price_` triple per combination name. `variant_product` must be non-zero or
     * `update()` takes its no-variant arm and this loop never runs.
     */
    private function payload(int $categoryId, array $combinations): array
    {
        $fields = [
            'name' => 'Scarf',
            'category_id' => $categoryId,
            'status' => 1,
            'variant_product' => 1,
            'price' => 10,
            'sale_price' => 0,
            'cost_price' => 5,
            'trending' => 0,
            'track_stock' => 1,
            'product_stock' => 7,
            'stock_status' => 'in_stock',
            'low_stock_threshold' => 0,
            'choice_no' => [1],
            /* ONE comma-separated STRING, not one array element per option. The handler does
               `implode('|', $request[$name])` and then `explode(',', $my_str)`, so an array of two
               values becomes the single combination name `Red|Blue` — measured: the insert then
               failed on a NOT NULL price, because no `price_Red|Blue` was posted. */
            'choice_options_1' => [implode(',', $combinations)],
        ];

        foreach ($combinations as $name) {
            $key = str_replace('.', '_', $name);
            $fields['sku_' . $key] = 'SKU-' . $key;
            $fields['stock_' . $key] = 5;
            $fields['price_' . $key] = 25;
        }

        return $fields;
    }

    private static function variantRows(int $productId): array
    {
        return \DB::table('product_variants')->where('product_id', $productId)
            ->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    // ───────────────────────────────────────────────────────────────────────────── the defect

    #[Test]
    public function test_a_variant_created_by_the_choice_path_carries_the_products_store(): void
    {
        [$merchant, $store, $product, $categoryId] = $this->arrange();

        $response = $this->actingAs($merchant)
            ->put(route('product.update', $product->id), $this->payload($categoryId, ['Red', 'Blue']));

        $this->assertNotSame(500, $response->status(),
            'the save failed outright, so nothing below is about store_id: '
            . substr(strip_tags((string) $response->getContent()), 0, 300));

        $rows = self::variantRows((int) $product->id);

        $this->assertNotSame([], $rows,
            'premise: the choice_no loop created no variant at all, so this test cannot see the '
            . 'column it is about. Check that variant_product is non-zero in the payload — '
            . 'update() takes its no-variant arm otherwise and never reaches this writer.');

        foreach ($rows as $row) {
            $this->assertSame((int) $store->id, (int) ($row['store_id'] ?? 0), sprintf(
                'the variant "%s" was created with store_id %s instead of the product\'s %d. '
                . 'A variant with no store has no tenant to attribute units to: '
                . 'ProductStockService::sourceFromWarehouse() returns early on it, so INV-001 / '
                . 'INV-007 warehouse sourcing silently records nothing when it sells, and every '
                . 'store-scoped reader stops seeing the row.',
                (string) $row['variant'],
                var_export($row['store_id'] ?? null, true),
                (int) $store->id
            ));
        }
    }

    /**
     * AND THE ROW A LATER SAVE *UPDATES* MUST END UP RIGHT TOO — the self-healing half the
     * attribute path's own note claims for its fix, driven rather than inherited.
     *
     * A pre-existing variant whose column has drifted (store 1, a real state this repository
     * records an operator's no-op save producing) must be corrected by the next save of that
     * combination, not merely left alone because the row already existed.
     */
    #[Test]
    public function test_a_drifted_variant_is_corrected_by_the_next_choice_save(): void
    {
        [$merchant, $store, $product, $categoryId] = $this->arrange();

        $drifted = ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'Red',
            'variation_option' => 'manage_stock',
            'sku' => 'F060-DRIFT',
            'price' => 10,
            'stock' => 3,
            'store_id' => 1,
        ]);

        $this->assertSame(1, (int) \DB::table('product_variants')
            ->where('id', $drifted->id)->value('store_id'),
            'premise: the fixture did not actually store the drifted value.');

        $response = $this->actingAs($merchant)
            ->put(route('product.update', $product->id), $this->payload($categoryId, ['Red']));

        $this->assertNotSame(500, $response->status());

        $this->assertSame((int) $store->id, (int) \DB::table('product_variants')
            ->where('id', $drifted->id)->value('store_id'),
            'a save covering this combination left the drifted store_id in place, so the row '
            . 'stays invisible to every store-scoped reader');
    }

    // ────────────────────────────────────────────────────────────────────────────── controls

    /**
     * THE CONTROL THAT MATTERS: the fix must not touch the values the save is actually about.
     * A change that stamped the store and lost the stock or the price would pass the cases above.
     */
    #[Test]
    public function test_the_save_still_writes_the_price_stock_and_sku_it_was_given(): void
    {
        [$merchant, , $product, $categoryId] = $this->arrange();

        $this->actingAs($merchant)
            ->put(route('product.update', $product->id), $this->payload($categoryId, ['Red']));

        $row = \DB::table('product_variants')
            ->where('product_id', $product->id)->where('variant', 'Red')->first();

        $this->assertNotNull($row, 'premise: the combination was not written at all.');
        $this->assertSame(25.0, (float) $row->price, 'the posted price was lost');
        $this->assertSame(5, (int) $row->stock, 'the posted stock was lost');
        $this->assertStringContainsString('SKU-Red', (string) $row->sku, 'the posted sku was lost');
    }

    /**
     * AND THE WRITER MUST NOT REACH ANOTHER TENANT'S VARIANT ROW. The combination lookup is
     * `ProductVariant::where('product_id', ...)->where('variant', ...)` with no store predicate —
     * safe only because `$product` is ownership-checked first, which is a claim worth driving
     * rather than reading: another store's product with the SAME combination name must be
     * untouched.
     */
    #[Test]
    public function test_another_stores_identically_named_variant_is_untouched(): void
    {
        [$merchant, , $product, $categoryId] = $this->arrange();
        [, $storeB] = $this->makeTenant();

        $foreignProduct = Product::forceCreate([
            'name' => 'Scarf', 'slug' => 'f060-b-' . $this->uniqueFixtureRef(),
            'description' => 'x', 'price' => 10, 'track_stock' => 1, 'trending' => 0,
            'stock_status' => 'in_stock', 'product_stock' => 7, 'status' => 1,
            'variant_product' => 1, 'store_id' => $storeB->id,
            'created_by' => $storeB->created_by,
        ]);

        $foreign = ProductVariant::forceCreate([
            'product_id' => $foreignProduct->id,
            'variant' => 'Red',
            'variation_option' => 'manage_stock',
            'sku' => 'F060-STORE-B',
            'price' => 999,
            'stock' => 77,
            'store_id' => $storeB->id,
        ]);

        $this->actingAs($merchant)
            ->put(route('product.update', $product->id), $this->payload($categoryId, ['Red']));

        $after = (array) \DB::table('product_variants')->where('id', $foreign->id)->first();

        $this->assertSame((int) $storeB->id, (int) $after['store_id'],
            "store B's variant had its store_id rewritten by a store-A save");
        $this->assertSame(999.0, (float) $after['price'], "store B's variant price was rewritten");
        $this->assertSame(77, (int) $after['stock'], "store B's variant stock was rewritten");
    }
}
