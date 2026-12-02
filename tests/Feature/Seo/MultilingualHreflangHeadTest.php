<?php

namespace Tests\Feature\Seo;

use App\Models\Store;
use App\Models\User;
use App\Support\Seo\PublicLocales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `hreflang` IN THE RENDERED HEAD, FOR ARABIC AND ENGLISH.  GAP-943 / `P03-MP-01(a)`.
 * =================================================================================================
 *
 * THE TRAP THIS FILE EXISTS TO AVOID, and it is the reason the limb was thought unbuildable: an
 * `hreflang` annotation whose `href` does not vary, or whose `href` does not serve the language it
 * names, is WORSE than omitting the annotation. `J112`, verbatim: *"every `<link rel="alternate"
 * hreflang="ar">` and `hreflang="en">` the page could emit would carry the page's own URL — a
 * self-referential pair that tells a crawler nothing and that Google documents as an error rather
 * than as a no-op."*
 *
 * SO THE CENTREPIECE IS NOT "THE URLS DIFFER". It is
 * `test_every_advertised_url_really_serves_the_language_it_is_advertised_as`, which **fetches every
 * href the page publishes and reads the language out of the document that comes back**. That is the
 * only assertion that can tell a working annotation from a decorative one, and it is what makes the
 * whole limb a delivery rather than a claim. Asserting the markup alone would have been satisfied
 * by any two distinct strings.
 *
 * ASSERTED ON THE RENDERED HEAD, PARSED AS A DOM — never as a substring of the source. CLAUDE.md:
 * a census over source is a census of a different document than the reader gets, and
 * `strip_tags()` on these pages has already inverted an absence assertion once (80,007 bytes became
 * 18,679 because the inline scripts carry bare `<` comparisons).
 *
 * RECIPROCITY IS ASSERTED TOO. An `hreflang` set is only valid if the annotation is bidirectional:
 * if the English page names the Arabic one, the Arabic page must name the English one back, or a
 * crawler discards the pair. The set is therefore asserted IDENTICAL on every language version of
 * the same page, which is a property of building it from the URL and the store rather than from the
 * resolved locale.
 */
class MultilingualHreflangHeadTest extends TestCase
{
    use RefreshDatabase;

    private Store $english;

    private Store $arabic;

    protected function setUp(): void
    {
        parent::setUp();

        $this->english = $this->makeStore('Aleppo Soap House', 'hreflang-en', 'en');
        $this->arabic = $this->makeStore('متجر الصابون', 'hreflang-ar', 'ar');
    }

    private function makeStore(string $name, string $slug, string $language, int $active = 1): Store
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

    // ---------------------------------------------------------------------------------------------
    // the oracles
    // ---------------------------------------------------------------------------------------------

    private function document(string $html): \DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($document);
    }

    /** @return array<string,string> hreflang => href, as a crawler would read them */
    private function alternatesOf(string $html): array
    {
        $alternates = [];

        foreach ($this->document($html)->query('//link[@rel="alternate"][@hreflang]') as $element) {
            $alternates[$element->getAttribute('hreflang')] = $element->getAttribute('href');
        }

        return $alternates;
    }

    private function canonicalOf(string $html): ?string
    {
        foreach ($this->document($html)->query('//link[@rel="canonical"]') as $element) {
            return $element->getAttribute('href');
        }

        return null;
    }

    private function documentLanguageOf(string $html): ?string
    {
        foreach ($this->document($html)->query('//html') as $element) {
            return $element->getAttribute('lang');
        }

        return null;
    }

    private function body(string $url): string
    {
        $response = $this->get($url);

        $this->assertSame(200, $response->getStatusCode(), $url . ' did not answer 200');

        return $response->getContent();
    }

    // ---------------------------------------------------------------------------------------------
    // 1. the storefront, English store
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_an_english_stores_page_advertises_arabic_english_and_x_default(): void
    {
        $alternates = $this->alternatesOf($this->body('/' . $this->english->slug . '/home'));

        $bare = route('landing_page', $this->english->slug);

        $this->assertSame([
            'en' => $bare,
            'ar' => $bare . '?lang=ar',
            'x-default' => $bare,
        ], $alternates);
    }

    #[Test]
    public function test_an_arabic_stores_page_advertises_the_mirror_image(): void
    {
        $alternates = $this->alternatesOf($this->body('/' . $this->arabic->slug . '/home'));

        $bare = route('landing_page', $this->arabic->slug);

        $this->assertSame([
            'ar' => $bare,
            'en' => $bare . '?lang=en',
            'x-default' => $bare,
        ], $alternates);
    }

    /**
     * THE ASSERTION THAT MAKES THIS REAL.  Every `href` the page publishes is FETCHED and the
     * language of the returned document is compared with the `hreflang` that named it.
     *
     * A set of distinct strings satisfies every other case in this file. Only this one can fail
     * when the annotation and the resolver disagree — which is exactly what would have happened had
     * the locale URL been annotated without being honoured, and what `J112` predicted.
     *
     * `x-default` is checked against the store's OWN language, because that is what the bare URL
     * serves and what `x-default` therefore means here.
     */
    #[Test]
    public function test_every_advertised_url_really_serves_the_language_it_is_advertised_as(): void
    {
        foreach ([$this->english, $this->arabic] as $store) {
            $expectedForXDefault = PublicLocales::effectiveDefault($store->default_language);

            $alternates = $this->alternatesOf($this->body('/' . $store->slug . '/home'));

            /* REACHABILITY. This case PASSED on an empty set before the feature existed, which is
               CLAUDE.md's "the assertion was satisfied by an empty array" in its purest form: the
               loop below is the only thing that can fail, so with nothing to loop over the whole
               centrepiece reads green against a page carrying no annotation at all. */
            $this->assertCount(3, $alternates, $store->slug . ' published no alternate set to verify');

            foreach ($alternates as $hreflang => $href) {
                $served = $this->documentLanguageOf($this->body($href));

                $this->assertSame(
                    $hreflang === 'x-default' ? $expectedForXDefault : $hreflang,
                    $served,
                    "{$store->slug}: the page advertised as '{$hreflang}' at {$href} served '{$served}'"
                );
            }
        }
    }

    /**
     * RECIPROCITY. Each language version must name the whole set, the same set, or a crawler
     * discards the annotation as one-sided.
     */
    #[Test]
    public function test_every_language_version_of_a_page_publishes_the_same_set(): void
    {
        $bare = $this->alternatesOf($this->body('/' . $this->english->slug . '/home'));
        $arabic = $this->alternatesOf($this->body('/' . $this->english->slug . '/home?lang=ar'));

        $this->assertSame($bare, $arabic, 'the Arabic version published a different alternate set');
        $this->assertNotSame([], $bare, 'premise: there is a set to compare');
    }

    /**
     * THE SET IS A FUNCTION OF THE URL AND THE STORE, NOT OF THE VISITOR. A cookie that changed it
     * would publish a different annotation to different crawlers of one URL.
     */
    #[Test]
    public function test_the_visitors_cookie_does_not_change_the_published_set(): void
    {
        $plain = $this->alternatesOf($this->body('/' . $this->english->slug . '/home'));

        $withCookie = $this->alternatesOf(
            $this->withCookie('LANGUAGE', 'ar')->get('/' . $this->english->slug . '/home')->getContent()
        );

        $this->assertCount(3, $plain, 'premise: there is a set that a cookie could have changed');
        $this->assertSame($plain, $withCookie);
    }

    /** Every href is distinct — `J112`'s "href does not vary" failure, asserted away. */
    #[Test]
    public function test_no_two_language_annotations_name_the_same_url(): void
    {
        $alternates = $this->alternatesOf($this->body('/' . $this->english->slug . '/home'));

        unset($alternates['x-default']);

        // Reachability: two empty arrays are identical, so this passes with no annotation at all.
        $this->assertCount(2, $alternates, 'premise: both languages are annotated');

        $this->assertSame(
            array_values($alternates),
            array_values(array_unique($alternates)),
            'two languages were annotated with one URL, which is the failure this limb was closed over'
        );
    }

    /** The canonical of each version is the href that names it: the two controls agree. */
    #[Test]
    public function test_the_canonical_of_each_version_is_the_url_that_advertises_it(): void
    {
        $alternates = $this->alternatesOf($this->body('/' . $this->english->slug . '/home'));

        $this->assertCount(3, $alternates, 'premise: there is a set whose members can be fetched');

        foreach ($alternates as $hreflang => $href) {
            if ($hreflang === 'x-default') {
                continue;
            }

            $this->assertSame(
                $href,
                $this->canonicalOf($this->body($href)),
                "the page at {$href} canonicalises somewhere other than itself"
            );
        }
    }

    // ---------------------------------------------------------------------------------------------
    // 2. where it must NOT appear
    // ---------------------------------------------------------------------------------------------

    /**
     * A WITHHELD PAGE PUBLISHES NO ALTERNATES. The same rule the `Organization` block already
     * follows: a page a crawler is told to ignore has no language versions worth announcing, and
     * annotating one would be the only place the block appeared on a `noindex` page.
     */
    #[Test]
    public function test_a_withheld_page_publishes_no_alternates(): void
    {
        $html = $this->get('/' . $this->english->slug . '/cart')->getContent();

        $this->assertSame([], $this->alternatesOf($html));
        $this->assertStringContainsString('noindex', (string) $this->robotsOf($html), 'premise: the basket is noindex');
    }

    /** An inactive store's pages are `noindex`, so they publish nothing either. */
    #[Test]
    public function test_an_inactive_stores_page_publishes_no_alternates(): void
    {
        $inactive = $this->makeStore('Closed Shop', 'hreflang-off', 'en', 0);

        /*
         * THE WARM-UP IS A PREMISE, NOT A CONVENIENCE, and this case measured 503 without it.
         * `StorefrontSeoIndexingTest::test_a_deactivated_stores_pages_are_withheld_from_the_index`
         * records why: `ActiveTheme` looks the store up `->where('is_active', 1)`, so for a
         * deactivated store it never calls `Theme::set()` and no theme view root is prepended —
         * `HomeController::landing_page` then aborts 503 because `main_file` exists only under
         * `themes/`. `Theme::set()`'s prepended location survives for the rest of the PROCESS, so
         * once any active store on the same theme has been served the deactivated store's pages
         * render at 200, which in a persistent php-fpm worker is the ordinary state.
         */
        $this->assertSame(
            200,
            $this->get('/' . $this->english->slug . '/home')->getStatusCode(),
            'premise: an active store on this theme renders, which is what warms the view root'
        );

        $html = $this->body('/' . $inactive->slug . '/home');

        $this->assertStringContainsString('noindex', (string) $this->robotsOf($html), 'premise');
        $this->assertSame([], $this->alternatesOf($html));
    }

    private function robotsOf(string $html): ?string
    {
        foreach ($this->document($html)->query('//meta[@name="robots"]') as $element) {
            return trim($element->getAttribute('content'));
        }

        return null;
    }

    // ---------------------------------------------------------------------------------------------
    // 3. tenancy — the annotation is another place a store's URL could leak into another's head
    // ---------------------------------------------------------------------------------------------

    /**
     * THE STORE COMES FROM THE ROUTE. `StorefrontSeo`'s docblock records why: storefront routes sit
     * in the `web` group with a session cookie path of `/`, so a visitor who also holds a merchant
     * panel login is a populated web-guard principal on EVERY storefront request — other
     * merchants' storefronts included. Built from the guard, this block would publish store A's
     * URLs inside store B's head and a crawler would then republish them. The alternate set is a
     * THIRD place that could happen, after the canonical and the organization name.
     */
    #[Test]
    public function test_a_visitor_holding_another_merchants_panel_session_still_gets_this_stores_urls(): void
    {
        $other = User::where('email', 'hreflang-ar@example.test')->first();

        $this->assertNotNull($other, 'premise: the other merchant exists');

        $html = $this->actingAs($other)->get('/' . $this->english->slug . '/home')->getContent();

        $alternates = $this->alternatesOf($html);

        $this->assertNotSame([], $alternates);

        foreach ($alternates as $hreflang => $href) {
            $this->assertStringContainsString($this->english->slug, $href, $hreflang);
            $this->assertStringNotContainsString($this->arabic->slug, $href, $hreflang);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // 4. the official site
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_official_site_publishes_a_canonical_and_an_alternate_set(): void
    {
        $html = $this->body('/platform/pricing');

        $this->assertSame(route('platform.pricing'), $this->canonicalOf($html));

        $alternates = $this->alternatesOf($html);

        $this->assertArrayHasKey('ar', $alternates);
        $this->assertArrayHasKey('en', $alternates);
        $this->assertArrayHasKey('x-default', $alternates);
        $this->assertSame(route('platform.pricing'), $alternates['x-default']);
    }

    /** Same centrepiece on the official site: every advertised URL serves what it claims. */
    #[Test]
    public function test_every_official_site_url_serves_the_language_it_is_advertised_as(): void
    {
        foreach (['/platform/pricing', '/platform/features', '/platform/faq'] as $page) {
            $alternates = $this->alternatesOf($this->body($page));

            $this->assertNotSame([], $alternates, $page . ' published no alternates');

            foreach ($alternates as $hreflang => $href) {
                if ($hreflang === 'x-default') {
                    continue;
                }

                $this->assertSame(
                    $hreflang,
                    $this->documentLanguageOf($this->body($href)),
                    "{$page}: the page advertised as '{$hreflang}' at {$href} served another language"
                );
            }
        }
    }

    /**
     * `x-default` ON THE OFFICIAL SITE NAMES THE BARE URL, AND THE BARE URL'S OWN LANGUAGE IS
     * ASSERTED RATHER THAN ASSUMED.
     *
     * `SetLocate` resolves an anonymous visitor's locale from the super admin's own `language` row
     * before falling back to `en` — the platform's crawler-facing default is therefore a stored
     * value, not a constant. So the annotation is derived from the same source and this case proves
     * the two agree by moving that row.
     */
    #[Test]
    public function test_the_official_sites_default_annotation_agrees_with_what_the_bare_url_serves(): void
    {
        User::forceCreate([
            'name' => 'Operator',
            'email' => 'operator@example.test',
            'password' => bcrypt('x'),
            'type' => 'super admin',
            'created_by' => 1,
            'language' => 'ar',
            'email_verified_at' => now(),
        ]);

        \Illuminate\Support\Facades\Cache::forget('super_admin_details');

        $html = $this->body('/platform/pricing');

        $served = $this->documentLanguageOf($html);
        $alternates = $this->alternatesOf($html);

        $this->assertSame('ar', $served, 'premise: SetLocate really does read the operator row');

        $this->assertSame(
            route('platform.pricing'),
            $alternates[$served],
            'the bare URL is annotated as some language other than the one it serves'
        );
        $this->assertSame($alternates['x-default'], $alternates[$served]);
    }

    /** A documentation article is parameterised, so its canonical has to be rebuilt, not echoed. */
    #[Test]
    public function test_a_parameterised_official_site_page_annotates_its_own_url(): void
    {
        $response = $this->get('/platform/docs');

        $this->assertSame(200, $response->getStatusCode(), 'premise: the documentation index renders');

        $alternates = $this->alternatesOf($response->getContent());

        $this->assertSame(route('platform.docs.index'), $alternates['x-default'] ?? null);
    }

    /** The search page is deliberately off the surface, so it gains nothing. */
    #[Test]
    public function test_the_documentation_search_publishes_no_alternates(): void
    {
        $response = $this->get('/platform/docs/search?q=shipping');

        $this->assertSame(200, $response->getStatusCode(), 'premise: the search page renders');
        $this->assertSame([], $this->alternatesOf($response->getContent()));
    }
}
