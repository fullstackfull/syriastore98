<?php

namespace Tests\Feature\Storefront;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * NO LANGUAGE VALUE TAKES THE SITE DOWN.  `P03-MP-01` / `GAP-117`.
 * =================================================================================================
 *
 * `PHASE-03-MP-01-MULTILINGUAL-SEO.md` §8.7 reported, and did not fix, that a `default_language`
 * "containing a space or a `!` makes that store's whole storefront answer HTTP 500", adding that it
 * "is reachable by a merchant through a form that validates nothing, and it takes down only their
 * own shop".
 *
 * MEASURED 2026-12-05 THROUGH RENDERED PAGES, AND THE LAST CLAUSE IS WRONG — IT IS NOT ONLY THE
 * MERCHANT'S OWN SHOP AND IT DOES NOT NEED THE FORM.
 *
 *     GET /change-language-store/a!            302  (the storefront's own language switcher,
 *                                                    anonymous, no CSRF token, route parameter
 *                                                    written straight into the session AND a
 *                                                    1440-minute cookie with no validation)
 *     GET /{slug}/home          then           500
 *     GET /                     then           500
 *     GET /login                then           500
 *     GET /{slug}/sitemap.xml   then           500
 *
 * `SetLocate` is appended to the WHOLE `web` group, so one anonymous GET makes every page the
 * platform serves answer 500 for that visitor until the cookie expires — the storefront, the
 * official site, the login form and a signed-in merchant's entire panel. A GET needs no form and
 * no token, so any third-party page can fire it at a visitor with an `<img src>`.
 *
 * ROOT CAUSE, from the two throwing sites rather than from the symptom:
 *
 *     Illuminate\Translation\Translator::setLocale   throws on `/` and `\`
 *     Symfony\Component\Translation\Translator       ::assertValidLocale() throws on anything
 *                                                    outside its own accepted byte set
 *
 * So the defect is not "a space and a `!`": it is that five unvalidated inputs — a route
 * parameter, the session, the cookie, `users.language` and `stores.default_language` — reach
 * `App::setLocale()` at four sites on the `web` group. `App\Support\Localization\SafeLocale`
 * carries the measurement; this file drives the surfaces.
 *
 * BOTH DIRECTIONS, because a guard that refuses too much is the same defect with a different
 * symptom: every value that serves a language today must still serve exactly that language, which
 * is what `test_a_language_that_works_today_is_unchanged` asserts.
 *
 * -------------------------------------------------------------------------------------------------
 * MUTATION BATTERY: 10 reverts, 8 CAUGHT, 2 DECLARED SURVIVORS.
 * `tests/Support/bin/mutate-s-front-locale-outage.py` reverts each guard to the code that shipped
 * before this slice and names the case that must redden. It found a real hole on its first run:
 * reverting `SetLocate`'s one line left every case green, because the switch refusal now stops the
 * value entering the session at all, so nothing in the file was reading a session that already
 * held one — which is precisely the state of every visitor whose 1440-minute cookie was written
 * yesterday. `test_a_session_poisoned_before_the_guard_shipped_does_not_break_the_site` exists
 * because of that run, and it drives `/login` rather than a storefront page so that `SetLocate` is
 * the only guard in the path.
 *
 * The two survivors are declared rather than hidden:
 *
 *  1. `ThemeLanguage`'s addressed-locale guard. `PublicLocales::forRequest()` answers only from
 *     `PublicLocales::LOCALES` — `ar` or `en`, both acceptable — so NO input can distinguish the
 *     guarded line from the unguarded one. It is kept so that all three resolvers express one
 *     rule, which is `ThemeLanguage`'s own docblock's lesson, and it is unreachable by
 *     construction rather than untested by omission.
 *  2. The `trim($locale) === ''` limb of `SafeLocale::isAcceptable()`. EQUIVALENT MUTANT, measured:
 *     the accepted pattern is quantified `+`, so `''` and a whitespace-only value are already
 *     refused by the pattern alone. The limb states the intent the class docblock discusses (the
 *     empty column rendered `<html lang="">`) and changes no behaviour.
 */
class StorefrontLocaleOutageTest extends TestCase
{
    use RefreshDatabase;

    private function makeStore(string $slug, string $language): Store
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
            'name' => 'Shop ' . $slug,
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

    // ---------------------------------------------------------------------------------------------
    // 1. the anonymous switch route — the vector that reaches every surface
    // ---------------------------------------------------------------------------------------------

    /**
     * @return array<string,array{0:string}>
     */
    public static function hostileSwitchValueProvider(): array
    {
        return [
            'the reported value' => ['not a language!!'],
            'one disallowed byte' => ['a!'],
            'a space' => ['ar en'],
        ];
    }

    /**
     * THE ORACLE IS "UNCHANGED", NOT "200", and the first draft of this test got that wrong in a
     * way worth keeping: it asserted 200 on each surface and failed on `/`, which answers **302**
     * as its own ordinary behaviour (the front door redirects). Keying a refusal on a bare status
     * code is the trap CLAUDE.md records — and the stricter oracle is also the safer one here,
     * because "every surface answers 200 afterwards" could be satisfied by a guard that redirected
     * everything, while "every surface answers exactly what it answered before" cannot.
     */
    #[Test]
    #[DataProvider('hostileSwitchValueProvider')]
    public function test_the_storefront_language_switch_cannot_take_the_platform_down(string $hostile): void
    {
        $this->makeStore('outage-shop', 'en');

        $surfaces = ['/outage-shop/home', '/', '/login', '/outage-shop/sitemap.xml'];

        $before = [];

        foreach ($surfaces as $url) {
            $status = $this->get($url)->getStatusCode();

            $this->assertLessThan(500, $status, 'premise: ' . $url . ' is broken before the switch');

            $before[$url] = $status;
        }

        $this->get('/change-language-store/' . $hostile);

        foreach ($surfaces as $url) {
            $this->assertSame(
                $before[$url],
                $this->get($url)->getStatusCode(),
                $url . ' changed its answer after one anonymous GET to the language switch, which'
                . ' is how a visitor used to be locked out of every page of the platform'
            );
        }
    }

    /**
     * The junk must not be STORED either. Returning the visitor to a working page while leaving the
     * bad value in their session would only move the 500 to whichever request reads it next —
     * `PaymentService` reads the same cookie at three sites, and `EmailTemplateController` reads
     * `users.language`.
     */
    #[Test]
    public function test_a_refused_language_is_not_written_to_the_session(): void
    {
        $this->makeStore('outage-session', 'en');

        $this->get('/change-language-store/a!');

        $this->assertNotSame('a!', session('LANGUAGE'));
    }

    /**
     * ALL THREE SWITCH HANDLERS, because they are three copies of one body and a guard on one of
     * them leaves the other two writing the same session key that `SetLocate` reads on every
     * request of the `web` group. `change-languages/{lang}` is anonymous like the storefront's own;
     * `change-language/{lang}` sits behind `['auth','xss','setlocate','verified']` and is driven as
     * a verified merchant, which is the only principal that reaches it.
     */
    #[Test]
    public function test_no_language_switch_route_stores_a_value_the_translator_refuses(): void
    {
        $store = $this->makeStore('outage-routes', 'en');

        $this->get('/change-languages/a!');

        $this->assertNotSame('a!', session('LANGUAGE'), 'change-languages stored it');

        $merchant = User::where('email', 'outage-routes@example.test')->firstOrFail();

        $this->actingAs($merchant)->get('/change-language/a!');

        $this->assertNotSame(
            'a!',
            $merchant->fresh()->language,
            'change-language wrote users.language, which SetLocate reads on every request'
        );
    }

    /**
     * A SESSION OR COOKIE POISONED BEFORE THIS SLICE SHIPPED, which is the case the refusal above
     * cannot help with and the one the mutation battery found the suite blind to.
     *
     * The switch now refuses the value, so after this slice nothing new writes it — but a cookie
     * written yesterday lives 1440 minutes and a session row lives until it expires, so `SetLocate`
     * must survive reading one. `/login` is driven deliberately: it is NOT a storefront route, so
     * `ThemeLanguage` and the view composer do not run on it and `SetLocate` is the only guard in
     * the path. Reverting that one line turns this case red; with the storefront route it stayed
     * green, because two other guards covered for it.
     */
    #[Test]
    public function test_a_session_poisoned_before_the_guard_shipped_does_not_break_the_site(): void
    {
        $this->makeStore('outage-legacy', 'en');

        foreach (['/login', '/outage-legacy/home'] as $url) {
            $status = $this->withSession(['LANGUAGE' => 'a!'])
                ->withCookie('LANGUAGE', 'a!')
                ->get($url)
                ->getStatusCode();

            $this->assertLessThan(
                500,
                $status,
                $url . ' is still down for a visitor whose session or cookie already holds the value'
            );
        }
    }

    // ---------------------------------------------------------------------------------------------
    // 2. the merchant's own stored setting — §8.7 as reported
    // ---------------------------------------------------------------------------------------------

    /**
     * @return array<string,array{0:string}>
     */
    public static function hostileStoredLanguageProvider(): array
    {
        return [
            'the value §8.7 names' => ['not a language!!'],
            'one disallowed byte' => ['a!'],
            'a traversal' => ['ar/../en'],
        ];
    }

    #[Test]
    #[DataProvider('hostileStoredLanguageProvider')]
    public function test_a_stored_language_nobody_validated_does_not_close_the_shop(string $hostile): void
    {
        $this->makeStore('outage-stored', $hostile);

        $response = $this->get('/outage-stored/home');

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'the storefront is down for a value the merchant typed into a form that validates nothing'
        );

        $this->assertSame(
            'en',
            $this->documentLocaleOf((string) $response->getContent()),
            'the page rendered, but not in a language the translator can serve'
        );
    }

    /**
     * The empty column is a real state in the fixture data and it rendered `<html lang="">`, an
     * empty attribute value no crawler or screen reader can read. The ladder every other consumer
     * uses — `PublicLocales::effectiveDefault()` — has always treated it as "nothing chosen".
     */
    #[Test]
    public function test_an_empty_stored_language_does_not_render_an_empty_lang_attribute(): void
    {
        $this->makeStore('outage-empty', '');

        $html = (string) $this->get('/outage-empty/home')->getContent();

        $this->assertNotSame('', $this->documentLocaleOf($html));
    }

    // ---------------------------------------------------------------------------------------------
    // 3. the other direction — nothing that works today changes
    // ---------------------------------------------------------------------------------------------

    /**
     * @return array<string,array{0:string}>
     */
    public static function workingLanguageProvider(): array
    {
        return [
            'English' => ['en'],
            'Arabic' => ['ar'],
            'a shipped third language' => ['fr'],
            'a language NAME, which is not a tag and has always been served' => ['english'],
            'the three-part value measured at 200' => ['xx-YY-zz'],
            'a dot' => ['ar.en'],
        ];
    }

    #[Test]
    #[DataProvider('workingLanguageProvider')]
    public function test_a_language_that_works_today_is_unchanged(string $language): void
    {
        $this->makeStore('outage-ok', $language);

        $response = $this->get('/outage-ok/home');

        $this->assertSame(200, $response->getStatusCode());

        $this->assertSame(
            $language,
            $this->documentLocaleOf((string) $response->getContent()),
            'the guard changed the language of a store that was working, which is the same defect'
            . ' in the other direction'
        );
    }

    /** The switch still switches: the guard must not break the feature it is protecting. */
    #[Test]
    public function test_the_switch_still_switches(): void
    {
        $this->makeStore('outage-switch', 'en');

        $this->get('/change-language-store/ar');

        $this->assertSame('ar', session('LANGUAGE'), 'the switch stopped storing the choice');

        /*
         * THE COOKIE IS SENT EXPLICITLY, and that is a harness fact rather than a product one. The
         * handler calls `Cookie::queue()`, which sets a cookie on the RESPONSE; a browser would
         * return it on the next request and PHPUnit's client does not. The storefront view composer
         * reads `Cookie::get('LANGUAGE')` and no session key at all, so without this line the
         * follow-up page resolves the store default and the assertion below would read `en` against
         * perfectly correct code. (The hostile cases above need no such line: `SetLocate` reads the
         * SESSION first, which does persist, and that alone was enough to 500 every surface.)
         */
        $html = (string) $this->withCookie('LANGUAGE', 'ar')
            ->get('/outage-switch/home')
            ->getContent();

        $this->assertSame('ar', $this->documentLocaleOf($html));
    }
}
