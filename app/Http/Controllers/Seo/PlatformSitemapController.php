<?php

namespace App\Http\Controllers\Seo;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Support\Docs\DocumentationLibrary;
use App\Support\Seo\PublicLocales;
use App\Support\Seo\SitemapXml;
use App\Support\Storefront\StorefrontSeo;
use App\Support\Storefront\StorefrontSitemapRoute;
use Illuminate\Http\Response;

/**
 * THE HOST ROOT'S `robots.txt`, THE PLATFORM SITEMAP INDEX AND THE OFFICIAL SITE'S OWN SITEMAP.
 * `P03-MP-01(b)` / `GAP-117` / the owner's ruling on `J113`.
 * =================================================================================================
 *
 * THE OWNER REFUSED `J113`'s option 3 (close the limb as *not applicable to a path-based
 * multi-tenant host*) and named the requirement as *"tenant-aware sitemaps"*, which selects option
 * 1: *"Add a `Sitemap:` line to the shared root file. It must name a single URL, so it would have
 * to be a platform-level sitemap index listing each store's sitemap — which does not exist and is a
 * slice, not a line."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT `J113` MEASURED IS WHY A SITEMAP *INDEX* IS THE ANSWER AND NOT A WORKAROUND.
 *
 * A crawler fetches `robots.txt` from the **origin root and from nowhere else**, so a per-store file
 * would be "a route that returns a file no crawler ever requests". One file governs every tenant
 * AND the platform's own marketing site. A `Sitemap:` directive takes exactly ONE absolute URL — so
 * the only construct that lets one shared file speak for many tenants is an index whose members are
 * the per-tenant documents. That is the sitemaps protocol's own answer to this shape of host, which
 * is the sense in which the path-based layout never made the requirement irrelevant.
 *
 * -------------------------------------------------------------------------------------------------
 * `robots()` CARRIES NO MIDDLEWARE AND READS NO DATABASE, AND THAT IS THE LOAD-BEARING DECISION.
 *
 * A crawler treats a 5xx `robots.txt` as **disallow everything** for a period. The file it replaces
 * was static and therefore could not fail with the application; a dynamic one that could would turn
 * an outage into a de-indexing of every tenant at once. So the route is declared
 * `->withoutMiddleware('web')` — which also excludes `SetLocate`, appended to that group, whose
 * anonymous path reads the operator row — and this method composes a constant plus `url()`.
 * `PlatformSitemapIndexAndRobotsTest::test_robots_txt_runs_no_database_query` COUNTS the queries
 * rather than trusting that no model is named here.
 *
 * ACCESS IS UNCHANGED, DELIBERATELY. `J113`: editing the shared file changes crawler behaviour "for
 * every tenant and for the platform's own marketing site … No Phase 03 requirement authorises
 * that." The ruling authorised discoverability, not a crawl policy, so the body is the previous
 * allow-all plus one `Sitemap:` line and no `Disallow` rule is introduced. Indexability stays where
 * it is: per route, in `StorefrontSeo::robotsDirectiveFor()`, default `noindex` for an unlisted
 * route, asserted against the real router by `StorefrontSeoRouteCensusTest`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE INDEX IS TENANT-AWARE IN THE ONE WAY THAT MATTERS: it lists only stores whose sitemap really
 * answers. `SitemapController::show()` looks its store up `->where('is_active', 1)` and `abort(404)`s
 * otherwise, so advertising a deactivated store would publish a dead document and a crawler reports
 * that against the whole host. `test_every_sitemap_the_index_advertises_really_answers` FETCHES
 * every member rather than trusting that the two agree.
 *
 * **AND THEY ARE NO LONGER THE SAME PREDICATE, WHICH THIS PARAGRAPH CLAIMED UNTIL 2026-12-06.** It
 * read *"the two predicates are therefore the same predicate"*, and `P03-MP-01` §8 bullet 8's
 * directory-listing control makes this one STRICTLY NARROWER: a store that asked not to be listed
 * is absent here while its own sitemap goes on answering 200. The direction is the safe one — the
 * index never advertises a document that does not answer, which is the property the test holds —
 * but an equality claim would have sent the next reader to delete one of the two predicates as a
 * duplicate. See `activeStores()` and `App\Support\Storefront\StorefrontDirectoryListing`.
 *
 * KNOWN BOUND, stated rather than hidden: the sitemaps protocol caps one index at 50,000 members,
 * so a platform with more active stores than `StorefrontSeo::SITEMAP_MAX_URLS` needs a PAGED index.
 * The cap is applied here, which truncates rather than producing an invalid document — the honest
 * failure of the two — and the paged form is already named in `GAP-117`'s own
 * engineering-remainder list ("no sitemap cache or index past the enforced 50,000 cap"), so it is
 * recorded rather than left to be discovered.
 *
 * `disableCache()` ON THE STORE READ. `Store` is `Cachable`, model caching is enabled and the
 * production cache store is `database`, which is not taggable — so laravel-model-caching's flush
 * after ANY model save is a `Cache::flush()` over the whole store. `SitemapController`'s own header
 * records the measured consequence of letting an anonymous enumeration into that cache (one
 * `Setting::updateOrCreate()` erased four of four seeded payment keys), and an index over every
 * store on the platform is the largest such read in the application.
 */
final class PlatformSitemapController extends Controller
{
    /** The host-root `robots.txt`. Named so `routes/web.php` and the tests cite one spelling. */
    public const ROBOTS_NAME = 'robots.txt';

    /** The platform sitemap INDEX, the single URL the `Sitemap:` directive may name. */
    public const INDEX_NAME = 'sitemap.index';

    /** The official site's own `<urlset>`, one member of that index. */
    public const OFFICIAL_NAME = 'platform.sitemap';

    /**
     * The one file a crawler fetches from the origin root.
     *
     * The previous `public/robots.txt`, verbatim, plus the `Sitemap:` directive. `url()` rather than
     * a configured host so the directive is correct in every environment, which is the other reason
     * this cannot be a static file: a `Sitemap:` value must be an absolute URL.
     */
    public function robots(): Response
    {
        $body = "User-agent: *\nDisallow:\n\nSitemap: " . url('/sitemap.xml') . "\n";

        return response($body, 200)->header('Content-Type', 'text/plain; charset=UTF-8');
    }

    /**
     * The platform sitemap index: the official site's own document, then one per active store.
     *
     * The official site comes first so a crawler reaching the index for the first time finds the
     * platform's own pages without reading to the end of a long tenant list.
     */
    public function index(): Response
    {
        $members = [route(self::OFFICIAL_NAME)];

        $remaining = StorefrontSeo::SITEMAP_MAX_URLS - count($members);

        foreach ($this->activeStores($remaining) as $store) {
            $members[] = route(StorefrontSitemapRoute::NAME, $store->slug);
        }

        return response(SitemapXml::index($members), 200)
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    /**
     * The official site's own URL set, each entry carrying its Arabic and English versions.
     *
     * THE ENTRIES COME FROM `PublicLocales::PLATFORM_SITE_ROUTES`, which is the same list the head
     * block uses, so the sitemap cannot advertise a page whose head says nothing — and the
     * documentation SEARCH page is absent from both for the same reason `search.product` is
     * withheld on the storefront.
     *
     * THE PARAMETERISED DOCUMENTATION ROUTES ARE EXPANDED FROM THE CORPUS, not guessed:
     * `DocumentationLibrary::categories()` and `::articles()` are the same readers
     * `PlatformDocsController` serves those pages from, so a slug that is not published is not
     * listed. The corpus is read in ONE locale on purpose — the article ids are shared across the
     * pair and `articles()` fills the fallbacks in, so reading both would list each URL twice.
     */
    public function official(): Response
    {
        /* URL => the locales its content exists in, or null for "all of them". A map rather than a
           list because `P03-MP-01` made the alternates per-entry; `array_unique` on a list of
           strings became the keys doing the same job. */
        $entries = [];

        foreach (PublicLocales::PLATFORM_SITE_ROUTES as $name) {
            $route = \Illuminate\Support\Facades\Route::getRoutes()->getByName($name);

            if ($route === null) {
                continue;
            }

            if ($route->parameterNames() === []) {
                $entries[route($name)] = null;
            }
        }

        foreach ($this->documentationUrls() as $url => $locales) {
            $entries[$url] = $locales;
        }

        $entries = array_slice($entries, 0, StorefrontSeo::SITEMAP_MAX_URLS, true);

        $default = PublicLocales::officialSiteDefault();

        $rows = [];

        foreach ($entries as $loc => $locales) {
            $rows[] = [
                'loc' => $loc,
                'lastmod' => null,
                'alternates' => PublicLocales::alternates($loc, $default, $locales),
            ];
        }

        return response(
            SitemapXml::urlset($rows),
            200
        )->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    /**
     * Every published documentation category and article URL.
     *
     * Wrapped: the corpus is read from disk and cached, and the official site must stay reachable on
     * an installation whose corpus is absent or unreadable. A sitemap missing its documentation
     * section is a smaller failure than the platform's whole sitemap answering 500.
     *
     * `P03-MP-01`: EACH ARTICLE URL CARRIES THE LOCALES ITS CONTENT REALLY EXISTS IN, so the entry
     * can stop claiming a language version the corpus does not hold. A category URL carries null,
     * i.e. no filter, for the reason {@see \App\Support\Seo\PlatformSiteSeo} states at its own
     * filter: `published()` already drops a category with no published articles in that locale, so
     * a category page that renders has content in it.
     *
     * @return array<string,list<string>|null> URL => the locales holding it, or null for all
     */
    private function documentationUrls(): array
    {
        $locale = PublicLocales::LOCALES[0];
        $urls = [];

        try {
            foreach (DocumentationLibrary::categories($locale) as $category) {
                $slug = $category['slug'] ?? null;

                if (is_string($slug) && $slug !== '') {
                    $urls[route('platform.docs.category', $slug)] = null;
                }
            }

            foreach (DocumentationLibrary::articles($locale) as $article) {
                $category = $article['category'] ?? null;
                $slug = $article['slug'] ?? null;

                if (is_string($category) && $category !== '' && is_string($slug) && $slug !== '') {
                    $urls[route('platform.docs.article', [$category, $slug])]
                        = DocumentationLibrary::localesHolding($category, $slug);
                }
            }
        } catch (\Throwable) {
            return $urls;
        }

        return $urls;
    }

    /**
     * The stores whose storefront sitemap answers.
     *
     * `is_active = 1` is the same predicate `SitemapController::show()` looks its store up with, so
     * the index and the documents it names cannot disagree. A store with no slug has no URL and
     * listing one would advertise a link to nothing.
     *
     * @return \Illuminate\Support\Collection<int,Store>
     */
    private function activeStores(int $limit)
    {
        if ($limit <= 0) {
            return collect();
        }

        /*
         * `P03-MP-01` §8 bullet 8 — A MERCHANT WHO ASKED NOT TO BE LISTED IS NOT LISTED.
         *
         * The bullet named the honest cost of this document: no page becomes reachable that was not
         * already public, but the ROSTER of the platform's merchants becomes enumerable in one
         * request. It is now the merchant's own choice, default LISTED, so this predicate changes
         * nothing for any store that has not asked — see
         * `App\Support\Storefront\StorefrontDirectoryListing` for the decision and for why the
         * excluded set is folded newest-row-wins in PHP rather than asked as a subquery (a
         * subquery would keep a merchant out after they turned the setting back on, on any store
         * carrying duplicate `settings` rows, which this product really has).
         *
         * EXCLUSION FROM THIS INDEX AND NOTHING ELSE: the store's own `/{slug}/sitemap.xml` goes on
         * answering and its pages keep their `robots` verdict, both asserted by
         * `PlatformDirectoryListingTest`.
         */
        $excluded = \App\Support\Storefront\StorefrontDirectoryListing::excludedStoreIds();

        return Store::query()
            ->disableCache()
            ->where('is_active', 1)
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->when($excluded !== [], static fn ($query) => $query->whereNotIn('id', $excluded))
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'slug']);
    }
}
