<?php

namespace Tests\Feature\Seo;

use App\Support\Docs\DocumentationLibrary;
use App\Support\Seo\PlatformSiteSeo;
use App\Support\Seo\PublicLocales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P03-MP-01(b)` AND `(c)` — ON THE RENDERED PAGE, WHICH IS THE ONLY PLACE THESE TWO ARE TRUE.
 * =================================================================================================
 *
 * A canonical, an `hreflang`, a `robots` directive and a JSON-LD block are claims made to a
 * machine that will never run this test suite. Every one of them is emitted by a Blade layout from
 * a value a class computed, and this project has already recorded both halves of that seam failing
 * silently: a layout that `@yield`s printed nothing for two views handed a `$slot` (HTTP 200,
 * perfect chrome, empty content), and a `curl` probe reported `dir="ltr"` five times and
 * `dir="rtl"` zero times on a page it had never actually rendered in Arabic. So this file drives
 * HTTP, in both locales, and reads the DOM.
 *
 * -------------------------------------------------------------------------------------------------
 * `(b)` THE CRAWL POLICY, AND WHY IT IS ONE PAGE
 * -------------------------------------------------------------------------------------------------
 *
 * `platform/layout.blade.php` carried `<meta name="robots" content="index,follow">` as a LITERAL,
 * so every page that extends it said the same thing — including the documentation search, which
 * `PlatformSiteSeo`'s own docblock calls *"an unbounded query-shaped address space"* and withholds
 * `hreflang` from for exactly that reason. Withholding the multiplier while keeping the invitation
 * leaves `?q=order`, `?q=orders` and `?q=ORDER` as three indexable addresses with thin duplicated
 * content and, by that same design, **no canonical to collapse them onto**.
 *
 * {@see self::test_every_page_on_this_layout_is_classified_and_the_split_is_the_route_list()} is
 * the case that keeps this honest as the site grows: it drives **every** view that extends the
 * layout, derives the expected directive from `PublicLocales::PLATFORM_SITE_ROUTES` rather than
 * from a second list, and asserts the two sets are non-empty. A new public page therefore has to
 * join that list to be indexable, and a new non-public one is `noindex` without anybody
 * remembering — three facts (indexable, canonical, language versions) read from one place.
 *
 * -------------------------------------------------------------------------------------------------
 * `(c)` THE STRUCTURED DATA, PARSED RATHER THAN MATCHED
 * -------------------------------------------------------------------------------------------------
 *
 * Every assertion about a block goes through `json_decode`. A regex over the page would pass on a
 * block that is well-formed-looking and unparseable, which is the failure mode that matters: an
 * invalid JSON-LD block is **worse than none**, because the page claims a machine-readable
 * identity and then publishes nothing. `json_decode` is the consumer's own instrument.
 */
class PlatformSiteStructuredDataRenderTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every view that extends `platform.layout`, as `route name => URI`.
     *
     * A LITERAL, and {@see self::test_premise_the_literal_covers_every_view_on_this_layout()} ties
     * it to the view directory in both directions — a page added to the layout and not to this
     * table fails, so the census below cannot quietly shrink.
     *
     * @var array<string,string>
     */
    private const PAGES = [
        'platform.home' => '/platform',
        'platform.features' => '/platform/features',
        'platform.pricing' => '/platform/pricing',
        'platform.onboarding' => '/platform/getting-started',
        'platform.faq' => '/platform/faq',
        'platform.contact' => '/platform/contact',
        'platform.legal' => '/platform/legal',
        'platform.docs.index' => '/platform/docs',
        'platform.docs.category' => '/platform/docs/orders',
        'platform.docs.article' => '/platform/docs/orders/how-an-order-moves',
        'platform.docs.search' => '/platform/docs/search?q=order',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        DocumentationLibrary::forget();
    }

    protected function tearDown(): void
    {
        DocumentationLibrary::forget();
        parent::tearDown();
    }

    private function fetch(string $uri, string $locale): string
    {
        $response = $this->withSession(['LANGUAGE' => $locale])->get($uri);

        $this->assertSame(200, $response->getStatusCode(),
            "PREMISE: `{$uri}` does not answer 200 in `{$locale}`.");

        return $response->getContent();
    }

    /** The page's `robots` directive, read from the document. */
    private function robots(string $html, string $uri): string
    {
        $this->assertSame(1, preg_match('~<meta name="robots" content="([^"]*)"~', $html, $m),
            "`{$uri}` renders no robots directive at all, so there is nothing to classify");

        return $m[1];
    }

    /** @return list<array<string,mixed>> every JSON-LD block on the page, decoded */
    private function blocks(string $html, string $uri): array
    {
        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $m);

        $out = [];

        foreach ($m[1] as $json) {
            $decoded = json_decode($json, true);

            $this->assertIsArray($decoded,
                "`{$uri}` publishes a block that is not valid JSON (".json_last_error_msg()
                ."). An invalid block is worse than none: the page claims an identity and says "
                ."nothing. The block was: {$json}");

            $out[] = $decoded;
        }

        return $out;
    }

    /* ---------------------------------------------------------------------------------------------
     * PREMISES
     * ------------------------------------------------------------------------------------------- */

    #[Test]
    public function test_premise_the_literal_covers_every_view_on_this_layout(): void
    {
        $views = [];

        /* A RECURSIVE ITERATOR AND NOT `glob('platform/**')`. The first draft of this scan used
           the `**` spelling plus a second `glob` unioned with `+`, and it found SIX of the eleven
           views -- PHP's `glob` does not expand `**` recursively, and `+` on two integer-keyed
           arrays keeps the left operand's keys and discards the rest. The premise caught it, which
           is what a premise is for. */
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('resources/views/platform'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            if (str_contains((string) file_get_contents($file->getPathname()), "@extends('platform.layout')")) {
                $views[] = basename($file->getFilename(), '.blade.php');
            }
        }

        $this->assertNotSame([], $views, 'PREMISE: no view extends the layout, so the scan is wrong.');
        $this->assertCount(count($views), self::PAGES,
            'the number of views extending `platform.layout` ('.count($views).': '
            .implode(', ', $views).') is not the number of pages this file drives ('
            .count(self::PAGES).'). A page added to the layout must be added here, or the crawl '
            .'policy census below silently stops covering it.');
    }

    #[Test]
    public function test_premise_every_page_resolves_the_route_name_it_is_filed_under(): void
    {
        foreach (self::PAGES as $name => $uri) {
            $this->assertTrue(Route::has($name), "PREMISE: route `{$name}` does not exist.");

            $response = $this->get($uri);
            $this->assertSame(200, $response->getStatusCode(), "PREMISE: `{$uri}` is not reachable.");

            /* THE URI AND THE ROUTE NAME MUST BE THE SAME PAGE, or the directive assertion below
               would be keyed on a name the request never resolved — and `docs/search` versus
               `docs/{category}` is a real precedence hazard that `routes/web.php` comments on. */
            $this->assertSame($name, Route::getRoutes()->match(
                \Illuminate\Http\Request::create($uri)
            )->getName(), "`{$uri}` does not resolve to `{$name}`.");
        }
    }

    /* ---------------------------------------------------------------------------------------------
     * (b) THE CRAWL POLICY
     * ------------------------------------------------------------------------------------------- */

    #[Test]
    public function test_every_page_on_this_layout_is_classified_and_the_split_is_the_route_list(): void
    {
        $public = [];
        $private = [];

        foreach (self::PAGES as $name => $uri) {
            foreach (['en', 'ar'] as $locale) {
                $directive = $this->robots($this->fetch($uri, $locale), $uri);

                /* THE EXPECTATION IS DERIVED, NOT TABULATED. A second list here would be a second
                   thing to keep in step with `PublicLocales::PLATFORM_SITE_ROUTES`, which is the
                   duplicated-figure hazard this project records; keyed on the list means a page
                   joining it becomes indexable, canonical and bilingual in one edit. */
                $expected = in_array($name, PublicLocales::PLATFORM_SITE_ROUTES, true)
                    ? PlatformSiteSeo::ROBOTS_PUBLIC
                    : PlatformSiteSeo::ROBOTS_PRIVATE;

                $this->assertSame($expected, $directive,
                    "`{$uri}` in `{$locale}` says `{$directive}`. The route list says it should "
                    . "say `{$expected}`.");
            }

            in_array($name, PublicLocales::PLATFORM_SITE_ROUTES, true)
                ? $public[] = $name
                : $private[] = $name;
        }

        /* BOTH SETS MUST BE NON-EMPTY, which is what stops this case passing vacuously. A
           classification that put every page on one side would satisfy every assertion above. */
        $this->assertNotSame([], $public, 'no page is indexable, so the directive is broken.');
        $this->assertNotSame([], $private,
            'every page is indexable, so the split this requirement is about does not exist.');
    }

    #[Test]
    public function test_the_search_page_is_withheld_from_the_index_and_keeps_its_links(): void
    {
        /* The page the whole of (b) is about, asserted on its own so a failure names it. */
        $html = $this->fetch('/platform/docs/search?q=order', 'en');

        $this->assertSame('noindex,follow', $this->robots($html, 'search'),
            'the documentation search is indexable again. `?q=order`, `?q=orders` and `?q=ORDER` '
            . 'are then three thin indexable pages with no canonical between them.');

        /* `follow` IS NOT COSMETIC: the search page's entire content is links to articles that ARE
           indexed, so a `nofollow` would discard the one thing on it worth having. Asserted as the
           reason rather than as a string — the page really does link to an article. */
        $this->assertStringContainsString('follow', $this->robots($html, 'search'));
        $this->assertStringContainsString(route('platform.docs.article', ['orders', 'how-an-order-moves']), $html,
            'the search page offers no article link, so `follow` is asserting nothing');
    }

    #[Test]
    public function test_the_withheld_page_is_the_one_with_no_canonical_and_the_rest_have_one(): void
    {
        /* THE TWO CONTROLS ARE ONE READING AND THIS IS WHERE THAT IS ASSERTED. The search page's
           absence from the canonical set was already deliberate; the defect was that the robots
           directive disagreed with it. A page may be (indexable AND canonical) or (withheld AND
           not canonical) — never one of each. */
        foreach (self::PAGES as $name => $uri) {
            $html = $this->fetch($uri, 'en');
            $canonical = preg_match('~<link rel="canonical"~', $html);
            $indexable = $this->robots($html, $uri) === PlatformSiteSeo::ROBOTS_PUBLIC;

            $this->assertSame($indexable, $canonical === 1,
                "`{$uri}` is ".($indexable ? 'indexable' : 'withheld').' and '
                .($canonical === 1 ? 'carries' : 'carries no').' canonical. The two controls must '
                .'agree: an indexable page with no canonical is a duplicate-content invitation, '
                .'and a withheld page with one is a contradiction.');
        }
    }

    /* ---------------------------------------------------------------------------------------------
     * (c) THE STRUCTURED DATA
     * ------------------------------------------------------------------------------------------- */

    #[Test]
    public function test_the_home_page_publishes_the_organisation_in_both_languages(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $blocks = $this->blocks($this->fetch('/platform', $locale), '/platform');

            $this->assertSame(['Organization', 'WebSite'], array_column($blocks, '@type'),
                "the `{$locale}` home page does not publish the organisation and the site");

            $this->assertSame($locale, $blocks[1]['inLanguage'],
                'the WebSite block must annotate the language the page was served in');
            $this->assertSame(route('platform.home'), $blocks[0]['url']);
        }
    }

    #[Test]
    public function test_an_article_publishes_itself_in_both_languages(): void
    {
        $uri = '/platform/docs/orders/how-an-order-moves';

        foreach (['en', 'ar'] as $locale) {
            $article = DocumentationLibrary::article($locale, 'orders', 'how-an-order-moves');
            $blocks = $this->blocks($this->fetch($uri, $locale), $uri);

            $this->assertSame(['TechArticle', 'BreadcrumbList'], array_column($blocks, '@type'));
            $this->assertSame($article['title'], $blocks[0]['headline'],
                "the `{$locale}` page publishes a headline that is not the article's own title");
            $this->assertSame($locale, $blocks[0]['inLanguage']);
            $this->assertCount(3, $blocks[1]['itemListElement']);
        }
    }

    #[Test]
    public function test_the_arabic_page_publishes_arabic_rather_than_the_english_fallback(): void
    {
        /* The failure this guards is specific and has happened on this surface before: a UI string
           or a corpus title resolving to English inside a page served `dir="rtl"`. The direction
           is asserted FIRST, because a probe that never rendered the Arabic page at all is how
           this was previously got wrong. */
        $html = $this->fetch('/platform/docs/orders/how-an-order-moves', 'ar');

        $this->assertStringContainsString('dir="rtl"', $html,
            'PREMISE: the page was not served in Arabic, so nothing below measures Arabic.');

        $blocks = $this->blocks($html, 'ar article');

        $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $blocks[0]['headline']);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $blocks[0]['description']);

        foreach ($blocks[1]['itemListElement'] as $item) {
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $item['name'],
                'a breadcrumb name rendered in English inside an Arabic page');
        }
    }

    #[Test]
    public function test_a_page_with_nothing_to_say_publishes_no_empty_block(): void
    {
        /* An empty `<script type="application/ld+json"></script>` is a malformed block, not an
           absent one, and a consumer reports it as an error on a page that meant to say nothing. */
        foreach (['/platform/features', '/platform/pricing', '/platform/docs',
                  '/platform/docs/search?q=order'] as $uri) {
            $html = $this->fetch($uri, 'en');

            $this->assertSame(0, preg_match_all('~<script type="application/ld\+json">~', $html),
                "`{$uri}` publishes a structured-data block and should publish none");
            $this->assertStringNotContainsString('application/ld+json', $html);
        }
    }

    #[Test]
    public function test_every_block_on_every_page_parses(): void
    {
        /* The whole-site sweep. `blocks()` fails on anything `json_decode` refuses, so this case
           is the one that would catch an encoding change that made the output safe and unreadable
           — which every other assertion here would survive, because they read decoded values. */
        $counted = 0;

        foreach (self::PAGES as $uri) {
            foreach (['en', 'ar'] as $locale) {
                foreach ($this->blocks($this->fetch($uri, $locale), $uri) as $block) {
                    $this->assertArrayHasKey('@context', $block, "a block on `{$uri}` has no @context");
                    $this->assertSame('https://schema.org', $block['@context']);
                    $this->assertArrayHasKey('@type', $block);
                    $counted++;
                }
            }
        }

        $this->assertGreaterThan(0, $counted, 'the site published no blocks at all.');
    }
}
