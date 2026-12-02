<?php

namespace Tests\Feature\Seo;

use App\Models\Store;
use App\Models\User;
use App\Support\Seo\PublicLocales;
use App\Support\Storefront\StorefrontSeo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE BACKWARD-COMPATIBILITY PROOF.  `P03-MP-01(a)` / `GAP-117` / the owner's ruling on `J112`.
 * =================================================================================================
 *
 * THE CONSTRAINT THE RULING NAMED, verbatim: *"**Preserve existing shared URLs and use a
 * backward-compatible URL strategy.**"*  A locale segment that 404s or 301s an already-shared link
 * is not acceptable; an additive locale-addressable form that leaves every current URL working is.
 *
 * THIS FILE DRIVES THAT CLAIM RATHER THAN ARGUING IT. Four properties, each measured:
 *
 *   1. EVERY public URL that works today still resolves to the SAME controller action, bare.
 *   2. Appending the locale parameter changes neither the matched action nor the HTTP status —
 *      so no existing address acquires a redirect, a 404 or a different handler.
 *   3. The bare URL's `rel=canonical` is byte-identical to what it was before this work: the
 *      store's own language keeps the address AND the canonical identity that every inbound link
 *      and every already-indexed URL already has. `PublicLocales::withLocale()` is the identity
 *      function for the default locale, which is the whole of why this is additive.
 *   4. The NEW address self-canonicalises instead of being collapsed onto the bare one — the
 *      objection `J112` raised against the query-parameter option, closed rather than inherited.
 *
 * THE ROUTE SET IS DERIVED FROM THE ROUTER, NOT LISTED BY HAND. CLAUDE.md §7 records four censuses
 * that missed what they claimed to cover because they were keyed on a spelling: uri words, a
 * `Route::post` line, a uri prefix, and an exemption scoped to the methods somebody happened to
 * look at. The derivation here is "a GET route carrying a `storeSlug` parameter whose other
 * parameters are all optional" — the same question `StorefrontSeo::forRequest()` asks — plus the
 * official site's own declared pages, and `test_the_census_sees_the_whole_public_surface` fails if
 * either collapses.
 */
class MultilingualUrlBackwardCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $merchant = User::forceCreate([
            'name' => 'Merchant compat',
            'email' => 'compat@example.test',
            'password' => bcrypt('x'),
            'type' => 'admin',
            'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        $this->store = Store::forceCreate([
            'name' => 'Aleppo Soap House',
            'email' => 'store-compat@example.test',
            'slug' => 'compat-store',
            'theme_id' => 'stylique',
            'created_by' => $merchant->id,
            'is_active' => 1,
            'default_language' => 'en',
        ]);

        $merchant->current_store = $this->store->id;
        $merchant->save();
    }

    /**
     * Storefront GET routes a visitor can reach with nothing but the slug.
     *
     * `storeSlug` is the derivation, exactly as `StorefrontSeo::forRequest()` and
     * `StorefrontSeoRouteCensusTest` use it. A route with a REQUIRED second parameter (a product
     * slug, a collection) is excluded here because the fixture would have to invent a row for it;
     * those are covered by `test_a_parameterised_page_url_is_unchanged_too`, which builds the row.
     *
     * @return array<string,string> route name => URL
     */
    private function slugOnlyStorefrontUrls(): array
    {
        $urls = [];

        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            if (! in_array('storeSlug', $route->parameterNames(), true)) {
                continue;
            }

            $optional = true;

            foreach ($route->parameterNames() as $parameter) {
                if ($parameter === 'storeSlug') {
                    continue;
                }

                if (! str_contains($route->uri(), '{' . $parameter . '?}')) {
                    $optional = false;
                    break;
                }
            }

            if (! $optional) {
                continue;
            }

            $name = $route->getName();

            if ($name === null) {
                continue;
            }

            try {
                $urls[$name] = route($name, [$this->store->slug], false);
            } catch (\Throwable) {
                continue;
            }
        }

        return $urls;
    }

    /** @return array<string,string> route name => URL */
    private function officialSiteUrls(): array
    {
        $urls = [];

        foreach (PublicLocales::PLATFORM_SITE_ROUTES as $name) {
            $route = Route::getRoutes()->getByName($name);

            if ($route === null || $route->parameterNames() !== []) {
                continue;
            }

            $urls[$name] = route($name, [], false);
        }

        return $urls;
    }

    // ---------------------------------------------------------------------------------------------
    // reachability first — every assertion below is satisfied by an empty set otherwise
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_census_sees_the_whole_public_surface(): void
    {
        $this->assertGreaterThan(
            20,
            count($this->slugOnlyStorefrontUrls()),
            'the storefront URL derivation collapsed, so every claim in this file would pass vacuously'
        );

        $this->assertGreaterThan(5, count($this->officialSiteUrls()));
    }

    // ---------------------------------------------------------------------------------------------
    // 1 and 2. the parameter is additive at the router
    // ---------------------------------------------------------------------------------------------

    /**
     * THE ROUTER ANSWERS WITH THE SAME ACTION FOR BOTH SPELLINGS, for every public URL.
     *
     * This is the claim an owner cares about — "a link I have already shared still goes where it
     * went" — reduced to the thing that decides it. It is asserted over the DERIVED set so a new
     * public route is covered the day it is declared, and it names the action rather than the
     * status, because a status can agree for two different reasons while the handler differs.
     */
    #[Test]
    public function test_appending_the_locale_parameter_changes_no_routes_destination(): void
    {
        $urls = array_merge($this->slugOnlyStorefrontUrls(), $this->officialSiteUrls());

        $disagreements = [];

        foreach ($urls as $name => $url) {
            $bare = $this->matchedActionFor($url);
            $localised = $this->matchedActionFor($url . '?' . PublicLocales::PARAMETER . '=ar');

            if ($bare !== $localised) {
                $disagreements[] = $name . '   ' . $url . '   ' . $bare . ' -> ' . $localised;
            }
        }

        $this->assertSame([], $disagreements, implode("\n", $disagreements));
    }

    private function matchedActionFor(string $url): string
    {
        try {
            return Route::getRoutes()->match(Request::create($url))->getActionName();
        } catch (\Throwable $e) {
            return 'NO MATCH: ' . $e::class;
        }
    }

    /**
     * AND OVER REAL HTTP, where middleware, the theme resolver and the view composer all run.
     *
     * The status must AGREE between the two spellings — not be 200. A page that answers 302 today
     * (an inactive module, a missing row) must go on answering 302, because "unchanged" is the
     * claim; and `assertNotSame(404)` is asserted separately, so a route that disappeared cannot
     * satisfy this by agreeing with itself.
     */
    #[Test]
    public function test_every_public_page_answers_the_same_over_http_with_and_without_the_parameter(): void
    {
        $urls = array_merge($this->slugOnlyStorefrontUrls(), $this->officialSiteUrls());

        $disagreements = [];

        foreach ($urls as $name => $url) {
            $bare = $this->get($url)->getStatusCode();
            $localised = $this->get($url . '?' . PublicLocales::PARAMETER . '=ar')->getStatusCode();

            if ($bare !== $localised) {
                $disagreements[] = $name . '   ' . $url . '   ' . $bare . ' -> ' . $localised;
            }

            $this->assertNotSame(404, $bare, $name . ' (' . $url . ') is a 404 BEFORE the parameter');
        }

        $this->assertSame([], $disagreements, implode("\n", $disagreements));
    }

    /** No redirect is introduced: the locale URL is the page itself, not a hop to the bare one. */
    #[Test]
    public function test_the_locale_url_is_the_page_and_not_a_redirect(): void
    {
        $response = $this->get('/' . $this->store->slug . '/home?lang=ar');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($response->headers->get('Location'));
    }

    // ---------------------------------------------------------------------------------------------
    // 3. the bare URL's canonical identity is untouched
    // ---------------------------------------------------------------------------------------------

    /**
     * THE PROPERTY THAT MAKES THIS BACKWARD COMPATIBLE FOR SEARCH, not just for links.
     *
     * An indexed URL's canonical is its identity. If the bare URL's canonical had acquired a
     * `lang` parameter, every already-indexed storefront URL would have been told it is no longer
     * the canonical version of itself — the "moves every published URL" outcome in a different
     * costume. So the bare canonical is asserted to carry NO locale parameter and to equal exactly
     * what `route()` builds, which is what it equalled before this work.
     */
    #[Test]
    public function test_the_bare_urls_canonical_is_what_it_was_before_this_work(): void
    {
        foreach (['home' => 'landing_page', 'about' => 'page.about', 'faq' => 'page.faq'] as $page => $name) {
            $canonical = $this->canonicalOf($this->get('/' . $this->store->slug . '/' . $page)->getContent());

            $this->assertSame(route($name, $this->store->slug), $canonical);
            $this->assertStringNotContainsString(PublicLocales::PARAMETER . '=', (string) $canonical);
        }
    }

    /**
     * THE OTHER HALF, and it is the one `J112` warned about: *"a parameter-only variant is
     * routinely treated as the same page"*. That is true only while the canonical collapses it.
     * `StorefrontSeo::canonicalUrl()` dropped EVERY query parameter but a validated `page`, so
     * without this the Arabic URL would have carried the English URL's canonical and the whole
     * annotation would have been self-defeating.
     */
    #[Test]
    public function test_the_locale_url_self_canonicalises(): void
    {
        $canonical = $this->canonicalOf(
            $this->get('/' . $this->store->slug . '/home?lang=ar')->getContent()
        );

        $this->assertSame(
            PublicLocales::withLocale(route('landing_page', $this->store->slug), 'ar', 'en'),
            $canonical
        );
        $this->assertStringContainsString('lang=ar', (string) $canonical);
    }

    /** A locale the product does not serve is not a page, so it canonicalises to the bare URL. */
    #[Test]
    public function test_an_unserved_locale_parameter_canonicalises_to_the_bare_url(): void
    {
        $canonical = $this->canonicalOf(
            $this->get('/' . $this->store->slug . '/home?lang=fr')->getContent()
        );

        $this->assertSame(route('landing_page', $this->store->slug), $canonical);
    }

    /** Tracking parameters are still dropped — this did not become "keep every parameter". */
    #[Test]
    public function test_tracking_parameters_are_still_not_part_of_the_canonical(): void
    {
        $canonical = $this->canonicalOf(
            $this->get('/' . $this->store->slug . '/home?utm_source=x&fbclid=y&lang=ar')->getContent()
        );

        $this->assertStringNotContainsString('utm_source', (string) $canonical);
        $this->assertStringNotContainsString('fbclid', (string) $canonical);
        $this->assertStringContainsString('lang=ar', (string) $canonical);
    }

    /**
     * A PAGINATED URL KEEPS ITS PAGE AND GAINS THE LOCALE, in a fixed order.
     *
     * `?page=N` is part of a paginated route's identity (`StorefrontSeo::PAGINATED_ROUTES`), so the
     * two parameters have to coexist — and the order has to be deterministic, because a canonical
     * whose parameter order varied would be two canonicals for one page.
     */
    #[Test]
    public function test_a_paginated_url_carries_both_its_page_and_its_locale(): void
    {
        $canonical = $this->canonicalOf(
            $this->get('/' . $this->store->slug . '/product-list?page=2&lang=ar')->getContent()
        );

        $this->assertSame(
            route('page.product-list', $this->store->slug) . '?page=2&lang=ar',
            $canonical
        );
    }

    // ---------------------------------------------------------------------------------------------
    // 4. a parameterised page, built from a real row
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_a_parameterised_page_url_is_unchanged_too(): void
    {
        $product = \App\Models\Product::forceCreate([
            'name' => 'Olive Oil Soap',
            'slug' => 'olive-oil-soap',
            'price' => 10,
            'product_stock' => 5,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'store_id' => $this->store->id,
            'created_by' => $this->store->created_by,
        ]);

        $url = route('page.product', [$this->store->slug, $product->slug], false);

        $this->assertSame(
            $this->matchedActionFor($url),
            $this->matchedActionFor($url . '?lang=ar'),
            'a product URL changed destination when the parameter was appended'
        );

        $bare = $this->get($url);
        $this->assertSame(200, $bare->getStatusCode(), 'premise: the product page renders');
        $this->assertSame(
            route('page.product', [$this->store->slug, $product->slug]),
            $this->canonicalOf($bare->getContent())
        );

        $localised = $this->get($url . '?lang=ar');
        $this->assertSame(200, $localised->getStatusCode());
        $this->assertStringContainsString('lang=ar', (string) $this->canonicalOf($localised->getContent()));
    }

    // ---------------------------------------------------------------------------------------------
    // 5. nothing acquired a locale SEGMENT
    // ---------------------------------------------------------------------------------------------

    /**
     * THE PATH-PREFIX OPTION STAYS UNBUILT, AND THIS IS THE RATCHET THAT SAYS SO. `J112`'s option
     * 1 would have given every storefront route a locale segment, which the ruling forbids; a later
     * change that quietly introduced one — even beside the existing routes — would start moving
     * published links. No route may carry a path parameter named for a locale.
     */
    #[Test]
    public function test_no_route_carries_a_locale_path_segment(): void
    {
        $offenders = [];

        foreach (Route::getRoutes() as $route) {
            foreach (['locale', 'lang', 'language'] as $parameter) {
                if (in_array($parameter, $route->parameterNames(), true) && $this->isPublicSurface($route)) {
                    $offenders[] = $route->uri() . '   ' . $route->getActionName();
                }
            }
        }

        $this->assertSame([], $offenders, implode("\n", $offenders));
    }

    private function isPublicSurface(\Illuminate\Routing\Route $route): bool
    {
        return PublicLocales::isPublicSeoRoute($route->getName())
            || in_array('storeSlug', $route->parameterNames(), true);
    }

    /** And the withheld storefront routes are still classified exactly as they were. */
    #[Test]
    public function test_the_indexing_classification_is_unchanged_by_this_work(): void
    {
        $this->assertContains('landing_page', StorefrontSeo::INDEXABLE_ROUTES);
        $this->assertContains('page.cart', StorefrontSeo::WITHHELD_ROUTES);
        $this->assertContains('search.product', StorefrontSeo::WITHHELD_ROUTES);
        $this->assertContains('checkout', StorefrontSeo::WITHHELD_ROUTES);
    }

    private function canonicalOf(string $html): ?string
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        foreach ((new \DOMXPath($document))->query('//link[@rel="canonical"]') as $element) {
            return $element->getAttribute('href');
        }

        return null;
    }
}
