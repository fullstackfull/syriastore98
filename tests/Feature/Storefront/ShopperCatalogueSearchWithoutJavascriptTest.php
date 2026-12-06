<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `CUST-003` «بحث ذكي» — BROWSING AND SEARCHING A CATALOGUE WITHOUT JAVASCRIPT.
 * =================================================================================================
 *
 * WHAT WAS MEASURED BEFORE ANYTHING WAS BUILT. Two of this row's three clauses were already
 * delivered and the row says so: the search doors are hardened (`GAP-351`) and the Arabic
 * orthographic fold is stored and shared (`ProductNameIndex`). What nobody had measured is that the
 * shopper-facing SURFACE of both needed script to show anything at all:
 *
 *   1. `HomeController::product_page()` passed **no products to its view**. The grid was fetched by
 *      the page's own `$(document).ready` from `{slug}/product-filter`, so with scripting off
 *      `{slug}/product-list` rendered an empty `div.product_filter` and the heading
 *      "All Products (**0**)" over a full catalogue.
 *   2. The header search form carries **no `action` and no `method`** in all three themes, and the
 *      script that drives it calls `preventDefault()` — so with scripting off, submitting a search
 *      reloaded the same empty page.
 *   3. There is **no search results surface** in the product at all, with or without script: the
 *      shipped script asks for the first match and sends the browser to THAT PRODUCT, or to the 404
 *      page. A shopper looking for "lamp" either lands on one lamp or on an error screen.
 *   4. The fragment's paginator is `<button onclick="product_page_filter(n)">`, so page 2 was
 *      unreachable without script even though the handler honours `?page=`.
 *
 * WHAT THIS SLICE DOES **NOT** DO, deliberately: it invents no search semantics. The name predicate
 * is `ProductNameIndex::applyNameFilter()`, the one the three shipped doors already use, and
 * «مرادفات» as a curated synonym dictionary and «فلاتر ديناميكية» remain owner decision `J38`.
 *
 * FOUR WAYS A TEST OVER THIS SURFACE PASSES FOR THE WRONG REASON, all four measured here or in the
 * favourites slice beside it:
 *
 *  1. **A PRODUCT NAME IS IN EVERY STOREFRONT PAGE.** The header search `<datalist>` lists every
 *     product of the store on every page, so `assertStringContainsString($product->name)` over a
 *     page proves the product exists and nothing else. It cost two assertions in the favourites
 *     slice, in both directions. Everything here is read inside `div.product_filter`.
 *  2. A grid that rendered NOTHING would pass every "is absent" assertion, so every absence has a
 *     presence beside it.
 *  3. `Product` is absent from `config/tenancy.php`'s `scoped_models`, so `StoreScope` adds no
 *     predicate for ANY principal and the handler's own `store_id` is the whole isolation — which
 *     is why the cross-store cases drive the OTHER store's page as their control rather than
 *     trusting the framework.
 *  4. The search term travels in the URL, so a term that matched by accident would look like a
 *     working filter: each search case names a product that must NOT come back.
 */
class ShopperCatalogueSearchWithoutJavascriptTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    private Store $storeA;

    private Store $storeB;

    private Product $lamp;

    private Product $rug;

    private Product $screen;

    private Product $hidden;

    private Product $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        /* Neither the route's store nor its owner is id 1 -- see the favourites suite's trap 6. */
        $this->makeTenant('cat-burn-one', 'en');
        $this->makeTenant('cat-burn-two', 'en');

        $this->storeA = $this->makeTenant('cat-store-a', 'en');
        $this->storeB = $this->makeTenant('cat-store-b', 'ar');

        $this->lamp = $this->product($this->storeA, 'Brass lamp');
        $this->rug = $this->product($this->storeA, 'Wool rug');
        $this->screen = $this->product($this->storeA, 'شاشة كبيرة');
        $this->hidden = $this->product($this->storeA, 'Unpublished lamp', 0);
        $this->foreign = $this->product($this->storeB, 'Olive soap');
    }

    // ---------------------------------------------------------------------------------------------
    // fixture
    // ---------------------------------------------------------------------------------------------

    private function makeTenant(string $slug, string $language, string $theme = 'stylique'): Store
    {
        $merchant = User::forceCreate([
            'name' => 'Merchant ' . $slug,
            'email' => $slug . '@example.test',
            'password' => bcrypt('x'),
            'type' => 'admin',
            'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        $store = Store::forceCreate([
            'name' => 'Store ' . $slug,
            'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug,
            'theme_id' => $theme,
            'created_by' => $merchant->id,
            'is_active' => 1,
            'default_language' => $language,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return $store;
    }

    private function product(Store $store, string $name, int $status = 1): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'cat-cat-' . $store->slug, 'store_id' => $store->id],
            ['name' => 'Home', 'status' => 1]
        );

        return Product::forceCreate([
            'name' => $name,
            'slug' => (Str::slug($name) ?: 'p') . '-' . $store->id . '-' . Str::random(4),
            'price' => 70.00,
            'product_stock' => 4,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => $status,
            'stock_status' => 'in_stock',
            'category_id' => $category->id,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    // ---------------------------------------------------------------------------------------------
    // oracles
    // ---------------------------------------------------------------------------------------------

    private function document(string $html): \DOMXPath
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($dom);
    }

    /** The whole catalogue page, with the premise that it IS the catalogue page. */
    private function page(Store $store, array $query = []): string
    {
        $url = '/' . $store->slug . '/product-list' . ($query === [] ? '' : '?' . http_build_query($query));

        $response = $this->get($url);

        $this->assertSame(200, $response->getStatusCode(),
            'premise: ' . $url . ' answered HTTP ' . $response->getStatusCode());

        return (string) $response->getContent();
    }

    /**
     * ONLY THE GRID — trap 1. The header `<datalist>` names every product of the store on every
     * page, so a name read off the whole page says nothing about what was rendered.
     */
    private function grid(Store $store, array $query = []): string
    {
        $html = $this->page($store, $query);

        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $container = (new \DOMXPath($dom))
            ->query('//*[contains(@class, "product_filter")]')
            ->item(0);

        $this->assertNotNull($container,
            'premise: the catalogue page lost the container the grid goes in');

        $inner = '';

        foreach ($container->childNodes as $child) {
            $inner .= $dom->saveHTML($child);
        }

        return $inner;
    }

    /** The heading's count, as the SERVER rendered it. */
    private function headingCount(Store $store, array $query = []): string
    {
        $node = $this->document($this->page($store, $query))
            ->query('//*[contains(@class, "product_count")]')
            ->item(0);

        $this->assertNotNull($node, 'premise: the catalogue page has no count to read');

        return trim($node->textContent);
    }

    // =============================================================================================
    // browsing with no script at all
    // =============================================================================================

    /** THE CATALOGUE LISTS ITS PRODUCTS, SERVER-RENDERED. */
    #[Test]
    public function test_the_catalogue_lists_its_products_without_any_script(): void
    {
        $grid = $this->grid($this->storeA);

        $this->assertStringContainsString($this->lamp->name, $grid,
            'the catalogue page rendered no products. It used to pass none to its view and let the '
            . 'script fetch them.');
        $this->assertStringContainsString($this->rug->name, $grid);
        $this->assertStringContainsString($this->screen->name, $grid);
    }

    /** AND THE COUNT IS THE SERVER'S, NOT THE LITERAL ZERO IT USED TO BE. */
    #[Test]
    public function test_the_heading_counts_the_products_rather_than_saying_zero(): void
    {
        $this->assertSame('3', $this->headingCount($this->storeA),
            'the heading did not count the catalogue — it read the literal 0 until the script '
            . 'answered, which is what a shopper with no script was left with');

        /* The control: the count follows the result set, so it is not a second literal. */
        $this->assertSame('1', $this->headingCount($this->storeA, ['search_product' => 'Brass']));
    }

    /** AN UNPUBLISHED PRODUCT IS NOT LISTED, AND THE PUBLISHED ONE BESIDE IT IS. */
    #[Test]
    public function test_an_unpublished_product_is_not_listed(): void
    {
        $grid = $this->grid($this->storeA);

        $this->assertStringNotContainsString($this->hidden->name, $grid,
            'the server-rendered grid offered a product the merchant has unpublished');
        $this->assertStringContainsString($this->lamp->name, $grid,
            'the grid rendered nothing at all, so the absence above proves nothing');
    }

    /** ANOTHER STORE'S PRODUCT IS NOT LISTED HERE, AND IS LISTED ON ITS OWN STORE. */
    #[Test]
    public function test_another_stores_product_is_not_listed_here(): void
    {
        $this->assertStringNotContainsString($this->foreign->name, $this->grid($this->storeA),
            "store A's catalogue listed a product belonging to store B");

        $this->assertStringContainsString($this->foreign->name, $this->grid($this->storeB),
            'the product is not listed on its OWN store either, so the absence above proves '
            . 'nothing. `Product` is outside scoped_models, so the handler predicate is the whole '
            . 'isolation.');
    }

    /**
     * THE OTHER TWO ROUTES ON THIS HANDLER STILL WORK — `collections/{list}` AND `brand/{list}`.
     *
     * `HomeController::product_page()` backs three routes, not one: the catalogue page and these
     * two, which pass a category or brand slug as the same second argument. Each resolves that slug
     * to ids and the delegation merges them in as the filter's own `product_tag` / `product_brand`
     * keys, so a change made for the catalogue page could silently have rendered the whole
     * catalogue on a collection page. Driven because the route list said to look.
     */
    #[Test]
    public function test_the_collection_and_brand_routes_still_narrow_the_grid(): void
    {
        $other = Category::firstOrCreate(
            ['slug' => 'lighting-' . $this->storeA->slug, 'store_id' => $this->storeA->id],
            ['name' => 'Lighting', 'status' => 1]
        );

        $sconce = $this->product($this->storeA, 'Iron sconce');
        $sconce->category_id = $other->id;
        $sconce->save();

        $response = $this->get('/' . $this->storeA->slug . '/collections/' . $other->slug);

        $response->assertOk();

        $html = (string) $response->getContent();

        $container = $this->document($html)->query('//*[contains(@class, "product_filter")]')->item(0);

        $this->assertNotNull($container, 'premise: the collection page has no grid container');

        $grid = '';

        foreach ($container->childNodes as $child) {
            $grid .= $container->ownerDocument->saveHTML($child);
        }

        $this->assertStringContainsString($sconce->name, $grid,
            'the collection page rendered no products of its own collection');
        $this->assertStringNotContainsString($this->rug->name, $grid,
            'the collection page rendered the whole catalogue — the delegation dropped the '
            . 'category the route resolved');

        /* The brand route answers too; this store has no brands, so the premise is the status code. */
        $this->get('/' . $this->storeA->slug . '/brand/anything')->assertOk();
    }

    // =============================================================================================
    // searching with no script at all
    // =============================================================================================

    /** A TERM IN THE URL NARROWS THE GRID, AND THE REST OF THE CATALOGUE GOES AWAY. */
    #[Test]
    public function test_a_search_term_narrows_the_grid(): void
    {
        $narrowed = $this->grid($this->storeA, ['search_product' => 'lamp']);

        $this->assertStringContainsString($this->lamp->name, $narrowed,
            'the search did not find the product whose name holds the term');
        $this->assertStringNotContainsString($this->rug->name, $narrowed,
            'the term was accepted and ignored: the whole catalogue came back');

        /* AND IT STILL REFUSES THE UNPUBLISHED ONE, whose name also holds the term. */
        $this->assertStringNotContainsString($this->hidden->name, $narrowed,
            'a search offered an unpublished product — the GAP-351 shape, on a new door');

        /* The control: without the term both are there, so the absence above is the term's doing. */
        $whole = $this->grid($this->storeA);
        $this->assertStringContainsString($this->rug->name, $whole);
    }

    /** THE SHIPPED SCRIPT'S OWN URL KEY WORKS TOO. */
    #[Test]
    public function test_the_scripts_own_search_key_is_honoured(): void
    {
        $this->assertStringContainsString($this->lamp->name, $this->grid($this->storeA, ['search' => 'lamp']),
            'the key the shipped script puts in a URL on its no-results path is not honoured, so a '
            . 'shopper arriving that way gets the whole catalogue');
        $this->assertStringNotContainsString($this->rug->name, $this->grid($this->storeA, ['search' => 'lamp']));
    }

    /**
     * THE FRAGMENT ENDPOINT ANSWERS BOTH KEYS TOO, AND A MUTATION IS WHY THIS CASE EXISTS.
     *
     * `{slug}/product-filter` is the endpoint the page's own script fetches the grid from, and it
     * is a real route anybody can request. Removing the `?? $request->get('search')` limb from the
     * handler SURVIVED the case above, because `product_page()` resolves both keys itself and
     * merges the result into the request before delegating — so the page kept working and the
     * endpoint quietly stopped honouring half of its input. Two readers of one key, tested
     * separately.
     */
    #[Test]
    public function test_the_fragment_endpoint_honours_both_search_keys(): void
    {
        foreach (['search_product', 'search'] as $key) {
            $response = $this->get('/' . $this->storeA->slug . '/product-filter?' . $key . '=lamp');

            $response->assertOk();

            $html = (string) ($response->json('html') ?? '');

            $this->assertStringContainsString($this->lamp->name, $html, sprintf(
                'the fragment endpoint did not narrow on `%s`', $key
            ));
            $this->assertStringNotContainsString($this->rug->name, $html, sprintf(
                'the fragment endpoint accepted `%s` and ignored it', $key
            ));
            $this->assertSame(1, (int) $response->json('product_count'), sprintf(
                'the count the endpoint reports does not follow the `%s` filter', $key
            ));
        }
    }

    /** A TERM NOBODY'S PRODUCT MATCHES IS AN EMPTY GRID, NOT AN ERROR. */
    #[Test]
    public function test_a_term_that_matches_nothing_is_an_empty_grid_on_a_working_page(): void
    {
        $grid = $this->grid($this->storeA, ['search_product' => 'zzz-nothing-matches-this']);

        $this->assertStringNotContainsString($this->lamp->name, $grid);
        $this->assertStringNotContainsString($this->rug->name, $grid);
        $this->assertSame('0', $this->headingCount($this->storeA, ['search_product' => 'zzz-nothing-matches-this']));
    }

    /**
     * THE ARABIC FOLD IS REACHABLE WITHOUT SCRIPT.
     *
     * `شاشه` (teh, no dots on the final letter) must reach `شاشة كبيرة`. This is the slice the row
     * already recorded as built; what is new is that it is now reachable from a page a shopper can
     * use with scripting off. Driven through the surface, not through the helper, because the point
     * is that this door asks it.
     */
    #[Test]
    public function test_the_stored_arabic_fold_answers_this_door(): void
    {
        $grid = $this->grid($this->storeA, ['search_product' => 'شاشه']);

        $this->assertStringContainsString($this->screen->name, $grid,
            'the catalogue search does not ask the shared Arabic fold, so a shopper typing the '
            . 'bare spelling cannot reach the product');
        $this->assertStringNotContainsString($this->lamp->name, $grid,
            'the fold widened the query into the whole catalogue');
    }

    /** A TERM DOES NOT REACH ANOTHER STORE'S IDENTICALLY NAMED PRODUCT. */
    #[Test]
    public function test_a_search_does_not_cross_into_another_store(): void
    {
        $twin = $this->product($this->storeB, 'Brass lamp');

        $grid = $this->grid($this->storeA, ['search_product' => 'Brass lamp']);

        $this->assertStringContainsString($this->lamp->name, $grid,
            'premise: this store\'s own product was not found');
        $this->assertStringNotContainsString('/' . $this->storeB->slug . '/product/' . $twin->slug, $grid,
            'the search reached another store\'s product. The name is the same in both stores, so '
            . 'the URL is what tells them apart.');
    }

    // =============================================================================================
    // the controls a shopper with no script actually uses
    // =============================================================================================

    /** THE SEARCH CONTROL IS A PLAIN GET FORM THAT POSTS TO THIS PAGE, WITH A LABELLED FIELD. */
    #[Test]
    public function test_the_search_control_is_a_plain_get_form_with_an_accessible_name(): void
    {
        $xpath = $this->document($this->page($this->storeA));

        $form = $xpath->query('//form[@data-ss-section="catalogue-search"]')->item(0);

        $this->assertNotNull($form, 'the catalogue page offers no search form a browser can submit');
        $this->assertSame('GET', strtoupper($form->getAttribute('method')),
            'a search is a read; a POST would want a token and could not be bookmarked');
        $this->assertStringContainsString('/' . $this->storeA->slug . '/product-list',
            $form->getAttribute('action'),
            'the form has no destination — which is exactly the defect in all three theme headers');

        $input = $xpath->query('.//input[@data-ss-catalogue-search]', $form)->item(0);

        $this->assertNotNull($input, 'the form has no search field');
        $this->assertSame('search_product', $input->getAttribute('name'),
            'the field name must be the one the header input already carries, or a shopper '
            . 'arriving from the header lands on an unfiltered page');

        $id = $input->getAttribute('id');

        $this->assertNotSame('', $id, 'the field has no id, so no label can name it');
        $this->assertSame(1, $xpath->query('//label[@for="' . $id . '"]')->length,
            'the search field has no label — a placeholder is not an accessible name');
    }

    /** THE TERM IS SHOWN BACK, AND THERE IS A WAY OUT OF IT. */
    #[Test]
    public function test_the_page_shows_the_term_back_and_offers_a_way_out(): void
    {
        $xpath = $this->document($this->page($this->storeA, ['search_product' => 'lamp']));

        $input = $xpath->query('//input[@data-ss-catalogue-search]')->item(0);

        $this->assertSame('lamp', $input->getAttribute('value'),
            'the search field came back empty, so a shopper narrowing a result set cannot see or '
            . 'refine what they asked for');

        $clear = $xpath->query('//a[@data-ss-catalogue-search-clear]')->item(0);

        $this->assertNotNull($clear, 'a narrowed catalogue offers no way back to the whole one');
        $this->assertStringContainsString('lamp', $clear->textContent,
            'the way out does not say what it is leaving, which is the same unnamed-control '
            . 'problem as "Add to Wishlist" repeated down a page');

        /* And it is absent when there is nothing to clear. */
        $this->assertSame(0,
            $this->document($this->page($this->storeA))->query('//a[@data-ss-catalogue-search-clear]')->length,
            'the whole catalogue offers a "show the whole catalogue" link');
    }

    /**
     * PAGING WITHOUT SCRIPT, AND ONLY WITHOUT SCRIPT.
     *
     * The fragment's own paginator is `<button onclick="product_page_filter(n)">`. The links added
     * here live inside `<noscript>`, so a shopper WITH script sees exactly the paginator they see
     * today and never two of them — which is why this case asserts the `<noscript>` element itself
     * and not merely that a link exists.
     */
    #[Test]
    public function test_a_shopper_with_no_script_can_reach_the_second_page(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->product($this->storeA, 'Filler candle ' . $i);
        }

        $html = $this->page($this->storeA);

        $this->assertMatchesRegularExpression('/<noscript>.*data-ss-section="catalogue-pages".*<\/noscript>/s',
            $html, 'the no-script paginator is not inside <noscript>, so a shopper with script '
            . 'would see two paginators');

        $next = $this->document($html)->query('//a[@data-ss-catalogue-page="next"]')->item(0);

        $this->assertNotNull($next, 'a catalogue of 15 products over a page size of 12 offers no '
            . 'next page without script');

        $second = $this->get(str_replace(url('/'), '', $next->getAttribute('href')));

        $this->assertSame(200, $second->getStatusCode());

        $firstPage = $this->grid($this->storeA);
        $secondPage = (string) $second->getContent();

        $this->assertStringNotContainsString('data-ss-catalogue-page="next"', $secondPage,
            'the second page of a two-page catalogue still offers a next page');
        $this->assertStringContainsString('data-ss-catalogue-page="previous"', $secondPage,
            'the second page offers no way back');

        /*
         * The page really is a DIFFERENT page: 15 products, 12 to a page. COUNTED OVER THE CARD
         * ELEMENT, not over a string: `product_id="` occurs TWICE per card (the wishlist control
         * and the basket control), so a substring count reads 24 and a reader would conclude the
         * page size is wrong.
         */
        $this->assertSame(12, $this->document($firstPage)->query('//*[@in_wishlist]')->length,
            'premise: the first page did not render a full page of cards');
    }

    /** THE TERM SURVIVES PAGING, which is the whole reason the links carry the query string. */
    #[Test]
    public function test_a_narrowed_result_set_stays_narrowed_across_pages(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->product($this->storeA, 'Brass lamp number ' . $i);
        }

        $next = $this->document($this->page($this->storeA, ['search_product' => 'Brass']))
            ->query('//a[@data-ss-catalogue-page="next"]')->item(0);

        $this->assertNotNull($next, 'premise: 13 matching products over a page size of 12 offered '
            . 'no second page');
        $this->assertStringContainsString('search_product=Brass', urldecode($next->getAttribute('href')),
            'the next-page link drops the search term, so page 2 of a search is the whole '
            . 'catalogue');
    }

    // =============================================================================================
    // the three themes, and the one copy
    // =============================================================================================

    /**
     * EVERY THEME'S HEADER SEARCH NOW HAS SOMEWHERE TO GO.
     *
     * The storefront header is a THEME file and there are three of them. `techzonix`'s desktop
     * control was a `<div>` with a submit button inside it, which could never submit anything.
     *
     * THE SENTENCE THAT USED TO END THIS PARAGRAPH IS NO LONGER TRUE AND IS CORRECTED RATHER THAN
     * DELETED: it said the mobile search popup *"is left alone and recorded rather than
     * converted"*, which is what this slice did and why. The popup was converted on 2026-12-06 on
     * the same terms as the header — see the popup cases at the end of this file, which also record
     * the one thing the conversion does NOT buy.
     */
    #[Test]
    public function test_all_three_theme_headers_can_submit_a_search_without_script(): void
    {
        foreach (['greentic', 'stylique', 'techzonix'] as $theme) {
            $path = 'themes/' . $theme . '/views/front_end/partison/header.blade.php';
            $source = $this->sourceWithoutComments($path);

            $this->assertMatchesRegularExpression(
                '/<form[^>]*id="desktop-search-form"[^>]*>/',
                $source,
                $theme . "'s header search control is not a form, so its submit button cannot "
                . 'submit anything without script'
            );

            $form = [];
            preg_match('/<form[^>]*id="desktop-search-form"[^>]*>/', $source, $form);

            $this->assertStringContainsString('method="GET"', $form[0],
                $theme . "'s header search form has no method");
            $this->assertStringContainsString("route('page.product-list'", $form[0],
                $theme . "'s header search form has no destination — submitting it reloads the "
                . 'same page, which is the measured defect');
        }
    }

    /** THE VIEWS THIS SLICE LIVES IN HAVE ONE COPY EACH. */
    #[Test]
    public function test_no_theme_overrides_the_views_this_slice_lives_in(): void
    {
        foreach (['front_end/pages/product-list.blade.php', 'front_end/pages/product_list_filter.blade.php'] as $view) {
            $this->assertFileExists(base_path('resources/views/' . $view));

            foreach (['greentic', 'stylique', 'techzonix'] as $theme) {
                $this->assertFileDoesNotExist(base_path('themes/' . $theme . '/views/' . $view),
                    $theme . ' overrides ' . $view . ', so this slice is only in three quarters of '
                    . 'the product and the other copy has to be changed too');
            }
        }
    }

    /** THE ARABIC STORE RENDERS THE CONTROL IN ARABIC, INSIDE AN RTL DOCUMENT. */
    #[Test]
    public function test_the_arabic_store_renders_the_search_control_in_arabic_and_rtl(): void
    {
        $html = $this->page($this->storeB);

        $this->assertMatchesRegularExpression('/<html[^>]+dir="rtl"/i', $html,
            'the Arabic store did not render a right-to-left document');

        $xpath = $this->document($html);
        $form = $xpath->query('//form[@data-ss-section="catalogue-search"]')->item(0);

        $this->assertNotNull($form, 'the Arabic store has no search form');

        $id = $xpath->query('.//input[@data-ss-catalogue-search]', $form)->item(0)->getAttribute('id');
        $label = $xpath->query('//label[@for="' . $id . '"]')->item(0);

        $this->assertSame(__('Search this store', [], 'ar'), trim($label->textContent),
            'the search field is labelled in English on an Arabic storefront');
        $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', trim($label->textContent),
            'the Arabic label holds no Arabic letters, so a missing translation would pass the '
            . 'assertion above by equality with the English fallback');
    }

    /**
     * THE CONTROL USES ONLY UTILITIES THE DARK-MODE LAYER RE-POINTS.
     *
     * The storefront loads the Tailwind runtime JIT CDN, so a utility is injected after the theme
     * stylesheet and wins on source order, and `public/css/storefront-appearance.css` re-points
     * only a FIXED set of them. A colour utility outside that set stays light on a dark page while
     * passing every light-mode check — the measured shape of the 18 contrast failures that survived
     * a stylesheet that had already been fixed.
     */
    #[Test]
    public function test_the_search_control_uses_only_utilities_the_dark_mode_layer_maps(): void
    {
        /*
         * THE MAPPED SET IS READ OUT OF THE LAYER, NOT LISTED HERE, and the recognition pattern is
         * the one `ShopperFavouritesWithoutJavascriptTest` uses -- a second spelling of either
         * would be a second copy of the same judgement, which is the hazard `CLAUDE.md` §3 records.
         * `text-sm` and `font-medium` are not colour utilities and are deliberately not matched:
         * an over-wide pattern reports them as unmapped, which is a false finding that teaches the
         * next reader to ignore this case.
         */
        preg_match_all(
            '/\.((?:text|bg|border)-(?:gray-\d{2,3}|white|black|primary))\b/',
            (string) file_get_contents(base_path('public/css/storefront-appearance.css')),
            $m
        );
        $mapped = array_unique($m[1]);

        $this->assertNotEmpty($mapped, 'premise: no mapped utility was read out of the dark layer');

        $source = $this->sourceWithoutComments('resources/views/front_end/pages/product-list.blade.php');

        /*
         * SCOPED TO THE BLOCK. An assertion over this whole view answers "does any component on
         * this page use an unmapped utility", which is a different question and one the shipped
         * filter panel would answer for me.
         */
        $block = [];
        preg_match('/data-ss-section="catalogue-search".*?<\/form>/s', $source, $block);

        $this->assertNotSame([], $block, 'premise: the search control was not found in the view, so '
            . 'this case scanned nothing');

        $pages = [];
        preg_match('/data-ss-section="catalogue-pages".*?<\/nav>/s', $source, $pages);

        $this->assertNotSame([], $pages, 'premise: the no-script paginator was not found');

        preg_match_all(
            '/\b((?:text|bg|border)-[a-z]+-\d{2,3}|(?:text|bg)-(?:white|black))\b/',
            $block[0] . $pages[0],
            $used
        );

        $this->assertNotSame([], $used[1], 'premise: no colour utility was read out of the two '
            . 'blocks, so this case is asserting nothing');

        foreach (array_unique($used[1]) as $utility) {
            $this->assertContains($utility, $mapped, sprintf(
                'the catalogue search control uses "%s", which public/css/storefront-appearance.css '
                . 'does not re-point for dark mode. Use a mapped utility or a .ss-* class.',
                $utility
            ));
        }

        foreach (['ltr:', 'rtl:', 'ml-', 'mr-', 'pl-', 'pr-', 'text-left', 'text-right'] as $directional) {
            $this->assertStringNotContainsString($directional, $block[0] . $pages[0], sprintf(
                'the catalogue search control uses the physical-direction utility "%s", which is '
                . 'wrong in Arabic only -- the direction nobody checks first.',
                $directional
            ));
        }
    }

    /**
     * THE SCRIPT PATH KEEPS THE TERM.
     *
     * A SOURCE assertion, and it says so: the filter function rebuilds its query string from
     * scratch on every call, so without this read the FIRST request the script makes — on page load
     * — would replace a result set with the whole catalogue. A request-level test cannot see this,
     * because the suite never runs the page's JavaScript.
     */
    #[Test]
    public function test_the_scripted_filter_carries_the_term_too(): void
    {
        $source = $this->sourceWithoutComments('resources/views/front_end/pages/product-list.blade.php');

        $this->assertStringContainsString("$('#ss_search_term').val()", $source,
            'the scripted filter does not read the term the server answered with, so its first '
            . 'request would discard the search');
        $this->assertStringContainsString('search_product,', $source,
            'the term is read but not put in the query string the script sends');
        $this->assertStringContainsString('id="ss_search_term"', $source,
            'nothing renders the field the script reads');
    }

    // =============================================================================================
    // the mobile search popup -- four copies, one of them dormant
    // =============================================================================================

    /**
     * THE POPUP SUBMITS FOR REAL, IN EVERY THEME THAT RENDERS IT.
     *
     * MEASURED BEFORE THE CHANGE, and it is worse than the header was: the form had no `method` and
     * no `action`, and the input had **no `name` at all**, so a submit sent nothing and reloaded
     * whatever page the shopper was on. The term travelled only in the jQuery handler that
     * intercepts the submit.
     *
     * WHAT THE CONVERSION DOES NOT BUY, SAID HERE SO NOBODY READS THESE CASES AS A NO-SCRIPT PATH.
     * The popup container ships with Tailwind's `hidden` class and each theme's own `custom.js`
     * removes it; the toggle is a `<button>` with a click listener. So this surface still needs
     * script to be SEEN, and {@see test_the_popup_still_needs_script_to_open_and_says_which_path_does_not()}
     * pins that, because a reader who believed otherwise would delete the catalogue page's own
     * field — which IS the narrow-viewport no-script path. What the conversion fixes is the case
     * where the two independent scripts disagree (the theme's vanilla `custom.js` opens the popup,
     * the jQuery handler is absent or errored) and the missing destination.
     *
     * =============================================================================================
     * ONE THEME PER TEST, AND THIS IS THE FIFTH WAY A TEST OVER THIS SURFACE PASSES FOR THE WRONG
     * REASON — MEASURED HERE, ON THIS CASE, BY A MUTATION THAT SURVIVED.
     *
     * The first version of this case was a `foreach` over the three themes inside ONE test method.
     * It passed, 25 assertions, and it was measuring greentic three times. `Theme::set()` works by
     * `prependLocation()`, so the view finder's path list ACCUMULATES within a process and the
     * FIRST matching location wins: once greentic's directory is in front, a later request for a
     * techzonix store still resolves greentic's copy of the component. Probed directly — all three
     * stores rendered the identical single-line input that only greentic's file contains.
     *
     * The proof it mattered: `mutate-catalogue-search-no-script.py`'s mutation 11 strips
     * `name="search_product"` from TECHZONIX's copy, and against the loop it **SURVIVED** — the
     * file it edited was never rendered. Laravel rebuilds the application between test METHODS, so
     * a data provider gives each theme a clean view finder; a loop inside one method cannot.
     *
     * AND EACH THEME'S OWN COPY IS FINGERPRINTED, because "the component rendered" and "THIS
     * theme's component rendered" are different claims and the loop could not tell them apart.
     */
    public static function popupThemes(): array
    {
        return [
            /*
             * theme => a pattern that matches ONLY that theme's copy of the component, so the case
             * can say which file it really measured. greentic is the only copy carrying a
             * `search-results` container; stylique closes its input with `/>`; techzonix is the
             * only one whose input tag spans two lines.
             */
            'greentic' => ['greentic', '~class="search-results~'],
            'stylique' => ['stylique', '~id="search-input"[^>]*class="w-full form-input pe-10" />~'],
            'techzonix' => ['techzonix', '~id="search-input" name="search_product"\s*\n~'],
        ];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('popupThemes')]
    public function test_the_mobile_search_popup_is_a_real_get_form(string $theme, string $fingerprint): void
    {
        $store = $this->makeTenant('cat-popup-' . $theme, 'en', $theme);
        $html = $this->page($store);
        $xpath = $this->document($html);
        $form = $xpath->query('//form[@id="mobile-search-form"]')->item(0);

        $this->assertNotNull($form, $theme . ' renders no mobile search form at all, so this '
            . 'case measured nothing. The popup is a component with one copy per theme.');

        /* PREMISE: THE THEME'S OWN COPY IS THE ONE THAT RENDERED — see the docblock. Read off the
           raw HTML rather than the DOM, because two of the three fingerprints are whitespace and
           attribute order that a DOM round-trip normalises away. */
        $popup = [];
        preg_match('~<div id="search-popup-container".*?</div>\s*</div>~s', $html, $popup);

        $this->assertNotSame([], $popup, 'premise: the popup container was not found in the page');
        $this->assertMatchesRegularExpression($fingerprint, $popup[0], sprintf(
            "%s's own copy of the popup did not render. Theme::set() prepends view locations and "
            . 'the first match wins within a process, so another theme\'s file answered. A loop '
            . 'over the themes in one test method measured greentic three times and a mutation of '
            . "techzonix's copy survived it.",
            $theme
        ));

        $this->assertSame('GET', strtoupper($form->getAttribute('method')),
            $theme . "'s popup form has no GET method, so a submit without script would post "
            . 'to a route that does not accept it');
        $this->assertSame(
            route('page.product-list', $store->slug),
            $form->getAttribute('action'),
            $theme . "'s popup form does not point at the catalogue page. With no action a "
            . 'submit reloads the page the shopper is on and the term is lost.'
        );

        $input = $xpath->query('.//input[@id="search-input"]', $form)->item(0);

        $this->assertNotNull($input, $theme . "'s popup has no search input");
        $this->assertSame('search_product', $input->getAttribute('name'), $theme
            . "'s popup input carries no name, or the wrong one. `search_product` is the key "
            . 'HomeController::product_page() reads first and the key the desktop header form '
            . 'already uses; an input with no name submits nothing.');
        $this->assertNotSame('', trim($input->getAttribute('aria-label')), $theme
            . "'s popup input has no accessible name. The dialog heading beside it is not one: "
            . 'a screen-reader user lands on the field itself.');

        /* THE SUBMIT MUST STILL BE A SUBMIT. Three of the four copies leave `type` off, which
           defaults to submit; `type="button"` would make the whole form unsubmittable while
           looking identical, and the magnifier beside it is exactly that. */
        $submit = $xpath->query('.//button[not(@type) or @type="submit"]', $form);

        $this->assertGreaterThan(0, $submit->length, $theme . "'s popup has no submit button, "
            . 'so the form cannot be submitted by clicking anything in it');
    }

    /**
     * ALL FOUR COPIES, INCLUDING THE DORMANT ONE.
     *
     * `config('theme.active')` is `stylique`, so a store with an empty `theme_id` renders
     * STYLIQUE's views rather than the `resources/views` fallback — which means the fourth copy of
     * this component is not reachable by any store today and a rendered case cannot cover it. It
     * still has to stay in step: the day a theme ships without the file, it is what renders. This
     * is the same four-copy rule `CLAUDE.md` §6 records for the storefront layout.
     */
    #[Test]
    public function test_every_copy_of_the_popup_carries_the_same_four_properties(): void
    {
        $copies = [
            'resources/views/components/search-popup.blade.php',
            'themes/greentic/views/components/search-popup.blade.php',
            'themes/stylique/views/components/search-popup.blade.php',
            'themes/techzonix/views/components/search-popup.blade.php',
        ];

        foreach ($copies as $copy) {
            $this->assertFileExists(base_path($copy));

            $source = $this->sourceWithoutComments($copy);

            $form = [];
            preg_match('/<form[^>]*id="mobile-search-form"[^>]*>/s', $source, $form);

            $this->assertNotSame([], $form, $copy . ' has no mobile search form, so the three '
                . 'assertions below would have been about nothing');

            $this->assertStringContainsString('method="GET"', $form[0],
                $copy . "'s popup form has no method");
            $this->assertStringContainsString("route('page.product-list'", $form[0],
                $copy . "'s popup form has no destination");

            $input = [];
            preg_match('/<input[^>]*id="search-input"[^>]*>/s', $source, $input);

            $this->assertNotSame([], $input, $copy . ' has no search input');
            $this->assertStringContainsString('name="search_product"', $input[0],
                $copy . "'s popup input carries no name");
            $this->assertStringContainsString('aria-label=', $input[0],
                $copy . "'s popup input has no accessible name");

            /* THE PLACEHOLDER WAS A HARDCODED ENGLISH STRING IN ALL FOUR COPIES -- the one piece of
               this component an Arabic shopper reads before typing. */
            $this->assertStringNotContainsString('placeholder="What are you looking for?"', $source,
                $copy . ' still hardcodes the English placeholder, so an Arabic storefront asks '
                . 'its shopper a question in English');
        }
    }

    /**
     * THE SCRIPTED BEHAVIOUR IS BYTE-IDENTICAL, AND THAT IS A MEASURED CLAIM.
     *
     * `handleSearch()` binds by ID and reads the input by ID, and it calls `preventDefault()` —
     * so adding a method, an action and a name changes nothing at all for a shopper with script.
     * If either id ever moves, the script silently stops binding and the popup falls back to a
     * plain GET: better than today's nothing, but a different product, so it must not happen
     * quietly. There is ONE copy of the script (`front_end/jQueryRoute.blade.php`, included by all
     * four layouts) and four copies of the markup, which is the asymmetry this case holds.
     */
    #[Test]
    public function test_the_scripted_search_still_binds_the_popup_by_the_same_ids(): void
    {
        $script = $this->sourceWithoutComments('resources/views/front_end/jQueryRoute.blade.php');

        $this->assertStringContainsString("handleSearch('#mobile-search-form', '#search-input')",
            $script, 'the jQuery handler no longer binds the popup by those ids, so the scripted '
            . 'behaviour is NOT byte-identical to what was measured');
        $this->assertStringContainsString('e.preventDefault()', $script,
            'the handler no longer suppresses the native submit, so a scripted shopper would now '
            . 'navigate instead of being sent to the first match -- a behaviour change this slice '
            . 'promised not to make');

        foreach ([
            'resources/views/components/search-popup.blade.php',
            'themes/greentic/views/components/search-popup.blade.php',
            'themes/stylique/views/components/search-popup.blade.php',
            'themes/techzonix/views/components/search-popup.blade.php',
        ] as $copy) {
            $source = $this->sourceWithoutComments($copy);

            $this->assertStringContainsString('id="mobile-search-form"', $source,
                $copy . ' renamed the form, so the one script that drives it binds nothing');
            $this->assertStringContainsString('id="search-input"', $source,
                $copy . ' renamed the input, so the script reads nothing and each theme\'s own '
                . 'custom.js can no longer focus it when the popup opens');
        }
    }

    /**
     * THE POPUP IS NOT THE NO-SCRIPT PATH, AND THE PAGE'S OWN FIELD IS.
     *
     * This is the case that stops the conversion from being over-read. The container ships hidden
     * and only script unhides it; the toggle is a `<button>`, and each theme's `custom.js` listens
     * for a click WITHOUT calling `preventDefault()` — so turning that toggle into a link would
     * both navigate and open the popup. It therefore stays a button, and the narrow-viewport
     * no-script path stays the catalogue page's own search form.
     */
    #[Test]
    public function test_the_popup_still_needs_script_to_open_and_says_which_path_does_not(): void
    {
        foreach (['greentic', 'stylique', 'techzonix'] as $theme) {
            $header = $this->sourceWithoutComments(
                'themes/' . $theme . '/views/front_end/partison/header.blade.php'
            );

            $this->assertMatchesRegularExpression('/<button[^>]*id="search-toggle"/', $header,
                $theme . "'s popup toggle is no longer a button. Its own custom.js binds a click "
                . 'listener and does not suppress the default, so an anchor would navigate AND '
                . 'open the popup. Convert the catalogue page instead -- it already works.');
        }

        /* AND THE PATH THAT NEEDS NOTHING IS STILL THERE. An absence assertion with no presence
           beside it is trap 2 of this file. */
        $form = $this->document($this->page($this->storeA))
            ->query('//form[@data-ss-section="catalogue-search"]')->item(0);

        $this->assertNotNull($form, 'the catalogue page has lost its own search form, which is the '
            . 'only search a shopper with no script can use at any viewport width');
    }

    /** THE ARABIC STORE ASKS ITS QUESTION IN ARABIC. */
    #[Test]
    public function test_the_popup_is_translated_on_an_arabic_storefront(): void
    {
        $xpath = $this->document($this->page($this->storeB));
        $input = $xpath->query('//input[@id="search-input"]')->item(0);

        $this->assertNotNull($input, 'premise: the Arabic store renders no popup input');

        foreach (['placeholder', 'aria-label'] as $attribute) {
            $value = trim($input->getAttribute($attribute));

            $this->assertNotSame('', $value,
                'the Arabic popup input has no ' . $attribute);
            $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', $value, sprintf(
                'the popup input\'s %s reads "%s" on an Arabic storefront. A missing translation '
                . 'key falls back to the English string, which is exactly what this asserts '
                . 'against -- the heading key existed and its Arabic value was "منتجات البحث", '
                . '"products of the search", corrected in the same change.',
                $attribute,
                $value
            ));
        }

        $heading = $xpath->query('//div[@id="search-popup-container"]//h3')->item(0);

        $this->assertNotNull($heading, 'premise: the popup has no heading to read');
        $this->assertSame(__('Search Products', [], 'ar'), trim($heading->textContent),
            'the popup heading is not the Arabic translation');
    }

    // =============================================================================================
    // RULING D-26 (owner, 2026-12-06) -- the SCRIPTED search ends on the catalogue, not on the
    // 404 page, and the jump it keeps is an EXACT-match jump
    // =============================================================================================

    /**
     * THE SCRIPT BLOCK, SCOPED. Every assertion below reads the `handleSearch` block ONLY.
     *
     * A rendered storefront page carries `theme404Page` as a page-level variable for
     * `front-theme.js`'s own paths, so "the page does not mention the error url" is a question
     * about a different thing and would answer the wrong way whatever this slice did.
     */
    private function scriptBlock(string $html, string $needle): string
    {
        $scripts = $this->document($html)->query('//script');

        foreach ($scripts as $script) {
            $text = $script->textContent;

            if (str_contains($text, $needle)) {
                return $text;
            }
        }

        $this->fail('premise: no rendered <script> block contains ' . $needle);
    }

    /**
     * BLADE COMMENTS REMOVED. This is not a precaution, it is a repair: the first run of the two
     * cases that use it passed against a MUTATED file, because the comments this slice added to
     * the techzonix header and to the `handleSearch` block quote the very strings those cases
     * look for -- `id="desktop-search-input"` and `encodeURIComponent`. Two instances, in the
     * paragraphs explaining the change, which is the census-reads-comments trap arriving inside
     * the fix for it. Found by the mutation roster, not by reading.
     */
    private function withoutBladeComments(string $source): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
    }

    /** One function's SOURCE, by a brace walk from its declaration -- so node can run it. */
    private function jsFunction(string $block, string $name): string
    {
        $start = strpos($block, 'function ' . $name . '(');

        $this->assertNotFalse($start, 'premise: the block declares no ' . $name . '()');

        $depth = 0;
        $seen = false;

        for ($i = $start, $end = strlen($block); $i < $end; $i++) {
            if ($block[$i] === '{') {
                $depth++;
                $seen = true;
            } elseif ($block[$i] === '}') {
                $depth--;

                if ($seen && $depth === 0) {
                    return substr($block, $start, $i - $start + 1);
                }
            }
        }

        $this->fail('premise: ' . $name . '() is not brace-balanced');
    }

    /**
     * RUN the gate rather than read it. The same instrument as
     * `tests/Unit/Ci/StorefrontKeyboardBandReadingIsLiveTest`: a source assertion would pass
     * against a function that reads correctly and answers wrongly, and the whole point of this
     * ruling is WHICH ROW is chosen.
     */
    private function runExactMatchGate(string $source, array $cases): array
    {
        $probe = $source . "\n"
            . 'var cases = ' . json_encode($cases, JSON_THROW_ON_ERROR) . ";\n"
            . 'var out = cases.map(function (c) {' . "\n"
            . '    var row = ssFirstExactMatch(c.response, c.term);' . "\n"
            . '    return row ? String(row.url) : null;' . "\n"
            . '});' . "\n"
            . 'process.stdout.write(JSON.stringify(out));';

        $command = escapeshellcmd('node') . ' -e ' . escapeshellarg($probe) . ' 2>&1';
        $output = shell_exec($command);

        $this->assertIsString($output, 'node produced nothing. This case FAILS rather than skips: '
            . 'a skipped case here is an unmeasured ruling.');

        $decoded = json_decode(trim((string) $output), true);

        $this->assertIsArray($decoded, 'node did not answer with the verdict array: ' . $output);

        return $decoded;
    }

    /**
     * THE 404 PATH IS GONE, IN BOTH LANGUAGES.
     *
     * Keyed on the RENDERED url (`/<slug>/error`), not on the route name: the block's own comment
     * records the path it used to take, which is the census-reads-comments trap, and the rendered
     * url appears in neither the comment nor anywhere else in the block.
     */
    #[Test]
    public function test_the_scripted_search_no_longer_sends_a_shopper_to_the_error_page(): void
    {
        foreach ([$this->storeA, $this->storeB] as $store) {
            $block = $this->scriptBlock($this->page($store), 'function handleSearch(');

            $this->assertStringNotContainsString('/' . $store->slug . '/error', $block, sprintf(
                'the scripted search on the %s storefront (%s) still names the error page. '
                . 'RULING D-26 sends a search that resolves to nothing to the catalogue.',
                $store->default_language,
                $store->slug
            ));

            $this->assertStringContainsString('/' . $store->slug . '/product-list', $block,
                'the scripted search does not name the catalogue page');
            $this->assertStringContainsString('search_product=', $block,
                'the scripted search does not carry the term in the key the catalogue reads');
            /* SCOPED to the function that builds the url: the block's comment names this too. */
            $this->assertStringContainsString('encodeURIComponent',
                $this->jsFunction($block, 'ssCatalogueSearchUrl'),
                'the term is concatenated raw, so a term holding & or # loses everything after it');
        }
    }

    /**
     * THE JUMP IS AN EXACT-MATCH JUMP -- MEASURED BY RUNNING IT.
     *
     * WHAT IT DID BEFORE, and the reason this case exists: `handleSearch` took
     * `response[0].url`, and `HomeController::search_products()` returns EVERY `name LIKE %term%`
     * row in no imposed order. So a term matching forty products sent the shopper to whichever row
     * the engine happened to return first. Reported to the owner with this slice; the jump is kept
     * only for the case the ruling authorised.
     */
    #[Test]
    public function test_the_jump_fires_on_an_exact_name_match_and_on_nothing_else(): void
    {
        $block = $this->scriptBlock($this->page($this->storeA), 'function handleSearch(');
        $gate = $this->jsFunction($block, 'ssFirstExactMatch');

        $verdicts = $this->runExactMatchGate($gate, [
            /* 0 -- partial matches only. The old code jumped to the first of these. */
            ['term' => 'lamp', 'response' => [
                ['name' => 'Brass lamp', 'url' => '/s/product/brass-lamp', 'found' => true],
                ['name' => 'Lamp shade', 'url' => '/s/product/lamp-shade', 'found' => true],
            ]],
            /* 1 -- an exact match that is NOT first, so "first row" and "exact row" differ. */
            ['term' => 'Lamp shade', 'response' => [
                ['name' => 'Brass lamp', 'url' => '/s/product/brass-lamp', 'found' => true],
                ['name' => 'Lamp shade', 'url' => '/s/product/lamp-shade', 'found' => true],
            ]],
            /* 2 -- the no-result SENTINEL, whose `name` IS the typed term. */
            ['term' => 'nothing here', 'response' => [
                ['name' => 'nothing here', 'url' => '/s/error', 'found' => false],
            ]],
            /* 3 -- case and surrounding space do not make an exact match inexact. */
            ['term' => '  brass LAMP ', 'response' => [
                ['name' => 'Brass lamp', 'url' => '/s/product/brass-lamp', 'found' => true],
            ]],
            /* 4 -- an empty answer. */
            ['term' => 'lamp', 'response' => []],
        ]);

        $this->assertSame([
            null,
            '/s/product/lamp-shade',
            null,
            '/s/product/brass-lamp',
            null,
        ], $verdicts, 'the exact-match gate chose the wrong row. Verdict order: partial-only, '
            . 'exact-not-first, sentinel, case/space, empty.');

        /*
         * AND THE HANDLER CALLS IT. Measured: a roster entry that restored `response[0]` at the
         * CALL SITE survived every assertion above, because they run the gate in isolation. A
         * correct function nobody calls is the same defect as a wrong one.
         */
        $handler = $this->jsFunction($block, 'handleSearch');

        $this->assertStringContainsString('ssFirstExactMatch(response, searchTerm)', $handler,
            'the submit handler does not use the exact-match gate');
        $this->assertStringNotContainsString('response[0]', $handler,
            'the submit handler still reads the first row directly, which is the arbitrary '
            . 'partial-match jump this ruling removed');
    }

    /**
     * THE SENTINEL IS WHY THE GATE NEEDED A FLAG. Measured at the handler, both branches.
     *
     * `search_products()` answers a no-match with ONE element whose `name` is the term the shopper
     * typed, so an exact-name comparison matches it and hands back the error url. Without `found`
     * the gate above would have reproduced the defect it replaces.
     */
    #[Test]
    public function test_the_search_endpoint_marks_its_no_result_sentinel(): void
    {
        $hit = $this->getJson('/' . $this->storeA->slug . '/search-product?product=Brass lamp');

        $hit->assertOk();
        $this->assertSame('Brass lamp', $hit->json('0.name'));
        $this->assertTrue($hit->json('0.found'), 'a real match is not marked found');

        $miss = $this->getJson('/' . $this->storeA->slug . '/search-product?product=zzz-no-such-thing');

        $miss->assertOk();
        $this->assertSame('zzz-no-such-thing', $miss->json('0.name'),
            'premise: the no-match branch still echoes the typed term, which is what makes an '
            . 'exact-name comparison dangerous');
        $this->assertFalse($miss->json('0.found'), 'the no-result sentinel is not marked');
        $this->assertStringEndsWith('/error', (string) $miss->json('0.url'),
            'premise: the sentinel still carries the error url, so the flag is the only thing '
            . 'telling a client this is not a product');
    }

    /**
     * THE NO-SCRIPT PATH STILL WORKS, AND IT IS THE SAME DESTINATION -- so the two halves cannot
     * diverge again. Both languages.
     */
    #[Test]
    public function test_a_no_result_term_lands_on_a_working_catalogue_page_with_no_script(): void
    {
        foreach ([$this->storeA, $this->storeB] as $store) {
            $html = $this->page($store, ['search_product' => 'zzz-no-such-thing']);

            $xpath = $this->document($html);
            $form = $xpath->query('//form[@data-ss-section="catalogue-search"]')->item(0);

            $this->assertNotNull($form, 'the catalogue search form is gone from ' . $store->slug);
            $this->assertSame('GET', strtoupper($form->getAttribute('method')),
                'the catalogue search form is not a GET form on ' . $store->slug);
            $this->assertStringContainsString('/' . $store->slug . '/product-list',
                $form->getAttribute('action'),
                'the form does not point at the catalogue on ' . $store->slug);

            $this->assertSame('0', $this->headingCount($store, ['search_product' => 'zzz-no-such-thing']),
                'a term matching nothing should count zero products on a working page, not take '
                . 'the shopper off the catalogue');

            $input = $xpath->query('//input[@id="ss-catalogue-search"]')->item(0);

            $this->assertNotNull($input, 'the term is not echoed back on ' . $store->slug);
            $this->assertSame('zzz-no-such-thing', $input->getAttribute('value'));
        }
    }

    /**
     * THE DESTINATION THE SCRIPT USES IS THE URL THE FORM POSTS TO. The two halves are asserted
     * against each other rather than each against a literal, which is what stops them drifting.
     */
    #[Test]
    public function test_the_scripted_destination_is_the_forms_own_action(): void
    {
        $html = $this->page($this->storeA);

        $action = $this->document($html)
            ->query('//form[@data-ss-section="catalogue-search"]')
            ->item(0)
            ->getAttribute('action');

        $block = $this->scriptBlock($html, 'function handleSearch(');

        $this->assertStringContainsString("'" . $action . "'", $block,
            'the scripted search does not send shoppers to the same url the no-script form '
            . 'submits to: ' . $action);
    }

    /**
     * EVERY THEME'S HEADER INPUT CARRIES THE ID `handleSearch` BINDS, and a translated placeholder.
     *
     * A SAFE-SET ENUMERATION over the three header copies, not a hunt. techzonix carried
     * `id="product"` alone, so the selector matched nothing, `.val()` was `undefined` and `.trim()`
     * threw AFTER `preventDefault()` -- that theme's header search did nothing at all, and no test
     * over the other two themes could see it.
     */
    #[Test]
    public function test_every_theme_header_search_input_is_the_one_the_script_binds(): void
    {
        $headers = [
            'greentic' => 'themes/greentic/views/front_end/partison/header.blade.php',
            'stylique' => 'themes/stylique/views/front_end/partison/header.blade.php',
            'techzonix' => 'themes/techzonix/views/front_end/partison/header.blade.php',
        ];

        foreach ($headers as $theme => $path) {
            $raw = file_get_contents(base_path($path));

            $this->assertIsString($raw, 'premise: ' . $theme . ' has no header to read');

            $source = $this->withoutBladeComments($raw);

            $this->assertStringContainsString('id="desktop-search-input"', $source,
                $theme . "'s header search input does not carry the id handleSearch binds, so "
                . 'submitting it throws after preventDefault and nothing happens');

            $this->assertStringContainsString('id="desktop-search-form"', $source,
                $theme . "'s header search form does not carry the id handleSearch binds");

            /*
             * SCOPED TO THE FORM, which is this project's own rule: an assertion over a whole
             * header answers "does this string appear anywhere in it". Run unscoped it found a
             * real but different thing -- greentic's `#mobile-search` bar, which nothing toggles
             * and no shopper can see -- and would have gone on failing for a reason that has
             * nothing to do with the control this case is about.
             */
            $start = strpos($source, 'id="desktop-search-form"');
            $block = substr($source, (int) $start, (int) (strpos($source, '</form>', (int) $start) - $start));

            $this->assertDoesNotMatchRegularExpression('/placeholder="[A-Za-z][^"{]*"/', $block,
                $theme . "'s header search input carries a literal English placeholder, which "
                . 'reads in English on an Arabic storefront');
        }
    }

    /**
     * A THEME WHOSE INPUT IS MISSING DEGRADES TO THE PLAIN FORM, and the ORDER is the claim.
     *
     * `preventDefault()` cannot be called before the input is known to exist: that is precisely
     * how techzonix's header search became a dead control -- the default was cancelled and the
     * line that threw came next. Asserted as an order rather than a presence, because a guard
     * placed after the cancellation reads identically to one placed before it.
     */
    #[Test]
    public function test_the_handler_checks_for_its_input_before_cancelling_the_submit(): void
    {
        $block = $this->scriptBlock($this->page($this->storeA), 'function handleSearch(');
        $handler = $this->jsFunction($block, 'handleSearch');

        $guard = strpos($handler, '$input.length');
        $cancel = strpos($handler, 'preventDefault');

        $this->assertNotFalse($guard, 'the handler does not check that its input exists at all, so '
            . 'a theme that omits the id has a dead search control instead of a working form');
        $this->assertNotFalse($cancel, 'premise: the handler no longer cancels the submit');
        $this->assertLessThan($cancel, $guard,
            'the handler cancels the form submission BEFORE checking that its input exists, so a '
            . 'theme that omits the id cannot fall back to the plain GET form');
    }

    /**
     * THE DATALIST PATH IS A SECOND SCRIPTED SEARCH, and it reached the error page by its own
     * road. Both handler bodies are read by a brace walk, so the assertion is about the HANDLER
     * and not about whether a string appears in a 1,400-line asset.
     */
    #[Test]
    public function test_the_datalist_search_path_neither_navigates_per_keystroke_nor_errors(): void
    {
        $asset = file_get_contents(base_path('public/assets/js/front-theme.js'));

        $this->assertIsString($asset, 'premise: the theme asset is not readable');

        $anchor = "\$(document).on('input',\".search_input\", function (e) {";
        $start = strpos($asset, $anchor);

        $this->assertNotFalse($start,
            'premise: the per-keystroke handler is no longer declared the way this case finds it');

        $body = substr($asset, $start, (int) (strpos($asset, '});', $start) + 3) - $start);

        $this->assertStringNotContainsString('window.location', $body,
            'typing one character in the header search still replaces the page. Measured: this '
            . 'handler navigated on EVERY keystroke, to a product or to the error page, so '
            . "techzonix's header search could not be typed into.");

        $fallback = $this->jsFunction($asset, 'searchFallbackUrl');

        $this->assertStringContainsString('catalogueSearchPage', $fallback,
            'the datalist path still has no catalogue destination');
        $this->assertStringContainsString('search_product=', $fallback,
            'the datalist path does not carry the term in the key the catalogue reads');
    }

    // ---------------------------------------------------------------------------------------------
    // the typeahead -- bounded, and still exact
    // ---------------------------------------------------------------------------------------------

    /**
     * THE SUGGESTION ENDPOINT IS BOUNDED. `CUST-003`, and the decision is recorded on
     * `HomeController::SEARCH_SUGGESTION_LIMIT`.
     *
     * MEASURED BEFORE THE CAP: `search_products()` answered with EVERY published product whose
     * name matched, on every keystroke -- so a shop with two thousand products serialised two
     * thousand rows per character typed. Twelve is `PRODUCT_GRID_PER_PAGE`, so a shopper who types
     * and a shopper who browses are told about the same number of products at a time.
     *
     * The fixture is deliberately larger than the cap by a margin: a cap asserted against exactly
     * `limit + 1` rows passes for an off-by-one.
     */
    #[Test]
    public function test_the_typeahead_answers_at_most_the_suggestion_limit(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->product($this->storeA, sprintf('Aaa lamp %02d', $i));
        }

        $rows = $this->suggestions($this->storeA, 'lamp');

        $this->assertGreaterThan(
            \App\Http\Controllers\HomeController::SEARCH_SUGGESTION_LIMIT,
            21,
            'premise: the fixture does not exceed the cap, so this case cannot measure it'
        );

        $this->assertCount(\App\Http\Controllers\HomeController::SEARCH_SUGGESTION_LIMIT, $rows);

        foreach ($rows as $row) {
            $this->assertTrue($row['found'] ?? null, 'a capped answer carried the no-match sentinel');
            $this->assertStringContainsString('lamp', strtolower((string) $row['name']));
        }

        /*
         * AND IT IS THE ALPHABETICAL TWELVE, which is what makes the cap a DECISION rather than
         * whatever twelve rows the engine produced. `limit` with no `order by` differs between
         * MySQL and SQLite, so an unordered cap would be a different dozen in production than in
         * every test here — and this fixture catches it, because insertion order puts `Brass lamp`
         * (from `setUp`) first and alphabetical order puts it thirteenth.
         */
        $this->assertSame([
            'Aaa lamp 01', 'Aaa lamp 02', 'Aaa lamp 03', 'Aaa lamp 04', 'Aaa lamp 05', 'Aaa lamp 06',
            'Aaa lamp 07', 'Aaa lamp 08', 'Aaa lamp 09', 'Aaa lamp 10', 'Aaa lamp 11', 'Aaa lamp 12',
        ], array_column($rows, 'name'), 'the capped answer is not the alphabetical twelve');
    }

    /**
     * AND THE EXACTLY-NAMED PRODUCT SURVIVES THE CAP.
     *
     * THIS IS THE CASE THE CAP COULD HAVE BROKEN SILENTLY. `RULING D-26` made `handleSearch` jump
     * straight to a product whose name EQUALS what the shopper typed and fall through to the
     * filtered catalogue otherwise. The jump reads the endpoint's answer, so a cap that dropped the
     * exact row would have sent the one shopper who typed a whole product name -- the most
     * confident search there is -- to a filtered list instead of to the product, and nothing about
     * that is visible in a cap assertion.
     *
     * The twenty decoys are named so they sort BEFORE the exact row, which is what puts it outside
     * the first twelve: ordering is by name, so a fixture whose exact row sorts first would pass
     * with the extra query removed.
     */
    #[Test]
    public function test_an_exactly_named_product_survives_the_cap(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->product($this->storeA, sprintf('Aaa lamp %02d', $i));
        }

        $exact = $this->product($this->storeA, 'lamp');

        $rows = $this->suggestions($this->storeA, 'lamp');
        $names = array_column($rows, 'name');

        $this->assertCount(\App\Http\Controllers\HomeController::SEARCH_SUGGESTION_LIMIT, $rows,
            'the restored row widened the answer past the cap');

        $this->assertContains('lamp', $names,
            'the exactly-named product was dropped by the cap, so the search path RULING D-26 '
            . 'built jumps to the filtered catalogue instead of to the product');

        $position = array_search('lamp', $names, true);

        $this->assertSame(
            url($this->storeA->slug . '/product/' . $exact->slug),
            $rows[$position]['url'],
            'the restored row does not carry the product\'s own url'
        );
    }

    /**
     * THE NO-MATCH SENTINEL IS UNCHANGED BY ANY OF IT.
     *
     * `RULING D-26` rests on that branch: one row, `found` false, the typed term as its `name` and
     * `<slug>/error` as its url, which both scripted consumers now skip. The cap and the
     * exact-match query are both upstream of it, and either could have turned a no-match into a
     * match -- the exact query especially, since it runs precisely when nothing was found.
     */
    #[Test]
    public function test_a_term_that_matches_nothing_still_answers_the_sentinel(): void
    {
        $rows = $this->suggestions($this->storeA, 'zzzznothing');

        $this->assertCount(1, $rows);
        $this->assertFalse($rows[0]['found']);
        $this->assertSame('zzzznothing', $rows[0]['name']);
        $this->assertStringEndsWith('/error', (string) $rows[0]['url']);
    }

    /**
     * NEITHER THE CAP NOR THE EXACT QUERY CROSSES A STORE.
     *
     * `Product` is absent from `config/tenancy.php`'s `scoped_models`, so `StoreScope` adds NO
     * predicate for any principal and the handler's own `store_id` is the whole isolation. The new
     * exact-match query is a SECOND query with a SECOND `store_id` -- the shape that produced
     * `GAP-341` in this door's API twin, where an ungrouped `orWhere` escaped the tenant predicate
     * because `AND` binds tighter than `OR`. Driven in the direction that catches it: the other
     * store holds the only product with the exact name.
     */
    #[Test]
    public function test_the_typeahead_does_not_reach_another_stores_catalogue(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->product($this->storeB, sprintf('Aaa lamp %02d', $i));
        }

        $this->product($this->storeB, 'teapot');

        $rows = $this->suggestions($this->storeA, 'lamp');

        foreach ($rows as $row) {
            $this->assertStringNotContainsString('Aaa lamp', (string) $row['name'],
                'the typeahead offered another store\'s product');
        }

        $this->assertSame(['Brass lamp'], array_column($rows, 'name'),
            'this store has exactly one published product matching "lamp"');

        // AND THE EXACT LIMB, WHICH IS THE ONE THAT RUNS WHEN THIS STORE HAS NOTHING.
        $foreign = $this->suggestions($this->storeA, 'teapot');

        $this->assertCount(1, $foreign);
        $this->assertFalse($foreign[0]['found'],
            'the exact-match query answered with another store\'s product');
    }

    /**
     * AN UNPUBLISHED PRODUCT IS STILL NOT OFFERED, BY EITHER QUERY.
     *
     * `$this->hidden` is `Unpublished lamp`. The `status = 1` predicate was `CUST-003`'s own
     * earlier finding on this handler; the exact-match query is a new site that had to repeat it,
     * and a second query missing a predicate the first one has is how `GAP-351` happened across
     * four search doors.
     */
    #[Test]
    public function test_the_typeahead_never_offers_an_unpublished_product(): void
    {
        $rows = $this->suggestions($this->storeA, 'Unpublished lamp');

        $this->assertCount(1, $rows);
        $this->assertFalse($rows[0]['found'],
            'an unpublished product was offered by name, and the link would have worked');
    }

    /**
     * THE SHARED `<datalist>` IS CAPPED ON THE SAME NUMBER.
     *
     * The heavier half, and invisible because it is a view variable rather than a request:
     * `ViewServiceProvider` shared the WHOLE published catalogue into `$search_products`, which
     * every theme header renders as `<option>` elements -- on EVERY page of the storefront, before
     * a shopper has typed anything.
     */
    #[Test]
    public function test_the_shared_datalist_is_capped_on_the_same_number(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->product($this->storeA, sprintf('Aaa lamp %02d', $i));
        }

        $xpath = $this->document($this->page($this->storeA));
        $options = $xpath->query('//datalist[@id="products"]/option');

        $this->assertGreaterThan(0, $options->length, 'premise: the header renders no datalist at '
            . 'all, so a cap assertion over it would pass on an empty document');

        $this->assertLessThanOrEqual(
            \App\Http\Controllers\HomeController::SEARCH_SUGGESTION_LIMIT,
            $options->length,
            'the header still serialises the whole catalogue into every page'
        );
    }

    /**
     * ALL THREE THEMES HAVE A LIVE TYPEAHEAD.
     *
     * MEASURED: `front-theme.js` binds its `input` and `change` handlers to `.search_input`, and
     * only techzonix's header carried the class. So greentic and stylique showed the twelve
     * server-shared suggestions and never narrowed them, which is also why capping the share
     * WITHOUT this would have been a real reduction -- twelve products and no way to reach the
     * thirteenth from the box. Stylique is the trap: its wrapper `div` is `search-input` with a
     * HYPHEN, a different selector no handler reads.
     *
     * Comments stripped BOTH ways, because the paragraphs this slice added to those headers name
     * the class they look for -- the same trap, in the same place, for the third time in this
     * lane's work (`§4.1`).
     */
    #[Test]
    public function test_all_three_theme_headers_bind_the_live_typeahead(): void
    {
        foreach (['greentic', 'stylique', 'techzonix'] as $theme) {
            $path = 'themes/' . $theme . '/views/front_end/partison/header.blade.php';
            $source = $this->withoutBladeComments($this->sourceWithoutComments($path));

            $inputs = [];
            preg_match_all('/<input[^>]*list="products"[^>]*>/', $source, $inputs);

            $this->assertCount(1, $inputs[0], $theme . ' does not have exactly one input bound to '
                . 'the shared datalist');

            $input = $inputs[0][0];

            $this->assertMatchesRegularExpression('/class="[^"]*\bsearch_input\b/', $input,
                $theme . "'s search input is not bound to front-theme.js's handlers, so its "
                . 'suggestion list never narrows as the shopper types');

            $this->assertSame(1, preg_match_all('/\sid="/', $input), $theme . "'s search input "
                . 'carries more than one id attribute — a browser keeps the first and the rest '
                . 'name nothing');
        }
    }

    /** AND THE CLASS SURVIVES INTO THE RENDERED PAGE, not only into the source. */
    #[Test]
    public function test_the_rendered_header_input_carries_the_typeahead_class(): void
    {
        $xpath = $this->document($this->page($this->storeA));
        $inputs = $xpath->query('//input[@list="products"]');

        $this->assertGreaterThan(0, $inputs->length, 'premise: the rendered page has no input '
            . 'bound to the datalist');

        $this->assertStringContainsString('search_input', $inputs->item(0)->getAttribute('class'),
            'the rendered input is not bound to the live typeahead');
    }

    /**
     * THE ENDPOINT'S ANSWER, DECODED. A premise on the status and on the shape, because a 500 and
     * a `{}` both decode to an empty list and an assertion over one would read as "no suggestions".
     *
     * @return array<int, array<string, mixed>>
     */
    private function suggestions(Store $store, string $term): array
    {
        $response = $this->get('/' . $store->slug . '/search-product?product=' . urlencode($term));

        $this->assertSame(200, $response->getStatusCode(), 'premise: the suggestion endpoint '
            . 'answered HTTP ' . $response->getStatusCode());

        $rows = json_decode((string) $response->getContent(), true);

        $this->assertIsArray($rows, 'premise: the suggestion endpoint did not answer a json list');
        $this->assertNotSame([], $rows, 'premise: the endpoint answered an EMPTY list, which this '
            . 'handler never does — it answers the no-match sentinel instead');

        return $rows;
    }
}
