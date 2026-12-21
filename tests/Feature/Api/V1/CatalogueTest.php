<?php

namespace Tests\Feature\Api\V1;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 (Amendment 04) — Stream A, A4: api/v1 catalogue reads.
 *
 * The decisive test is cross-tenant isolation: Product and Category are unscoped,
 * so store B's catalogue must be invisible through store A's slug — in the list,
 * in search, and (above all) in product-detail-by-id, which must be
 * where(store_id)+where(id), never a bare find().
 */
final class CatalogueTest extends SecurityTestCase
{
    use RefreshDatabase;

    private string $slugA;
    private string $slugB;
    private int $storeAId;
    private int $storeBId;
    private int $ownerA;
    private int $ownerB;
    private int $catA;
    private int $productA1;
    private int $productB1;

    protected function setUp(): void
    {
        parent::setUp();
        [$merchantA, $storeA] = $this->makeTenant();
        [$merchantB, $storeB] = $this->makeTenant();
        $this->ownerA = (int) $merchantA->id;
        $this->ownerB = (int) $merchantB->id;
        $this->slugA = $storeA->slug;
        $this->slugB = $storeB->slug;
        $this->storeAId = (int) $storeA->id;
        $this->storeBId = (int) $storeB->id;

        $this->catA = (int) Category::create(['name' => 'Medicine A', 'slug' => 'medicine-a', 'status' => 1, 'store_id' => $this->storeAId])->id;
        Category::create(['name' => 'Secret B', 'slug' => 'secret-b', 'status' => 1, 'store_id' => $this->storeBId]);

        $this->productA1 = $this->makeProduct($this->storeAId, 'Aspirin A', 10.0, 8.0, $this->catA);
        $this->makeProduct($this->storeAId, 'Bandage A', 5.0, 0.0, $this->catA);
        $this->productB1 = $this->makeProduct($this->storeBId, 'Forbidden B', 99.0, 0.0, null);

        ProductVariant::create(['product_id' => $this->productA1, 'variant' => '100mg', 'sku' => 'ASP-100', 'price' => 10.0]);
    }

    private function makeProduct(int $storeId, string $name, float $price, float $sale, ?int $catId): int
    {
        $p = new Product([
            'name' => $name, 'slug' => \Illuminate\Support\Str::slug($name) . '-' . $storeId,
            'price' => $price, 'sale_price' => $sale, 'status' => 1, 'product_type' => null,
            'category_id' => $catId, 'store_id' => $storeId, 'product_stock' => 50, 'stock_status' => 'in_stock',
            'average_rating' => 4, 'track_stock' => 0, 'variant_product' => 0, 'trending' => 0,
        ]);
        $p->created_by = $storeId === $this->storeAId ? $this->ownerA : $this->ownerB; // not fillable
        $p->save();
        return (int) $p->id;
    }

    private function url(string $slug, string $path): string
    {
        return '/api/v1/' . $slug . '/' . $path;
    }

    public function test_categories_are_store_scoped(): void
    {
        $r = $this->getJson($this->url($this->slugA, 'categories'))->assertOk()->assertJsonPath('status', 1);
        $names = array_column($r->json('data.categories'), 'name');
        $this->assertContains('Medicine A', $names);
        $this->assertNotContains('Secret B', $names, 'store B category leaked into store A');
    }

    public function test_products_list_is_store_scoped_and_paginates(): void
    {
        $r = $this->getJson($this->url($this->slugA, 'products'))->assertOk()->assertJsonPath('status', 1);
        $names = array_column($r->json('data.products'), 'name');
        $this->assertContains('Aspirin A', $names);
        $this->assertContains('Bandage A', $names);
        $this->assertNotContains('Forbidden B', $names, "store B product leaked into store A's list");
        $this->assertSame(2, $r->json('data.pagination.total'));
    }

    public function test_sale_price_drives_final_price(): void
    {
        $r = $this->getJson($this->url($this->slugA, 'products?category_id=' . $this->catA));
        $byName = collect($r->json('data.products'))->keyBy('name');
        $this->assertEquals(8.0, $byName['Aspirin A']['final_price']); // sale 8 < price 10
        $this->assertEquals(5.0, $byName['Bandage A']['final_price']); // no sale → base price
    }

    public function test_search_filters_within_the_store(): void
    {
        $r = $this->getJson($this->url($this->slugA, 'search?q=Aspirin'))->assertOk();
        $names = array_column($r->json('data.products'), 'name');
        $this->assertSame(['Aspirin A'], $names);

        // Searching store A for store B's product name finds nothing.
        $this->getJson($this->url($this->slugA, 'search?q=Forbidden'))->assertOk()->assertJsonPath('data.pagination.total', 0);
    }

    public function test_search_requires_a_term(): void
    {
        $this->getJson($this->url($this->slugA, 'search'))->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'query_required');
    }

    public function test_product_detail_is_store_guarded_and_includes_variants(): void
    {
        $r = $this->getJson($this->url($this->slugA, 'products/' . $this->productA1))->assertOk()->assertJsonPath('status', 1);
        $r->assertJsonPath('data.product.name', 'Aspirin A');
        $this->assertEquals(8.0, $r->json('data.product.final_price'));
        $this->assertCount(1, $r->json('data.product.variants'));
        $this->assertSame('ASP-100', $r->json('data.product.variants.0.sku'));
    }

    public function test_product_detail_by_id_cannot_cross_tenants(): void
    {
        // Store B's product id requested through store A's slug → not_found (the GAP-243 guard).
        $this->getJson($this->url($this->slugA, 'products/' . $this->productB1))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'not_found');

        // And it IS reachable through its own store.
        $this->getJson($this->url($this->slugB, 'products/' . $this->productB1))
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.product.name', 'Forbidden B');
    }

    // --- GAP-V1-05: product detail BY SLUG (new door; id route unchanged) -----

    private function slugOf(int $storeId, string $name): string
    {
        return \Illuminate\Support\Str::slug($name) . '-' . $storeId;
    }

    public function test_product_detail_by_slug_returns_the_product_for_the_right_store(): void
    {
        $slug = $this->slugOf($this->storeAId, 'Aspirin A');
        $r = $this->getJson($this->url($this->slugA, 'products/by-slug/' . $slug))
            ->assertOk()->assertJsonPath('status', 1);
        $r->assertJsonPath('data.product.name', 'Aspirin A');
        $this->assertEquals(8.0, $r->json('data.product.final_price'));
        $this->assertCount(1, $r->json('data.product.variants'));
        $this->assertSame('ASP-100', $r->json('data.product.variants.0.sku'));
    }

    public function test_product_detail_by_slug_body_is_identical_to_by_id(): void
    {
        $slug = $this->slugOf($this->storeAId, 'Aspirin A');
        $byId = $this->getJson($this->url($this->slugA, 'products/' . $this->productA1))->assertOk()->json('data.product');
        $bySlug = $this->getJson($this->url($this->slugA, 'products/by-slug/' . $slug))->assertOk()->json('data.product');
        $this->assertSame($byId, $bySlug, 'by-slug detail body must match by-id byte for byte');
    }

    public function test_product_detail_by_slug_cannot_cross_tenants(): void
    {
        // Store B's product slug requested through store A's slug → not_found (unscoped Product guard).
        $slugB = $this->slugOf($this->storeBId, 'Forbidden B');
        $this->getJson($this->url($this->slugA, 'products/by-slug/' . $slugB))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'not_found');

        // And it IS reachable through its own store's slug.
        $this->getJson($this->url($this->slugB, 'products/by-slug/' . $slugB))
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.product.name', 'Forbidden B');
    }

    public function test_product_detail_by_unknown_slug_is_not_found(): void
    {
        $this->getJson($this->url($this->slugA, 'products/by-slug/no-such-product'))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'not_found');
    }
}
