<?php

namespace Tests\Unit\Seo;

use App\Support\Seo\PublicLocales;
use App\Support\Storefront\StorefrontSeo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE LOCALE-ADDRESSABLE URL, UNIT LEVEL.  `P03-MP-01(a)` / `GAP-117` / owner ruling `J112`.
 * =================================================================================================
 *
 * THE OWNER REFUSED THE CLOSE. Verbatim: *"Do not accept permanent single-language search
 * visibility merely because the existing URL architecture is inconvenient. Complete the original
 * Phase 03 multilingual SEO requirements using the existing storefront and official-site
 * architecture. … **Preserve existing shared URLs and use a backward-compatible URL strategy.**"*
 *
 * `J112` listed four options. The ruling's constraint selects exactly one of them:
 *
 *   1. per-language PATH PREFIX — "every storefront route gains a segment, so existing links, any
 *      external link a merchant has published, and the per-store sitemap all move".  REFUSED by
 *      "preserve existing shared URLs".
 *   2. per-language QUERY PARAMETER — the only option that is strictly ADDITIVE.  **CHOSEN.**
 *   3. per-language SUBDOMAIN — "the host is shared by every tenant and by the platform's own
 *      site, so it is an infrastructure and certificate decision".  Not engineering's to take.
 *   4. DECLINE and record that one language per store is indexed.  REFUSED by the ruling's first
 *      sentence.
 *
 * `J112`'s two objections to option 2 are the engineering work, not reasons to avoid it, and both
 * are asserted here and in `tests/Feature/Seo/`:
 *
 *   (a) *"a parameter-only variant is routinely treated as the same page"* — true only if the
 *       canonical collapses it. `StorefrontSeo::canonicalUrl()` now CARRIES the parameter, so each
 *       locale URL self-canonicalises (`MultilingualHreflangHeadTest`).
 *   (b) *"it adds a second source of truth beside the cookie that `ThemeLanguage` would have to be
 *       taught to honour"* — there are in fact THREE locale resolvers on the public surface, and
 *       `MultilingualLocaleResolutionTest` drives each one. This class is the single rule all three
 *       delegate to, which is the shape `ThemeLanguage`'s own docblock requires: *"two guards
 *       expressing the SAME rule is defence in depth; two guards expressing DIFFERENT rules is the
 *       defect above."*
 */
class PublicLocalesTest extends TestCase
{
    use RefreshDatabase;

    // ---------------------------------------------------------------------------------------------
    // 1. the parameter is parsed strictly, never trusted
    // ---------------------------------------------------------------------------------------------

    #[Test]
    #[DataProvider('acceptedSpellings')]
    public function test_a_supported_locale_is_read_from_the_query_string(string $raw, string $expected): void
    {
        $request = Request::create('/shop/home?' . PublicLocales::PARAMETER . '=' . urlencode($raw));

        $this->assertSame($expected, PublicLocales::fromQuery($request));
    }

    public static function acceptedSpellings(): array
    {
        return [
            'arabic' => ['ar', 'ar'],
            'english' => ['en', 'en'],
            'upper case' => ['AR', 'ar'],
            'padded' => [' en ', 'en'],
            /*
             * MEASURED, AND NOT WHAT THIS CASE WAS FIRST WRITTEN TO EXPECT. `?lang=en%00` arrives
             * as the raw bytes `en\0` (`Request::create('/x?lang=en%00')->query('lang')` is
             * `656e00` — probed, not assumed), and `trim()`'s default character list includes
             * `\0`, `\n`, `\r`, `\t` and `\v`. So the padding normalises away and the value is
             * accepted.
             *
             * THE FIRST DRAFT OF THIS FILE ASSERTED THE OPPOSITE AND WAS WRONG, so the invariant
             * that actually makes this safe is asserted directly below instead of being inferred
             * from a list of spellings: `in_array(..., LOCALES, true)` is strict, so whatever comes
             * back is BYTE-IDENTICAL to one of the two constants. A padded spelling therefore
             * cannot carry a byte past the allowlist — it either normalises to a constant or
             * answers null.
             */
            'a null byte, which trim() removes' => ["en\0", 'en'],
            'a newline, likewise' => ["\nar", 'ar'],
        ];
    }

    /**
     * THE STRUCTURAL INVARIANT, which is what makes the parse safe rather than the spelling list.
     *
     * Every accepted answer is byte-identical to a member of `LOCALES`, so no input can put a byte
     * of its own into the locale that reaches `App::setLocale()` and, through it, the translation
     * loader's `resources/lang/<code>` directory name. Driven over a corpus that mixes the
     * accepted, the normalising and the hostile.
     */
    #[Test]
    public function test_the_answer_is_always_one_of_the_declared_locales_or_null(): void
    {
        $corpus = [
            'ar', 'en', 'AR', ' en ', "en\0", "\nar", 'fr', '', '../../en', 'en/../ar',
            'ar-SY', 'EN;DROP', '0', 'ar ar', str_repeat('a', 300),
        ];

        $seen = [];

        foreach ($corpus as $raw) {
            $answer = PublicLocales::fromQuery(
                Request::create('/shop/home?' . PublicLocales::PARAMETER . '=' . urlencode($raw))
            );

            $this->assertTrue(
                $answer === null || in_array($answer, PublicLocales::LOCALES, true),
                'fromQuery() answered something that is not a declared locale: ' . var_export($answer, true)
            );

            $seen[$answer === null ? 'null' : $answer] = true;
        }

        // Reachability: the corpus must have exercised both directions, or this passes vacuously.
        $this->assertArrayHasKey('null', $seen);
        $this->assertArrayHasKey('ar', $seen);
        $this->assertArrayHasKey('en', $seen);
    }

    /**
     * EVERY REFUSAL IS A DIFFERENT KIND OF HOSTILE VALUE, and each must answer null rather than
     * reaching `App::setLocale()`. A locale code becomes a directory name in
     * `resources/lang/<code>` for the translation loader, so a traversal spelling that got through
     * would be a file-system question and not a cosmetic one. The allowlist is what makes that
     * unreachable; these cases are what prove the allowlist is the thing deciding.
     */
    #[Test]
    #[DataProvider('refusedSpellings')]
    public function test_anything_that_is_not_a_supported_locale_is_refused(string $query): void
    {
        $request = Request::create('/shop/home?' . $query);

        $this->assertNull(PublicLocales::fromQuery($request));
    }

    public static function refusedSpellings(): array
    {
        return [
            'absent' => ['utm_source=newsletter'],
            'empty' => ['lang='],
            'a locale the product ships no bilingual content for' => ['lang=fr'],
            'a traversal' => ['lang=../../en'],
            'a path' => ['lang=en/../ar'],
            'an array' => ['lang[]=ar'],
            'a locale with a region' => ['lang=ar-SY'],
            'nonsense' => ['lang=' . 'x'],
        ];
    }

    /**
     * THE PARAMETER IS READ FROM THE QUERY STRING AND NOT FROM THE BAG.
     *
     * The tenancy skill: `Request::__get` reads `all()` BEFORE route parameters, and `all()` is
     * `array_replace_recursive($this->input(), $this->allFiles())` — so `$request->lang` on a POST
     * can be a body field or even a multipart FILE part. `query()` reads the query string only.
     * This matters because the locale decides which `resources/lang` directory the translator
     * loads; it must come from the URL, which is the thing hreflang annotates, and from nothing
     * else.
     */
    #[Test]
    public function test_the_locale_comes_from_the_query_string_and_not_from_a_posted_body(): void
    {
        $request = Request::create('/shop/home', 'POST', [PublicLocales::PARAMETER => 'ar']);

        $this->assertSame('ar', $request->lang, 'premise: the bag really does carry it');
        $this->assertNull(PublicLocales::fromQuery($request), 'but the locale is not taken from there');
    }

    // ---------------------------------------------------------------------------------------------
    // 2. the URL algebra — the backward-compatibility core
    // ---------------------------------------------------------------------------------------------

    /**
     * THE DEFAULT LOCALE'S URL IS THE URL THAT EXISTS TODAY, BYTE FOR BYTE.
     *
     * This single property is what makes the strategy backward compatible: a store's own default
     * language keeps the bare URL, so every link a merchant has published, every inbound link and
     * every already-indexed URL keeps its address AND its canonical identity. Only the non-default
     * locale gets a new address, and that address did not exist before.
     */
    #[Test]
    public function test_the_default_locale_keeps_the_bare_url_unchanged(): void
    {
        $url = 'https://host.test/aleppo-soap/product/olive-bar';

        $this->assertSame($url, PublicLocales::withLocale($url, 'en', 'en'));
        $this->assertSame($url, PublicLocales::withLocale($url, 'ar', 'ar'));
    }

    #[Test]
    public function test_a_non_default_locale_gets_an_additive_parameter(): void
    {
        $this->assertSame(
            'https://host.test/aleppo-soap/home?lang=ar',
            PublicLocales::withLocale('https://host.test/aleppo-soap/home', 'ar', 'en')
        );
    }

    /**
     * `?page=2` IS PART OF A PAGINATED URL'S IDENTITY (`StorefrontSeo::PAGINATED_ROUTES`), so the
     * locale is added BESIDE it and the existing parameter is not disturbed — and the order is
     * fixed, because a canonical that varied its parameter order would be two canonicals.
     */
    #[Test]
    public function test_the_locale_is_added_beside_an_existing_query_parameter(): void
    {
        $this->assertSame(
            'https://host.test/aleppo-soap/product-list?page=2&lang=ar',
            PublicLocales::withLocale('https://host.test/aleppo-soap/product-list?page=2', 'ar', 'en')
        );
    }

    /** Idempotent: building the Arabic URL from the Arabic URL must not yield `?lang=ar&lang=ar`. */
    #[Test]
    public function test_building_a_locale_url_twice_does_not_duplicate_the_parameter(): void
    {
        $once = PublicLocales::withLocale('https://host.test/s/home', 'ar', 'en');

        $this->assertSame($once, PublicLocales::withLocale($once, 'ar', 'en'));
        $this->assertSame(
            'https://host.test/s/home',
            PublicLocales::withLocale($once, 'en', 'en'),
            'and the default locale STRIPS it rather than leaving a contradiction'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // 3. the alternate set — what hreflang will name
    // ---------------------------------------------------------------------------------------------

    /**
     * EVERY `href` IN THE SET IS DISTINCT, which is the whole point. `J112`: *"emitting tags whose
     * `href` does not vary is worse than omitting them"* — so this is asserted as a property of the
     * set rather than hoped for.
     */
    #[Test]
    #[DataProvider('storeDefaults')]
    public function test_the_alternate_set_names_a_distinct_url_for_every_locale(string $default, array $expected): void
    {
        $alternates = PublicLocales::alternates('https://host.test/s/home', $default);

        $this->assertSame($expected, $alternates);

        $hrefs = array_values(array_diff_key($alternates, ['x-default' => true]));
        $this->assertSame($hrefs, array_unique($hrefs), 'two language annotations named the same URL');
    }

    public static function storeDefaults(): array
    {
        return [
            'an English store' => ['en', [
                'en' => 'https://host.test/s/home',
                'ar' => 'https://host.test/s/home?lang=ar',
                'x-default' => 'https://host.test/s/home',
            ]],
            'an Arabic store' => ['ar', [
                'ar' => 'https://host.test/s/home',
                'en' => 'https://host.test/s/home?lang=en',
                'x-default' => 'https://host.test/s/home',
            ]],
            'a store whose default is a third language' => ['fr', [
                'fr' => 'https://host.test/s/home',
                'ar' => 'https://host.test/s/home?lang=ar',
                'en' => 'https://host.test/s/home?lang=en',
                'x-default' => 'https://host.test/s/home',
            ]],
        ];
    }

    /** `x-default` is the bare URL in every case: it is the address that existed before this work. */
    #[Test]
    public function test_x_default_always_names_the_url_that_already_existed(): void
    {
        foreach (['en', 'ar', 'de'] as $default) {
            $this->assertSame(
                'https://host.test/s/home',
                PublicLocales::alternates('https://host.test/s/home', $default)['x-default']
            );
        }
    }

    // ---------------------------------------------------------------------------------------------
    // 4. the effective default — the same ladder the three resolvers use
    // ---------------------------------------------------------------------------------------------

    /**
     * `ThemeLanguage`'s steps 3 and 4, restated as one function so the canonical, the alternate set
     * and the resolver cannot disagree about which language the bare URL serves. An empty
     * `stores.default_language` is a real state in the fixture data — that is why step 4 exists.
     */
    #[Test]
    #[DataProvider('effectiveDefaults')]
    public function test_the_effective_default_follows_the_stores_own_column_then_the_platform(
        ?string $column,
        string $expected
    ): void {
        config(['platform.default_language' => 'en']);

        $this->assertSame($expected, PublicLocales::effectiveDefault($column));
    }

    public static function effectiveDefaults(): array
    {
        return [
            'the store chose Arabic' => ['ar', 'ar'],
            'the store chose English' => ['en', 'en'],
            'the store chose a third language' => ['fr', 'fr'],
            'the store chose nothing' => ['', 'en'],
            'the column is null' => [null, 'en'],
            'padded and upper case' => [' AR ', 'ar'],
        ];
    }

    #[Test]
    public function test_the_platform_default_is_honoured_when_the_store_has_none(): void
    {
        config(['platform.default_language' => 'ar']);

        $this->assertSame('ar', PublicLocales::effectiveDefault(''));
        $this->assertSame('en', PublicLocales::effectiveDefault('en'), 'the store still outranks it');
    }

    // ---------------------------------------------------------------------------------------------
    // 5. the gate — which routes the URL locale applies to
    // ---------------------------------------------------------------------------------------------

    /**
     * THE GATE IS WHAT KEEPS THE MERCHANT PANEL OUT OF THIS. `SetLocate` is appended to the WHOLE
     * `web` group (`bootstrap/app.php`), so a URL locale honoured unconditionally there would let a
     * query parameter re-language the panel and the operator's screens. The locale URL exists for
     * the public, crawlable surface and the gate says so by name.
     */
    #[Test]
    public function test_the_public_surface_is_exactly_the_indexable_storefront_plus_the_official_site(): void
    {
        foreach (StorefrontSeo::INDEXABLE_ROUTES as $name) {
            $this->assertTrue(
                PublicLocales::isPublicSeoRoute($name),
                "an indexable storefront route is not on the public locale surface: {$name}"
            );
        }

        foreach (PublicLocales::PLATFORM_SITE_ROUTES as $name) {
            $this->assertTrue(PublicLocales::isPublicSeoRoute($name));
        }
    }

    #[Test]
    #[DataProvider('routesOffTheSurface')]
    public function test_a_route_that_is_not_public_content_is_not_locale_addressable(?string $name): void
    {
        $this->assertFalse(PublicLocales::isPublicSeoRoute($name));
    }

    public static function routesOffTheSurface(): array
    {
        return [
            'the merchant dashboard' => ['dashboard'],
            'the settings screen' => ['setting.index'],
            'a platform operator screen' => ['platform.stores.index'],
            'the storefront checkout' => ['checkout'],
            'the storefront basket' => ['page.cart'],
            'a storefront search result' => ['search.product'],
            'the documentation search' => ['platform.docs.search'],
            'an unnamed route' => [null],
        ];
    }

    /**
     * REACHABILITY, in both directions. A classified name that no route answers to would make the
     * gate pass vacuously; the census trap CLAUDE.md records is a set assertion that is satisfied
     * by two empty arrays.
     */
    #[Test]
    public function test_every_platform_site_route_name_is_a_real_public_get_route(): void
    {
        $this->assertNotSame([], PublicLocales::PLATFORM_SITE_ROUTES);

        foreach (PublicLocales::PLATFORM_SITE_ROUTES as $name) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, "no route answers to the name {$name}");
            $this->assertContains('GET', $route->methods(), "{$name} is not a GET route");
            $this->assertNotContains(
                'auth',
                $route->gatherMiddleware(),
                "{$name} is behind authentication, so it is not public content"
            );
        }
    }
}
