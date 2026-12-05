<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Support\Storefront\StorefrontSitemapContents;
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

        /*
         * THE FIVE CONTENT PREDICATES AND THE CAP LADDER NOW LIVE IN
         * `App\Support\Storefront\StorefrontSitemapContents`, verbatim and with each
         * measurement that produced them.
         *
         * They moved for `P03-MP-01`'s merchant-facing surface: the panel tells a merchant how many
         * URLs this document publishes, and a panel that counted rows with its own `where()` clauses
         * beside these ones would be a second copy of a figure — the hazard CLAUDE.md records twice
         * over. `StorefrontSitemapContentsTest` fetches THIS route and asserts its `<url>` count
         * equals what the panel reports, in both directions, so neither reader can drift.
         */
        return response($this->toXml(StorefrontSitemapContents::entriesFor($store), $store), 200)
            ->header('Content-Type', 'application/xml; charset=UTF-8');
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
     * @param array<int,array{kind:string,loc:string,lastmod:?string}> $entries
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
