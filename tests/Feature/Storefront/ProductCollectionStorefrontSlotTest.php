<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\ProductCollectionPlacement;
use App\Models\Store;
use App\Models\User;
use App\Services\ProductCollectionResolver;
use App\Support\Catalogue\CollectionKind;
use App\Support\Catalogue\CollectionSlot;
use App\Support\Catalogue\CollectionSort;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `PRD-006` — THE PLACED COLLECTION, ON THE PAGES A SHOPPER ACTUALLY OPENS.
 * =================================================================================================
 *
 *     PRD-006  مجموعات منتجات يدوية وذكية وربطها بالثيمات.
 *              Manual and smart product collections, linked to themes
 *
 * WHAT THIS ADDS TO A FEATURE THAT ALREADY HAS TESTS. `ProductCollectionResolverTest` drives the
 * resolver and its tenancy predicates; `ProductCollectionController`'s screens are tested for the
 * merchant. **Nothing rendered a placement on the storefront** — measured by grep before this
 * slice: `ProductCollectionResolver` appeared in no file under `resources/views/` or `themes/`. So
 * «وربطها بالثيمات» — *linked to the themes* — had a merchant screen, four slot tokens, a
 * placements table, a resolver and no shop. A merchant could place a collection and nothing
 * appeared anywhere.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THESE CASES AVOID PASSING FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **EVERY CASE IS A REAL PAGE REQUEST.** The slot markup is emitted by a Blade partial through
 *    a `@push`/`@stack` sequence that `StorefrontSectionOrder::permute()` decides, so a test that
 *    called `slotContent()` and asserted on its array would prove nothing about whether a shopper
 *    sees anything. Three routes are driven: `/{slug}/home`, `/{slug}/product/{slug}` and
 *    `/{slug}/product-list`.
 *
 * 2. **ALL THREE THEMES.** The home page is `main_file.blade.php` and there are THREE of them, one
 *    per theme, each with its own `$ssBlocks` sequence — `CLAUDE.md`'s four-copies hazard in its
 *    other form. A slot added to one and missed in two is invisible to a single-theme test, so
 *    {@see test_every_theme_renders_a_home_placement()} drives each.
 *
 * 3. **THE THEMELESS STORE IS A CASE AND NOT AN AFTERTHOUGHT.** `stores.theme_id` is NOT NULL, so
 *    a store with no theme chosen carries the empty STRING and is rendered from
 *    `config('theme.active')` — which is also the slug its merchant's placement form offers. A
 *    view that looked up placements under `$store->theme_id` would find none, silently, for
 *    exactly those stores.
 *
 * 4. **EVERY ABSENCE CASE HAS A POSITIVE CONTROL.** A partial that rendered nothing at all would
 *    satisfy "another store's placement is not shown", "a disabled one is not shown" and "an empty
 *    collection shows no heading" together, so each drives a placement that IS rendered in the
 *    same assertion pass.
 *
 * 5. **NEITHER STORE IS STORE 1 AND NEITHER STORE'S ID IS ITS OWNER'S** — decoys first, so "the
 *    route's store", "store 1" and "its owner's id" are three different numbers.
 *
 * 6. **THE MARKUP IS READ THROUGH THE DOM.** `assertSee` on a product name would pass on a page
 *    that printed it in the catalogue grid, in a script tag or in a `<meta>`; the oracle below
 *    reads the slot element's own subtree.
 */
class ProductCollectionStorefrontSlotTest extends TestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    private Store $other;

    private Product $mug;

    private Product $tin;

    protected function setUp(): void
    {
        parent::setUp();

        // Decoys first — see trap 5. The second is a store with no merchant of its own, so the
        // store under test does not come out with store id == owner id.
        [$decoy] = $this->makeTenant('cs-decoy-a');
        $this->makeStore($decoy, 'cs-decoy-b');

        [$this->merchant, $this->store] = $this->makeTenant('cs-shop');
        [, $this->other] = $this->makeTenant('cs-rival');

        $this->assertNotSame(1, (int) $this->store->id, 'premise: the store under test is store 1');
        $this->assertNotSame((int) $this->merchant->id, (int) $this->store->id,
            'premise: the store id equals its owner\'s user id, so two wrong answers are one number');

        $this->mug = $this->product($this->store, 'Blue mug');
        $this->tin = $this->product($this->store, 'Tea tin');

        ProductCollectionResolver::forget();

        $this->assertTrue(ProductCollectionResolver::available(),
            'premise: PRD-006\'s tables are absent, so every page below renders the '
            . 'production-shaped arm rather than the feature');

        (new User)->flushCache();
        \Illuminate\Support\Facades\Cache::forget('admin_details');
    }

    // ---------------------------------------------------------------------------------------------
    // fixture
    // ---------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: Store} */
    private function makeTenant(string $slug): array
    {
        $merchant = User::forceCreate([
            'name' => 'Merchant ' . $slug, 'email' => $slug . '@example.test',
            'password' => bcrypt('x'), 'type' => 'admin', 'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        return [$merchant->fresh(), $this->makeStore($merchant, $slug)];
    }

    private function makeStore(User $owner, string $slug, string $theme = 'stylique'): Store
    {
        return Store::forceCreate([
            'name' => 'Store ' . $slug,
            'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug,
            'theme_id' => $theme,
            'created_by' => $owner->id,
            'is_active' => 1,
            'default_language' => 'en',
        ]);
    }

    private function product(Store $store, string $name): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'cs-cat-' . $store->slug, 'store_id' => $store->id],
            ['name' => 'Kitchen', 'status' => 1]
        );

        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $store->id,
            'price' => 40.00, 'product_stock' => 5, 'track_stock' => 0,
            'variant_product' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'category_id' => $category->id, 'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /** A manual collection holding the named products, in the merchant's own order. */
    private function collection(Store $store, string $name, array $products, array $attributes = []): ProductCollection
    {
        $collection = ProductCollection::forceCreate(array_merge([
            'store_id' => $store->id,
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $store->id,
            'kind' => CollectionKind::MANUAL,
            'status' => 1,
            'rule_match' => 'all',
            'product_sort' => CollectionSort::MANUAL,
        ], $attributes));

        foreach (array_values($products) as $position => $product) {
            DB::table('product_collection_products')->insert([
                'store_id' => $store->id,
                'collection_id' => $collection->id,
                'product_id' => $product->id,
                'position' => $position,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $collection;
    }

    private function place(
        Store $store,
        ProductCollection $collection,
        string $slot,
        array $attributes = []
    ): ProductCollectionPlacement {
        return ProductCollectionPlacement::forceCreate(array_merge([
            'store_id' => $store->id,
            'collection_id' => $collection->id,
            'theme_id' => $store->theme_id === '' ? 'stylique' : $store->theme_id,
            'slot' => $slot,
            'position' => 0,
            'status' => 1,
            'heading' => null,
        ], $attributes));
    }

    // ---------------------------------------------------------------------------------------------
    // the pages, and the oracle
    // ---------------------------------------------------------------------------------------------

    private function homePage(Store $store): string
    {
        return $this->page('/' . $store->slug . '/home', $store);
    }

    private function productPage(Store $store, Product $product): string
    {
        return $this->page('/' . $store->slug . '/product/' . $product->slug, $store);
    }

    private function shopPage(Store $store): string
    {
        return $this->page('/' . $store->slug . '/product-list', $store);
    }

    /**
     * ONE STOREFRONT PAGE, WITH THE VIEW FINDER'S MEMO CLEARED FIRST — AND THAT LINE IS THE REASON
     * THE THREE-THEME CASE MEASURES THREE THEMES.
     *
     * MEASURED, by a mutation that should have failed and did not
     * (`mutate-prd006-storefront-slot.py` #12 and #13): with greentic's slot removed from its own
     * `$ssBlocks`, the greentic store's home page STILL rendered the slot, because it was
     * rendering **stylique's** `main_file.blade.php`.
     *
     * WHY. `ActiveTheme` middleware calls `Theme::set($themeName)`, which `prependLocation()`s that
     * theme's view root — but Laravel's `FileViewFinder` MEMOISES resolved view names in
     * `$this->views`, and `prependLocation()` does not clear it. So the first `main_file` resolved
     * in a process wins for every later request in that process, whatever theme is prepended
     * afterwards. In production that is invisible: each request is its own php-fpm process and
     * `laravel/octane` is not installed. Inside one PHPUnit process it means **any test that
     * renders two different themes' pages measures the first theme twice**, and a per-theme
     * assertion then proves nothing about the other two.
     *
     * `flush()` clears exactly that memo and nothing else; the middleware re-prepends on the next
     * request. This is a test accommodating a framework memoisation, not a production workaround —
     * and it is written here rather than in the one case that needs it so that no later case in
     * this file can be weakened by forgetting it.
     */
    private function page(string $path, Store $store): string
    {
        $this->app['view']->getFinder()->flush();

        $response = $this->get($path);

        $this->assertSame(200, $response->getStatusCode(),
            $path . ' did not render (HTTP ' . $response->getStatusCode() . ').');

        return (string) $response->getContent();
    }

    /**
     * WHAT EACH RENDERED SLOT SAYS, read off the slot element's own subtree — see trap 6.
     *
     * @return list<array{slot: string, collection: int, heading: string, products: list<string>}>
     */
    private function slots(string $html): array
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($dom);
        $out = [];

        foreach ($xpath->query('//*[@data-ss-collection-slot]') as $node) {
            $heading = $xpath->query('.//h2', $node);
            $names = [];

            // The grid renders `<x-product-card>` and the sidebar a list of links; both put the
            // product's name in an anchor whose href is its own product page.
            foreach ($xpath->query(".//a[contains(@href, '/product/')]", $node) as $link) {
                $text = trim(preg_replace('/\s+/', ' ', (string) $link->textContent));

                if ($text !== '' && ! in_array($text, $names, true)) {
                    $names[] = $text;
                }
            }

            $out[] = [
                'slot' => $node->getAttribute('data-ss-collection-slot'),
                'collection' => (int) $node->getAttribute('data-ss-collection'),
                'heading' => $heading->length > 0
                    ? trim(preg_replace('/\s+/', ' ', (string) $heading->item(0)->textContent))
                    : '',
                'products' => $names,
            ];
        }

        return $out;
    }

    // =============================================================================================
    // the slot renders at all
    // =============================================================================================

    #[Test]
    public function test_a_placed_collection_renders_on_the_home_page(): void
    {
        $collection = $this->collection($this->store, 'Ramadan picks', [$this->mug, $this->tin]);
        $this->place($this->store, $collection, CollectionSlot::HOME_FEATURED);

        $slots = $this->slots($this->homePage($this->store));

        $this->assertCount(1, $slots, 'the home page renders ' . count($slots)
            . ' collection slots rather than one. Before this slice it rendered none at all.');

        $this->assertSame(CollectionSlot::HOME_FEATURED, $slots[0]['slot']);
        $this->assertSame((int) $collection->id, $slots[0]['collection']);
        $this->assertSame('Ramadan picks', $slots[0]['heading'],
            'the slot does not use the collection\'s name as its heading.');
        $this->assertSame(['Blue mug', 'Tea tin'], $slots[0]['products'],
            'the slot does not render the collection\'s products in the merchant\'s own order.');
    }

    #[Test]
    public function test_every_theme_renders_a_home_placement(): void
    {
        foreach (['stylique', 'greentic', 'techzonix'] as $theme) {
            $store = $this->makeStore($this->merchant, 'cs-theme-' . $theme, $theme);
            $product = $this->product($store, 'Mug for ' . $theme);
            $collection = $this->collection($store, 'Picks for ' . $theme, [$product]);
            $this->place($store, $collection, CollectionSlot::HOME_FEATURED);

            $slots = $this->slots($this->homePage($store));

            $this->assertCount(1, $slots, $theme . '\'s home page renders no collection slot. '
                . 'There is one `main_file.blade.php` per theme and each has its own section '
                . 'sequence, so a slot added to one and missed in the others is invisible to a '
                . 'single-theme test.');
            $this->assertSame('Picks for ' . $theme, $slots[0]['heading'], $theme);
            $this->assertSame(['Mug for ' . $theme], $slots[0]['products'], $theme);
        }
    }

    #[Test]
    public function test_a_themeless_store_renders_the_placement_its_merchant_was_offered(): void
    {
        $store = $this->makeStore($this->merchant, 'cs-themeless', '');
        $product = $this->product($store, 'Themeless mug');
        $collection = $this->collection($store, 'Themeless picks', [$product]);

        $this->assertSame((string) config('theme.active', 'stylique'),
            ProductCollectionResolver::renderedTheme($store),
            'premise: the themeless store does not resolve the configured default, so the '
            . 'placement below is not the one its merchant would have been offered');

        // The slug the merchant's own form offers for such a store, which is NOT `theme_id`.
        $this->place($store, $collection, CollectionSlot::HOME_FEATURED, [
            'theme_id' => (string) config('theme.active', 'stylique'),
        ]);

        $slots = $this->slots($this->homePage($store));

        $this->assertCount(1, $slots, 'a store with no theme chosen renders no placement. '
            . '`stores.theme_id` is the empty STRING for such a store while the page is rendered '
            . 'from `config(\'theme.active\')`, so a lookup on the column finds nothing — '
            . 'silently, for exactly the stores whose merchants were offered the default.');
        $this->assertSame(['Themeless mug'], $slots[0]['products']);
    }

    #[Test]
    public function test_the_two_home_slots_are_separate_rows(): void
    {
        $featured = $this->collection($this->store, 'Featured picks', [$this->mug]);
        $secondary = $this->collection($this->store, 'Second row', [$this->tin]);

        $this->place($this->store, $featured, CollectionSlot::HOME_FEATURED);
        $this->place($this->store, $secondary, CollectionSlot::HOME_SECONDARY);

        $slots = $this->slots($this->homePage($this->store));

        $this->assertSame(
            [CollectionSlot::HOME_FEATURED, CollectionSlot::HOME_SECONDARY],
            array_column($slots, 'slot'),
            'the two home slots did not both render in their fixed order. They are in `$ssBlocks` '
            . 'and not in `$ssOrderable`, so the merchant\'s saved section order cannot move them.'
        );
        $this->assertSame(['Blue mug'], $slots[0]['products']);
        $this->assertSame(['Tea tin'], $slots[1]['products']);
    }

    #[Test]
    public function test_the_product_page_renders_its_own_slot(): void
    {
        $collection = $this->collection($this->store, 'Goes well with', [$this->tin]);
        $this->place($this->store, $collection, CollectionSlot::PRODUCT_RELATED);

        $slots = $this->slots($this->productPage($this->store, $this->mug));

        $this->assertCount(1, $slots, 'the product page renders no collection slot.');
        $this->assertSame(CollectionSlot::PRODUCT_RELATED, $slots[0]['slot']);
        $this->assertSame(['Tea tin'], $slots[0]['products']);
    }

    #[Test]
    public function test_the_shop_page_renders_its_sidebar_slot_as_a_list(): void
    {
        $collection = $this->collection($this->store, 'Shop favourites', [$this->mug, $this->tin]);
        $this->place($this->store, $collection, CollectionSlot::SHOP_SIDEBAR);

        $html = $this->shopPage($this->store);
        $slots = $this->slots($html);

        $this->assertCount(1, $slots, 'the shop page renders no sidebar collection slot.');
        $this->assertSame(CollectionSlot::SHOP_SIDEBAR, $slots[0]['slot']);
        $this->assertSame(['Blue mug', 'Tea tin'], $slots[0]['products']);

        /*
         * THE SIDEBAR IS THE LIST LAYOUT AND NOT THE CARD GRID. The sidebar is a quarter-width
         * column that is a drawer on mobile; a four-column product grid inside it is unreadable.
         * Asserted on the element rather than on a class name, so a restyle does not fail it.
         */
        $this->assertStringContainsString('<ul', $this->slotMarkup($html),
            'the sidebar slot rendered the product-card grid rather than the narrow list.');
    }

    /** The first slot element's own markup, for the one case that is about its shape. */
    private function slotMarkup(string $html): string
    {
        $at = strpos($html, 'data-ss-collection-slot');

        $this->assertNotFalse($at, 'premise: no slot was rendered at all');

        return substr($html, $at, 1500);
    }

    // =============================================================================================
    // absence — each with a positive control, see trap 4
    // =============================================================================================

    #[Test]
    public function test_a_store_with_no_placement_renders_exactly_what_it_rendered_before(): void
    {
        $this->assertSame([], $this->slots($this->homePage($this->store)));
        $this->assertSame([], $this->slots($this->productPage($this->store, $this->mug)));
        $this->assertSame([], $this->slots($this->shopPage($this->store)));

        // THE CONTROL: the same three pages DO render once a placement exists, so the absences
        // above are about the placement and not about a partial that never renders.
        $collection = $this->collection($this->store, 'Ramadan picks', [$this->mug]);

        foreach ([
            CollectionSlot::HOME_FEATURED,
            CollectionSlot::PRODUCT_RELATED,
            CollectionSlot::SHOP_SIDEBAR,
        ] as $slot) {
            $this->place($this->store, $collection, $slot);
        }

        $this->assertCount(1, $this->slots($this->homePage($this->store)));
        $this->assertCount(1, $this->slots($this->productPage($this->store, $this->mug)));
        $this->assertCount(1, $this->slots($this->shopPage($this->store)));
    }

    #[Test]
    public function test_another_stores_placement_is_not_rendered(): void
    {
        $theirProduct = $this->product($this->other, 'Rival mug');
        $theirCollection = $this->collection($this->other, 'Rival picks', [$theirProduct]);
        $this->place($this->other, $theirCollection, CollectionSlot::HOME_FEATURED);

        $this->assertSame([], $this->slots($this->homePage($this->store)),
            'this store\'s home page rendered another store\'s placement. `ProductCollection` and '
            . '`Product` both add NO scope predicate for any principal, so the resolver\'s own '
            . '`store_id` limbs are the whole control on an anonymous public page.');

        // THE CONTROL: the rival's own home page does render it.
        $this->assertCount(1, $this->slots($this->homePage($this->other)),
            'PREMISE: the rival\'s placement renders nowhere, so the assertion above is about an '
            . 'unreachable fixture');
    }

    #[Test]
    public function test_a_disabled_placement_or_collection_renders_nothing(): void
    {
        $collection = $this->collection($this->store, 'Ramadan picks', [$this->mug]);
        $disabledPlacement = $this->place($this->store, $collection, CollectionSlot::HOME_FEATURED, [
            'status' => 0,
        ]);

        $this->assertSame([], $this->slots($this->homePage($this->store)),
            'a placement the merchant switched off still rendered.');

        $disabledPlacement->status = 1;
        $disabledPlacement->save();
        $collection->status = 0;
        $collection->save();

        $this->assertSame([], $this->slots($this->homePage($this->store)),
            'a collection the merchant switched off still rendered through an enabled placement.');

        // THE CONTROL: with both enabled it renders.
        $collection->status = 1;
        $collection->save();

        $this->assertCount(1, $this->slots($this->homePage($this->store)));
    }

    #[Test]
    public function test_a_collection_that_selects_nothing_renders_no_empty_heading(): void
    {
        $empty = $this->collection($this->store, 'Nothing in here', []);
        $this->place($this->store, $empty, CollectionSlot::HOME_FEATURED);

        $this->assertSame([], $this->slots($this->homePage($this->store)),
            'a collection with no products rendered its heading with nothing under it, which '
            . 'reads to a shopper as a shop with nothing in it.');

        // THE CONTROL: the same placement renders once the collection selects something.
        DB::table('product_collection_products')->insert([
            'store_id' => $this->store->id, 'collection_id' => $empty->id,
            'product_id' => $this->mug->id, 'position' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertCount(1, $this->slots($this->homePage($this->store)));
    }

    #[Test]
    public function test_a_placement_in_one_slot_does_not_render_in_another(): void
    {
        $collection = $this->collection($this->store, 'Ramadan picks', [$this->mug]);
        $this->place($this->store, $collection, CollectionSlot::HOME_FEATURED);

        $this->assertSame([], $this->slots($this->productPage($this->store, $this->mug)),
            'a home-page placement rendered on the product page, so the four slots are one slot.');
        $this->assertSame([], $this->slots($this->shopPage($this->store)));
        $this->assertCount(1, $this->slots($this->homePage($this->store)),
            'PREMISE: the placement renders nowhere at all');
    }

    // =============================================================================================
    // the merchant's own words
    // =============================================================================================

    #[Test]
    public function test_the_merchants_heading_overrides_the_collection_name_and_is_not_translated(): void
    {
        $collection = $this->collection($this->store, 'Ramadan picks', [$this->mug]);
        $this->place($this->store, $collection, CollectionSlot::HOME_FEATURED, [
            // An Arabic heading, which `__()` would hand to an English lookup and print as a key.
            'heading' => 'مختارات رمضان',
        ]);

        $slots = $this->slots($this->homePage($this->store));

        $this->assertCount(1, $slots);
        $this->assertSame('مختارات رمضان', $slots[0]['heading'],
            'the slot printed the collection name or a lookup key rather than the heading the '
            . 'merchant typed.');
    }

    #[Test]
    public function test_the_limit_caps_the_products_a_slot_renders(): void
    {
        $products = [$this->mug, $this->tin];

        for ($i = 0; $i < 8; $i++) {
            $products[] = $this->product($this->store, 'Extra ' . $i);
        }

        $collection = $this->collection($this->store, 'Everything', $products);
        $this->place($this->store, $collection, CollectionSlot::HOME_FEATURED);

        $slots = $this->slots($this->homePage($this->store));

        $this->assertCount(1, $slots);
        $this->assertCount(8, $slots[0]['products'],
            'the home slot rendered ' . count($slots[0]['products']) . ' products. A storefront '
            . 'row shows a handful; an uncapped collection would render a merchant\'s whole '
            . 'catalogue into the home page.');
    }
}
