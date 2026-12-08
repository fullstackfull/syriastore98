<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `CUST-003` / ITEM 11 — THE CATALOGUE FILTER PANEL, FOR A SHOPPER WITH NO JAVASCRIPT.
 * =================================================================================================
 *
 * WHAT WAS MEASURED BEFORE THIS SUITE EXISTED, and why none of it was visible to the suite that
 * already covers this page:
 *
 * 1. **The panel was not in a form.** Its category boxes carry `name="categories[]"` and its brand
 *    boxes `name="dietary_preferences[]"`, and nothing on the page submitted them. "Apply Filters"
 *    was a `<button>` whose only behaviour was a click handler that rebuilt a query string and
 *    fetched the grid by AJAX. With scripting off every box was tickable and nothing applied.
 *
 * 2. **The handler read the other spelling.** `product_page_filter()` `explode(',')`d
 *    `product_tag` and `product_brand` — the joined strings the page's own script builds — so even
 *    a hand-made `?categories[]=3` was ignored. The markup and the handler had never agreed.
 *
 * 3. **The checked state came from the route only.** `$category_ids` was filled from a category
 *    SLUG in the path, so a form submission would have returned with every box clear beside a
 *    narrowed grid: the filters applied and invisible, which is worse than no form at all.
 *
 * 4. **The sort select had no `name`**, so a sort choice lived only inside the script's query
 *    string, and `$('#tag_' + id)` / `$('#brand_' + id)` — the script's own restore-from-url step —
 *    matched NO element in any theme, because the boxes are `#category-{id}` and `#diet_{id}`.
 *
 * THE TRAPS THIS SUITE IS BUILT AROUND (the same ones the search suite beside it records):
 *
 * - **The grid, not the page.** The header `<datalist>` names every product of the store on every
 *   page, so a product name read off the whole document says nothing about what was rendered.
 *   Every listing assertion here reads the `product_filter` container alone.
 * - **The route's store is not store 1 and its owner is not user 1**, so a handler that filters by
 *   the wrong number cannot pass by coincidence.
 * - **`Product` and `Category` are absent from `config/tenancy.php`'s `scoped_models`**, so
 *   `StoreScope` adds NO predicate for any principal and every isolation assertion here is about
 *   the handler's own `store_id`, not about a scope.
 * - **A 200 is not a screen.** The panel is asserted by DOM shape — the form's method, action and
 *   fields, and the boxes' `checked` attribute — never by a status code.
 */
class ShopperCatalogueFiltersWithoutJavascriptTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private Category $lamps;

    private Category $rugs;

    private ProductBrand $northern;

    private ProductBrand $southern;

    private Product $brassLamp;

    private Product $woolRug;

    private Product $southernLamp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTenant('fil-burn-one', 'en');
        $this->makeTenant('fil-burn-two', 'en');

        $this->storeA = $this->makeTenant('fil-store-a', 'en');
        $this->storeB = $this->makeTenant('fil-store-b', 'ar');

        $this->lamps = $this->category($this->storeA, 'Lamps');
        $this->rugs = $this->category($this->storeA, 'Rugs');

        $this->northern = $this->brand($this->storeA, 'Northern');
        $this->southern = $this->brand($this->storeA, 'Southern');

        $this->brassLamp = $this->product($this->storeA, 'Brass lamp', $this->lamps, $this->northern);
        $this->woolRug = $this->product($this->storeA, 'Wool rug', $this->rugs, $this->northern);
        $this->southernLamp = $this->product($this->storeA, 'Southern lamp', $this->lamps, $this->southern);

        /* Another store's row in the same category NAME, to catch a predicate that keys on names. */
        $foreignCategory = $this->category($this->storeB, 'Lamps');
        $this->product($this->storeB, 'Olive lamp', $foreignCategory, $this->brand($this->storeB, 'Northern'));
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

    private function category(Store $store, string $name): Category
    {
        return Category::forceCreate([
            'name' => $name,
            'slug' => Str::slug($name) . '-' . $store->id,
            'status' => 1,
            'store_id' => $store->id,
        ]);
    }

    private function brand(Store $store, string $name): ProductBrand
    {
        return ProductBrand::forceCreate([
            'name' => $name,
            'slug' => Str::slug($name) . '-' . $store->id,
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    private function product(Store $store, string $name, Category $category, ProductBrand $brand): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => Str::slug($name) . '-' . $store->id,
            'price' => 70.00,
            'product_stock' => 4,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'category_id' => $category->id,
            'brand_id' => $brand->id,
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

    private function page(Store $store, array $query = []): string
    {
        $url = '/' . $store->slug . '/product-list' . ($query === [] ? '' : '?' . http_build_query($query));

        $response = $this->get($url);

        $this->assertSame(200, $response->getStatusCode(),
            'premise: ' . $url . ' answered HTTP ' . $response->getStatusCode());

        return (string) $response->getContent();
    }

    /** THE GRID ONLY — trap 1. */
    private function grid(Store $store, array $query = []): string
    {
        $html = $this->page($store, $query);

        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $container = (new \DOMXPath($dom))->query('//*[contains(@class, "product_filter")]')->item(0);

        $this->assertNotNull($container, 'premise: the catalogue page lost its grid container');

        $inner = '';

        foreach ($container->childNodes as $child) {
            $inner .= $dom->saveHTML($child);
        }

        return $inner;
    }

    /** @return array<int, string> the ids of the boxes the SERVER rendered as checked */
    private function checkedBoxes(Store $store, array $query = []): array
    {
        $nodes = $this->document($this->page($store, $query))
            ->query('//form[@id="ss-catalogue-filter-form"]//input[@type="checkbox"][@checked]');

        $ids = [];

        foreach ($nodes as $node) {
            $ids[] = $node->getAttribute('id');
        }

        sort($ids);

        return $ids;
    }

    // =============================================================================================
    // the panel is a form a browser can submit
    // =============================================================================================

    /** THE PANEL IS A REAL GET FORM POINTING AT THE CATALOGUE. */
    #[Test]
    public function test_the_filter_panel_is_a_plain_get_form(): void
    {
        $form = $this->document($this->page($this->storeA))
            ->query('//form[@id="ss-catalogue-filter-form"]')
            ->item(0);

        $this->assertNotNull($form, 'the filter panel is not inside a form, so with scripting off '
            . 'every box is tickable and nothing is ever applied');
        $this->assertSame('GET', strtoupper($form->getAttribute('method')),
            'the filter panel is not a GET form, so a filtered catalogue cannot be bookmarked, '
            . 'sent or reloaded');
        $this->assertStringContainsString('/' . $this->storeA->slug . '/product-list',
            $form->getAttribute('action'),
            'the filter panel does not submit to the catalogue page');
        $this->assertSame('catalogue-filters', $form->getAttribute('data-ss-section'));
    }

    /** THE BOXES ARE INSIDE IT, with the names the handler now reads. */
    #[Test]
    public function test_every_filter_box_is_inside_the_form(): void
    {
        $xpath = $this->document($this->page($this->storeA));

        /* Two categories and two brands in this store's fixture; `$filter_tag` and `$brands` are
           the status-1 rows of the store, so these counts ARE the panel. */
        foreach (['categories[]' => 2, 'dietary_preferences[]' => 2] as $name => $expected) {
            $inside = $xpath->query(
                '//form[@id="ss-catalogue-filter-form"]//input[@name="' . $name . '"]'
            );

            $this->assertSame($expected, $inside->length, sprintf(
                'expected %d %s boxes inside the filter form, found %d. A box outside the form is '
                . 'not submitted, which is the defect this slice closed.',
                $expected,
                $name,
                $inside->length
            ));
        }
    }

    /** ONE CONTROL, TWO PATHS: the apply button is a submit AND the scripted handler cancels it. */
    #[Test]
    public function test_the_apply_button_submits_and_the_script_cancels_it(): void
    {
        $button = $this->document($this->page($this->storeA))
            ->query('//form[@id="ss-catalogue-filter-form"]//button[@id="product_filter_btn"]')
            ->item(0);

        $this->assertNotNull($button, 'the apply button is not inside the filter form');
        $this->assertSame('submit', $button->getAttribute('type'),
            'the apply button does not submit, so the form cannot be applied without script');

        $source = file_get_contents(base_path('resources/views/front_end/pages/product-list.blade.php'));
        $start = strpos((string) $source, "on('click', '#product_filter_btn'");

        $this->assertNotFalse($start, 'premise: the scripted apply handler is gone');

        $handler = substr((string) $source, $start, 600);

        $this->assertStringContainsString('preventDefault', $handler,
            'the scripted path no longer cancels the submission it would otherwise also perform, '
            . 'so a shopper WITH script navigates away and the AJAX refresh is thrown away');
    }

    /** THE SEARCH TERM TRAVELS WITH A FILTER SUBMISSION. The search form is a separate form. */
    #[Test]
    public function test_a_filter_submission_carries_the_search_term(): void
    {
        $hidden = $this->document($this->page($this->storeA, ['search_product' => 'lamp']))
            ->query('//form[@id="ss-catalogue-filter-form"]//input[@name="search_product"]')
            ->item(0);

        $this->assertNotNull($hidden, 'a filter submission would drop the shopper\'s search term, '
            . 'because the search control is a different form');
        $this->assertSame('lamp', $hidden->getAttribute('value'));
    }

    /** THE SORT SELECT JOINS THE FORM BY ITS `form` ATTRIBUTE, and it has a name at last. */
    #[Test]
    public function test_the_sort_select_is_submitted_with_the_filters(): void
    {
        $select = $this->document($this->page($this->storeA))
            ->query('//select[@id="filter_product"]')
            ->item(0);

        $this->assertNotNull($select, 'premise: the sort select is gone');
        $this->assertSame('filter_product', $select->getAttribute('name'),
            'the sort select has no name, so a sort choice cannot survive a submission or a reload');
        $this->assertSame('ss-catalogue-filter-form', $select->getAttribute('form'),
            'the sort select is outside the filter form and does not join it, so applying filters '
            . 'silently resets the sort');
    }

    // =============================================================================================
    // the handler reads the spelling the markup sends
    // =============================================================================================

    /** THE ARRAY SPELLING NARROWS THE GRID — the spelling the boxes have always had. */
    #[Test]
    public function test_the_array_spelling_narrows_the_catalogue(): void
    {
        $grid = $this->grid($this->storeA, ['categories' => [$this->rugs->id]]);

        $this->assertStringContainsString($this->woolRug->name, $grid,
            'a `categories[]` submission did not narrow the grid. The handler read only the joined '
            . '`product_tag`, which is the one spelling the panel does NOT send.');
        $this->assertStringNotContainsString($this->brassLamp->name, $grid);
        $this->assertStringNotContainsString($this->southernLamp->name, $grid);
    }

    /** THE JOINED SPELLING STILL WORKS — the script's own, which must not regress. */
    #[Test]
    public function test_the_joined_spelling_still_narrows_the_catalogue(): void
    {
        $grid = $this->grid($this->storeA, ['product_tag' => (string) $this->rugs->id]);

        $this->assertStringContainsString($this->woolRug->name, $grid,
            'the scripted spelling regressed, which would break the filter for every shopper WITH '
            . 'script');
        $this->assertStringNotContainsString($this->brassLamp->name, $grid);
    }

    /** BOTH SPELLINGS AT ONCE ARE MERGED, not one silently dropped. */
    #[Test]
    public function test_both_spellings_in_one_request_are_merged(): void
    {
        $grid = $this->grid($this->storeA, [
            'categories' => [$this->rugs->id],
            'product_tag' => (string) $this->lamps->id,
        ]);

        $this->assertStringContainsString($this->woolRug->name, $grid,
            'the array spelling was dropped when both were present');
        $this->assertStringContainsString($this->brassLamp->name, $grid,
            'the joined spelling was dropped when both were present');
    }

    /** THE BRAND BOXES, whose name is `dietary_preferences[]` — a template leftover, kept. */
    #[Test]
    public function test_the_brand_boxes_narrow_the_catalogue(): void
    {
        $grid = $this->grid($this->storeA, ['dietary_preferences' => [$this->southern->id]]);

        $this->assertStringContainsString($this->southernLamp->name, $grid,
            'a `dietary_preferences[]` submission did not narrow the grid, so the brand half of '
            . 'the panel is still decoration');
        $this->assertStringNotContainsString($this->brassLamp->name, $grid);
        $this->assertStringNotContainsString($this->woolRug->name, $grid);
    }

    /** CATEGORY AND BRAND TOGETHER, which is what a shopper actually does. */
    #[Test]
    public function test_a_category_and_a_brand_narrow_together(): void
    {
        $grid = $this->grid($this->storeA, [
            'categories' => [$this->lamps->id],
            'dietary_preferences' => [$this->northern->id],
        ]);

        $this->assertStringContainsString($this->brassLamp->name, $grid);
        $this->assertStringNotContainsString($this->southernLamp->name, $grid,
            'the brand predicate was not applied beside the category one');
        $this->assertStringNotContainsString($this->woolRug->name, $grid);
    }

    /** RUBBISH IS IGNORED RATHER THAN THROWN. The literal `undefined` is a value this page sends. */
    #[Test]
    public function test_nonsense_filter_values_leave_the_catalogue_whole(): void
    {
        foreach ([
            ['categories' => ['undefined']],
            ['product_tag' => 'undefined'],
            ['categories' => ['', '0', '-4', 'abc']],
            ['categories' => 'undefined'],
        ] as $query) {
            $grid = $this->grid($this->storeA, $query);

            $this->assertStringContainsString($this->brassLamp->name, $grid,
                'a filter value of ' . json_encode($query) . ' narrowed or broke the catalogue. '
                . 'The shipped script really sends the literal string `undefined`.');
        }
    }

    /** A FILTER DOES NOT CROSS INTO ANOTHER STORE, with `Category` carrying no live scope. */
    #[Test]
    public function test_a_filter_cannot_reach_another_stores_catalogue(): void
    {
        $foreign = Category::withoutGlobalScopes()
            ->where('store_id', $this->storeB->id)
            ->first();

        $this->assertNotNull($foreign, 'premise: the other store has no category');

        $grid = $this->grid($this->storeA, ['categories' => [$foreign->id]]);

        $this->assertStringNotContainsString('Olive lamp', $grid,
            'store B\'s product was listed inside store A\'s catalogue. `Category` and `Product` '
            . 'are both absent from `scoped_models`, so the handler\'s own `store_id` is the whole '
            . 'isolation here.');
    }

    // =============================================================================================
    // the panel comes back ticked
    // =============================================================================================

    /** THE CHECKED STATE SURVIVES A SUBMISSION — the array spelling. */
    #[Test]
    public function test_the_boxes_come_back_ticked_after_an_array_submission(): void
    {
        $this->assertSame(
            ['category-' . $this->rugs->id, 'diet_' . $this->southern->id],
            $this->checkedBoxes($this->storeA, [
                'categories' => [$this->rugs->id],
                'dietary_preferences' => [$this->southern->id],
            ]),
            'the panel came back with the wrong boxes ticked. Clear boxes beside a narrowed grid '
            . 'is worse than no form: the filters are applied and invisible.'
        );
    }

    /** AND THE JOINED SPELLING TOO, so a scripted url re-opened is still readable. */
    #[Test]
    public function test_the_boxes_come_back_ticked_after_a_joined_submission(): void
    {
        $this->assertSame(
            ['category-' . $this->lamps->id, 'diet_' . $this->northern->id],
            $this->checkedBoxes($this->storeA, [
                'product_tag' => (string) $this->lamps->id,
                'product_brand' => (string) $this->northern->id,
            ])
        );
    }

    /** NOTHING IS TICKED WHEN NOTHING IS ASKED. The complement, so the above cannot pass vacuously. */
    #[Test]
    public function test_no_box_is_ticked_on_the_whole_catalogue(): void
    {
        $this->assertSame([], $this->checkedBoxes($this->storeA),
            'boxes are ticked on an unfiltered catalogue, which would mean the seeding reads '
            . 'something it should not');
    }

    /** ARRIVING BY A CATEGORY SLUG STILL TICKS ITS BOX — the behaviour that was already there. */
    #[Test]
    public function test_the_route_slug_still_ticks_its_own_box(): void
    {
        /*
         * THE SLUG ROUTE IS `collections/{list}`, not a second segment on `product-list`.
         * Measured: `page.product-list` takes the store slug only; `collections.all` and
         * `brands.all` are the two routes that reach `product_page()` with a category slug. A
         * first draft of this case drove `/product-list/<slug>` and read ZERO ticked boxes --
         * which is what a 404 looks like through an XPath query, i.e. a case that would have
         * "failed" for a reason unrelated to its claim.
         */
        $xpath = $this->document((string) $this->get(
            '/' . $this->storeA->slug . '/collections/' . $this->rugs->slug
        )->getContent());

        $checked = $xpath->query(
            '//form[@id="ss-catalogue-filter-form"]//input[@id="category-' . $this->rugs->id . '"][@checked]'
        );

        $this->assertSame(1, $checked->length,
            'the category-slug route no longer ticks its own box, which this slice must not change');
    }

    /**
     * THE FILTER RESTORE IS SERVER-SIDE, SO NO CLIENT SELECTOR CAN DRIFT FROM THE MARKUP'S IDS.
     *
     * CUST-003 removed the client-side re-tick ENTIRELY rather than correcting its prefixes: it had
     * looked for `#tag_{id}` / `#brand_{id}` while the markup has `#category-{id}` / `#diet_{id}`, so
     * it re-ticked nothing in any theme. The checked state is now rendered by the SERVER from values
     * validated against this store (HomeController::product_page()), which re-ticks a reopened or
     * shared filter URL with JavaScript OFF -- driven by `test_the_category_slug_route_ticks_its_own_box`
     * -- and cannot drift from the markup because there is no second selector to keep in step. So this
     * asserts the ABSENCE of any client-side restore selector (the wrong prefixes AND the right ones
     * alike, since a second selector in any spelling is the thing that drifted) and the PRESENCE of
     * the server-rendered `checked` the markup carries for both groups.
     */
    #[Test]
    public function test_the_scripted_restore_uses_the_ids_the_markup_has(): void
    {
        $source = (string) file_get_contents(
            base_path('resources/views/front_end/pages/product-list.blade.php')
        );

        foreach (["\$('#tag_' + tag)", "\$('#brand_' + brand)", "\$('#category-' + tag)", "\$('#diet_' + brand)"] as $clientRestore) {
            $this->assertStringNotContainsString($clientRestore, $source, sprintf(
                'a client-side filter-restore selector (%s) is back. CUST-003 removed every one '
                . 'because a second selector drifts from the markup; the restore is server-side now '
                . 'and must stay so.', $clientRestore));
        }

        $this->assertStringContainsString("in_array(\$category->id, \$category_ids ?? [])", $source,
            'the category checkbox no longer renders its `checked` from the server-validated '
            . '$category_ids, so a reopened filter URL does not re-tick categories with JS off.');
        $this->assertStringContainsString("in_array(\$preference->id, \$brand_select ?? [])", $source,
            'the dietary/brand checkbox no longer renders its `checked` from the server-validated '
            . '$brand_select, so a reopened filter URL does not re-tick brands with JS off.');
    }

    // =============================================================================================
    // bilingual
    // =============================================================================================

    /** THE ARABIC STORE GETS THE SAME FORM, IN ARABIC, UNDER RTL. */
    #[Test]
    public function test_the_arabic_store_renders_the_filter_panel_in_arabic(): void
    {
        $html = $this->page($this->storeB);
        $xpath = $this->document($html);

        $form = $xpath->query('//form[@id="ss-catalogue-filter-form"]')->item(0);

        $this->assertNotNull($form, 'the Arabic storefront has no filter form');

        $this->assertMatchesRegularExpression('/<html[^>]+dir="rtl"/', $html,
            'the Arabic storefront is not rendered RTL, so no judgement about this panel in '
            . 'Arabic means anything');

        $button = $xpath->query('//button[@id="product_filter_btn"]')->item(0);

        $this->assertNotNull($button, 'the Arabic storefront has no apply button');
        $this->assertSame(__('Apply Filters', [], 'ar'), trim($button->textContent),
            'the apply button is not the Arabic translation');

        $heading = $xpath->query('//form[@id="ss-catalogue-filter-form"]//h3')->item(0);

        $this->assertNotNull($heading);
        $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', trim($heading->textContent),
            'the panel\'s first heading reads in English on an Arabic storefront');
    }

    /** AND IT NARROWS THERE TOO, which is the half a markup assertion cannot see. */
    #[Test]
    public function test_the_arabic_store_can_filter_without_script(): void
    {
        $foreignCategory = Category::withoutGlobalScopes()
            ->where('store_id', $this->storeB->id)
            ->first();

        $grid = $this->grid($this->storeB, ['categories' => [$foreignCategory->id]]);

        $this->assertStringContainsString('Olive lamp', $grid,
            'the Arabic storefront could not filter its own catalogue');
    }

    // ---------------------------------------------------------------------------------------------
    // the price band -- the one control of this panel that item 11 did not reach
    // ---------------------------------------------------------------------------------------------

    /**
     * THE SLIDER SHOWS THE BAND THE URL NAMES.
     *
     * MEASURED BEFORE THIS: `product-list.blade.php` reads `$selected_max_price` in three places --
     * the range input's `value`, the figure printed beside it, and the hidden `max_price` the form
     * submits -- and NO handler had ever passed it, so `?? $max_price` won every time. A shopper
     * who filtered to 80 got a narrowed grid beside a control reading the catalogue's maximum: the
     * filter applied and invisible, which is the same defect as the unticked checkboxes item 11
     * closed, in the one control that slice did not touch (it only changed the fields it had made
     * into form inputs).
     *
     * Asserted on the CONTROL, not on the url: the attribute is what a shopper sees and what the
     * next submission carries.
     */
    #[Test]
    public function test_the_price_slider_shows_the_band_the_url_names(): void
    {
        $xpath = $this->document($this->page($this->storeA, ['max_price' => 40]));

        $slider = $xpath->query('//input[@id="priceRangeSlider"]')->item(0);
        $hidden = $xpath->query('//input[@id="maxPriceInput"]')->item(0);

        $this->assertNotNull($slider, 'the panel has no price slider');
        $this->assertNotNull($hidden, 'the panel has no hidden max_price field');

        $this->assertSame('40', $slider->getAttribute('value'),
            'the slider renders at the catalogue maximum however low a maximum the url names');
        $this->assertSame('40', $hidden->getAttribute('value'),
            'the hidden field carries the catalogue maximum, so the next submission WIDENS the '
            . 'band the shopper arrived with');

        $this->assertSame('70', $slider->getAttribute('max'), 'premise: the catalogue maximum is '
            . 'not 70, so "40 is not the maximum" is not what this case measured');
    }

    /** WITH NOTHING IN THE URL IT IS THE CATALOGUE'S MAXIMUM — the first render, unchanged. */
    #[Test]
    public function test_a_first_render_still_offers_the_whole_price_range(): void
    {
        $xpath = $this->document($this->page($this->storeA));

        $slider = $xpath->query('//input[@id="priceRangeSlider"]')->item(0);

        $this->assertSame('70', $slider->getAttribute('value'));
        $this->assertSame('70', $slider->getAttribute('max'));
    }

    /**
     * A VALUE OUTSIDE THE RANGE IS CLAMPED INTO IT, AND THE GRID IS UNAFFECTED EITHER WAY.
     *
     * A `value` outside an input's own `min`/`max` is a control in an invalid state showing a
     * figure no shopper can drag back to. The grid is filtered by `product_page_filter()` from the
     * REQUEST, not from this variable, so this changes what the panel says and never what the
     * catalogue shows -- which is the half that makes the clamp safe to apply.
     */
    #[Test]
    public function test_a_price_outside_the_catalogues_range_is_clamped_to_the_control(): void
    {
        $above = $this->document($this->page($this->storeA, ['max_price' => 9999]));
        $this->assertSame('70', $above->query('//input[@id="priceRangeSlider"]')->item(0)->getAttribute('value'));

        $below = $this->document($this->page($this->storeA, ['max_price' => -5]));
        $this->assertSame('0', $below->query('//input[@id="priceRangeSlider"]')->item(0)->getAttribute('value'));

        $this->assertStringContainsString('Brass lamp', $this->grid($this->storeA, ['max_price' => 9999]),
            'a price above the catalogue maximum narrowed the grid');
    }

    /**
     * AND THE SCRIPT'S OWN "undefined" IS NOT A PRICE.
     *
     * `product_page_filter()` tests for the literal string `'undefined'` because this surface's
     * script really sends it, and a handler that trusted it would render a slider at `0` -- an
     * empty-looking band on a page with products in it.
     */
    #[Test]
    public function test_the_scripts_undefined_is_not_read_as_a_price(): void
    {
        $xpath = $this->document($this->page($this->storeA, ['max_price' => 'undefined']));

        $this->assertSame('70', $xpath->query('//input[@id="priceRangeSlider"]')->item(0)->getAttribute('value'),
            'the literal string "undefined" was read as a price');
    }

    /**
     * THE PANEL IS SUBMITTED EXACTLY AS A BROWSER WOULD SUBMIT IT — AND THIS IS THE CASE THAT
     * FOUND THE DEFECT EVERY OTHER CASE IN THIS FILE WAS BLIND TO.
     *
     * Every other narrowing case here hands `page()` a query array it built itself, which is a
     * field set NO browser produces: it names the keys the case is about and nothing else. A real
     * submission sends EVERY field of the form, and the panel carries a hidden `max_price` on every
     * submission. MEASURED: that alone emptied the catalogue, because the handler's lower bound was
     * `null` whenever the request named no minimum and `price >= NULL` rejects every row. The panel
     * this lane made submittable therefore answered an EMPTY grid for every no-script shopper, and
     * fifteen green cases in this file could not see it.
     *
     * So the field set is READ OFF THE RENDERED FORM rather than written here. A field added to the
     * panel later is submitted by this case without anybody remembering to add it, which is the
     * only version of this oracle that cannot go stale.
     */
    #[Test]
    public function test_submitting_the_panel_as_a_browser_would_still_lists_the_products(): void
    {
        $fields = $this->panelFields($this->storeA);

        $this->assertArrayHasKey('max_price', $fields, 'premise: the panel no longer submits a '
            . 'price bound, so this case is not measuring what it was written for');
        $this->assertArrayHasKey('min_price', $fields);
        $this->assertArrayHasKey('filter_product', $fields, 'premise: the sort select has left the '
            . 'form, so a browser-equivalent submission no longer carries it');

        $grid = $this->grid($this->storeA, $fields);

        foreach (['Brass lamp', 'Wool rug', 'Southern lamp'] as $name) {
            $this->assertStringContainsString($name, $grid, 'submitting the panel with nothing '
                . 'touched dropped "' . $name . '" — the fields the form sends are not the fields '
                . 'the handler can read');
        }

        // AND WITH ONE BOX TICKED IT STILL NARROWS, so the case above cannot pass merely because
        // the handler ignores the whole field set.
        $narrowed = $this->grid($this->storeA, $fields + ['categories' => [$this->lamps->id]]);

        $this->assertStringContainsString('Brass lamp', $narrowed);
        $this->assertStringNotContainsString('Wool rug', $narrowed);
    }

    /**
     * A URL THAT NAMES ONLY A MAXIMUM STILL LISTS PRODUCTS — THE HANDLER'S OWN HALF OF THE REPAIR.
     *
     * The panel now submits both bounds, which fixes the submission path and HIDES the defect: with
     * `min_price=0` always present the handler's fallback is never reached. But a url naming only a
     * maximum is a perfectly ordinary request -- a bookmark, a shared link, the `?max_price=40` the
     * price-slider cases above drive -- and before this change it answered an EMPTY catalogue,
     * because `whereBetween('price', [null, 70])` rejects every row. Two sufficient halves, so each
     * one needs its own case or a mutation to either reads as covered by the other.
     */
    #[Test]
    public function test_a_url_that_names_only_a_maximum_still_lists_products(): void
    {
        $grid = $this->grid($this->storeA, ['max_price' => 70]);

        $this->assertStringContainsString('Brass lamp', $grid,
            'a url naming only a maximum emptied the catalogue');

        // AND THE BOUND IS REALLY APPLIED, so the line above cannot pass because the predicate was
        // dropped altogether. Every product in this fixture is priced 70.
        $this->assertStringNotContainsString('Brass lamp', $this->grid($this->storeA, ['max_price' => 50]),
            'a maximum below every product in the catalogue listed products anyway');
    }

    /**
     * EVERY FIELD THE RENDERED FILTER FORM WOULD SUBMIT WITH NOTHING TOUCHED.
     *
     * Unchecked boxes are omitted, as a browser omits them; a `<select>` contributes its selected
     * option, or its first, as a browser does. Fields that join the form by the HTML5 `form`
     * attribute are included wherever they sit in the document — the sort select is one, and a
     * query built by hand would always have missed it.
     *
     * @return array<string, string>
     */
    private function panelFields(Store $store): array
    {
        $xpath = $this->document($this->page($store));
        $form = $xpath->query('//form[@id="ss-catalogue-filter-form"]')->item(0);

        $this->assertNotNull($form, 'premise: the page renders no filter form at all');

        $out = [];

        $nodes = array_merge(
            iterator_to_array($xpath->query('.//input[@name] | .//select[@name]', $form)),
            iterator_to_array($xpath->query('//*[@form="ss-catalogue-filter-form"][@name]'))
        );

        foreach ($nodes as $node) {
            $name = $node->getAttribute('name');

            if ($name === '' || str_ends_with($name, '[]')) {
                /* An array field is a checkbox group here; unticked, a browser sends nothing. */
                continue;
            }

            if ($node->nodeName === 'select') {
                $options = $xpath->query('.//option', $node);
                $chosen = null;

                foreach ($options as $option) {
                    if ($option->hasAttribute('selected')) {
                        $chosen = $option;
                        break;
                    }
                }

                $chosen = $chosen ?: $options->item(0);

                if ($chosen !== null) {
                    $out[$name] = $chosen->hasAttribute('value')
                        ? $chosen->getAttribute('value')
                        : trim($chosen->textContent);
                }

                continue;
            }

            $type = strtolower($node->getAttribute('type'));

            if (in_array($type, ['checkbox', 'radio'], true) && ! $node->hasAttribute('checked')) {
                continue;
            }

            if ($type === 'submit' || $type === 'button') {
                continue;
            }

            $out[$name] = $node->getAttribute('value');
        }

        return $out;
    }
}
