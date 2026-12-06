<?php

namespace App\Support\Seo;

use App\Support\Storefront\StorefrontSeo;
use Illuminate\Http\Request;

/**
 * THE LOCALE-ADDRESSABLE PUBLIC URL.  `P03-MP-01(a)` / `GAP-117` / owner ruling on `J112`.
 * =================================================================================================
 *
 * THE OWNER REFUSED THE CLOSE, verbatim:
 *
 *     "Do not accept permanent single-language search visibility merely because the existing URL
 *      architecture is inconvenient. Complete the original Phase 03 multilingual SEO requirements
 *      using the existing storefront and official-site architecture. Support Arabic and English
 *      discoverability, correct canonical URLs, valid hreflang where applicable and tenant-aware
 *      sitemaps. PRESERVE EXISTING SHARED URLS AND USE A BACKWARD-COMPATIBLE URL STRATEGY. Do not
 *      claim hreflang or robots requirements are automatically irrelevant solely because the host
 *      is path-based."
 *
 * WHAT THE RULING SELECTS. `J112` costed four options; the constraint leaves exactly one.
 * A path prefix (`/{lang}/{slug}/…`) moves every published storefront link and the per-store
 * sitemap with it, which "preserve existing shared URLs" forbids. A subdomain per language is an
 * infrastructure and certificate decision on a host shared by every tenant. Declining is what the
 * first sentence refuses. **A query parameter is the only strictly ADDITIVE form**, and it is one
 * of the three shapes a language version is conventionally addressed by.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO OBJECTIONS `J112` RAISED AGAINST THIS OPTION ARE THE WORK, AND BOTH ARE BUILT.
 *
 *  (a) "a parameter-only variant is routinely treated as the same page" — only while the canonical
 *      collapses it. `StorefrontSeo::canonicalUrl()` previously dropped EVERY query parameter but
 *      a validated `page`, which would have canonicalised the Arabic URL onto the English one and
 *      made the annotation self-defeating. It now carries the locale, so each language version
 *      self-canonicalises and the two controls agree instead of contradicting each other.
 *
 *  (b) "it adds a second source of truth beside the cookie that `ThemeLanguage` would have to be
 *      taught to honour" — THERE ARE THREE RESOLVERS ON THE PUBLIC SURFACE, not one, and a change
 *      made in fewer than three does nothing on the surface it misses. Measured:
 *
 *        `SetLocate`                  appended to the whole `web` group (bootstrap/app.php) —
 *                                     the official site's resolver, and the panel's
 *        `ThemeLanguage`              route middleware on the storefront group, so it runs AFTER
 *                                     `SetLocate` and overrides it
 *        `ViewServiceProvider`'s      composes every storefront view and calls `App::setLocale()`
 *        storefront composer          again at RENDER time, so on a PAGE it has the last word
 *
 *      `ThemeLanguage`'s own docblock records why that third one matters: a page request composes
 *      the view, so the composer masked a tenancy defect in the middleware for months and only a
 *      JSON route exposed it. All three now delegate to `forRequest()` below, which is the shape
 *      that docblock demands — "two guards expressing the SAME rule is defence in depth; two
 *      guards expressing DIFFERENT rules is the defect above."
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE SET IS `ar` AND `en` AND NOT `resources/lang`'s FIFTEEN DIRECTORIES.
 *
 * `Utility::languages()` is the product's language list and is the wrong source here twice over:
 * it reads `auth()` (so it answers differently for a visitor, a merchant and the operator — the
 * guard-dependence CLAUDE.md warns about) and it reads the operator's `disable_lang` setting. An
 * hreflang set must be a function of the URL and the content, not of who is asking.
 *
 * `ar` and `en` are the two languages this product ships CONTENT for in both halves — the official
 * site's copy and the documentation corpus are bilingual Arabic/English by requirement, and
 * CLAUDE.md states the product itself as "Bilingual Arabic (RTL) and English (LTR)". The other
 * thirteen directories translate chrome only, with no bilingual content behind them, and an
 * hreflang naming a language version that is not really a version is the defect `J112` named.
 *
 * ON A STOREFRONT THE MERCHANT'S OWN COPY IS NOT TRANSLATED — product names, descriptions and
 * custom pages are stored once, in whatever language the merchant wrote them, and only the
 * surrounding chrome follows the locale. That is a RECOGNISED language-version shape, not a
 * degenerate one: translating the template while the primary content stays in one language is an
 * explicitly documented way to serve a multilingual audience, and it is what makes the Arabic
 * navigation, labels, forms and direction of an Arabic-reading shopper's page a real alternate
 * worth annotating. What it is NOT is a claim that the products are described in two languages,
 * and nothing here claims that.
 *
 * -------------------------------------------------------------------------------------------------
 * THE GATE. `SetLocate` runs on the ENTIRE `web` group, the merchant panel and the operator's
 * screens included. A URL locale honoured there unconditionally would let any link re-language
 * somebody's panel. `isPublicSeoRoute()` is the whole of the surface: the storefront routes that
 * are already classified indexable, plus the official site's own public pages. Everything else —
 * the panel, the basket, the checkout, a search result — resolves its locale exactly as it does
 * today, and `MultilingualLocaleResolutionTest` drives a panel screen to prove it.
 */
final class PublicLocales
{
    /**
     * The query-string key.
     *
     * `lang` is this application's own spelling for the same idea in two places already —
     * `LanguageController` names its parameter `$lang` and `Api\MerchantHelpController` reads
     * `$request->query('lang')` to pick an article's language — so this introduces no new
     * vocabulary. Measured before choosing it: no storefront or official-site GET route reads a
     * `lang` key for any other purpose, so the parameter was previously inert on every URL this
     * touches, which is what makes adding it additive rather than a change of meaning.
     */
    public const PARAMETER = 'lang';

    /**
     * The locales a public URL may name. See the class docblock for why it is these two.
     *
     * @var array<int,string>
     */
    public const LOCALES = ['ar', 'en'];

    /**
     * The official site's own public content pages.
     *
     * `platform.docs.search` IS DELIBERATELY ABSENT, for the reason `StorefrontSeo`'s
     * `WITHHELD_ROUTES` gives for `search.product`: a search URL is an unbounded query-shaped
     * address space, so giving it language versions multiplies crawl waste instead of reach. Its
     * locale resolution and its head are therefore unchanged by this work.
     *
     * Asserted to be real, public, GET routes by
     * `PublicLocalesTest::test_every_platform_site_route_name_is_a_real_public_get_route`, so a
     * rename cannot leave this list pointing at nothing.
     *
     * @var array<int,string>
     */
    public const PLATFORM_SITE_ROUTES = [
        'platform.home',
        'platform.features',
        'platform.pricing',
        'platform.onboarding',
        'platform.faq',
        'platform.contact',
        'platform.legal',
        'platform.docs.index',
        'platform.docs.category',
        'platform.docs.article',
    ];

    /**
     * The locale this URL names, or null when it names none.
     *
     * `query()` AND NOT `$request->lang`. The tenancy skill: `Request::__get` reads `all()` before
     * route parameters and `all()` is `array_replace_recursive($this->input(), $this->allFiles())`,
     * so the bag can be fed by a posted field or by a multipart FILE part named `lang` — the exact
     * shape of the defect recorded at D6 stage 1. The locale decides which `resources/lang`
     * directory the translator loads and it is the thing hreflang annotates, so it must come from
     * the URL and from nowhere else.
     *
     * The allowlist is the only thing that decides. A locale code reaches the translation loader
     * as a directory name, so `../`, a null byte and every other spelling answer null here by
     * being absent from `LOCALES` rather than by being recognised as hostile — which is the
     * safe-set form CLAUDE.md requires, since a list of dangerous spellings is always short by the
     * one nobody thought of.
     */
    public static function fromQuery(Request $request): ?string
    {
        $raw = $request->query(self::PARAMETER);

        if (! is_string($raw)) {
            return null;
        }

        $code = strtolower(trim($raw));

        return in_array($code, self::LOCALES, true) ? $code : null;
    }

    /**
     * Is this a value that may be published as an `hreflang` attribute?
     *
     * A conservative reading of a language tag: a 2-3 letter primary subtag, then any number of
     * short alphanumeric subtags (`ar`, `en`, `fr`, `ar-sy`, `zh-hans`). Narrower than BCP 47,
     * which also admits 4-8 letter registered primary subtags — none of which this product ships a
     * `resources/lang` directory for, and a tag nobody can serve is not one worth announcing.
     *
     * The direction of the error matters and is chosen: a REFUSED tag costs that store its
     * annotation, which is the state it was in before this work; an ACCEPTED junk tag costs it the
     * whole annotation anyway AND tells a crawler something false. So the conservative pattern is
     * the safe one in both directions.
     *
     * Note that language tags are case-insensitive in both `hreflang` and HTML's `lang`, so the
     * lowercasing `effectiveDefault()` performs cannot disagree with the page's own `<html lang>`
     * in any way a crawler can see — which is why a store whose column holds `AR` is annotated as
     * `ar` without that being a mismatch.
     */
    public static function isLanguageTag(string $code): bool
    {
        return preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/', $code) === 1;
    }

    /** Is this route one whose URL may carry a locale? See the class docblock's GATE paragraph. */
    public static function isPublicSeoRoute(?string $routeName): bool
    {
        if ($routeName === null) {
            return false;
        }

        return in_array($routeName, StorefrontSeo::INDEXABLE_ROUTES, true)
            || in_array($routeName, self::PLATFORM_SITE_ROUTES, true);
    }

    /**
     * The locale this REQUEST is addressed in, or null to leave the existing resolution alone.
     *
     * The one function all three resolvers call. Null is the "nothing to say" answer, so a caller
     * that receives it must keep the locale it would have resolved anyway — not substitute a
     * default, which would change behaviour on every URL that carries no parameter.
     */
    public static function forRequest(?Request $request = null): ?string
    {
        $request ??= request();

        if (! $request instanceof Request) {
            return null;
        }

        if (! self::isPublicSeoRoute($request->route()?->getName())) {
            return null;
        }

        return self::fromQuery($request);
    }

    /**
     * Which language the BARE URL serves — `ThemeLanguage` steps 3 and 4, as one function.
     *
     * Not restated anywhere else on purpose: the canonical, the alternate set and the three
     * resolvers must agree about which locale needs no parameter, and a duplicated ladder is the
     * hazard CLAUDE.md records for every duplicated figure. An empty `stores.default_language` is
     * a real state in the fixture data, which is why the platform fallback is part of the ladder
     * rather than a separate branch at each site.
     *
     * The answer is NOT restricted to `LOCALES`: a store whose default is a third language really
     * does serve that language at its bare URL, and saying otherwise would make the `x-default`
     * annotation a false statement.
     */
    public static function effectiveDefault(?string $storeLanguage): string
    {
        $code = strtolower(trim((string) $storeLanguage));

        if ($code !== '') {
            return $code;
        }

        $platform = strtolower(trim((string) config('platform.default_language', 'en')));

        return $platform !== '' ? $platform : 'en';
    }

    /**
     * WHICH LANGUAGE THE OFFICIAL SITE'S BARE URL SERVES TO A CRAWLER.
     *
     * NOT `config('platform.default_language')`, and that took measuring. `SetLocate` is the
     * official site's resolver and for a visitor with no session and no cookie — which is every
     * crawler — its ladder is:
     *
     *     Session('LANGUAGE')  ->  Cookie('LANGUAGE')  ->  the SUPER ADMIN's own `language` row
     *                                                      (Cache::remember('super_admin_details'))
     *                                                  ->  'en'
     *
     * So the platform's crawler-facing language is a STORED VALUE the operator can change, not a
     * constant. An `x-default` annotation built from the config key would therefore have claimed
     * `en` on a site serving Arabic the moment the operator's own row said `ar` — a false
     * statement in the one annotation whose whole job is to say which version is the fallback.
     *
     * The same cache key is read on purpose, so this answer cannot drift from the one `SetLocate`
     * acted on within a single request.
     * `MultilingualHreflangHeadTest::test_the_official_sites_default_annotation_agrees_with_what_the_bare_url_serves`
     * moves that row and asserts the page and the annotation still agree, which is the only check
     * that can see a drift between these two ladders.
     *
     * It is wrapped because the official site must render on an installation where no operator row
     * has been seeded: an exception here would turn the company's home page into a 500, which is
     * the rule `resources/views/platform/layout.blade.php` already applies to
     * `getSuperAdminAllSetting()`.
     */
    public static function officialSiteDefault(): string
    {
        try {
            $operator = \Illuminate\Support\Facades\Cache::remember(
                'super_admin_details',
                3600,
                static fn () => \App\Models\User::where('type', 'super admin')->first()
            );

            $language = strtolower(trim((string) ($operator->language ?? '')));
        } catch (\Throwable) {
            $language = '';
        }

        return $language !== '' ? $language : self::effectiveDefault('');
    }

    /**
     * The URL that serves `$locale`, given that `$default` is served by the bare URL.
     *
     * THE DEFAULT LOCALE RETURNS THE URL IT WAS HANDED, UNCHANGED. That is the backward-compatible
     * half of the strategy and it is the property `MultilingualUrlBackwardCompatibilityTest`
     * exists to prove: every address a merchant has already published keeps working, keeps its
     * handler and keeps its canonical identity, because for the store's own language this function
     * is the identity function.
     *
     * An existing `lang` is REPLACED rather than appended to, so building a locale URL twice is
     * idempotent and the default locale's form cannot end up carrying a contradiction.
     */
    public static function withLocale(string $url, string $locale, string $default): string
    {
        [$path, $query] = array_pad(explode('?', $url, 2), 2, null);

        $parameters = [];

        if (is_string($query) && $query !== '') {
            parse_str($query, $parameters);
        }

        unset($parameters[self::PARAMETER]);

        if ($locale !== $default) {
            $parameters[self::PARAMETER] = $locale;
        }

        $rebuilt = http_build_query($parameters);

        return $rebuilt === '' ? (string) $path : $path . '?' . $rebuilt;
    }

    /**
     * Every language version of this URL, keyed by its hreflang value.
     *
     * `x-default` names the BARE URL in every case — the address that existed before this work,
     * which is the one an unannotated crawler and every existing inbound link already use.
     *
     * EVERY `href` IS DISTINCT. `J112`: "emitting tags whose `href` does not vary is worse than
     * omitting them". That is a property of this function and
     * `PublicLocalesTest::test_the_alternate_set_names_a_distinct_url_for_every_locale` asserts it
     * rather than trusting it.
     *
     * The default locale comes FIRST, so the rendered block leads with the page's own language.
     *
     * `$onlyLocales` NARROWS THE CLAIM TO THE LANGUAGES THE PAGE IS REALLY IN, and null — the
     * default — means every locale, which is the behaviour every caller had before it existed.
     * `P03-MP-01`: this function is ROUTE-shaped. It knows a URL has two addressable forms and
     * nothing about whether the content behind them exists twice, which is true of every surface
     * on this site EXCEPT the documentation centre: `DocumentationLibrary::article()` falls back
     * across locales on purpose, so an English-only article is served, correctly and with a
     * notice, at its Arabic address — and this function then advertised `hreflang="ar"` for a page
     * in English, in the head and in the sitemap. **MEASURED as a red test before it was changed**
     * (`UntranslatedArticleLanguageVersionsTest`), against a one-language fixture, because the
     * shipped corpus is paired and cannot exhibit it.
     *
     * A LANGUAGE VERSION THAT IS NOT REALLY A VERSION IS THE DEFECT `J112` NAMED, one level in:
     * there the hrefs did not vary, here the href varies and the LANGUAGE does not. The remedy is
     * the same — state nothing rather than state something untrue.
     *
     * `x-default` IS KEPT WHATEVER THE FILTER SAYS, because it names an address and makes no claim
     * about a language. But a set holding ONLY `x-default` claims nothing at all, so it is returned
     * empty instead: one tag whose href duplicates a canonical is the shape `J112` rejects.
     *
     * @param  list<string>|null  $onlyLocales  the locales whose content really exists, or null for all
     * @return array<string,string> hreflang value => URL
     */
    public static function alternates(string $url, string $default, ?array $onlyLocales = null): array
    {
        /*
         * FAIL CLOSED ON A DEFAULT THAT IS NOT A LANGUAGE TAG, and this is a defect found in this
         * change by reading its own input source rather than by a failing test.
         *
         * MEASURED: `SettingController`'s settings writer is
         * `$default_language = $request->has('default_language') ? $request->default_language : 'en';`
         * assigned straight to `stores.default_language`, a plain nullable `string` column with no
         * validation and no allowlist anywhere on that path — so a merchant can store any bytes
         * they can post. `officialSiteDefault()` reads `users.language`, which is no stricter.
         *
         * The default locale is published as an `hreflang` ATTRIBUTE VALUE, and an `hreflang` that
         * is not a well-formed language tag makes a crawler discard the WHOLE annotation. So one
         * merchant's junk setting would have silently cost that store both of its language
         * versions, in the quiet direction where nothing fails and nobody is told.
         *
         * Returning the empty set is the same rule `StorefrontSeo::robotsDirectiveFor()` already
         * follows: when the truth cannot be stated, nothing is claimed. The CANONICAL still
         * renders, because a page's address is a fact that does not depend on its language.
         *
         * THE WRITER IS DELIBERATELY NOT CHANGED. It is another surface, more than one writer
         * reaches that column, and rows written before any rule would still exist — which is
         * CLAUDE.md's rule for a stored setting a page prints: validate where it is PRINTED, not
         * only where it is written.
         */
        if (! self::isLanguageTag($default)) {
            return [];
        }

        $bare = self::withLocale($url, $default, $default);

        /* Null means "no filter". An EMPTY array is a filter that admits nothing, and the two must
           not collapse: the second is reachable (an article in no locale) and must emit nothing. */
        $holds = static fn (string $locale): bool => $onlyLocales === null || in_array($locale, $onlyLocales, true);

        $alternates = $holds($default) ? [$default => $bare] : [];

        foreach (self::LOCALES as $locale) {
            if ($locale === $default || ! $holds($locale)) {
                continue;
            }

            $alternates[$locale] = self::withLocale($url, $locale, $default);
        }

        if ($alternates === []) {
            /* Only `x-default` would remain, and it claims no language. See the docblock. */
            return [];
        }

        $alternates['x-default'] = $bare;

        return $alternates;
    }
}
