<?php

namespace App\Support\Seo;

use App\Support\Docs\DocumentationLibrary;
use Illuminate\Http\Request;

/**
 * THE OFFICIAL SITE'S CANONICAL URL AND LANGUAGE VERSIONS.  `P03-MP-01(a)` / `GAP-117`.
 * =================================================================================================
 *
 * The owner's ruling names both halves of the public surface — *"using the existing storefront and
 * **official-site** architecture"* — so the company's own marketing site and its bilingual
 * documentation centre get the same two controls the storefront already has.
 *
 * MEASURED BEFORE THIS CLASS EXISTED, in `resources/views/platform/layout.blade.php`'s `<head>`:
 * a `<title>`, a `<meta name="description">` and `<meta name="robots" content="index,follow">`,
 * and **zero `rel=canonical`, zero `rel=alternate` and zero `hreflang`** on any of the eleven
 * public pages. So the official site invited crawlers in and then told them nothing about which
 * address a page is, or that it exists in two languages.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS A CLASS AND ONE BLADE LINE, NOT MARKUP IN THE LAYOUT.
 *
 * `platform/layout.blade.php` is `@extends`ed by every page of the site, so it is the right seam —
 * but the rules (which routes are public content, how a locale URL is spelled, which language the
 * bare URL serves) are the SAME rules the storefront applies, and a second copy of them in Blade
 * would be a second thing to keep in step. `App\Support\Seo\PublicLocales` is the single authority
 * and this class is the thin adapter that hands the layout a string.
 *
 * THE ROUTE DECIDES, NOT THE GUARD AND NOT THE REQUEST'S OWN PATH. The same discipline
 * `StorefrontSeo::forRequest()` applies: the canonical is REBUILT from the route's name and
 * parameters, so a parameterised documentation article canonicalises to the address `route()`
 * generates rather than to whatever spelling the visitor arrived on, and every query parameter is
 * dropped except the locale. `utm_*`, `fbclid` and a documentation search's `q` are not part of
 * which page this is.
 *
 * NOTHING IS EMITTED FOR A ROUTE THAT IS NOT ON `PublicLocales::PLATFORM_SITE_ROUTES`. The
 * documentation SEARCH page is the live case and is deliberately absent from that list, so it is
 * served exactly as it is today — a search URL is an unbounded query-shaped address space, and
 * giving it language versions multiplies crawl waste instead of reach.
 */
final class PlatformSiteSeo
{
    /** What the site's own public content says. The value every page carried as a literal. */
    public const ROBOTS_PUBLIC = 'index,follow';

    /** What anything else on this layout says. See {@see self::robotsDirectiveForCurrentRequest()}. */
    public const ROBOTS_PRIVATE = 'noindex,follow';

    private function __construct(
        private readonly string $routeName,
        /** @var array<string,mixed> */
        private readonly array $routeParameters,
        private readonly ?string $addressedLocale,
    ) {
    }

    /** The SEO facts for an official-site request, or null when this is not one. */
    public static function forRequest(?Request $request = null): ?self
    {
        $request ??= request();

        if (! $request instanceof Request) {
            return null;
        }

        $route = $request->route();
        $name = $route?->getName();

        if ($route === null || $name === null) {
            return null;
        }

        if (! in_array($name, PublicLocales::PLATFORM_SITE_ROUTES, true)) {
            return null;
        }

        return new self($name, $route->parameters(), PublicLocales::forRequest($request));
    }

    /**
     * The `<head>` links for the current request, as DATA rather than as markup.
     *
     * IT RETURNED A MARKUP STRING UNTIL THE BLOCKING UNIT GATE OBJECTED, AND THE OBJECTION WAS
     * RIGHT. The layout printed it with `{!! !!}`, which made it the 2,355th raw print in
     * `resources/views` — and `UnescapedOutputCensusTest` requires every one of those to be safe
     * by shape or carry a disposition. Two ways out were available and only one of them is honest:
     *
     *   - declare a new "safe shape" for this class, or add an inventory entry. Both are true
     *     statements (every value went through `e()`), but both ALSO move that census's five
     *     measured totals and the documents that quote them, for a print that did not need to be
     *     raw at all;
     *   - return a `Htmlable` and print it with `{{ }}`. That would have RENDERED the same markup
     *     while making the census blind to it, because `e()` returns a Htmlable's markup
     *     unescaped. That is evading a ratchet, which CLAUDE.md names as the thing not to do.
     *
     * So the markup moved into the layout as an ordinary escaped loop: there is now NO raw print,
     * the escaping is Blade's own rather than this class's, and the census's totals are untouched
     * because nothing was added to count. A ratchet asking for a classification was answered by
     * removing the thing it was classifying.
     *
     * @return list<array{rel:string,hreflang?:string,href:string}>
     */
    public static function headLinksForCurrentRequest(): array
    {
        return self::forRequest()?->headLinks() ?? [];
    }

    /**
     * `P03-MP-01(b)` — the `<meta name="robots">` directive for the current request.
     *
     * THIS CLASS'S OWN DOCBLOCK NAMED THE DEFECT AND STOPPED ONE STEP SHORT OF IT. It says the
     * documentation SEARCH page is *"an unbounded query-shaped address space"* and withholds the
     * language versions from it because *"giving it language versions multiplies crawl waste
     * instead of reach"* — which is right, and which leaves the waste itself in place. The layout
     * served every page `index,follow` from a literal, so `?q=order`, `?q=orders` and `?q=ORDER`
     * were three indexable addresses with thin duplicated content and, by this class's own design,
     * **no canonical to collapse them onto**. Withholding the multiplier is not the same as
     * declining the invitation.
     *
     * `noindex,follow` AND NOT `noindex,nofollow`. The search page's entire content is links to
     * articles that ARE indexed, so `follow` is what makes it useful to a crawler at all; a
     * `nofollow` would discard the one thing on the page worth having.
     *
     * KEYED ON THE SAME LIST AS EVERYTHING ELSE HERE, which is what makes this safe to extend: a
     * page added to `PublicLocales::PLATFORM_SITE_ROUTES` becomes indexable, carries a canonical
     * and carries language versions in one edit, and a page left off it gets none of the three.
     * Three facts that must agree cannot drift apart when they are read from one place.
     *
     * MEASURED FIRST: exactly eleven views `@extends('platform.layout')`, and exactly ONE of them
     * — `platform/docs/search.blade.php` — is not on that list, so this directive changes one page
     * and the platform-site SEO tests drive both halves of the split: a listed page indexable,
     * the one off-list page private.
     */
    public static function robotsDirectiveForCurrentRequest(): string
    {
        return self::forRequest() === null ? self::ROBOTS_PRIVATE : self::ROBOTS_PUBLIC;
    }

    /**
     * This page's address with no locale on it — the one that existed before this work, and the
     * one every language version is derived from.
     *
     * Null when the route cannot be rebuilt, because a wrong canonical is worse than none. That is
     * reachable: `route()` throws for a parameter set it cannot satisfy.
     */
    private function urlWithoutLocale(): ?string
    {
        try {
            return route($this->routeName, $this->routeParameters);
        } catch (\Throwable) {
            return null;
        }
    }

    public function canonicalUrl(): ?string
    {
        $url = $this->urlWithoutLocale();

        if ($url === null || $this->addressedLocale === null) {
            return $url;
        }

        return PublicLocales::withLocale($url, $this->addressedLocale, PublicLocales::officialSiteDefault());
    }

    /** @return array<string,string> hreflang => href */
    public function alternateUrls(): array
    {
        $url = $this->urlWithoutLocale();

        return $url === null ? [] : PublicLocales::alternates(
            $url,
            PublicLocales::officialSiteDefault(),
            $this->localesWithContent()
        );
    }

    /**
     * `P03-MP-01` — THE LANGUAGES THIS PAGE'S CONTENT REALLY EXISTS IN, or null for "all of them".
     *
     * EVERY OFFICIAL-SITE PAGE BUT ONE IS BILINGUAL BY CONSTRUCTION: its prose is `__()` keys in
     * both catalogues, so the Arabic version exists whenever the English one does and there is
     * nothing to check. Returning null for those is not laziness — it is the statement that the
     * question does not arise, and it keeps `alternates()` behaving for them exactly as it did.
     *
     * A DOCUMENTATION ARTICLE IS THE EXCEPTION, because its content is a FILE and a file can be
     * absent: `DocumentationLibrary::article()` then serves the other language with a notice, and
     * an `hreflang` built from the route alone would advertise a version that is not one. Measured
     * red first, against a one-language fixture, in
     * `tests/Feature/Seo/UntranslatedArticleLanguageVersionsTest`.
     *
     * A CATEGORY IS DELIBERATELY NOT FILTERED, and the reason is the schema rather than a judgement
     * call: a category page's own text is a translated title from `DocumentationLibrary`'s map plus
     * the list of its articles, and `published()` already DROPS a category with no published
     * articles in that locale — so a category page that renders in a locale has content in it. The
     * one shape this leaves is a category whose articles are all one-language, where the listing is
     * Arabic chrome over English titles; that is the fallback's own documented posture and not a
     * missing page.
     *
     * @return list<string>|null
     */
    private function localesWithContent(): ?array
    {
        if ($this->routeName !== 'platform.docs.article') {
            return null;
        }

        $category = $this->routeParameters['category'] ?? null;
        $article = $this->routeParameters['article'] ?? null;

        if (! is_string($category) || ! is_string($article)) {
            return null;
        }

        return DocumentationLibrary::localesHolding($category, $article);
    }

    /**
     * The canonical link and the language versions, in the order a reader of the head would expect.
     *
     * NO ESCAPING HAPPENS HERE, on purpose, and that is the difference from the storefront's
     * `StorefrontSeo::render()`: that one is appended to a string the four storefront layouts print
     * raw, so it must escape its own attributes. This one hands structured values to a Blade loop
     * whose `{{ }}` escapes them — one escaping layer, belonging to the framework, in the place a
     * reader of the template can see it. `route()` percent-encodes, so no value can currently carry
     * a quote in any case; the layer is there because GAP-118 measured three injected elements out
     * of exactly this kind of head interpolation in `metaKeywordSetting()`.
     *
     * @return list<array{rel:string,hreflang?:string,href:string}>
     */
    public function headLinks(): array
    {
        $links = [];

        $canonical = $this->canonicalUrl();

        if ($canonical !== null) {
            $links[] = ['rel' => 'canonical', 'href' => $canonical];
        }

        foreach ($this->alternateUrls() as $hreflang => $href) {
            $links[] = ['rel' => 'alternate', 'hreflang' => (string) $hreflang, 'href' => $href];
        }

        return $links;
    }
}
