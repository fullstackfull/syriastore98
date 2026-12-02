<?php

namespace App\Support\Seo;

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

    /** The `<head>` block, or '' when there is nothing to say. */
    public static function markupForCurrentRequest(): string
    {
        return self::forRequest()?->render() ?? '';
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

        return $url === null ? [] : PublicLocales::alternates($url, PublicLocales::officialSiteDefault());
    }

    /**
     * `e()` on every attribute value. `route()` percent-encodes, so neither a canonical nor an
     * alternate can currently carry a quote — but the storefront's own `metaKeywordSetting()`
     * carried an unescaped interpolation into a quoted attribute until GAP-118 measured three
     * injected elements out of it, and relying on a caller's encoding is how that survived. The
     * layout prints this string raw, so the escaping belongs here.
     */
    public function render(): string
    {
        $lines = [];

        $canonical = $this->canonicalUrl();

        if ($canonical !== null) {
            $lines[] = '<link rel="canonical" href="' . e($canonical) . '">';
        }

        foreach ($this->alternateUrls() as $hreflang => $href) {
            $lines[] = '<link rel="alternate" hreflang="' . e($hreflang) . '" href="' . e($href) . '">';
        }

        return $lines === [] ? '' : "\n    " . implode("\n    ", $lines) . "\n";
    }
}
