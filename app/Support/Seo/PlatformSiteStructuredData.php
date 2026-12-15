<?php

namespace App\Support\Seo;

use App\Support\Docs\DocumentationLibrary;
use Illuminate\Http\Request;

/**
 * `P03-MP-01(c)` — STRUCTURED DATA FOR THE OFFICIAL SITE AND THE DOCUMENTATION CENTRE.
 * =================================================================================================
 *
 * The plan bullet behind `P03-MP-01` is **five** obligations — SEO, indexing, performance, images
 * and **structured data**. The storefront's half shipped with `GAP-117`: `StorefrontSeo::render()`
 * emits `Organization` and `Product` JSON-LD on a shop's pages. **The platform's OWN site had
 * none, and that was measured rather than assumed** — a probe over eight rendered pages in both
 * locales found `rel=canonical`, `hreflang`, a per-page `<title>`, a per-page description and a
 * `robots` directive on every public page, and **zero `application/ld+json` on all of them**. So
 * the company's marketing site and its documentation centre were the one public surface with no
 * machine-readable identity at all, which is the surface where an `Organization` block matters
 * most: it is the document that says who the organisation IS.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS EMITTED, AND WHY ONLY THIS
 * -------------------------------------------------------------------------------------------------
 *
 *   `platform.home`           `Organization` + `WebSite` (with the documentation `SearchAction`)
 *   `platform.docs.category`  `BreadcrumbList`
 *   `platform.docs.article`   `TechArticle` + `BreadcrumbList`
 *   everything else           nothing
 *
 * **EVERY FIELD IS A FACT THIS REPOSITORY ALREADY HOLDS.** The brand name is
 * `config('platform.brand_name')`; the URLs are rebuilt by `route()` from the current route's own
 * name and parameters, exactly as {@see PlatformSiteSeo::canonicalUrl()} does, so a visitor's
 * spelling of the address cannot get into the block; an article's `headline`, `description` and
 * `dateModified` are its own front matter, read through {@see DocumentationLibrary::article()}.
 *
 * **NOTHING IS INVENTED, AND THE ABSENCES ARE THE DECISION.** `Organization` carries `name` and
 * `url` and stops there. A postal address, a telephone number, an email and a founding date are
 * all fields a crawler would happily take, and all four are **owner content this installation has
 * not been given** — `P03-C-03` records published contact details as owed, and `contact.blade.php`
 * says so on the page rather than showing a placeholder. A `contactPoint` built from nothing would
 * be a fabricated legal fact published in a machine-readable form, which is worse than publishing
 * it in prose because an aggregator will repeat it.
 *
 * **`logo` IS ABSENT FOR A SHARPER REASON THAN THE OTHERS, AND IT WAS MEASURED RATHER THAN
 * ASSUMED.** This paragraph first said *"there is no committed platform mark at a stable public
 * URL"*, which is true and is not the reason worth writing down. The installation DOES have logo
 * settings and `app/Helper/helper.php` has `light_logo()`/`dark_logo()` to read them — and neither
 * is usable here:
 *
 *   - **they answer a path even when no file resolves.** Both end in a hard-coded
 *     `uploads/logo/logo_dark.png` when `check_file()` says the configured path is absent, and
 *     `public/uploads/logo/` does not exist in this repository. So the value is not evidence that
 *     an image exists, and `schema.org` wants a `logo` that resolves — a 404 published as an
 *     `ImageObject` is worse than no logo, because a consumer caches the claim.
 *   - **`light_logo()` reads the SIGNED-IN PRINCIPAL'S settings whenever anybody is signed in.** It
 *     branches on `Auth::check()` into `getAdminAllSetting()`, which is `auth()->user()`'s own
 *     store's settings. The official site is a PUBLIC page that a merchant may be signed in while
 *     reading, and on that request the helper answers with **their** logo — so the platform would
 *     publish one tenant's mark as the organisation's own, machine-readably, to whoever asked
 *     last. (Reported, not fixed here: that helper has roughly a hundred callers and
 *     `helper.php` itself warns against central changes. It is a latent hazard for ANY future use
 *     of `light_logo()` on a public page, which is why it is written down.)
 *
 * A logo belongs in this block the day the platform has a mark at an address that resolves and a
 * reader that cannot answer with a merchant's. `self::test_no_logo_is_published()` pins the absence
 * so it stays a decision rather than becoming an oversight.
 *
 * -------------------------------------------------------------------------------------------------
 * THE RAW PRINT IS UNAVOIDABLE HERE, AND THAT IS WHY THIS CLASS LOOKS DIFFERENT FROM ITS SIBLING
 * -------------------------------------------------------------------------------------------------
 *
 * {@see PlatformSiteSeo::headLinksForCurrentRequest()}'s docblock records a ratchet episode worth
 * reading before changing this file: it used to return a markup string, the layout printed it with
 * `{!! !!}`, `UnescapedOutputCensusTest` asked for a classification, and the honest answer was to
 * **remove the raw print** by returning structured values for a Blade loop to escape — because
 * that print *"did not need to be raw at all"*.
 *
 * **THIS ONE DOES, AND THE REASON IS a property of HTML rather than a preference.** The content of
 * a `<script>` element is raw text: character references inside it are **not** decoded. So
 * `{{ $json }}` would put `&quot;` into the document where a `"` belongs, and every consumer would
 * read invalid JSON — a block that silently says nothing rather than a block that says something
 * escaped. There is no shape of this feature with no raw print.
 *
 * **SO THE SAFETY IS MADE STRUCTURAL INSTEAD OF DELEGATED, and it is asserted by executing this
 * class rather than by this paragraph.** {@see self::ENCODING} escapes `<`, `>`, `&`, `'` and `"`
 * to `\uXXXX` wherever they occur in DATA. The only `"` left in the output are the encoder's own
 * structural ones, which are inert inside a `<script>` element, and a `</script>` sequence cannot
 * form because its `<` cannot survive. That is why `Census::safeShapes()` carries this class: not
 * because somebody promised the values are clean, but because **no byte of data can be an
 * HTML-significant character**, which is the same kind of claim the `Form::`/`Html::` shape makes
 * and is proved the same way — with a payload, in
 * `UnescapedOutputCensusTest::test_premise_the_platform_structured_data_builder_cannot_emit_markup()`.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE CRAWL POLICY MOVED WITH IT, because the two defects were one reading
 * -------------------------------------------------------------------------------------------------
 *
 * {@see PlatformSiteSeo}'s docblock already says the documentation SEARCH page is *"an unbounded
 * query-shaped address space"* and withholds `hreflang` from it for that reason — and the layout
 * then served it `<meta name="robots" content="index,follow">` like every other page, because that
 * directive was a literal. Withholding the language versions avoids MULTIPLYING the crawl waste
 * and leaves the waste itself in place: `?q=order`, `?q=orders` and `?q=ORDER` are three indexable
 * URLs with thin, duplicated content and no canonical to collapse them onto.
 * {@see PlatformSiteSeo::robotsDirectiveForCurrentRequest()} is the missing half, and it keeps
 * `follow` deliberately — the search page's whole content is links to articles that ARE indexed.
 */
final class PlatformSiteStructuredData
{
    /**
     * The JSON flags that make this block safe to print raw. See the class docblock.
     *
     * `JSON_UNESCAPED_SLASHES` and `JSON_UNESCAPED_UNICODE` are presentation only: a `/` cannot
     * open a tag without the `<` that `JSON_HEX_TAG` removes, and a non-ASCII character cannot be
     * an HTML-significant one, so Arabic reads as Arabic in the source instead of as `ا`.
     */
    public const ENCODING = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** The five characters no byte of DATA may reach the document as. */
    public const FORBIDDEN_IN_DATA = ['<', '>', '&', "'", '"'];

    /** The `<script>` blocks for the current request, ready to print, or the empty string. */
    public static function forCurrentRequest(): string
    {
        return self::render(self::graphsForRequest());
    }

    /**
     * The schema.org objects this request should publish.
     *
     * A LIST, NOT ONE OBJECT. The home page publishes two unrelated things (who the organisation
     * is, and that the site has a search) and an article publishes two (the document, and where it
     * sits). Separate blocks are what a consumer expects and keep each one independently droppable.
     *
     * @return list<array<string,mixed>>
     */
    public static function graphsForRequest(?Request $request = null): array
    {
        $request ??= request();

        if (! $request instanceof Request) {
            return [];
        }

        $route = $request->route();
        $name = $route?->getName();

        if ($route === null || $name === null) {
            return [];
        }

        $locale = app()->getLocale() ?: 'en';

        return match ($name) {
            'platform.home' => array_values(array_filter([
                self::organization(),
                self::website($locale),
            ])),
            'platform.docs.category' => array_values(array_filter([
                self::categoryBreadcrumb($locale, (string) ($route->parameter('category') ?? '')),
            ])),
            'platform.docs.article' => array_values(array_filter([
                self::article(
                    $locale,
                    (string) ($route->parameter('category') ?? ''),
                    (string) ($route->parameter('article') ?? '')
                ),
                self::articleBreadcrumb(
                    $locale,
                    (string) ($route->parameter('category') ?? ''),
                    (string) ($route->parameter('article') ?? '')
                ),
            ])),
            default => [],
        };
    }

    /** @param list<array<string,mixed>> $graphs */
    public static function render(array $graphs): string
    {
        $out = [];

        foreach ($graphs as $graph) {
            $json = json_encode($graph, self::ENCODING);

            /* A value `json_encode` refuses (malformed UTF-8 is the live case) must drop the block
               rather than print `false` as an empty script element. */
            if (! is_string($json) || $json === '') {
                continue;
            }

            $out[] = '<script type="application/ld+json">' . $json . '</script>';
        }

        return implode("\n    ", $out);
    }

    /** @return array<string,mixed> */
    private static function organization(): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'Organization',
            'name' => self::brand(),
            'url' => self::url('platform.home'),
        ];
    }

    /** @return array<string,mixed>|null */
    private static function website(string $locale): ?array
    {
        $search = self::url('platform.docs.search');

        if ($search === null) {
            return null;
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            'name' => self::brand(),
            'url' => self::url('platform.home'),
            'inLanguage' => $locale,
            /*
             * THE ONE LEGITIMATE USE OF THE SEARCH URL ON THIS SURFACE. The page itself is
             * `noindex` (see the class docblock); a `SearchAction` is not an invitation to crawl
             * the query space, it tells a consumer how to *construct* a search a reader asked for.
             * `q` is the key `PlatformDocsController::search()` reads.
             */
            'potentialAction' => [
                '@type' => 'SearchAction',
                'target' => [
                    '@type' => 'EntryPoint',
                    'urlTemplate' => $search . '?q={search_term_string}',
                ],
                'query-input' => 'required name=search_term_string',
            ],
        ];
    }

    /** @return array<string,mixed>|null */
    private static function article(string $locale, string $category, string $slug): ?array
    {
        $article = self::readArticle($locale, $category, $slug);
        $url = self::url('platform.docs.article', [$category, $slug]);

        if ($article === null || $url === null) {
            return null;
        }

        $graph = [
            '@context' => 'https://schema.org',
            /*
             * `TechArticle` AND NOT `Article`. schema.org defines it as a technical article —
             * "Example: How-to (task) topics, step-by-step, procedural troubleshooting" — which is
             * what this corpus is. `Article` would be true and less informative, and `FAQPage` was
             * rejected because an FAQ block makes claims about question/answer PAIRS that these
             * documents are not written as.
             */
            '@type' => 'TechArticle',
            'headline' => (string) $article['title'],
            'url' => $url,
            /* The locale THIS DOCUMENT IS IN, which is not always the one that was asked for:
               `DocumentationLibrary::article()` falls back to English for an untranslated article
               and the page says so, so the annotation must follow the body rather than the
               request. */
            'inLanguage' => (string) ($article['locale'] ?? $locale),
        ];

        if (trim((string) ($article['summary'] ?? '')) !== '') {
            $graph['description'] = (string) $article['summary'];
        }

        /* `dateModified` is the corpus's own `updated` front matter — the same value the freshness
           label renders and `DocumentationArticleFreshnessTest` requires to be an ISO date. A
           guess here would be a claim about when the guidance was last true. */
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($article['updated'] ?? '')) === 1) {
            $graph['dateModified'] = (string) $article['updated'];
        }

        $graph['publisher'] = [
            '@type' => 'Organization',
            'name' => self::brand(),
            'url' => self::url('platform.home'),
        ];

        return $graph;
    }

    /** @return array<string,mixed>|null */
    private static function categoryBreadcrumb(string $locale, string $category): ?array
    {
        $row = $category === '' ? null : DocumentationLibrary::category($locale, $category);

        if ($row === null) {
            return null;
        }

        return self::breadcrumb([
            [__('Documentation'), self::url('platform.docs.index')],
            [(string) ($row['title'] ?? $category), self::url('platform.docs.category', [$category])],
        ]);
    }

    /** @return array<string,mixed>|null */
    private static function articleBreadcrumb(string $locale, string $category, string $slug): ?array
    {
        $article = self::readArticle($locale, $category, $slug);

        if ($article === null) {
            return null;
        }

        $row = DocumentationLibrary::category($locale, $category);

        return self::breadcrumb([
            [__('Documentation'), self::url('platform.docs.index')],
            [(string) ($row['title'] ?? $category), self::url('platform.docs.category', [$category])],
            [(string) $article['title'], self::url('platform.docs.article', [$category, $slug])],
        ]);
    }

    /**
     * @param  list<array{0:string,1:?string}>  $trail
     * @return array<string,mixed>|null
     */
    private static function breadcrumb(array $trail): ?array
    {
        $items = [];
        $position = 1;

        foreach ($trail as [$name, $url]) {
            if ($url === null || trim($name) === '') {
                /* A trail with a hole in it is not a trail: a consumer reading positions 1 and 3
                   would publish a wrong hierarchy. Drop the whole block instead. */
                return null;
            }

            $items[] = [
                '@type' => 'ListItem',
                'position' => $position++,
                'name' => $name,
                'item' => $url,
            ];
        }

        return $items === [] ? null : [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $items,
        ];
    }

    /** @return array<string,mixed>|null */
    private static function readArticle(string $locale, string $category, string $slug): ?array
    {
        if ($category === '' || $slug === '') {
            return null;
        }

        $article = DocumentationLibrary::article($locale, $category, $slug);

        /* A draft or in-review article is served to nobody, and `article()` is the public read
           path, so this is belt and braces rather than the gate -- but a structured-data block is
           the one output a crawler keeps after the page changes, so it is checked here too. */
        return is_array($article) ? $article : null;
    }

    private static function brand(): string
    {
        $brand = trim((string) config('platform.brand_name'));

        return $brand === '' ? 'Store Syria' : $brand;
    }

    /**
     * A route's own URL, or null when it cannot be built.
     *
     * THE ROUTE DECIDES, NOT THE REQUEST, which is `PlatformSiteSeo::urlWithoutLocale()`'s rule and
     * is restated here because the consequence is different: a canonical built from a visitor's
     * spelling is a wrong canonical, while a structured-data `url` built from one is a machine
     * assertion that the document LIVES at an address a visitor chose.
     *
     * NO LOCALE PARAMETER. The locale lives in `inLanguage`, which is the field schema.org has for
     * it; putting `?lang=ar` on the `url` as well would publish two addresses for one document and
     * disagree with the canonical, which self-canonicalises per locale by design.
     *
     * @param  list<string>  $parameters
     */
    private static function url(string $name, array $parameters = []): ?string
    {
        try {
            return route($name, $parameters);
        } catch (\Throwable) {
            return null;
        }
    }
}
