<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Services\WarehouseInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-P4-02` — THE THREE WAREHOUSE SCREENS, RENDERED IN ARABIC (RTL) AND ENGLISH (LTR).
 * =================================================================================================
 *
 * THIS IS NOT A DESIGN REVIEW. It is the set of failures that are invisible in the source and that
 * this project has paid for more than once:
 *
 *   AN EMPTY CONTENT AREA        A view written in the `<x-*-layout>` slot shape renders perfect
 *                                chrome and HTTP 200 with NOTHING in it, because the WorkDo layouts
 *                                `@yield` and contain zero `$slot` references — measured 2026-11-10
 *                                in all four language/theme combinations. A status-code assertion
 *                                photographs that as success, so every assertion here names a
 *                                string that must be ON THE PAGE.
 *   A BLADE COMPILER 500         Three measured 500s in this repository, none of whose messages
 *                                mentioned a comment: `storeUncompiledBlocks()` runs before
 *                                `compileComments()`, so a raw-PHP directive's NAME inside a
 *                                `{{-- --}}` comment opens a raw block to the next closing
 *                                directive. These three views carry long comments, so they are
 *                                RENDERED here rather than read.
 *   A HARD-CODED DIRECTION       The layout forces `dir` from the principal's own language; a
 *                                literal `dir="ltr"` or a directional margin in a view would
 *                                survive that silently. Asserted on the rendered document.
 *   A SCREEN THAT LIES WHEN THE  The migration is development-and-test only until an owner runs it,
 *   DIMENSION IS ABSENT          so in production neither table exists. An empty list with no
 *                                explanation would be a confident statement that the store has no
 *                                warehouses. That branch is unreachable under `RefreshDatabase`,
 *                                which creates both tables, so the last case DROPS them — the same
 *                                instrument `WarehouseDimensionTest` uses on the service.
 *
 * WHAT IT DOES NOT CLAIM: that the Arabic reads like Arabic, or that the contrast passes. Those are
 * human review and a contrast harness respectively, and this project records that a quick colour
 * probe is NOT the instrument. The Arabic strings EXISTING is a separate question and
 * `Tests\Unit\Commerce\WarehouseStringsAreTranslatedTest` is what answers it — a missing entry is
 * the quietest possible failure, because `__()` falls back to the English key and the page renders
 * perfectly, in the right direction, in the wrong language. Nothing here could see that.
 */
final class WarehouseScreensRenderBilinguallyTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string}> */
    public static function locales(): array
    {
        return ['english' => ['en'], 'arabic' => ['ar']];
    }

    protected function setUp(): void
    {
        parent::setUp();

        /* APP_DEBUG OFF. With it on, the debug bar injects its own markup and its own untranslated
           badges into every page, which is CLAUDE.md's rule for any rendered-page measurement: the
           control is the setting, never subtracting a count. */
        config(['app.debug' => false]);
    }

    #[DataProvider('locales')]
    public function test_the_warehouse_list_renders_in_both_directions(string $locale): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse($store->id, [
            'name' => 'Damascus depot',
            'code' => 'DAM',
            'address' => 'Mazzeh',
        ]);

        $response = $this->actingAs($this->merchantIn($locale, $store, $merchant))->get('/warehouses');

        $response->assertStatus(200);

        $html = (string) $response->getContent();

        $this->assertDirection($locale, $html);

        // The content area is really populated — the slot-layout trap.
        $this->assertStringContainsString('Damascus depot', $html, 'the warehouse row is absent');
        $this->assertStringContainsString('name="name"', $html, 'the create form is absent');
        $this->assertStringContainsString('ss-label__required', $html, 'the required marker is absent');
    }

    #[DataProvider('locales')]
    public function test_the_edit_screen_renders_in_both_directions(string $locale): void
    {
        [$merchant, $store] = $this->makeTenant();
        $id = WarehouseInventory::createWarehouse($store->id, ['name' => 'Aleppo depot']);

        $response = $this->actingAs($this->merchantIn($locale, $store, $merchant))
            ->get('/warehouses/' . $id . '/edit');

        $response->assertStatus(200);

        $html = (string) $response->getContent();

        $this->assertDirection($locale, $html);
        $this->assertStringContainsString('Aleppo depot', $html, 'the warehouse name is absent');
        $this->assertStringContainsString('name="priority"', $html, 'the edit form is absent');
    }

    #[DataProvider('locales')]
    public function test_the_stock_breakdown_renders_in_both_directions(string $locale): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse($store->id, ['name' => 'Damascus depot']);
        $named = WarehouseInventory::createWarehouse($store->id, ['name' => 'Aleppo depot']);

        $product = $this->product($store, 'Olive soap', 60);
        WarehouseInventory::allocate($store->id, $named, (int) $product->id, 0, 25);

        $response = $this->actingAs($this->merchantIn($locale, $store, $merchant))->get('/warehouses/stock');

        $response->assertStatus(200);

        $html = (string) $response->getContent();

        $this->assertDirection($locale, $html);
        $this->assertStringContainsString('Olive soap', $html, 'the product row is absent');
        $this->assertStringContainsString('data-ss-warehouse-quantity', $html, 'the breakdown is absent');
        $this->assertStringContainsString('name="warehouse_id"', $html, 'the allocation form is absent');
    }

    /**
     * `P04-P4-02` GAP (c) — THE PER-VARIANT ROWS RENDER IN BOTH DIRECTIONS TOO.
     *
     * The variant breakdown added its own strings and its own nested lists, and a nested `<ul>` with
     * an `ms-3` indent is exactly the shape that reads correctly in one direction and wrongly in the
     * other. The logical `ms-*` utilities flip with `dir`, which is why the indent is written that
     * way rather than as `margin-left`, and this case is what says so by measurement.
     *
     * THE ARABIC SENTENCE IS ASSERTED, NOT JUST THE DIRECTION. A missing `ar.json` entry returns the
     * ENGLISH string, so the page renders perfectly — HTTP 200, `dir="rtl"`, no error — in the wrong
     * language. `WarehouseStringsAreTranslatedTest` is the census for that; this is the render half,
     * and it is cheap here because the string is already on the page.
     */
    #[DataProvider('locales')]
    public function test_the_variant_breakdown_renders_in_both_directions(string $locale): void
    {
        [$merchant, $store] = $this->makeTenant();
        WarehouseInventory::createWarehouse($store->id, ['name' => 'Damascus depot']);
        $named = WarehouseInventory::createWarehouse($store->id, ['name' => 'Aleppo depot']);

        $product = $this->variantProduct($store, 'Laurel soap', 60);
        $variant = $this->variant($store, (int) $product->id, 'S-Red', 9);

        WarehouseInventory::allocate($store->id, $named, (int) $product->id, (int) $variant->id, 4);

        $response = $this->actingAs($this->merchantIn($locale, $store, $merchant))->get('/warehouses/stock');

        $response->assertStatus(200);

        $html = (string) $response->getContent();

        $this->assertDirection($locale, $html);
        $this->assertStringContainsString('S-Red', $html, 'the variant row is absent');
        $this->assertStringContainsString(
            'data-ss-variant-quantity="' . $variant->id . '-' . $named . '">4<',
            $html,
            "the variant's own allocation is absent from the rendered page"
        );
        $this->assertStringContainsString(
            'name="variant_id"',
            $html,
            'the per-variant allocation form is absent, so a merchant cannot set the figure'
        );

        if ($locale === 'ar') {
            $this->assertStringContainsString(
                'مخزونه الخاص',
                $html,
                'the per-variant stock label rendered in English on an Arabic page, which is what a '
                . 'missing ar.json entry looks like: the page is valid and the language is wrong'
            );

            return;
        }

        $this->assertStringContainsString('its own stock', $html, 'the per-variant stock label is absent');
    }

    /**
     * THE PRODUCTION STATE, which no other case in the suite reaches.
     *
     * `RefreshDatabase` creates both tables, so the "not installed" branch is only reachable by
     * dropping them — and it is the branch every production request would take until an owner runs
     * the migration. The screens must render, say why they are empty, and refuse a write for a
     * stated reason rather than throwing: `WarehouseInventory` answers its empty value for every
     * entry point and never raises.
     */
    public function test_a_screen_says_so_when_the_dimension_is_not_installed(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant = $this->merchantIn('en', $store, $merchant);

        Schema::drop('product_warehouse_stock');
        Schema::drop('warehouses');

        $this->assertFalse(WarehouseInventory::available(), 'PREMISE: the drop really happened');

        $response = $this->actingAs($merchant)->get('/warehouses');

        $response->assertStatus(200);
        $response->assertSee('not available on this installation yet', false);

        $written = $this->actingAs($merchant)->post('/warehouses', ['name' => 'Nowhere']);

        $this->assertTrue($written->isRedirect(), 'the create did not refuse');
        $this->assertStringContainsString(
            'not available',
            strtolower((string) session('error')),
            'the refusal did not say that warehouses are not installed here'
        );

        /* The breakdown screen too, because it reads the dimension on every row and would be the
           first thing to throw. */
        $this->actingAs($merchant)->get('/warehouses/stock')->assertStatus(200);
    }

    private function assertDirection(string $locale, string $html): void
    {
        if ($locale === 'ar') {
            $this->assertMatchesRegularExpression('/<html[^>]*dir="rtl"/', $html, 'Arabic must render RTL');

            return;
        }

        $this->assertMatchesRegularExpression('/<html[^>]*dir="ltr"/', $html, 'English must render LTR');
    }

    private function merchantIn(string $locale, $store, $merchant)
    {
        /* `language` AND NOT A LOCALE CALL. `layouts/app.blade.php` builds `dir` from
           `auth()->user()->language` — it sets `SITE_RTL` for `ar` and `he` and reads it on the
           `<html>` tag — so `App::setLocale()` alone would translate the strings and leave the
           document left-to-right, which is the half of this that a source test cannot see. */
        $merchant->current_store = $store->id;
        $merchant->language = $locale;
        $merchant->save();

        return $merchant->fresh();
    }

    /** A `variant_product` parent, whose own `product_stock` is NOT what its variants sell from. */
    private function variantProduct($store, string $name, int $stock): Product
    {
        $product = $this->product($store, $name, $stock);
        $product->variant_product = 1;
        $product->save();

        return $product->fresh();
    }

    /** Through Eloquent, for the reason `product()` gives: `ProductVariant` is `Cachable` too. */
    private function variant($store, int $productId, string $label, int $stock): \App\Models\ProductVariant
    {
        $variant = new \App\Models\ProductVariant();
        $variant->product_id = $productId;
        $variant->variant = $label;
        $variant->sku = 'WBI-' . $productId . '-' . $label;
        $variant->price = 10;
        $variant->stock = $stock;
        $variant->stock_order_status = 'not_allow';
        $variant->variation_option = 'manage_stock';
        $variant->store_id = $store->id;
        $variant->save();

        return $variant->fresh();
    }

    /** See `WarehouseScreenTest::product()` — written through Eloquent because `Product` is cached. */
    private function product($store, string $name, int $stock): Product
    {
        $product = new Product();
        $product->name = $name;
        $product->slug = \Illuminate\Support\Str::slug($name) . '-' . $store->id;
        $product->track_stock = 1;
        $product->stock_order_status = 'not_allow';
        $product->product_stock = $stock;
        $product->low_stock_threshold = 0;
        $product->price = 10;
        $product->sale_price = 0;
        $product->variant_product = 0;
        $product->status = 1;
        $product->store_id = $store->id;
        $product->created_by = $store->created_by;
        $product->save();

        return $product->fresh();
    }
}
