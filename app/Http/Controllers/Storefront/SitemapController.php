<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Support\Storefront\StorefrontSeo;
use Illuminate\Http\Response;

/**
 * ONE STORE'S XML SITEMAP.  GAP-117 / P03-MP-01 — the "الفهرسة" (indexing) half of the
 * owner-approved Phase 03 bullet at `master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md:222`.
 *
 * MEASURED BEFORE THIS FILE: `grep -rni sitemap routes/ app/Http/Controllers/` returned nothing.
 * There was no sitemap of any kind, for any store or for the platform site.
 *
 * -------------------------------------------------------------------------------------------------
 * IT IS PER STORE, AND THAT IS NOT A STYLE CHOICE. The storefront is multi-tenant by PATH PREFIX
 * (`/{storeSlug}/...`) on one host. A single host-root `/sitemap.xml` would have to enumerate every
 * tenant's catalogue in one document — a cross-tenant disclosure (any merchant reading the full
 * product list of every other) and unbounded in size. So each store publishes only its own URLs.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TENANCY CONTROL IS THE TWO EXPLICIT `store_id` PREDICATES, AND NOTHING ELSE.
 *
 * CLAUDE.md: `Product` and `Category` carry `StoreScope` but are NOT in `config/tenancy.php`'s
 * `scoped_models`, so `StoreScope::isActiveFor()` short-circuits and the scope adds NO predicate
 * for ANY principal — while `getGlobalScopes()` still answers `[StoreScope]` for both, which is why
 * checking that asks the wrong question. `Product::where('status', 1)->get()` here would have
 * published every tenant's catalogue under every tenant's slug. `StorefrontSitemapTest::
 * test_the_sitemap_never_lists_another_stores_products` is the case that reddens if either
 * predicate is removed.
 *
 * The store itself comes from the ROUTE parameter, never from `getCurrentStore()` or `auth()`,
 * which read the DEFAULT (`web`) guard and answer for a merchant's OWN store on any storefront
 * request that merchant makes — including requests to other merchants' storefronts.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS NOT HERE, each named rather than left to be discovered:
 *
 *  - **No sitemap INDEX.** The sitemaps protocol caps one document at 50,000 URLs; a catalogue
 *    past that needs an index document and paged children. The cap is enforced
 *    (`StorefrontSeo::SITEMAP_MAX_URLS`) and the overflow is simply not listed, which is the safe
 *    truncation — a document over the limit is rejected whole.
 *  - **No `Sitemap:` line in `public/robots.txt`,** so these are discoverable by submission to
 *    Search Console rather than automatically. That file is at the HOST root and shared with the
 *    platform's own website, so its contents are a platform-operator decision.
 *  - **No `<changefreq>` or `<priority>`.** Both are ignored by Google and inventing values for
 *    them would be noise presented as information.
 *  - **No custom pages (`page.custom`) or articles (`page.article`), AND THE REASON THIS GAVE WAS
 *    FALSE.** It said both "live in vendored module tables that do not load in any test run".
 *    They do not: `App\Models\Page` and `App\Models\Blog` are HOST models, both imported by
 *    `HomeController`, and `article_page` already reads `Blog` with an explicit `store_id`
 *    predicate at `HomeController:1235`. Both are fully reachable under the suite. Corrected after
 *    an independent review, because a stated-and-wrong blocker is worse than none: the next reader
 *    would have removed it and added `Page` to the sitemap.
 *
 *    The real position, per model:
 *      `page.article` — a straightforward addition. Nothing blocks it but the work.
 *      `page.custom`  — was blocked on a LIVE CROSS-TENANT LEAK, not on module loading.
 *                       `HomeController::customPage()` read `Page` with no `store_id` predicate,
 *                       so any store's page rendered under any slug, and `Page` carries no scope
 *                       and is absent from `scoped_models`. Listing it would have turned an
 *                       obscure URL into a document the platform publishes for every store. The
 *                       predicate is now in place (see that handler); enumerating it here is still
 *                       unbuilt, and is now only work.
 */
final class SitemapController extends Controller
{
    /**
     * The store's own content pages. A subset of `StorefrontSeo::INDEXABLE_ROUTES`: exactly the
     * indexable routes that need no parameter beyond the slug, so they can be listed without
     * enumerating anything. The parameterised ones (`page.product`, `collections.all`,
     * `brands.all`) are expanded from the store's own rows below; `page.custom` and `page.article`
     * are module-backed and are the documented omission above.
     *
     * @var array<int,string>
     */
    private const PAGE_ROUTES = [
        'landing_page',
        'page.product-list',
        'collections',
        'page.about',
        'page.faq',
        'page.blog',
        'page.contact_us',
        'privacy_page',
    ];

    public function show(string $storeSlug): Response
    {
        /*
         * `is_active` IS PART OF THE LOOKUP, not a later check. A deactivated store keeps serving
         * its whole storefront at HTTP 200 — measured: `App\Http\Middleware\ActiveTheme` filters
         * on `is_active` but its `abort('403', 'The store is not active.')` is commented out, and
         * `ViewServiceProvider`'s composer resolves the store with no `is_active` predicate at all.
         * `StorefrontSeo` answers `noindex` for such a store, so publishing a sitemap for it would
         * contradict every page it lists.
         */
        $store = Store::where('slug', $storeSlug)->where('is_active', 1)->first();

        if (! $store) {
            abort(404);
        }

        $entries = [];

        foreach (self::PAGE_ROUTES as $name) {
            $entries[] = ['loc' => route($name, $store->slug), 'lastmod' => null];
        }

        $remaining = StorefrontSeo::SITEMAP_MAX_URLS - count($entries);

        foreach ($this->categoriesOf($store, $remaining) as $category) {
            $entries[] = [
                'loc' => route('collections.all', [$store->slug, $category->slug]),
                'lastmod' => $category->updated_at?->toAtomString(),
            ];
        }

        $remaining = StorefrontSeo::SITEMAP_MAX_URLS - count($entries);

        foreach ($this->productsOf($store, $remaining) as $product) {
            $entries[] = [
                'loc' => route('page.product', [$store->slug, $product->slug]),
                'lastmod' => $product->updated_at?->toAtomString(),
            ];
        }

        $remaining = StorefrontSeo::SITEMAP_MAX_URLS - count($entries);

        foreach ($this->articlesOf($store, $remaining) as $article) {
            $entries[] = [
                'loc' => route('page.article', [$store->slug, $article->slug]),
                'lastmod' => $article->updated_at?->toAtomString(),
            ];
        }

        $remaining = StorefrontSeo::SITEMAP_MAX_URLS - count($entries);

        foreach ($this->customPagesOf($store, $remaining) as $page) {
            $entries[] = [
                'loc' => route('page.custom', [$store->slug, $page->page_slug]),
                'lastmod' => $page->updated_at?->toAtomString(),
            ];
        }

        return response($this->toXml($entries, $store), 200)
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    /**
     * This store's listable categories.
     *
     * `where('store_id', …)` is the tenant predicate — see the class docblock. `status = 1` matches
     * what the storefront itself lists (`HomeController::product_page` builds `$MainCategoryList`
     * with `Category::where('status', 1)->where('store_id', $store_id)`), so the sitemap cannot
     * advertise a collection the store does not show. A row with no slug has no URL, and listing
     * one would publish a link to nothing.
     *
     * @return \Illuminate\Support\Collection<int,Category>
     */
    private function categoriesOf(Store $store, int $limit)
    {
        if ($limit <= 0) {
            return collect();
        }

        /*
         * `disableCache()` — KEEP A WHOLE CATALOGUE OUT OF THE SHARED DATABASE CACHE.
         *
         * Added after an independent review. `Category` is `Cachable`, model caching is enabled, and the
         * default store is `database` in production — which is NOT taggable, so the flush that
         * laravel-model-caching performs after ANY model save is a `Cache::flush()` over the whole
         * store. `config/laravel-model-caching.php` records the measured consequence in its own
         * header: one `Setting::updateOrCreate()` erased four of four seeded payment keys.
         *
         * So without this, every anonymous sitemap fetch serialises up to the cap's worth of rows
         * into a single `cache` row that the next product or setting write throws away — a read
         * amplifier turned into a write amplifier against a table this repository has already
         * measured as fragile. The document is cheap to rebuild and nothing else wants this blob.
         */
        return Category::query()
            ->disableCache()
            ->where('store_id', $store->id)
            ->where('status', 1)
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'slug', 'updated_at']);
    }

    /**
     * This store's listable products.
     *
     * `status = 1` is the column the product editor writes and the storefront filters on
     * (`0 => Inactive, 1 => Active`, per the table's own comment), so a merchant who deactivates a
     * product removes it from the next crawl.
     *
     * `whereNull('product_type')` MATCHES THE STOREFRONT EXACTLY, and leaving it out was a real
     * gap in the first draft of this handler — found by working the change through
     * `.claude/agents/tenant-authz-reviewer.md`. EVERY host storefront product listing carries
     * `->where('product_type', null)`: `HomeController` lines 1172, 1251, 1294, 1332 and 1459. The
     * non-null values are module-owned product kinds — `'auction'` and `'digital'` are the two the
     * host names (`ModuleResourceOwnershipGuard:128,253`) — which have their own surfaces and are
     * absent from the shop's own list. `product_detail` has no such predicate, so they ARE
     * reachable by direct URL; a sitemap that listed them would therefore advertise products the
     * shop itself does not show. A sitemap must claim exactly what the shop claims.
     *
     * A KNOWN PRE-EXISTING ODDITY INHERITED ON PURPOSE, not fixed here: the ImportExport module
     * writes `'product_type' => $row['product_type'] ?? ''` (`ProductsImportData:148`) — the empty
     * STRING, not null — and `where('product_type', null)` compiles to `is null`, which `''` does
     * not satisfy. So an ordinary product imported without a declared type is invisible on the
     * storefront's own product list today, and is therefore absent from this sitemap too.
     * Consistent with the shop, and both are wrong; recorded rather than silently diverged from.
     *
     * @return \Illuminate\Support\Collection<int,Product>
     */
    private function productsOf(Store $store, int $limit)
    {
        if ($limit <= 0) {
            return collect();
        }

        return Product::query()
            ->disableCache()
            ->where('store_id', $store->id)
            ->whereNull('product_type')
            ->where('status', 1)
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'slug', 'updated_at']);
    }

    /**
     * This store's articles.  P03-MP-01 — the addition this class's own header called "only work".
     *
     * `Blog` IS A HOST MODEL (`app/Models/Blog.php`), imported by `HomeController`, and
     * `article_page()` already reads it with an explicit `store_id` predicate. The header's earlier
     * claim that it "lives in a vendored module table that does not load in any test run" was
     * retracted in the same header as false; nothing blocked this but the work.
     *
     * `where('store_id', …)` IS THE WHOLE TENANCY CONTROL. `Blog` carries no global scope and is
     * absent from `config/tenancy.php`'s `scoped_models` — the same position as `Product` and
     * `Category` — so an unscoped enumeration here would publish every tenant's articles under
     * every tenant's slug, in an anonymous public document. There is no `status` column on
     * `blogs`, so every row the store owns is content the shop shows (`article_page()` applies no
     * further predicate either): the sitemap claims exactly what the shop claims.
     *
     * `disableCache()` for the reason `categoriesOf()` records: `Blog` is `Cachable`, the
     * production cache store is not taggable, and serialising up to the cap's worth of rows into
     * one `cache` row that the next write throws away turns a read amplifier into a write
     * amplifier.
     *
     * @return \Illuminate\Support\Collection<int,\App\Models\Blog>
     */
    private function articlesOf(Store $store, int $limit)
    {
        if ($limit <= 0) {
            return collect();
        }

        return \App\Models\Blog::query()
            ->disableCache()
            ->where('store_id', $store->id)
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'slug', 'updated_at']);
    }

    /**
     * This store's published custom pages.  P03-MP-01.
     *
     * THE HEADER'S REASON FOR OMITTING THESE WAS A LIVE LEAK, AND IT IS CLOSED.
     * `HomeController::customPage()` read `Page` with **no `store_id` predicate**, so any store's
     * page rendered under any slug; listing them here would have turned an obscure URL into a
     * document the platform publishes for every store. That handler now carries the predicate
     * (`->where('store_id', …)->where('page_status', 1)`), so enumerating it is only work — and
     * this method mirrors both halves of that handler's own predicate.
     *
     * `page_status = 1` is not decoration: `customPage()` answers only for a published page, so a
     * draft listed here would be a published link to a page the handler refuses. `Page` carries no
     * scope either, so again the explicit `store_id` is the only control there is.
     *
     * @return \Illuminate\Support\Collection<int,\App\Models\Page>
     */
    private function customPagesOf(Store $store, int $limit)
    {
        if ($limit <= 0) {
            return collect();
        }

        return \App\Models\Page::query()
            ->disableCache()
            ->where('store_id', $store->id)
            ->where('page_status', 1)
            ->whereNotNull('page_slug')
            ->where('page_slug', '!=', '')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'page_slug', 'updated_at']);
    }

    /**
     * XML, through the one shared writer.
     *
     * THE ESCAPING RULE THAT USED TO LIVE HERE IS NOW `App\Support\Seo\SitemapXml`, verbatim and
     * with its measurement, because the platform sitemap index and the official site's own sitemap
     * needed the same rule and a second copy of it is the hazard CLAUDE.md records twice over (a
     * duplicated figure is only safe if something checks it; the second copy of a brace walk was
     * wrong AND passing). The short version, for a reader who stops here: `route()` percent-encodes
     * `<` and `>` and does NOT encode `&`, and one product slug with an ampersand made the WHOLE
     * document unparseable. The full measurement is in that class.
     *
     * EACH ENTRY NOW CARRIES ITS LANGUAGE VERSIONS.  `P03-MP-01(a)`, the owner's ruling. The
     * `<loc>` values are UNCHANGED — still the bare URLs a crawler may already hold from a
     * submitted sitemap — and the locale appears only in the `xhtml:link` annotations beside them.
     * That ordering is the backward-compatible one: had the `<loc>` moved, a merchant's submitted
     * sitemap would have re-declared its whole catalogue under new addresses, which is the outcome
     * the ruling's "preserve existing shared URLs" forbids.
     *
     * The annotation is how the Arabic set is DISCOVERABLE at all. A page reached as `?lang=ar` goes
     * on emitting the bare internal links it emits today — rewriting them is precisely the moving of
     * published links the ruling refuses — so a crawler reaches the Arabic versions through these
     * annotations and through each page's own `<head>`, and through nothing else.
     *
     * @param array<int,array{loc:string,lastmod:?string}> $entries
     */
    private function toXml(array $entries, Store $store): string
    {
        $default = \App\Support\Seo\PublicLocales::effectiveDefault($store->default_language);

        return \App\Support\Seo\SitemapXml::urlset(array_map(
            static fn (array $entry) => [
                'loc' => $entry['loc'],
                'lastmod' => $entry['lastmod'],
                'alternates' => \App\Support\Seo\PublicLocales::alternates($entry['loc'], $default),
            ],
            $entries
        ));
    }
}
