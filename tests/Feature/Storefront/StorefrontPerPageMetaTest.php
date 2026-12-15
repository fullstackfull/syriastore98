<?php

namespace Tests\Feature\Storefront;

use App\Models\Blog;
use App\Models\BlogCategory;
use App\Models\Category;
use App\Models\Page;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P03-MP-01` — PER-PAGE TITLES, DESCRIPTIONS AND SHARE CARDS. THE LAST UNBUILT LIMB.
 * =================================================================================================
 *
 * WHAT WAS MISSING, MEASURED BEFORE THIS CHANGE. `GAP-117` built the canonical URL, the robots
 * directive, `Organization` and `Product` JSON-LD and the sitemaps; `GAP-118` / `P03-MP-02` wired
 * the merchant's STORE-WIDE SEO meta into the `<head>`. Neither built the PER-PAGE half, and the
 * plan bullet's first word is SEO:
 *
 *   * `<title>` is `@ yield('page-title')` in all four copies of `front_end/layouts/app.blade.php`,
 *     and every storefront view sets a static generic string for it. Measured: the detail page of
 *     EVERY product of EVERY store titled itself `Products`; the product list the same; the home
 *     page `Home Page`; the blog `Blog Page`; collections `Collections Page`. The store's own name
 *     appeared in no `<title>` anywhere, so a search result for a shop was indistinguishable from
 *     a search result for any other shop on the platform.
 *   * `og:url` and `twitter:url` were `route('landing_page', $slug)` — the store HOME — on every
 *     page. Sharing a product link therefore published the shop's front door instead of the
 *     product, which is a share that goes to the wrong place rather than a markup nicety.
 *   * `og:type` was the literal `website` on a product page.
 *   * `<meta name="description">` was the store's single configured description on every page of
 *     the catalogue — the duplicate-description case, and the product's own text reached nothing.
 *   * `pages.page_meta_title`, `page_meta_description` and `page_meta_keywords` ARE COLLECTED from
 *     the merchant (`resources/views/page/create.blade.php` labels them Meta Title / Meta
 *     Description / Meta Keywords, `PageController::store()` and `::update()` write all three) and
 *     were read back by NOTHING — `GAP-118`'s defect shape exactly, one level down. A merchant
 *     filled in three SEO fields per CMS page and the page emitted the store-wide values.
 *
 * -------------------------------------------------------------------------------------------------
 * THE RULE THIS FILE ASSERTS, and it is deliberately narrow. The store's configured meta stays the
 * DEFAULT for every page — `P03-MP-02` asserts that on twelve pages and none of it moves. A page
 * that has its own SUBJECT (a product, a blog article, a merchant-written CMS page) carries that
 * subject's own title, description and share image instead. The `<title>` ELEMENT becomes
 * per-page everywhere, because a generic one is per-page information that was simply absent.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY. `Product` carries `StoreScope` and is ABSENT from `config/tenancy.php`'s
 * `scoped_models`, so the scope adds NO predicate for any principal; `Page` and `Blog` have no
 * scope at all. A subject resolved by slug alone would publish store A's product name, price-free
 * description and image inside store B's `<head>` the moment two stores shared a slug — and a
 * crawler would then republish it. Both shared-slug cases are driven here with slugs that really
 * are shared, and `page.custom` is the handler whose missing `store_id` predicate was a measured
 * cross-tenant leak (`HomeController::customPage()`'s own header records it).
 */
class StorefrontPerPageMetaTest extends TestCase
{
    use RefreshDatabase;

    private const A_KEYWORD = 'Aleppo Soap House — authentic laurel soap';

    private const A_DESC = 'The store-wide description that every page used to carry.';

    private User $merchantA;

    private Store $storeA;

    private User $merchantB;

    private Store $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        // APP_DEBUG OFF. CLAUDE.md: with it on the debug bar injects its own markup, and a
        // measurement of the <head> is then a measurement of the bar as well as the product.
        config(['app.debug' => false]);

        [$this->merchantA, $this->storeA] = $this->makeTenant('Aleppo Soap House', 'pm-store-a', 'en');
        [$this->merchantB, $this->storeB] = $this->makeTenant('Damascene Brocade', 'pm-store-b', 'en');

        Setting::putForStore('metakeyword', self::A_KEYWORD, $this->storeA->id, $this->merchantA->id);
        Setting::putForStore('metadesc', self::A_DESC, $this->storeA->id, $this->merchantA->id);
    }

    /** @return array{0: User, 1: Store} */
    private function makeTenant(string $name, string $slug, string $language): array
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
            'name' => $name,
            'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug,
            'theme_id' => 'stylique',
            'created_by' => $merchant->id,
            'is_active' => 1,
            'default_language' => $language,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant, $store];
    }

    private function product(Store $store, User $merchant, array $overrides = []): Product
    {
        $category = Category::forceCreate([
            'name' => 'Soap ' . $store->slug,
            'slug' => 'soap-' . $store->slug,
            'store_id' => $store->id,
            'status' => 1,
        ]);

        return Product::forceCreate(array_merge([
            'name' => 'Laurel Soap Bar',
            'slug' => 'laurel-soap-bar',
            'description' => 'Cold-pressed laurel and olive oil soap, cured for nine months in Aleppo.',
            'price' => 120.00,
            'sale_price' => 90.00,
            'product_stock' => 7,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'category_id' => $category->id,
            'average_rating' => 4,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ], $overrides));
    }

    private function cmsPage(Store $store, array $overrides = []): Page
    {
        return Page::forceCreate(array_merge([
            'page_name' => 'Shipping and returns',
            'page_slug' => 'shipping',
            'page_content' => '<p>We ship within three working days.</p>',
            'page_meta_title' => 'Shipping and returns policy',
            'page_meta_description' => 'How long delivery takes and how to return an order.',
            'page_meta_keywords' => 'shipping,returns',
            'page_status' => 1,
            'store_id' => $store->id,
        ], $overrides));
    }

    private function article(Store $store, array $overrides = []): Blog
    {
        $category = BlogCategory::forceCreate([
            'name' => 'Craft ' . $store->slug,
            'store_id' => $store->id,
            'status' => 1,
        ]);

        return Blog::forceCreate(array_merge([
            'title' => 'How laurel soap is cured',
            'slug' => 'how-laurel-soap-is-cured',
            'short_description' => 'Nine months on cedar racks, turned by hand every fortnight.',
            'content' => '<p>Long form.</p>',
            'category_id' => $category->id,
            'store_id' => $store->id,
        ], $overrides));
    }

    // ---------------------------------------------------------------------------------------------
    // the oracles — the DOM, never a substring. The question is what a crawler PARSES.
    // ---------------------------------------------------------------------------------------------

    private function document(string $html): \DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($dom);
    }

    /** The document's own `<title>`. The FIRST one, which is the one a crawler reads. */
    private function titleOf(string $html): ?string
    {
        foreach ($this->document($html)->query('//title') as $element) {
            return trim($element->textContent);
        }

        return null;
    }

    /** @return array<string,string> every `name=`/`property=` meta on the page, by key */
    private function metaOf(string $html): array
    {
        $out = [];

        foreach ($this->document($html)->query('//meta') as $element) {
            $key = $element->getAttribute('name') !== ''
                ? $element->getAttribute('name')
                : $element->getAttribute('property');

            if ($key !== '') {
                $out[$key] = trim($element->getAttribute('content'));
            }
        }

        return $out;
    }

    private function htmlOf(Store $store, string $path): string
    {
        $response = $this->get('/' . $store->slug . '/' . $path);

        // LIVENESS, both directions: a 404 and a 500 both satisfy "the other store's name is
        // absent", so neither may stand in for the claim.
        $this->assertSame(200, $response->getStatusCode(), sprintf(
            'GET /%s/%s answered %d, so nothing read from it is a reading of that page.',
            $store->slug, $path, $response->getStatusCode()
        ));

        return $response->getContent();
    }

    // ---------------------------------------------------------------------------------------------
    // the premise — what the four layouts and the collecting forms really do
    // ---------------------------------------------------------------------------------------------

    /**
     * DERIVED FROM THE GLOB, NOT TYPED OUT. A fifth theme would ship its own copy of this layout
     * and the theme's own wins at runtime, so a hand-written list of four is a list that goes
     * stale silently -- the exact failure mode a per-theme census exists to prevent. The SET
     * itself is ratcheted once, by `StorefrontSeoMetaCallSitesTest`; restating it here would be a
     * second copy of a figure, which this project records as only ever safe when something checks
     * it.
     *
     * @return array<string,array{0:string}>
     */
    public static function layouts(): array
    {
        $cases = [];

        // `dirname(__DIR__, 3)` and not `base_path()`: a data provider runs BEFORE the
        // application boots, so the container has no `basePath()` and the helper throws.
        $root = dirname(__DIR__, 3);

        foreach (glob($root . '/themes/*/views/front_end/layouts/app.blade.php') ?: [] as $path) {
            $relative = str_replace($root . '/', '', $path);
            $cases[basename(dirname($path, 4))] = [$relative];
        }

        // The `resources/views` fallback is reached by NO store (an uninstalled theme name answers
        // 503 before the composer runs), so no HTTP test can cover it and this is its only cover.
        $cases['fallback'] = ['resources/views/front_end/layouts/app.blade.php'];

        return $cases;
    }

    /**
     * ALL FOUR COPIES OR NONE. CLAUDE.md: the theme's own copy wins via `Theme::set()` ->
     * `prependLocation()`, so a layout-level storefront change made in fewer than four places
     * silently does nothing for the other themes — and the `resources/views` fallback is reached
     * by no store, so no HTTP test can cover it.
     */
    #[Test]
    #[DataProvider('layouts')]
    public function the_title_element_of_every_layout_copy_is_per_page(string $path): void
    {
        $source = (string) file_get_contents(base_path($path));

        $this->assertStringContainsString('storefrontPageTitle(', $source,
            "{$path} still yields its page-title straight into <title>. Every storefront view "
            . 'sets a static generic string there, so that copy titles every product of every '
            . 'store identically and names the store in no title at all.');

        $this->assertSame(1, preg_match_all('/<title>/', $source),
            "{$path} must hold exactly one <title> element: a crawler reads the first one.");
    }

    #[Test]
    public function the_merchant_really_is_asked_for_a_per_page_meta_title_and_description(): void
    {
        foreach (['page/create.blade.php', 'page/edit.blade.php'] as $view) {
            $source = (string) file_get_contents(base_path('resources/views/' . $view));

            foreach (['page_meta_title', 'page_meta_description'] as $field) {
                $this->assertStringContainsString($field, $source,
                    "resources/views/{$view} no longer collects {$field}, so there is no "
                    . 'merchant-written value for the storefront to read back.');
            }
        }
    }

    // ---------------------------------------------------------------------------------------------
    // a product page is about the product
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function a_product_page_titles_itself_with_the_product_and_the_store(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);
        $title = $this->titleOf($this->htmlOf($this->storeA, 'product/' . $product->slug));

        $this->assertNotNull($title);
        $this->assertStringContainsString('Laurel Soap Bar', (string) $title,
            'the product detail page must name the product in its own <title>');
        $this->assertStringContainsString('Aleppo Soap House', (string) $title,
            'and the store, so one shop\'s result is distinguishable from another\'s');
        $this->assertNotSame('Products', $title,
            'the measured pre-change value: every product of every store titled itself Products');
    }

    #[Test]
    public function a_product_pages_description_describes_the_product(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);
        $meta = $this->metaOf($this->htmlOf($this->storeA, 'product/' . $product->slug));

        $this->assertStringContainsString('Cold-pressed laurel', $meta['description'] ?? '',
            'the product\'s own text must reach its own description tag');
        $this->assertNotSame(self::A_DESC, $meta['description'] ?? null,
            'the store-wide description on every product page is the duplicate-description case');

        $this->assertStringContainsString('Cold-pressed laurel', $meta['og:description'] ?? '');
        $this->assertStringContainsString('Cold-pressed laurel', $meta['twitter:description'] ?? '');
    }

    #[Test]
    public function a_product_page_advertises_its_own_url_and_not_the_store_home(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);
        $meta = $this->metaOf($this->htmlOf($this->storeA, 'product/' . $product->slug));

        $expected = route('page.product', [
            'storeSlug' => $this->storeA->slug,
            'product_slug' => $product->slug,
        ]);

        $this->assertSame($expected, $meta['og:url'] ?? null,
            'og:url was route(landing_page, slug) on every page, so sharing a product published '
            . 'the shop front door instead of the product');
        $this->assertSame($expected, $meta['twitter:url'] ?? null);
        $this->assertNotSame(route('landing_page', $this->storeA->slug), $meta['og:url'] ?? null);
    }

    #[Test]
    public function a_product_page_is_an_open_graph_product(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);
        $meta = $this->metaOf($this->htmlOf($this->storeA, 'product/' . $product->slug));

        $this->assertSame('product', $meta['og:type'] ?? null,
            'og:type was the literal `website` on a product page');
    }

    #[Test]
    public function a_product_page_offers_its_own_title_to_the_share_card(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);
        $meta = $this->metaOf($this->htmlOf($this->storeA, 'product/' . $product->slug));

        $this->assertStringContainsString('Laurel Soap Bar', $meta['og:title'] ?? '');
        $this->assertStringContainsString('Laurel Soap Bar', $meta['twitter:title'] ?? '');
        $this->assertStringContainsString('Laurel Soap Bar', $meta['title'] ?? '');
    }

    // ---------------------------------------------------------------------------------------------
    // a CMS page is about what its merchant wrote — the collected-and-never-read fields
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function the_merchants_own_meta_title_and_description_for_a_cms_page_reach_that_page(): void
    {
        $page = $this->cmsPage($this->storeA);
        $html = $this->htmlOf($this->storeA, 'page/' . $page->page_slug);
        $meta = $this->metaOf($html);

        $this->assertStringContainsString('Shipping and returns policy', (string) $this->titleOf($html),
            'pages.page_meta_title is collected from the merchant and was read back by nothing');
        $this->assertSame('How long delivery takes and how to return an order.', $meta['description'] ?? null,
            'pages.page_meta_description is collected from the merchant and was read back by nothing');
        $this->assertSame('shipping,returns', $meta['keywords'] ?? null,
            'pages.page_meta_keywords likewise');
    }

    #[Test]
    public function a_cms_page_with_no_meta_title_falls_back_to_its_own_name(): void
    {
        $page = $this->cmsPage($this->storeA, [
            'page_meta_title' => null,
            'page_meta_description' => null,
            'page_meta_keywords' => null,
        ]);
        $html = $this->htmlOf($this->storeA, 'page/' . $page->page_slug);

        $this->assertStringContainsString('Shipping and returns', (string) $this->titleOf($html),
            'a merchant who wrote no meta title still gets the page\'s own name, not a generic one');
        $this->assertSame(self::A_DESC, $this->metaOf($html)['description'] ?? null,
            'and the store-wide description, which is the existing behaviour and must not move');
    }

    // ---------------------------------------------------------------------------------------------
    // an article is about the article
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function a_blog_article_titles_itself_with_the_article(): void
    {
        $article = $this->article($this->storeA);
        $html = $this->htmlOf($this->storeA, 'article/' . $article->slug);
        $meta = $this->metaOf($html);

        $this->assertStringContainsString('How laurel soap is cured', (string) $this->titleOf($html));
        $this->assertSame('article', $meta['og:type'] ?? null);
        $this->assertStringContainsString('Nine months on cedar racks', $meta['description'] ?? '');
        $this->assertSame(
            route('page.article', ['storeSlug' => $this->storeA->slug, 'slug' => $article->slug]),
            $meta['og:url'] ?? null
        );
    }

    /** `Blog` has no global scope at all, so the predicate in `articleSubject()` is the only one. */
    #[Test]
    public function a_shared_article_slug_never_titles_one_stores_page_with_the_others_article(): void
    {
        $this->article($this->storeA);
        $this->article($this->storeB, ['title' => 'Weaving brocade on a drawloom']);

        $aHtml = $this->htmlOf($this->storeA, 'article/how-laurel-soap-is-cured');
        $bHtml = $this->htmlOf($this->storeB, 'article/how-laurel-soap-is-cured');

        $this->assertStringContainsString('How laurel soap is cured', (string) $this->titleOf($aHtml));
        $this->assertStringContainsString('Weaving brocade on a drawloom', (string) $this->titleOf($bHtml));
    }

    // ---------------------------------------------------------------------------------------------
    // TENANCY — a shared slug must never publish the other store's subject
    // ---------------------------------------------------------------------------------------------

    /**
     * BOTH DIRECTIONS, AND THE FIRST DRAFT OF THIS TEST PASSED AGAINST A MUTANT WITH NO
     * `store_id` PREDICATE AT ALL.
     *
     * It drove store A only, and created store A's product FIRST, so `->first()` with no tenant
     * predicate returned store A's row by insertion order and the assertion was satisfied by an
     * accident of row order. CLAUDE.md records this class of false reading; the fix is to assert
     * from BOTH stores over one shared slug, so whichever row `first()` happens to return, one of
     * the two pages is wrong.
     */
    #[Test]
    public function a_shared_product_slug_never_titles_one_stores_page_with_the_others_product(): void
    {
        $this->product($this->storeA, $this->merchantA, ['name' => 'Laurel Soap Bar']);
        $this->product($this->storeB, $this->merchantB, ['name' => 'Brocade Table Runner']);

        $aTitle = (string) $this->titleOf($aHtml = $this->htmlOf($this->storeA, 'product/laurel-soap-bar'));
        $bTitle = (string) $this->titleOf($bHtml = $this->htmlOf($this->storeB, 'product/laurel-soap-bar'));

        $this->assertStringContainsString('Laurel Soap Bar', $aTitle);
        $this->assertStringNotContainsString('Brocade Table Runner', $aHtml,
            'the slug is shared between the two stores; a subject resolved by slug alone would '
            . 'publish store B\'s product name inside store A\'s head');

        $this->assertStringContainsString('Brocade Table Runner', $bTitle,
            'and the mirror case, which is the one an insertion-order accident fails');
        $this->assertStringNotContainsString('Laurel Soap Bar', $bHtml);
    }

    #[Test]
    public function a_shared_cms_page_slug_never_leaks_the_other_stores_meta(): void
    {
        $this->cmsPage($this->storeA, [
            'page_meta_title' => 'Aleppo shipping policy',
            'page_meta_description' => 'Store A only.',
        ]);
        $this->cmsPage($this->storeB, [
            'page_meta_title' => 'Damascene shipping policy',
            'page_meta_description' => 'Store B only.',
        ]);

        // BOTH DIRECTIONS over one shared slug, for the reason the product case records: driving
        // only the store whose row was inserted first is satisfied by row order, not by a
        // predicate. `customPage()`'s own header records that the missing `store_id` clause on
        // this exact table was a live cross-tenant leak, and a page slug is merchant-chosen free
        // text, so two stores both having `shipping` is the ordinary case.
        $aHtml = $this->htmlOf($this->storeA, 'page/shipping');
        $bHtml = $this->htmlOf($this->storeB, 'page/shipping');

        $this->assertStringContainsString('Aleppo shipping policy', (string) $this->titleOf($aHtml));
        $this->assertStringNotContainsString('Damascene shipping policy', $aHtml);
        $this->assertStringNotContainsString('Store B only.', $aHtml);

        $this->assertStringContainsString('Damascene shipping policy', (string) $this->titleOf($bHtml));
        $this->assertStringNotContainsString('Aleppo shipping policy', $bHtml);
        $this->assertStringNotContainsString('Store A only.', $bHtml);
    }

    #[Test]
    public function a_merchant_of_one_store_browsing_another_gets_the_browsed_stores_subject(): void
    {
        // THE GUARD TRAP. `getCurrentStore()` reads the DEFAULT (`web`) guard, so a merchant with
        // a live panel session is a populated principal on every storefront request — other
        // merchants' storefronts included. The subject must come from the ROUTE.
        $this->product($this->storeB, $this->merchantB, ['name' => 'Brocade Table Runner', 'slug' => 'runner']);

        $this->actingAs($this->merchantA, 'web');

        $html = $this->htmlOf($this->storeB, 'product/runner');

        $this->assertStringContainsString('Brocade Table Runner', (string) $this->titleOf($html));
        $this->assertStringContainsString('Damascene Brocade', (string) $this->titleOf($html));
        $this->assertStringNotContainsString('Aleppo Soap House', (string) $this->titleOf($html),
            'the signed-in merchant\'s own store must not name the page they are browsing');
    }

    // ---------------------------------------------------------------------------------------------
    // the generic pages, and everything P03-MP-02 already asserts
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function a_page_with_no_subject_still_names_the_store_in_its_title(): void
    {
        $title = (string) $this->titleOf($this->htmlOf($this->storeA, 'product-list'));

        $this->assertStringContainsString('Aleppo Soap House', $title,
            'a listing page has no subject of its own, but it is still THIS shop\'s listing');
        $this->assertNotSame('', trim($title));
    }

    #[Test]
    public function the_home_page_still_carries_the_stores_own_configured_meta(): void
    {
        // P03-MP-02 REGRESSION GUARD. The store's configured meta stays the default for every
        // page; this change only adds a subject where a page has one, and home has none.
        $meta = $this->metaOf($this->htmlOf($this->storeA, 'home'));

        $this->assertSame(self::A_KEYWORD, $meta['title'] ?? null);
        $this->assertSame(self::A_DESC, $meta['description'] ?? null);
        $this->assertSame('website', $meta['og:type'] ?? null);
        $this->assertSame(route('landing_page', $this->storeA->slug), $meta['og:url'] ?? null);
    }

    #[Test]
    public function a_store_that_configured_nothing_still_gets_a_non_empty_title(): void
    {
        [, $bare] = $this->makeTenant('Bare Shop', 'pm-bare', 'en');

        $title = (string) $this->titleOf($this->htmlOf($bare, 'home'));

        $this->assertNotSame('', trim($title), 'an empty <title> is worse than a generic one');
        $this->assertStringContainsString('Bare Shop', $title);
    }

    // ---------------------------------------------------------------------------------------------
    // escaping and Arabic — the subject is merchant-supplied free text
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function a_subject_name_cannot_break_out_of_the_title_or_the_attributes(): void
    {
        $this->product($this->storeA, $this->merchantA, [
            'name' => "Soap</title><script>alert('x')</script>",
            'slug' => 'breakout',
            'description' => "It's a 'quoted' <b>description</b>",
        ]);

        $html = $this->htmlOf($this->storeA, 'product/breakout');

        $this->assertStringNotContainsString('<script>alert', $html,
            'a merchant-written product name reaches the <head>; it must be escaped there');
        $this->assertSame(1, preg_match_all('/<title>/', $html),
            'a product name containing a closing title tag must not open a second one');

        $meta = $this->metaOf($html);
        $this->assertStringContainsString("It's a 'quoted'", $meta['description'] ?? '',
            'an apostrophe must be encoded on output, not dropped from the value');
    }

    #[Test]
    public function an_arabic_subject_renders_as_arabic(): void
    {
        $this->product($this->storeA, $this->merchantA, [
            'name' => 'صابون حلب بالغار',
            'slug' => 'ghar-soap',
            'description' => 'صابون مصنوع من زيت الزيتون وزيت الغار.',
        ]);

        $html = $this->htmlOf($this->storeA, 'product/ghar-soap');

        $this->assertStringContainsString('صابون حلب بالغار', $html,
            'Arabic must not be entity-encoded away');
        $this->assertStringContainsString('صابون حلب بالغار', (string) $this->titleOf($html));
    }

    // ---------------------------------------------------------------------------------------------
    // a description is a description, not a wall of HTML
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function a_long_html_description_is_reduced_to_plain_text_of_a_usable_length(): void
    {
        $this->product($this->storeA, $this->merchantA, [
            'slug' => 'verbose',
            'description' => '<p>' . str_repeat('Laurel and olive oil cured slowly. ', 40) . '</p>',
        ]);

        $description = $this->metaOf($this->htmlOf($this->storeA, 'product/verbose'))['description'] ?? '';

        $this->assertStringNotContainsString('<p>', $description, 'markup must be stripped');
        $this->assertLessThanOrEqual(200, mb_strlen($description),
            'a description tag longer than ~200 characters is truncated by every consumer anyway');
        $this->assertStringContainsString('Laurel and olive oil', $description);
    }
}
