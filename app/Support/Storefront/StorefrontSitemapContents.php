<?php

namespace App\Support\Storefront;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Database\Eloquent\Builder;

/**
 * WHAT ONE STORE PUBLISHES TO A SEARCH ENGINE — ONE DEFINITION, TWO READERS.
 * =================================================================================================
 *
 * `P03-MP-01` / `GAP-117`, the engineering remainder that read "no merchant-facing surface".
 *
 * `SitemapController` already held these five predicates, each with the measurement that produced
 * it. A merchant-facing panel that answered "your sitemap publishes 42 URLs" by writing its own
 * `where()` clauses beside them would be a second copy of a figure — the hazard CLAUDE.md records
 * twice over, and the one that has already cost this repository a second brace walk that was wrong
 * AND passing. So the predicates moved HERE and both readers call them:
 *
 *     `SitemapController::show()`              the document a crawler fetches
 *     `StorefrontVisibility::publishedCounts()` the counts the merchant is shown
 *
 * `StorefrontSitemapContentsTest` closes the loop by fetching the real sitemap route and asserting
 * the number of `<url>` elements in it equals what `publishedCounts()` reports, so the panel cannot
 * drift from the document even if somebody changes one predicate.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TENANCY CONTROL IS THE EXPLICIT `store_id` PREDICATE IN EVERY BUILDER, AND NOTHING ELSE.
 *
 * CLAUDE.md: `Product` and `Category` carry `StoreScope` but are absent from
 * `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits and the
 * scope adds NO predicate for any principal — while `getGlobalScopes()` still answers
 * `[StoreScope]` for both, which is why checking that asks the wrong question. `Blog` and `Page`
 * carry no scope at all. So every builder below states its own `store_id`, and the store is always
 * the one the CALLER resolved: the route's `{storeSlug}` for the public document, the authenticated
 * merchant's own `current_store` for the panel. Never `getCurrentStore()` from inside here, which
 * reads the default `web` guard and would answer for a merchant's own store on a request to
 * somebody else's storefront.
 *
 * `disableCache()` IS CARRIED OVER DELIBERATELY, with the reason `SitemapController` recorded: these
 * models are `Cachable`, the production cache store is `database` and therefore not taggable, so the
 * flush laravel-model-caching performs after ANY model save is a `Cache::flush()` over the whole
 * store — `config/laravel-model-caching.php` records one `Setting::updateOrCreate()` erasing four of
 * four seeded payment keys. Serialising up to the cap's worth of rows into one `cache` row that the
 * next write throws away turns a read amplifier into a write amplifier.
 */
final class StorefrontSitemapContents
{
    /**
     * The store's own content pages: exactly the indexable routes that need no parameter beyond the
     * slug, so they can be listed without enumerating anything.
     *
     * The parameterised ones (`page.product`, `collections.all`, `page.article`, `page.custom`) are
     * expanded from the store's own rows by the builders below. `brands.all` is indexable and is
     * NOT here and NOT expanded, which is the one asymmetry in this class and is inherited
     * unchanged from the controller rather than quietly fixed: a brand listing is reachable and
     * indexable but no brand enumeration has ever been in the document.
     *
     * @var array<int,string>
     */
    public const PAGE_ROUTES = [
        'landing_page',
        'page.product-list',
        'collections',
        'page.about',
        'page.faq',
        'page.blog',
        'page.contact_us',
        'privacy_page',
    ];

    /**
     * The content kinds, in the order the document lists them.
     *
     * THE ORDER IS LOAD-BEARING, not presentational: the sitemaps protocol caps one document at
     * `StorefrontSeo::SITEMAP_MAX_URLS` URLs and the overflow is truncated rather than paged, so
     * which rows survive the cap depends on this sequence. `allocate()` below is that arithmetic,
     * expressed once.
     *
     * @var array<int,string>
     */
    public const KINDS = ['pages', 'categories', 'products', 'articles', 'custom_pages'];

    /**
     * This store's listable categories.
     *
     * `status = 1` matches what the storefront itself lists (`HomeController::product_page` builds
     * `$MainCategoryList` with `Category::where('status', 1)->where('store_id', $store_id)`), so the
     * sitemap cannot advertise a collection the store does not show. A row with no slug has no URL,
     * and listing one would publish a link to nothing.
     *
     * @return Builder<Category>
     */
    public static function categories(Store $store): Builder
    {
        return Category::query()
            ->disableCache()
            ->where('store_id', $store->id)
            ->where('status', 1)
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('id');
    }

    /**
     * This store's listable products.
     *
     * `whereNull('product_type')` MATCHES THE STOREFRONT EXACTLY, and leaving it out was a real gap
     * in the controller's first draft — found by working that change through
     * `.claude/agents/tenant-authz-reviewer.md`. Every host storefront product listing carries
     * `->where('product_type', null)`; the non-null values are module-owned product kinds
     * (`'auction'`, `'digital'`) which have their own surfaces and are absent from the shop's own
     * list. `product_detail` has no such predicate, so they ARE reachable by direct URL; a sitemap
     * that listed them would advertise products the shop itself does not show, and a merchant panel
     * that counted them would report a figure the document does not contain.
     *
     * A KNOWN PRE-EXISTING ODDITY INHERITED ON PURPOSE: the ImportExport module writes
     * `'product_type' => $row['product_type'] ?? ''` — the empty STRING — and `whereNull` does not
     * match `''`, so an ordinary imported product is invisible on the storefront's own product list
     * today and is therefore absent here too. Consistent with the shop; both are wrong; recorded
     * rather than silently diverged from.
     *
     * @return Builder<Product>
     */
    public static function products(Store $store): Builder
    {
        return Product::query()
            ->disableCache()
            ->where('store_id', $store->id)
            ->whereNull('product_type')
            ->where('status', 1)
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('id');
    }

    /**
     * This store's articles.
     *
     * There is no `status` column on `blogs`, so every row the store owns is content the shop shows
     * (`HomeController::article_page()` applies no further predicate either): the sitemap claims
     * exactly what the shop claims.
     *
     * @return Builder<\App\Models\Blog>
     */
    public static function articles(Store $store): Builder
    {
        return \App\Models\Blog::query()
            ->disableCache()
            ->where('store_id', $store->id)
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('id');
    }

    /**
     * This store's published custom pages.
     *
     * `page_status = 1` is not decoration: `HomeController::customPage()` answers only for a
     * published page, so a draft listed here would be a published link to a page the handler
     * refuses. That handler's `store_id` predicate was itself a live cross-tenant leak until it was
     * added, and this mirrors both halves of it.
     *
     * @return Builder<\App\Models\Page>
     */
    public static function customPages(Store $store): Builder
    {
        return \App\Models\Page::query()
            ->disableCache()
            ->where('store_id', $store->id)
            ->where('page_status', 1)
            ->whereNotNull('page_slug')
            ->where('page_slug', '!=', '')
            ->orderBy('id');
    }

    /**
     * How many URLs of each kind the store HAS, before the cap.
     *
     * `count()` rather than `get()`: the panel asks how many, and fetching up to 50,000 rows to
     * answer that on a settings screen would be the read amplifier `disableCache()` exists to
     * avoid.
     *
     * @return array<string,int>
     */
    public static function availableCounts(Store $store): array
    {
        return [
            'pages' => count(self::PAGE_ROUTES),
            'categories' => self::categories($store)->count(),
            'products' => self::products($store)->count(),
            'articles' => self::articles($store)->count(),
            'custom_pages' => self::customPages($store)->count(),
        ];
    }

    /**
     * The per-document ceiling, as a PARAMETER with a production default.
     *
     * It is a parameter because the alternative is untestable: proving that the cap is cumulative
     * rather than per-kind needs more rows than the cap, and the real cap is fifty thousand. With
     * the seam, `StorefrontSitemapContentsTest` drives the real `entriesFor()` at a cap of 10 over
     * a dozen rows and compares it with `allocate()` — which is how the arrow-function defect below
     * was caught, and which also lets the counts be checked where `available` and `published`
     * DIFFER instead of only below the cap where they are equal by construction.
     */
    public static function cap(?int $cap = null): int
    {
        return $cap ?? StorefrontSeo::SITEMAP_MAX_URLS;
    }

    /**
     * How many of each kind the document actually carries, once the cap has been applied.
     *
     * A PURE FUNCTION OF THE COUNTS AND THE CAP, so it can be exercised at a cap of 10 instead of
     * 50,000. Proving the truncation through the real route would need fifty thousand rows, which
     * is why the arithmetic is separated from the document rather than asserted only through it.
     *
     * The sequence is `KINDS`: each kind takes what is left after the ones before it, which is what
     * the controller's `$remaining` ladder has always done.
     *
     * @param array<string,int> $available
     * @return array<string,int>
     */
    public static function allocate(array $available, int $cap): array
    {
        $published = [];
        $used = 0;

        foreach (self::KINDS as $kind) {
            $want = max(0, (int) ($available[$kind] ?? 0));
            $room = max(0, $cap - $used);
            $take = min($want, $room);

            $published[$kind] = $take;
            $used += $take;
        }

        return $published;
    }

    /**
     * What this store's sitemap publishes right now, by kind.
     *
     * @return array<string,int>
     */
    public static function publishedCounts(Store $store, ?int $cap = null): array
    {
        return self::allocate(self::availableCounts($store), self::cap($cap));
    }

    /**
     * Every entry the document carries, in order.
     *
     * `SitemapController::show()`'s whole body, moved here so the counts above and the document
     * below cannot be built from two different sets of predicates.
     *
     * @return array<int,array{kind:string,loc:string,lastmod:?string}>
     */
    public static function entriesFor(Store $store, ?int $cap = null): array
    {
        $cap = self::cap($cap);
        $entries = [];

        foreach (self::PAGE_ROUTES as $name) {
            if (count($entries) >= $cap) {
                break;
            }

            $entries[] = ['kind' => 'pages', 'loc' => route($name, $store->slug), 'lastmod' => null];
        }

        /*
         * THE ROOM LEFT IS RECOMPUTED AT EACH STEP, AND THE FIRST VERSION OF THIS METHOD DID NOT.
         *
         * It read `$remaining = static fn (): int => $cap - count($entries);` — and a PHP arrow
         * function captures by VALUE at the moment it is created, so every call answered
         * `$cap - 8`, the figure at definition time. The cap would have been enforced PER KIND
         * instead of cumulatively, and a store with 49,992 categories and 49,992 products would
         * have published a document the sitemaps protocol rejects whole. Measured with a
         * three-line script rather than reasoned about.
         *
         * No test in the suite could see it: the arithmetic in `allocate()` was right, and the
         * drift case compares the two only below the cap, where nothing is truncated either way.
         * That is why the cap is now a parameter and why
         * `test_the_document_enforces_the_cap_cumulatively_and_not_per_kind` drives this method at
         * a cap of 10.
         */
        foreach ([
            'categories' => [self::categories($store), 'collections.all', 'slug'],
            'products' => [self::products($store), 'page.product', 'slug'],
            'articles' => [self::articles($store), 'page.article', 'slug'],
            'custom_pages' => [self::customPages($store), 'page.custom', 'page_slug'],
        ] as $kind => [$query, $routeName, $slugColumn]) {
            $rows = self::take($query, $cap - count($entries), ['id', $slugColumn, 'updated_at']);

            foreach ($rows as $row) {
                $entries[] = [
                    'kind' => $kind,
                    'loc' => route($routeName, [$store->slug, $row->{$slugColumn}]),
                    'lastmod' => $row->updated_at?->toAtomString(),
                ];
            }
        }

        return $entries;
    }

    /**
     * @param Builder<*> $query
     * @param array<int,string> $columns
     * @return \Illuminate\Support\Collection<int,\Illuminate\Database\Eloquent\Model>
     */
    private static function take(Builder $query, int $limit, array $columns)
    {
        if ($limit <= 0) {
            return collect();
        }

        return $query->limit($limit)->get($columns);
    }
}
