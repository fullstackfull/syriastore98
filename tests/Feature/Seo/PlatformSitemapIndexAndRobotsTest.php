<?php

namespace Tests\Feature\Seo;

use App\Models\Store;
use App\Models\User;
use App\Support\Seo\PublicLocales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * TENANT-AWARE SITEMAPS, ADVERTISED FROM THE ONE SHARED ROOT.  `P03-MP-01(b)` / `GAP-117`.
 * =================================================================================================
 *
 * THE OWNER REFUSED THE CLOSE, verbatim: *"**tenant-aware sitemaps** … Do not claim hreflang or
 * robots requirements are automatically irrelevant solely because the host is path-based."*  That
 * selects `J113`'s **option 1** — *"Add a `Sitemap:` line to the shared root file. It must name a
 * single URL, so it would have to be a platform-level sitemap index listing each store's sitemap —
 * which does not exist and is a slice, not a line."*  This is that slice.
 *
 * WHAT `J113` MEASURED AND GOT RIGHT, and is the shape of the answer rather than an obstacle to it:
 * a crawler fetches `robots.txt` from the **origin root and from nowhere else**, so
 * `host/{slug}/robots.txt` would be "a route that returns a file no crawler ever requests". One
 * file governs every tenant AND the platform's own marketing site. A single `Sitemap:` directive
 * naming a sitemap INDEX is exactly the construct that lets one shared file speak for many tenants
 * without the file saying anything per-tenant.
 *
 * -------------------------------------------------------------------------------------------------
 * `public/robots.txt` HAD TO GO, AND THE REASON IS SHADOWING, NOT CONTENT.
 *
 * It was 24 bytes of allow-all with no `Sitemap:` line. A `Sitemap:` directive must be an ABSOLUTE
 * URL, so a static file would have to hard-code the host and would be wrong in every environment
 * but one — which is why this is a route and not an edited file. And a route cannot answer while
 * the file exists: the standard `try_files $uri $uri/ /index.php` serves `public/` first, so the
 * file would shadow the route silently and the only symptom would be a missing directive.
 * `test_no_static_file_shadows_the_route` fails if the file comes back, which is a real risk on a
 * vendored tree.
 *
 * ACCESS IS UNCHANGED. The owner authorised tenant-aware sitemaps, not a crawl policy for the whole
 * host — and `J113` is explicit that editing the shared file changes behaviour "for every tenant and
 * for the platform's own marketing site" and that no Phase 03 requirement authorises that. So the
 * body adds the `Sitemap:` line and NOTHING ELSE: no `Disallow` rule is introduced, and
 * `test_the_new_body_blocks_nothing_the_old_file_allowed` asserts that in the general form rather
 * than by comparing one string. Indexability stays where it already is — per route, in
 * `StorefrontSeo::robotsDirectiveFor()`, default `noindex`, asserted against the real router.
 *
 * `robots.txt` MUST NOT BE ABLE TO 5xx, which is why the route carries no middleware and reads no
 * database. A crawler reads a 5xx `robots.txt` as "disallow everything" for a period, so a
 * dynamic file that depends on the application being healthy would turn an outage into a
 * de-indexing. `test_robots_txt_runs_no_database_query` counts the queries rather than trusting
 * the absence of a model call.
 */
class PlatformSitemapIndexAndRobotsTest extends TestCase
{
    use RefreshDatabase;

    private Store $active;

    private Store $inactive;

    protected function setUp(): void
    {
        parent::setUp();

        $this->active = $this->makeStore('Aleppo Soap House', 'sitemap-active', 'en', 1);
        $this->inactive = $this->makeStore('Closed Shop', 'sitemap-closed', 'en', 0);
    }

    private function makeStore(string $name, string $slug, string $language, int $active): Store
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
            'is_active' => $active,
            'default_language' => $language,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return $store;
    }

    /** Parses the response as XML and FAILS on a malformed document, as a crawler does. */
    private function xml(string $body): \DOMDocument
    {
        $document = new \DOMDocument();

        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($body);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $this->assertTrue($loaded, 'the document is not well-formed XML: ' . ($errors[0]->message ?? ''));

        return $document;
    }

    /** @return array<int,string> */
    private function locsOf(string $body, string $element): array
    {
        $document = $this->xml($body);
        $locs = [];

        foreach ($document->getElementsByTagName($element) as $node) {
            foreach ($node->getElementsByTagName('loc') as $loc) {
                $locs[] = $loc->textContent;
                break;
            }
        }

        return $locs;
    }

    // ---------------------------------------------------------------------------------------------
    // 1. robots.txt
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_robots_txt_is_served_and_advertises_the_platform_sitemap(): void
    {
        $response = $this->get('/robots.txt');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));

        $body = $response->getContent();

        $this->assertStringContainsString('User-agent: *', $body);
        $this->assertStringContainsString('Sitemap: ' . url('/sitemap.xml'), $body);
    }

    /**
     * THE BACKWARD-COMPATIBILITY PROPERTY FOR THE SHARED FILE, asserted as a property and not as a
     * string comparison: no crawler loses any access it has today, for any tenant or for the
     * platform's own site. A `Disallow` with a non-empty path is the only thing that could take
     * access away, so the assertion is that there is none.
     */
    #[Test]
    public function test_the_new_body_blocks_nothing_the_old_file_allowed(): void
    {
        $response = $this->get('/robots.txt');

        // Premise: a 404 body carries no Disallow either, so this case passes vacuously without it.
        $this->assertSame(200, $response->getStatusCode());

        $body = $response->getContent();

        $this->assertStringContainsString('Disallow:', $body, 'premise: the directive is present to be judged');

        $blocking = [];

        foreach (preg_split('/\R/', $body) as $line) {
            if (preg_match('/^\s*Disallow\s*:\s*(\S.*)$/i', $line, $m) === 1) {
                $blocking[] = trim($m[1]);
            }
        }

        $this->assertSame([], $blocking, 'a Disallow rule now blocks a path for EVERY tenant and for the platform site');
    }

    /**
     * A 5xx `robots.txt` is read as "disallow everything", so the route must not be able to fail
     * with the application. Counted rather than reasoned: the route carries no middleware group, so
     * neither `SetLocate` (which reads the operator row) nor the session store runs.
     */
    #[Test]
    public function test_robots_txt_runs_no_database_query(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->get('/robots.txt');

        $queries = DB::getRawQueryLog();
        DB::disableQueryLog();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            [],
            array_map(static fn (array $q) => $q['raw_query'], $queries),
            'robots.txt touched the database, so an outage would de-index the whole host'
        );
    }

    /**
     * THE EFFECTIVE MIDDLEWARE, NOT THE DECLARED LIST — and the first draft of this case asked the
     * wrong question and failed against correct code.
     *
     * `Route::gatherMiddleware()` returns what was DECLARED: for a route in `routes/web.php` that
     * is `["web"]` whether or not it was excluded, because `withoutMiddleware()` records the
     * exclusion separately. Probed: declared `["web"]`, excluded `["web"]`, and
     * `Router::gatherRouteMiddleware()` — the list the kernel actually runs — `[]`. So the
     * assertion is against that third thing, which is the only one that decides whether `SetLocate`
     * and the session store touch this request. CLAUDE.md's `getGlobalScopes()` lesson in another
     * costume: the obvious accessor is not the one that answers the question.
     */
    #[Test]
    public function test_robots_txt_runs_no_middleware_at_all(): void
    {
        $route = Route::getRoutes()->getByName('robots.txt');

        $this->assertNotNull($route, 'the route is not declared');
        $this->assertContains('web', $route->gatherMiddleware(), 'premise: it is declared in the web group');
        $this->assertSame(
            [],
            app('router')->gatherRouteMiddleware($route),
            'robots.txt runs middleware, so a failure anywhere in that stack de-indexes the whole host'
        );
    }

    /**
     * THE SHADOWING GUARD. `public/robots.txt` is served by the web server before the application
     * is reached, so its presence would silently disable the route and drop the `Sitemap:`
     * directive with no error anywhere.
     */
    #[Test]
    public function test_no_static_file_shadows_the_route(): void
    {
        $this->assertFileDoesNotExist(
            public_path('robots.txt'),
            'a static public/robots.txt shadows the route and the Sitemap: directive disappears silently'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // 2. the platform sitemap INDEX — the tenant-aware half
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_index_is_a_well_formed_sitemap_index(): void
    {
        $response = $this->get('/sitemap.xml');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('xml', (string) $response->headers->get('Content-Type'));

        $document = $this->xml($response->getContent());

        $this->assertSame('sitemapindex', $document->documentElement->localName);
        $this->assertSame(
            'http://www.sitemaps.org/schemas/sitemap/0.9',
            $document->documentElement->namespaceURI
        );
    }

    #[Test]
    public function test_the_index_names_every_active_stores_sitemap_and_no_inactive_one(): void
    {
        $locs = $this->locsOf($this->get('/sitemap.xml')->getContent(), 'sitemap');

        $this->assertContains(route('storefront.sitemap', $this->active->slug), $locs);
        $this->assertNotContains(
            route('storefront.sitemap', $this->inactive->slug),
            $locs,
            'a deactivated store\'s sitemap answers 404, so advertising it publishes a dead document'
        );
    }

    #[Test]
    public function test_the_index_names_the_official_sites_own_sitemap(): void
    {
        $locs = $this->locsOf($this->get('/sitemap.xml')->getContent(), 'sitemap');

        $this->assertContains(route('platform.sitemap'), $locs);
    }

    /**
     * EVERY DOCUMENT THE INDEX ADVERTISES IS FETCHED. An index naming a 404 is worse than no index:
     * a crawler reports it as an error for the whole host, and the "it does not exist" half of
     * `J113`'s option 1 is exactly what this slice had to build rather than claim.
     */
    #[Test]
    public function test_every_sitemap_the_index_advertises_really_answers(): void
    {
        $locs = $this->locsOf($this->get('/sitemap.xml')->getContent(), 'sitemap');

        $this->assertGreaterThanOrEqual(2, count($locs), 'premise: the index advertises something');

        foreach ($locs as $loc) {
            $this->assertSame(200, $this->get($loc)->getStatusCode(), $loc . ' is advertised and does not answer 200');
        }
    }

    #[Test]
    public function test_the_index_is_throttled(): void
    {
        foreach (['sitemap.index', 'platform.sitemap'] as $name) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, $name . ' is not declared');

            $this->assertNotSame(
                [],
                array_filter(
                    $route->gatherMiddleware(),
                    static fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')
                ),
                $name . ' is an anonymous read that enumerates rows and carries no limiter'
            );
        }
    }

    // ---------------------------------------------------------------------------------------------
    // 3. the official site's own sitemap, with language versions
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_official_site_sitemap_lists_its_public_pages(): void
    {
        $locs = $this->locsOf($this->get('/platform/sitemap.xml')->getContent(), 'url');

        $this->assertContains(route('platform.home'), $locs);
        $this->assertContains(route('platform.pricing'), $locs);
        $this->assertContains(route('platform.docs.index'), $locs);

        $this->assertNotContains(
            route('platform.docs.search'),
            $locs,
            'a search URL is an unbounded address space and is deliberately off the public surface'
        );
    }

    /**
     * THE SITEMAP CARRIES THE LANGUAGE VERSIONS, which is the half that makes the Arabic set
     * DISCOVERABLE at all. A page reached as `?lang=ar` goes on emitting bare internal links — the
     * ruling forbids rewriting them — so a crawler finds the Arabic set through the `xhtml:link`
     * annotations here and through each page's own head, and through nothing else.
     */
    #[Test]
    public function test_every_official_site_entry_carries_its_language_alternates(): void
    {
        $document = $this->xml($this->get('/platform/sitemap.xml')->getContent());

        $entries = $document->getElementsByTagName('url');

        $this->assertGreaterThan(5, $entries->length, 'premise: there are entries to check');

        foreach ($entries as $entry) {
            $loc = $entry->getElementsByTagName('loc')->item(0)?->textContent;

            $hreflangs = [];

            foreach ($entry->getElementsByTagNameNS('http://www.w3.org/1999/xhtml', 'link') as $link) {
                $this->assertSame('alternate', $link->getAttribute('rel'));
                $hreflangs[$link->getAttribute('hreflang')] = $link->getAttribute('href');
            }

            foreach (PublicLocales::LOCALES as $locale) {
                $this->assertArrayHasKey($locale, $hreflangs, $loc . ' does not annotate ' . $locale);
            }

            $this->assertArrayHasKey('x-default', $hreflangs, $loc . ' has no x-default');
        }
    }

    /**
     * THE TWO SURFACES MUST AGREE. A sitemap annotation and a head annotation that named different
     * URLs for one page would be two contradictory claims about the same thing, and a crawler
     * resolves that by discarding both.
     */
    #[Test]
    public function test_the_sitemaps_alternates_match_the_pages_own_head(): void
    {
        $document = $this->xml($this->get('/platform/sitemap.xml')->getContent());

        $checked = 0;

        foreach ($document->getElementsByTagName('url') as $entry) {
            $loc = $entry->getElementsByTagName('loc')->item(0)?->textContent;

            if ($loc === null) {
                continue;
            }

            $fromSitemap = [];

            foreach ($entry->getElementsByTagNameNS('http://www.w3.org/1999/xhtml', 'link') as $link) {
                $fromSitemap[$link->getAttribute('hreflang')] = $link->getAttribute('href');
            }

            $response = $this->get($loc);

            if ($response->getStatusCode() !== 200) {
                continue;
            }

            $this->assertSame($fromSitemap, $this->headAlternatesOf($response->getContent()), $loc);
            $checked++;
        }

        $this->assertGreaterThan(5, $checked, 'premise: pages were actually compared');
    }

    /** @return array<string,string> */
    private function headAlternatesOf(string $html): array
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $alternates = [];

        foreach ((new \DOMXPath($document))->query('//link[@rel="alternate"][@hreflang]') as $element) {
            $alternates[$element->getAttribute('hreflang')] = $element->getAttribute('href');
        }

        return $alternates;
    }

    // ---------------------------------------------------------------------------------------------
    // 4. the per-store sitemap keeps its existing <loc> values and gains the alternates
    // ---------------------------------------------------------------------------------------------

    /**
     * BACKWARD COMPATIBILITY FOR A SITEMAP THAT HAS ALREADY BEEN SUBMITTED. Every `<loc>` is still
     * the bare URL — the address a crawler already holds — and the locale appears only inside the
     * `xhtml:link` annotations beside it. Had the `<loc>` values moved, a merchant's submitted
     * sitemap would have re-declared its whole catalogue under new addresses.
     */
    #[Test]
    public function test_a_stores_sitemap_still_lists_bare_urls(): void
    {
        $locs = $this->locsOf(
            $this->get(route('storefront.sitemap', $this->active->slug))->getContent(),
            'url'
        );

        $this->assertContains(route('landing_page', $this->active->slug), $locs);

        foreach ($locs as $loc) {
            $this->assertStringNotContainsString(
                PublicLocales::PARAMETER . '=',
                $loc,
                'a <loc> acquired a locale parameter, so an already-submitted sitemap changed addresses'
            );
        }
    }

    #[Test]
    public function test_a_stores_sitemap_entries_carry_the_language_alternates(): void
    {
        $document = $this->xml($this->get(route('storefront.sitemap', $this->active->slug))->getContent());

        $entries = $document->getElementsByTagName('url');

        $this->assertGreaterThan(3, $entries->length, 'premise: the store has entries');

        foreach ($entries as $entry) {
            $loc = $entry->getElementsByTagName('loc')->item(0)?->textContent;

            $hreflangs = [];

            foreach ($entry->getElementsByTagNameNS('http://www.w3.org/1999/xhtml', 'link') as $link) {
                $hreflangs[$link->getAttribute('hreflang')] = $link->getAttribute('href');
            }

            $this->assertSame($loc, $hreflangs['x-default'] ?? null, $loc . ': x-default is not the bare URL');
            $this->assertArrayHasKey('ar', $hreflangs, (string) $loc);
            $this->assertArrayHasKey('en', $hreflangs, (string) $loc);
        }
    }

    /**
     * TENANCY. The alternates are built from each `<loc>`, so a wrong store's slug could only get
     * in through the `<loc>` itself — but the annotation triples the number of places it would
     * appear, so it is asserted here as well as in `StorefrontSitemapTest`.
     */
    #[Test]
    public function test_a_stores_sitemap_never_names_another_store_in_an_alternate(): void
    {
        $body = $this->get(route('storefront.sitemap', $this->active->slug))->getContent();

        $this->assertStringContainsString($this->active->slug, $body, 'premise: this is the right store\'s sitemap');
        $this->assertStringNotContainsString($this->inactive->slug, $body);
    }

    // ---------------------------------------------------------------------------------------------
    // 5. the locale set has one definition
    // ---------------------------------------------------------------------------------------------

    /**
     * THE DOCUMENTATION CORPUS DECLARES ITS OWN BILINGUAL PAIR, and the two sets must not drift.
     * `DocumentationLibrary::LOCALES` is `['en', 'ar']` — the languages the corpus is actually
     * written in — so if a third were added there and not here, the sitemap would annotate two
     * languages for articles that exist in three, and the annotation would be incomplete rather
     * than wrong, which is harder to notice.
     */
    #[Test]
    public function test_the_public_locale_set_agrees_with_the_documentation_corpus(): void
    {
        $corpus = \App\Support\Docs\DocumentationLibrary::LOCALES;
        $public = PublicLocales::LOCALES;

        sort($corpus);
        sort($public);

        $this->assertSame($corpus, $public);
    }
}
