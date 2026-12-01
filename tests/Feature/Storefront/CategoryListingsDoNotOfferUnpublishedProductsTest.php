<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * GAP-356 / CUST-003 — THE HOME-PAGE CATEGORY BLOCKS LIST ONLY PUBLISHED PRODUCTS.
 * =================================================================================================
 *
 * `Category::product_details()` is `hasMany(Product::class, 'category_id', 'id')` with **no**
 * `status` predicate and **no** store predicate, and stylique's and greentic's home-page category
 * blocks iterate it (`themes/stylique/views/main_file.blade.php`,
 * `themes/greentic/views/main_file.blade.php`). So a product the merchant has unpublished was
 * listed, with its price and an add-to-cart control, on the storefront home page.
 *
 * DISTINCT FROM `GAP-351`, which closed four *search* doors. This is a *listing* door, and it is
 * how `SearchDoesNotOfferUnpublishedProductsTest` kept reading red after a correct search fix: a
 * page-wide assertion was photographing this reader as well as the dropdown. That file reports it
 * and deliberately does not change it; this one changes it.
 *
 * THE PREDICATE GOES AT THE CALL SITES, NOT ON THE RELATION, and that is the register's own
 * reasoning rather than a preference: `Category::getTotalProductAttribute()` counts
 * `product_details()` for a MERCHANT, and a merchant's "how many products are in this category"
 * count must still include the ones they have unpublished. Filtering the relation would silently
 * change that count. `test_the_relation_itself_is_unfiltered_so_the_merchants_own_count_is_intact`
 * is what stops a later simplification moving the predicate on to the relation.
 *
 * THE STORE PREDICATE IS MEASURED HERE TOO, AND IT WAS A SECOND DEFECT RATHER THAN A PRECAUTION.
 * `Product` carries no effective global scope (CLAUDE.md §1: it is not in `config/tenancy.php`'s
 * `scoped_models`, so `StoreScope` adds no predicate for any principal), and the relation keys on
 * `category_id` ALONE. Measured before the fix: a product belonging to store B whose `category_id`
 * holds store A's category id was listed on store A's home page. `products.category_id` has no
 * foreign key, so nothing in the schema prevents that row existing.
 *
 * WHY THE ASSERTIONS READ THE RELATION AND NOT THE PAGE BODY. The storefront home page renders
 * several independent product readers (bestsellers, a random 20, the search composer's dataset),
 * so a body-wide `assertDontSee` measures all of them at once and cannot say which one a change is
 * about — the rule CLAUDE.md §3 records for a stylesheet census, and the one that cost a red run
 * on the sibling file.
 */
final class CategoryListingsDoNotOfferUnpublishedProductsTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * A store, one active category, and a published plus an unpublished product in it.
     *
     * @return array{0: \App\Models\Store, 1: Category, 2: Product, 3: Product}
     */
    private function storeWithACategoryOfBothKinds(string $tag): array
    {
        [$merchant, $store] = $this->makeTenant();

        $category = Category::forceCreate([
            'name' => $tag . '-cat',
            'slug' => $tag . '-cat-' . $this->uniqueFixtureRef(),
            'store_id' => $store->id,
            'status' => 1,
        ]);

        $make = function (string $suffix, int $status, ?int $storeId = null) use ($tag, $store, $category, $merchant): Product {
            return Product::forceCreate([
                'name' => $tag . '-' . $suffix,
                'slug' => $tag . '-' . $suffix . '-' . $this->uniqueFixtureRef(),
                'price' => 100.00,
                'sale_price' => 100.00,
                'product_stock' => 10,
                'track_stock' => 0,
                'variant_product' => 0,
                'status' => $status,
                'stock_status' => 'in_stock',
                'category_id' => $category->id,
                'average_rating' => 4,
                'store_id' => $storeId ?? $store->id,
                'created_by' => $merchant->id,
            ]);
        };

        return [$store, $category, $make('published', 1), $make('unpublished', 0)];
    }

    /** The names the relation handed over, for one category of one eager-loaded collection. */
    private function listedNames($categories, int $categoryId): array
    {
        $category = collect($categories)->firstWhere('id', $categoryId);

        $this->assertNotNull($category, sprintf(
            'premise: category %d is in the dataset at all. Without it every absence assertion '
            . 'below passes vacuously.', $categoryId
        ));

        return collect($category->product_details)->pluck('name')->values()->all();
    }

    /*
    |--------------------------------------------------------------------------
    | 1 — the live door: the storefront home page
    |--------------------------------------------------------------------------
    */

    public function test_the_home_page_category_block_lists_the_published_product_and_not_the_unpublished_one(): void
    {
        config(['app.debug' => false]);

        [$store, $category, $published, $unpublished] = $this->storeWithACategoryOfBothKinds('home');

        /* `config('theme.active')` is stylique, but naming the theme makes the rendered block a
           premise rather than a coincidence of the config default (CLAUDE.md §6). */
        $store->theme_id = 'stylique';
        $store->save();

        $response = $this->get('/' . $store->slug . '/home');

        $this->assertSame(200, $response->status(),
            'premise: the storefront home page rendered, so the handler ran.');

        $data = $response->original->getData();

        $this->assertArrayHasKey('top_categories', $data,
            'premise: the handler still hands the theme its category block dataset. The two themes '
            . 'iterate `$category->product_details` over exactly this key.');

        $names = $this->listedNames($data['top_categories'], $category->id);

        $this->assertContains($published->name, $names,
            'PREMISE: the published product really is listed. Without this the absence below is '
            . 'satisfied by an empty relation — a broken fixture or a filtered-to-nothing query.');

        $this->assertNotContains($unpublished->name, $names,
            'the home-page category block listed a product the merchant has unpublished. '
            . 'GAP-356: `Category::product_details()` has no status predicate and the call site '
            . 'added none.');
    }

    public function test_the_home_page_category_block_does_not_reach_another_stores_product(): void
    {
        config(['app.debug' => false]);

        [$storeA, $categoryA] = $this->storeWithACategoryOfBothKinds('tenA');
        [, , $publishedB] = $this->storeWithACategoryOfBothKinds('tenB');

        /*
         * STORE B'S PRODUCT IS PUBLISHED AND IS MOVED ON TO STORE A'S CATEGORY ID. Only a store
         * predicate can exclude it: `Product` has no effective global scope and the relation keys
         * on `category_id` alone. `products.category_id` carries no foreign key, so this row is
         * one the schema permits.
         */
        $publishedB->category_id = $categoryA->id;
        $publishedB->save();

        $storeA->theme_id = 'stylique';
        $storeA->save();

        $response = $this->get('/' . $storeA->slug . '/home');
        $this->assertSame(200, $response->status(), 'premise: store A\'s home page rendered.');

        $names = $this->listedNames($response->original->getData()['top_categories'], $categoryA->id);

        $this->assertNotContains($publishedB->name, $names,
            'store B\'s product was listed on store A\'s home page. The category block\'s relation '
            . 'keys on `category_id` alone, so the call site owes the store predicate.');
    }

    /*
    |--------------------------------------------------------------------------
    | 2 — `getProductCategory()`, both of its branches
    |--------------------------------------------------------------------------
    */

    /**
     * BOTH BRANCHES ARE DRIVEN DIRECTLY, and the helper having no caller today is the reason to do
     * it rather than a reason to skip it: measured repo-wide, `getProductCategory` is referenced
     * only by its own declaration, so no HTTP route reaches it and a theme that calls it tomorrow
     * would inherit the defect silently.
     */
    public function test_the_named_category_branch_of_the_helper_lists_only_published_products(): void
    {
        [$store, $category, $published, $unpublished] = $this->storeWithACategoryOfBothKinds('named');

        $names = $this->listedNames(
            getProductCategory([$category->id], $store->id, $store->theme_id),
            $category->id
        );

        $this->assertContains($published->name, $names, 'premise: the helper returned the category with its published product.');
        $this->assertNotContains($unpublished->name, $names,
            'getProductCategory() named-category branch handed over an unpublished product.');
    }

    public function test_the_all_categories_branch_of_the_helper_lists_only_published_products(): void
    {
        [$store, $category, $published, $unpublished] = $this->storeWithACategoryOfBothKinds('all');

        $names = $this->listedNames(
            getProductCategory([], $store->id, $store->theme_id),
            $category->id
        );

        $this->assertContains($published->name, $names, 'premise: the helper returned the category with its published product.');
        $this->assertNotContains($unpublished->name, $names,
            'getProductCategory() all-categories branch handed over an unpublished product.');
    }

    public function test_the_helper_does_not_reach_another_stores_product(): void
    {
        [$storeA, $categoryA] = $this->storeWithACategoryOfBothKinds('helpA');
        [, , $publishedB] = $this->storeWithACategoryOfBothKinds('helpB');

        $publishedB->category_id = $categoryA->id;
        $publishedB->save();

        $names = $this->listedNames(
            getProductCategory([$categoryA->id], $storeA->id, $storeA->theme_id),
            $categoryA->id
        );

        $this->assertNotContains($publishedB->name, $names,
            'getProductCategory() handed store A another store\'s product.');
    }

    /*
    |--------------------------------------------------------------------------
    | 3 — what must NOT change
    |--------------------------------------------------------------------------
    */

    /**
     * THE MERCHANT'S OWN COUNT STILL COUNTS EVERYTHING. `getTotalProductAttribute()` reads
     * `product_details()->count()`, and a merchant asking how many products are in a category
     * means all of them. This is the assertion that keeps the predicate at the call sites: move it
     * on to the relation and this case goes red.
     */
    public function test_the_relation_itself_is_unfiltered_so_the_merchants_own_count_is_intact(): void
    {
        [, $category] = $this->storeWithACategoryOfBothKinds('count');

        $this->assertSame(2, (int) $category->fresh()->total_product,
            'the merchant-facing product count for a category no longer includes unpublished '
            . 'products. The storefront predicate has been moved on to the relation, which changes '
            . 'a figure the merchant reads — the reason GAP-356 names the call sites instead.');
    }
}
