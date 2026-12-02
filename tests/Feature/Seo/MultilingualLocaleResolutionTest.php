<?php

namespace Tests\Feature\Seo;

use App\Http\Middleware\SetLocate;
use App\Http\Middleware\ThemeLanguage;
use App\Models\Store;
use App\Models\User;
use App\Support\Seo\PublicLocales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE LOCALE URL IS HONOURED BY ALL THREE RESOLVERS.  `P03-MP-01(a)` / `GAP-117`.
 * =================================================================================================
 *
 * `J112`'s second objection to the query-parameter option was that it "adds a second source of
 * truth beside the cookie that `ThemeLanguage` would have to be taught to honour". MEASURED, and
 * the objection understated it: there are **THREE** locale resolvers on the public surface and they
 * run in this order, each overwriting the last.
 *
 *     SetLocate                       appended to the WHOLE `web` group (bootstrap/app.php:47)
 *     ThemeLanguage                   route middleware on routes/customer.php's storefront group,
 *                                     so it runs AFTER SetLocate and overrides it
 *     ViewServiceProvider's composer  composes every storefront view and calls App::setLocale()
 *                                     AGAIN at render time, so on a PAGE it has the last word
 *
 * `ThemeLanguage`'s own docblock is the reason this file drives all three rather than one: a page
 * request composes the view, so the composer silently corrected the middleware's answer and a
 * cross-tenant locale defect survived until a JSON route exposed it. A change made in fewer than
 * three places is invisible on the surface it misses — the same shape as the four copies of
 * `front_end/layouts/app.blade.php`.
 *
 * TWO INDEPENDENT ORACLES PER PAGE, each reading a different resolver:
 *
 *     <html lang="…">                 `app()->getLocale()`, i.e. whichever resolver ran last
 *     <html dir="…">                  the layout's `($currantLang == 'ar' || $currantLang == 'he')
 *                                     ? 'rtl' : 'ltr'`, i.e. the COMPOSER's own variable, which is
 *                                     not the locale at all
 *
 * A change that satisfied only the first would render an Arabic document laid out left to right.
 * Both are asserted on every locale case.
 *
 * THE SECOND ORACLE WAS WRONG IN THIS FILE'S FIRST DRAFT AND THE FOUR-COPY RULE IS WHY.
 * It asserted `rtl-main-style.css`, which is how the `resources/views` FALLBACK copy of
 * `front_end/layouts/app.blade.php` switches direction — and that copy is the one a store never
 * renders. All THREE theme copies (stylique, greentic, techzonix) carry `dir=` on `<html>` instead
 * and none of them loads `rtl-main-style.css` at all; `config('theme.active')` is `stylique`, so
 * even a themeless store renders a theme copy. The draft therefore failed on its own PREMISE case —
 * an Arabic store's bare URL, which has always been correct — rather than on the change under
 * test. CLAUDE.md's "a layout-level storefront change must be made four times" has a reading side:
 * a layout-level ASSERTION must be made against the copy that paints.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS DELIBERATELY NOT DONE, because each would move a published URL or a published link:
 *
 *  - NO COOKIE IS WRITTEN. The URL decides the locale for the request that names it and for nothing
 *    else. Writing `LANGUAGE` here would make one storefront link re-language the merchant's own
 *    PANEL on their next request — `SetLocate` reads that same cookie for the panel — which is a
 *    cross-surface side effect no part of this requirement asks for. The product's existing
 *    language switch still writes the cookie and still works.
 *
 *  - NO INTERNAL LINK IS REWRITTEN. A page reached as `?lang=ar` goes on emitting the bare links it
 *    emits today; rewriting them is precisely the "move every published URL" change the owner's
 *    ruling forbids. Discovery of the Arabic set does not depend on it: every page's head names its
 *    alternates and every sitemap entry carries them, which is what a crawler follows.
 */
class MultilingualLocaleResolutionTest extends TestCase
{
    use RefreshDatabase;

    private Store $english;

    private Store $arabic;

    protected function setUp(): void
    {
        parent::setUp();

        $this->english = $this->makeStore('Aleppo Soap House', 'locale-store-en', 'en');
        $this->arabic = $this->makeStore('متجر الصابون', 'locale-store-ar', 'ar');
    }

    private function makeStore(string $name, string $slug, string $language): Store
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

        return $store;
    }

    private function documentLocaleOf(string $html): ?string
    {
        return preg_match('/<html[^>]*\slang="([^"]*)"/i', $html, $m) === 1 ? $m[1] : null;
    }

    private function documentDirectionOf(string $html): ?string
    {
        return preg_match('/<html[^>]*\sdir="([^"]*)"/i', $html, $m) === 1 ? $m[1] : null;
    }

    private function body(string $url): string
    {
        $response = $this->get($url);

        $this->assertSame(200, $response->getStatusCode(), $url . ' did not answer 200');

        return $response->getContent();
    }

    // ---------------------------------------------------------------------------------------------
    // 1. the storefront page — every resolver, both directions
    // ---------------------------------------------------------------------------------------------

    /**
     * THE FINDING THE OWNER'S RULING IS ANSWERING, stated as a premise rather than as prose: a
     * crawler carries no cookie, so the BARE URL is deterministic and serves exactly one language —
     * the store's own. That is what made the Arabic half unindexable, and it is unchanged here,
     * which is the backward-compatible half.
     */
    #[Test]
    public function test_the_bare_url_serves_the_stores_own_language_as_it_always_has(): void
    {
        $english = $this->body('/' . $this->english->slug . '/home');

        $this->assertSame('en', $this->documentLocaleOf($english));
        $this->assertSame('ltr', $this->documentDirectionOf($english));

        $arabic = $this->body('/' . $this->arabic->slug . '/home');

        $this->assertSame('ar', $this->documentLocaleOf($arabic));
        $this->assertSame('rtl', $this->documentDirectionOf($arabic));
    }

    /** THE NEW HALF: the non-default language now has an address of its own that really serves it. */
    #[Test]
    public function test_the_locale_url_serves_arabic_on_an_english_store(): void
    {
        $html = $this->body('/' . $this->english->slug . '/home?lang=ar');

        $this->assertSame('ar', $this->documentLocaleOf($html), 'app()->getLocale() did not follow the URL');
        $this->assertSame(
            'rtl',
            $this->documentDirectionOf($html),
            'the view composer still answered with the store default, so the Arabic page is laid out left-to-right'
        );
    }

    #[Test]
    public function test_the_locale_url_serves_english_on_an_arabic_store(): void
    {
        $html = $this->body('/' . $this->arabic->slug . '/home?lang=en');

        $this->assertSame('en', $this->documentLocaleOf($html));
        $this->assertSame('ltr', $this->documentDirectionOf($html));
    }

    /**
     * THE URL OUTRANKS THE COOKIE, and it has to: the `href` in an `hreflang` annotation is a
     * promise that THAT address serves THAT language. A cookie that could override it would make
     * the promise conditional on who is asking, and the same URL would then carry two different
     * documents — which is the one thing a canonical and an alternate set cannot survive.
     */
    #[Test]
    public function test_the_url_outranks_the_visitors_cookie(): void
    {
        $html = $this->withCookie('LANGUAGE', 'en')
            ->get('/' . $this->english->slug . '/home?lang=ar')
            ->getContent();

        $this->assertSame('ar', $this->documentLocaleOf($html));
        $this->assertSame('rtl', $this->documentDirectionOf($html));
    }

    /** NO REGRESSION: with no parameter, the cookie decides exactly as it does today. */
    #[Test]
    public function test_without_the_parameter_the_cookie_still_decides(): void
    {
        $html = $this->withCookie('LANGUAGE', 'ar')
            ->get('/' . $this->english->slug . '/home')
            ->getContent();

        $this->assertSame('ar', $this->documentLocaleOf($html));
    }

    /** An unsupported value changes nothing — the page is the page that exists today. */
    #[Test]
    public function test_an_unsupported_locale_value_leaves_the_page_exactly_as_it_was(): void
    {
        $plain = $this->body('/' . $this->english->slug . '/home');
        $probed = $this->body('/' . $this->english->slug . '/home?lang=fr');

        $this->assertSame('en', $this->documentLocaleOf($probed));
        $this->assertSame($this->documentLocaleOf($plain), $this->documentLocaleOf($probed));
    }

    // ---------------------------------------------------------------------------------------------
    // 2. the official site
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_official_site_is_locale_addressable(): void
    {
        $arabic = $this->body('/platform/pricing?lang=ar');

        $this->assertSame('ar', $this->documentLocaleOf($arabic));
        $this->assertSame('rtl', $this->documentDirectionOf($arabic));

        $english = $this->body('/platform/pricing?lang=en');

        $this->assertSame('en', $this->documentLocaleOf($english));
        $this->assertSame('ltr', $this->documentDirectionOf($english));
    }

    // ---------------------------------------------------------------------------------------------
    // 3. the gate — the panel and the operator's screens are untouched
    // ---------------------------------------------------------------------------------------------

    /**
     * `SetLocate` IS APPENDED TO THE WHOLE `web` GROUP, so without the route gate a query parameter
     * on any URL would re-language the merchant panel and the operator's screens. Driven as a
     * DIRECT middleware call against a request bound to a real panel route: an HTTP test would need
     * that screen's whole plan-and-module premise, and CLAUDE.md records that such a premise
     * failing produces a 200 on the dashboard that a status assertion photographs as success.
     */
    #[Test]
    public function test_a_panel_route_does_not_take_its_locale_from_the_url(): void
    {
        foreach (['dashboard', 'setting.index', 'platform.stores.index'] as $name) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, "premise: {$name} is a real route");

            app()->setLocale('en');

            $this->runThrough(new SetLocate(), $route, '/whatever?lang=ar');

            $this->assertSame(
                'en',
                app()->getLocale(),
                "{$name} took its locale from the URL — the public-surface gate is not holding"
            );
        }
    }

    /**
     * And the storefront's own non-public routes likewise: a basket or a checkout is not public
     * content, so its locale resolution is unchanged.
     */
    #[Test]
    public function test_a_storefront_route_that_is_not_public_content_does_not_take_the_url_locale(): void
    {
        $route = Route::getRoutes()->getByName('page.cart');

        $this->assertNotNull($route);
        $this->assertFalse(PublicLocales::isPublicSeoRoute('page.cart'), 'premise: the basket is withheld');

        app()->setLocale('en');

        $this->runThrough(new ThemeLanguage(), $route, '/' . $this->english->slug . '/cart?lang=ar');

        $this->assertSame('en', app()->getLocale());
    }

    /**
     * THE MIDDLEWARE LEG ON ITS OWN. On a page the composer has the last word, so this is the only
     * case that can see `ThemeLanguage`'s own answer — which is what a controller's `__()` calls
     * read while it builds a flash message or a redirect, before any view is composed.
     */
    #[Test]
    public function test_the_storefront_middleware_itself_honours_the_locale_url(): void
    {
        $route = Route::getRoutes()->getByName('landing_page');

        $this->assertNotNull($route);

        app()->setLocale('en');

        $this->runThrough(new ThemeLanguage(), $route, '/' . $this->english->slug . '/home?lang=ar');

        $this->assertSame('ar', app()->getLocale());
    }

    /** Runs one middleware over a request bound to a real route, and returns nothing but its effect. */
    private function runThrough(object $middleware, \Illuminate\Routing\Route $route, string $uri): void
    {
        $request = Request::create($uri);
        $request->setRouteResolver(fn () => $route);

        $middleware->handle($request, fn () => new Response('ok'));
    }
}
