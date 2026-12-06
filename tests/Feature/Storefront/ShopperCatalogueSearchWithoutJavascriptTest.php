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

    private function makeTenant(string $slug, string $language): Store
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
            'theme_id' => 'stylique',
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
     * The storefront header is a THEME file and there are three of them; the mobile search popup is
     * opened by script and its input carries no `name` at all, so it is left alone and recorded
     * rather than converted. `techzonix`'s desktop control was a `<div>` with a submit button
     * inside it, which could never submit anything.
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
}
