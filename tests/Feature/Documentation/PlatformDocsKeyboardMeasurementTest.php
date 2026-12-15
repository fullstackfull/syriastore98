<?php

namespace Tests\Feature\Documentation;

use App\Support\Seo\PlatformSiteSeo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * P03-D-07 — THE CAPTURE STAGE OF THE DOCUMENTATION CENTRE'S KEYBOARD MEASUREMENT.
 * =================================================================================================
 *
 * `P03-D-07`'s requirement is "establish... accessibility" for the documentation centre, and the
 * row's own `Gap` field states the limit of what had been measured: *"Automated-only. Keyboard
 * order, focus management and label quality unmeasured, as the project itself states."* The
 * evidence behind it is an axe run — 0 WCAG A/AA nodes over four surfaces in four combinations —
 * and `PHASE-03-M7-INTEGRATION.md` §7 says plainly that *"zero axe violations is not an
 * accessibility pass. axe automates roughly a third of WCAG."*
 *
 * THE THREE NAMED THINGS ARE NOT WHAT AXE CHECKS, AND NONE OF THEM IS READABLE FROM BLADE.
 *
 *   - TAB ORDER is produced by the engine from the DOM, `tabindex`, `display`, `visibility`,
 *     `inert` and the layout. In RTL it is not the mirror of the LTR answer: a row that reads
 *     correctly left-to-right can tab in a sequence that makes no sense right-to-left. The docs
 *     centre is a three-column layout (breadcrumb, aside of 15 categories, article) in two
 *     directions, which is exactly the shape where this goes wrong.
 *
 *   - FOCUS MANAGEMENT is `:focus-visible`, which matches only for KEYBOARD focus — so
 *     `element.focus()` from script does not test it, and a rule declared in a stylesheet is not a
 *     ring that is VISIBLE against the thing it is drawn on (WCAG 1.4.11). This surface has an
 *     `auto` colour scheme, so the ring must clear 3:1 in BOTH appearances, against two different
 *     backdrops.
 *
 *   - LABEL QUALITY is the COMPUTED accessible name from the browser's own accessibility tree. It
 *     is the only instrument that can tell a `for` that resolves from a `for` that merely looks
 *     right, and the only one that sees an icon-only link for what it is.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THIS FILE EXISTS SEPARATELY FROM THE BROWSER HALF
 * -------------------------------------------------------------------------------------------------
 *
 * `tests/Support/bin/check-platform-docs-keyboard-live.cjs` drives the browser. This file is the
 * stage that produces the documents it drives, and it is A TEST THAT ALWAYS RUNS rather than a
 * conditionally-skipped one, because a skip would break the declared outcome set (CLAUDE.md §3).
 * What it asserts on every run is the PREMISE every browser reading downstream depends on; what it
 * additionally does, when `SS_DOCS_HTML_DIR` is set, is write those documents out.
 *
 * FOUR PREMISES, EACH BECAUSE A CAPTURE CAN LIE WHILE ANSWERING 200.
 *
 *  1. THE LANDED PATH, as exactly 200 and never a 3xx. A redirect that has been followed is also a
 *     page: another workstream found four committed evidence images that are photographs of the
 *     dashboard rather than the screen they were captioned with.
 *
 *  2. THE SURFACE. Asserted through the CANONICAL URL the layout emits, which is per-page and in
 *     one uniform shape, plus each view's own structural marker. The canonical comes from
 *     `PlatformSiteSeo::headLinksForCurrentRequest()`, i.e. from the route — so a capture named
 *     `article` whose canonical says `search` cannot pass, and a locale-dependent heading never
 *     has to be matched as prose.
 *
 *  3. THE DIRECTION, per case, because an Arabic capture that silently rendered LTR would report
 *     the LTR tab order twice and the RTL column would be a copy with a different name.
 *
 *  4. THE COLOUR SCHEME IS `auto`. `platform/layout.blade.php` sets `data-ss-theme="auto"` unless
 *     the operator has forced dark, and `auto` is the design system's name for "follow
 *     `prefers-color-scheme`". The browser half switches appearance with Playwright's
 *     `colorScheme`, which paints nothing at all if the document is pinned — so the dark half of
 *     the run would be a second light reading wearing a dark label. Asserted here rather than
 *     there, because the cause is in this document.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE SCRIPTS ARE KEPT, AND NOTHING IS FETCHED
 * -------------------------------------------------------------------------------------------------
 *
 * This is the opposite of the merchant-panel capture, which strips `<script>` because the settings
 * page's own AJAX deletes the panel on failure; and it needs none of the storefront capture's
 * Tailwind premise, because the platform site loads no runtime JIT. `PlatformAssetsAreLocalTest`
 * already fails the build if this layout ever references another origin, and the two stylesheets
 * that paint every ring and every backdrop measured downstream are asserted present here: a focus
 * indicator read without `store-syria-ds.css` is read against a cascade no reader ever sees.
 */
class PlatformDocsKeyboardMeasurementTest extends TestCase
{
    /**
     * The four public surfaces of the centre, with the marker only that one carries.
     *
     * `search` is driven WITH a query rather than empty, and that is the measurement rather than a
     * convenience: the empty state renders a sentence, while a result page renders the list of
     * links a reader actually tabs through. The query is per-locale because the search matches
     * words as they are written and does not search across languages — the page's own
     * `ss-ps-help` line says so.
     */
    private const SURFACES = [
        'index' => [
            'path' => 'platform/docs',
            'marker' => 'class="ss-ps-hero"',
            'why' => 'the hero block, which no other docs surface renders',
        ],
        'category' => [
            'path' => 'platform/docs/getting-started',
            'marker' => 'class="ss-ps-doccards"',
            'why' => 'the card list of a category\'s articles',
        ],
        'article' => [
            'path' => 'platform/docs/getting-started/create-your-first-store',
            'marker' => 'class="ss-ps-prose"',
            'why' => 'the rendered article body, which only an article page has',
        ],
        'search' => [
            'path' => 'platform/docs/search',
            'query' => ['en' => 'order', 'ar' => 'طلب'],
            'indexable' => false,
            'marker' => 'role="search"',
            'why' => 'the search landmark; the form is included elsewhere, so the canonical is '
                . 'what separates this surface from a category page',
        ],
    ];

    /** @return array<string, array{0: string}> */
    public static function locales(): array
    {
        return ['en' => ['en'], 'ar' => ['ar']];
    }

    /**
     * Written as one case per locale rather than one per surface so that a capture directory is
     * either complete for a direction or visibly missing it: a per-surface case can leave three of
     * four files behind and the browser half would measure whatever happened to be written.
     */
    #[Test]
    #[DataProvider('locales')]
    public function test_every_captured_docs_surface_is_the_surface_and_the_direction_it_claims(
        string $locale
    ): void {
        $dir = getenv('SS_DOCS_HTML_DIR') ?: null;

        if ($dir !== null && ! is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }

        foreach (self::SURFACES as $surface => $spec) {
            $url = '/' . $spec['path'];

            if (isset($spec['query'])) {
                $url .= '?q=' . urlencode($spec['query'][$locale]);
            }

            $response = $this->withSession(['LANGUAGE' => $locale])->get($url);

            /* 1. THE LANDED PATH, as exactly 200. A 302 to the front page is a successful HTTP
                  exchange that renders a real page somewhere else. */
            $this->assertSame(200, $response->getStatusCode(), sprintf(
                '%s answered %d, so whatever a browser would measure here is not the %s surface.',
                $url, $response->getStatusCode(), $surface
            ));

            $html = (string) $response->getContent();

            /* 2a. THE SURFACE, through the HEAD the layout computes from the ROUTE NAME.
                  AND THE EXPECTED HEAD IS NOT THE SAME FOR ALL FOUR, which is why this reads from
                  the spec rather than from one template. `platform.docs.search` is deliberately
                  absent from `PublicLocales::PLATFORM_SITE_ROUTES`: a result page is a reader's
                  query, so it is `noindex,follow` and carries no canonical at all. A premise that
                  demanded a canonical on every docs page would be asserting the crawl trap that
                  `P03-MP-01` §7A closed. So the three indexable surfaces are keyed on their own
                  canonical, and search is keyed on the directive that replaced it. */
            if (($spec['indexable'] ?? true) === true) {
                $canonical = url($spec['path']);

                $this->assertStringContainsString(
                    '<link rel="canonical" href="' . $canonical . '">',
                    $html,
                    sprintf(
                        '%s did not emit the canonical for %s. The canonical is this premise\'s '
                        . 'per-surface marker, and without it a capture cannot be told apart '
                        . 'from another docs page that shares its chrome.',
                        $url, $canonical
                    )
                );

                $this->assertStringContainsString(
                    '<meta name="robots" content="' . PlatformSiteSeo::ROBOTS_PUBLIC . '">',
                    $html,
                    "{$url} is an indexable surface and did not say so."
                );
            } else {
                $this->assertStringContainsString(
                    '<meta name="robots" content="' . PlatformSiteSeo::ROBOTS_PRIVATE . '">',
                    $html,
                    "{$url} is a reader's own query and must not invite a crawler. If this has "
                    . 'changed, the crawl trap closed by `P03-MP-01` §7A is open again and this '
                    . 'capture is not the surface this case believes it is.'
                );

                $this->assertStringNotContainsString('rel="canonical"', $html,
                    "{$url} emits a canonical. A search result page has no canonical form — the "
                    . 'query is the reader\'s, not the site\'s.');
            }

            /* 2b. AND THE VIEW'S OWN MARKER, because the canonical is emitted by the layout and
                   would still be correct if the content section rendered nothing at all. That is
                   not a hypothetical here: CLAUDE.md records two views that rendered perfect
                   chrome, HTTP 200 and an EMPTY CONTENT AREA in all four combinations. */
            $this->assertStringContainsString($spec['marker'], $html, sprintf(
                '%s rendered without %s (%s), so the %s surface\'s own content is not in this '
                . 'capture even though its chrome is.',
                $url, $spec['marker'], $spec['why'], $surface
            ));

            /* 3. THE DIRECTION. */
            $expectedDir = $locale === 'ar' ? 'rtl' : 'ltr';

            $this->assertMatchesRegularExpression(
                '/<html[^>]*\bdir="' . $expectedDir . '"/',
                $html,
                sprintf(
                    '%s did not render dir="%s", so a %s reading taken from this capture would be '
                    . 'the other direction\'s reading under this one\'s name.',
                    $url, $expectedDir, strtoupper($expectedDir)
                )
            );

            $this->assertMatchesRegularExpression(
                '/<html[^>]*\blang="' . $locale . '"/',
                $html,
                "{$url} did not declare lang=\"{$locale}\"."
            );

            /* 4. THE COLOUR SCHEME IS NOT PINNED, so the dark half of the browser run really
                  repaints. See the docblock: a pinned document makes `colorScheme: 'dark'` a
                  no-op and the dark figures become a copy of the light ones. */
            $this->assertStringContainsString('data-ss-theme="auto"', $html, sprintf(
                '%s is not in the `auto` colour scheme, so Playwright\'s prefers-color-scheme '
                . 'switch paints nothing and the dark readings downstream would be light '
                . 'readings with a dark label.',
                $url
            ));

            /* The two stylesheets that carry every ring and every backdrop measured downstream. */
            foreach (['css/store-syria-ds.css', 'css/store-syria-platform.css'] as $sheet) {
                $this->assertStringContainsString($sheet, $html,
                    "{$url} does not load {$sheet}, so a focus indicator measured from this "
                    . 'capture would be measured against a cascade no reader sees.');
            }

            if ($dir !== null) {
                file_put_contents(
                    rtrim($dir, '/') . "/docs-{$surface}-{$locale}.html",
                    $html
                );
            }
        }
    }

    /**
     * THE SEARCH CAPTURE REALLY HOLDS RESULTS, in both languages.
     *
     * Its own premise, separate from the loop above, because the failure is silent: a query that
     * matches nothing renders the "Nothing matched that" sentence inside the same chrome, with the
     * same canonical and the same marker, and the keyboard measurement would then be of a form and
     * an aside with no result list in the tab order at all. The Arabic term is the one that makes
     * this worth asserting — the search folds Arabic orthography but does not translate, so an
     * English query on the Arabic page is a legitimate way to get an empty page.
     */
    #[Test]
    #[DataProvider('locales')]
    public function test_the_search_capture_has_results_to_tab_through(string $locale): void
    {
        $query = self::SURFACES['search']['query'][$locale];

        $html = (string) $this->withSession(['LANGUAGE' => $locale])
            ->get('/platform/docs/search?q=' . urlencode($query))
            ->getContent();

        $this->assertStringContainsString('class="ss-ps-doccards"', $html,
            "The {$locale} search capture uses the query \"{$query}\" and it matched nothing, so "
            . 'the page in the capture directory is an empty state. The keyboard reading from it '
            . 'would carry no result links, and would be reported as the search surface.');
    }
}
