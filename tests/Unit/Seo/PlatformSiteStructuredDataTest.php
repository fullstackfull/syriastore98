<?php

namespace Tests\Unit\Seo;

use App\Support\Docs\DocumentationLibrary;
use App\Support\Seo\PlatformSiteStructuredData;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P03-MP-01(c)` — THE OFFICIAL SITE'S STRUCTURED DATA, AS A VALUE.
 * =================================================================================================
 *
 * `P03-MP-01`'s plan bullet is five obligations and **structured data** is one of them. It shipped
 * for the storefront with `GAP-117` (`StorefrontSeo` emits `Organization` and `Product`) and
 * **measured zero on the platform's own site**: a probe over eight rendered pages in both locales
 * found a canonical, `hreflang`, a title, a description and a `robots` directive on every public
 * page and not one `application/ld+json` anywhere. The company's marketing site and its
 * documentation centre were the one public surface with no machine-readable identity at all.
 *
 * THIS FILE OWNS THE VALUES AND `PlatformSiteStructuredDataRenderTest` OWNS THE PAGE, for the
 * reason the project keeps re-learning: a builder test that drives HTTP measures the router, the
 * layout and the locale resolver at the same time, so when it goes red it does not say which.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ABSENCES ARE THE CLAIM, AND THEY ARE ASSERTED AS AN EXACT KEY SET
 * -------------------------------------------------------------------------------------------------
 *
 * {@see self::test_the_organization_block_claims_only_what_the_installation_knows()} compares
 * `array_keys()` with a literal rather than checking that four named fields are absent. A list of
 * fields-that-must-not-appear is a dangerous-spellings list, and `schema.org/Organization` has
 * dozens — `telephone`, `address`, `email`, `faxNumber`, `taxID`, `vatID`, `foundingDate`,
 * `founder`, `numberOfEmployees` — every one of which a crawler would publish as fact. The
 * enumerate-the-safe-set rule applies to a JSON-LD block as much as to a source census, and here
 * the safe set is *two fields this repository can prove*.
 *
 * That matters beyond tidiness: `P03-C-03` records published contact details as **owed by the
 * owner**, and `contact.blade.php` says on the page that they are being confirmed rather than
 * showing a placeholder. A `contactPoint` assembled from nothing would be a fabricated legal fact
 * published in the one form an aggregator repeats without reading the page.
 */
class PlatformSiteStructuredDataTest extends TestCase
{
    /** The two fields an `Organization` may carry here. Everything else is owner content. */
    private const ORGANIZATION_KEYS = ['@context', '@type', 'name', 'url'];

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

    /** The blocks for a named route, with the parameters its URL needs. */
    private function graphs(string $routeName, array $parameters = []): array
    {
        $request = \Illuminate\Http\Request::create('/platform');

        $route = new \Illuminate\Routing\Route(['GET'], '/x', []);
        $route->name($routeName);
        $route->parameters = $parameters;

        $request->setRouteResolver(static fn () => $route);

        return PlatformSiteStructuredData::graphsForRequest($request);
    }

    /** @return array<string,mixed>|null */
    private function blockOfType(array $graphs, string $type): ?array
    {
        foreach ($graphs as $graph) {
            if (($graph['@type'] ?? null) === $type) {
                return $graph;
            }
        }

        return null;
    }

    /* ---------------------------------------------------------------------------------------------
     * WHICH ROUTES PUBLISH WHAT
     * ------------------------------------------------------------------------------------------- */

    #[Test]
    public function test_the_home_page_publishes_the_organisation_and_the_site(): void
    {
        $types = array_column($this->graphs('platform.home'), '@type');

        $this->assertSame(['Organization', 'WebSite'], $types,
            'the home page must publish who the organisation is and that the site has a search, '
            . 'in that order and nothing else');
    }

    #[Test]
    public function test_an_article_publishes_the_document_and_its_place(): void
    {
        $types = array_column(
            $this->graphs('platform.docs.article', ['category' => 'orders', 'article' => 'how-an-order-moves']),
            '@type'
        );

        $this->assertSame(['TechArticle', 'BreadcrumbList'], $types);
    }

    #[Test]
    public function test_a_category_publishes_only_its_place(): void
    {
        $types = array_column($this->graphs('platform.docs.category', ['category' => 'orders']), '@type');

        $this->assertSame(['BreadcrumbList'], $types);
    }

    #[Test]
    public function test_a_page_with_nothing_to_say_publishes_nothing(): void
    {
        /* THE COUNTER-CASE, and it is the one that stops this feature becoming noise. Four of the
           site's eleven pages have no schema.org type that is true of them -- a features list and
           a pricing table are not `Product`s, and an `Offer` built from a plan row would make
           price claims the pricing page already makes honestly in HTML. An empty block list is the
           correct answer, not a gap. */
        foreach (['platform.features', 'platform.pricing', 'platform.faq', 'platform.contact',
                  'platform.legal', 'platform.onboarding', 'platform.docs.index',
                  'platform.docs.search'] as $route) {
            $this->assertSame([], $this->graphs($route),
                "`{$route}` publishes a structured-data block and should publish none");
        }
    }

    #[Test]
    public function test_a_route_outside_the_site_publishes_nothing(): void
    {
        $this->assertSame([], $this->graphs('dashboard'));
        $this->assertSame([], $this->graphs('platform.documentation.index'));
    }

    /* ---------------------------------------------------------------------------------------------
     * WHAT THE BLOCKS MAY AND MAY NOT CLAIM
     * ------------------------------------------------------------------------------------------- */

    #[Test]
    public function test_the_organization_block_claims_only_what_the_installation_knows(): void
    {
        $organization = $this->blockOfType($this->graphs('platform.home'), 'Organization');

        $this->assertNotNull($organization);
        $this->assertSame(self::ORGANIZATION_KEYS, array_keys($organization),
            'the Organization block carries a field this installation has not been given. See the '
            . 'class docblock: contact details and a logo are owner content, and a fabricated one '
            . 'published as JSON-LD is repeated by aggregators without the page being read.');

        $this->assertSame('https://schema.org', $organization['@context']);
        $this->assertNotSame('', trim((string) $organization['name']));
        $this->assertStringContainsString('/platform', (string) $organization['url']);
    }

    /**
     * THE LOGO'S ABSENCE IS A DECISION AND THIS KEEPS IT ONE. The key-set case above already
     * refuses it, and this case exists so the REASON is attached to a failing assertion rather than
     * only to a docblock: `light_logo()` answers a path even when no file resolves, and it reads
     * the SIGNED-IN principal's own settings whenever anybody is signed in — so on a public page a
     * merchant is browsing it would publish THEIR logo as the platform's organisation mark. The
     * full measurement is in {@see PlatformSiteStructuredData}'s class docblock.
     */
    #[Test]
    public function test_no_logo_is_published(): void
    {
        $rendered = PlatformSiteStructuredData::render($this->graphs('platform.home'));

        $this->assertStringNotContainsString('logo', $rendered,
            'the organisation publishes a logo. `light_logo()` cannot be the source: it answers a '
            . 'path even when no file resolves, and it reads the signed-in principal\'s settings, '
            . 'so a merchant browsing the public site would have their own mark published as the '
            . 'platform\'s.');
        $this->assertStringNotContainsString('ImageObject', $rendered);
    }

    #[Test]
    public function test_the_search_action_names_the_key_the_handler_reads(): void
    {
        $website = $this->blockOfType($this->graphs('platform.home'), 'WebSite');

        $this->assertNotNull($website);

        $template = (string) $website['potentialAction']['target']['urlTemplate'];

        /* `q` IS NOT DECORATION: `PlatformDocsController::search()` reads `$request->query('q')`,
           so a template naming any other parameter would advertise a search that returns the whole
           corpus. Pinned to the handler's own key. */
        $this->assertStringContainsString('?q={search_term_string}', $template);
        $this->assertStringContainsString(route('platform.docs.search'), $template);
        $this->assertSame('required name=search_term_string', $website['potentialAction']['query-input']);
    }

    #[Test]
    public function test_an_article_block_carries_the_corpus_own_facts(): void
    {
        $article = DocumentationLibrary::article('en', 'orders', 'how-an-order-moves');
        $this->assertNotNull($article, 'PREMISE: the article this case drives does not exist.');

        $block = $this->blockOfType(
            $this->graphs('platform.docs.article', ['category' => 'orders', 'article' => 'how-an-order-moves']),
            'TechArticle'
        );

        $this->assertNotNull($block);
        $this->assertSame($article['title'], $block['headline']);
        $this->assertSame($article['summary'], $block['description']);
        $this->assertSame($article['updated'], $block['dateModified'],
            'dateModified must be the front matter the freshness label renders, not a guess about '
            . 'when the guidance was last true');
        $this->assertSame(route('platform.docs.article', ['orders', 'how-an-order-moves']), $block['url']);
    }

    /**
     * `DocumentationLibrary::article()` falls back to English for an untranslated article and the
     * page says so, so an `inLanguage` taken from the REQUEST would tell a consumer that English
     * text is Arabic — a wrong machine claim about the one property the annotation exists for.
     *
     * **THE FIRST VERSION OF THIS CASE COULD NOT TELL THE TWO APART, AND THE MUTATION RUN SAID SO.**
     * It swept every article in both locales and compared `$article['locale']` with the block's
     * `inLanguage` — 188 assertions, and a mutant that hard-coded the REQUEST locale survived all
     * of them. The reason is the corpus: every shipped article exists in both languages, so
     * `$article['locale']` is always the locale that was asked for and the two readings never
     * disagree. A sweep over a population that cannot contain the counter-example is a large number
     * of assertions measuring one thing.
     *
     * So the counter-example is CREATED: an English-only article, requested in Arabic. That is the
     * same instrument `ArticleFreshnessLabelRendersPerLocaleTest` uses for the fallback notice —
     * *"driven against a real gap the test creates and removes"* — and the sweep is kept beside it
     * as the premise it really is.
     */
    #[Test]
    public function test_the_language_follows_the_body_and_not_the_request(): void
    {
        $path = base_path('resources/docs/en/13-support/98-structured-data-locale-fixture.md');
        $this->assertFileDoesNotExist($path, 'PREMISE: the fixture path is already taken.');

        file_put_contents($path, implode("\n", [
            '---',
            'title: An article nobody translated',
            'order: 98',
            'summary: A fixture for PlatformSiteStructuredDataTest.',
            'updated: 2026-12-06',
            'status: published',
            '---',
            '',
            '## Written in English only',
            '',
            'This file is written and deleted by a test.',
            '',
        ]));

        try {
            DocumentationLibrary::forget();
            app()->setLocale('ar');

            $article = DocumentationLibrary::article('ar', 'support', 'structured-data-locale-fixture');

            $this->assertNotNull($article, 'PREMISE: the library does not read the fixture at all.');
            $this->assertSame('en', $article['locale'],
                'PREMISE: the fixture is not serving the English fallback, so there is no '
                . 'disagreement between body and request to measure.');

            $block = $this->blockOfType(
                $this->graphs('platform.docs.article', [
                    'category' => 'support', 'article' => 'structured-data-locale-fixture',
                ]),
                'TechArticle'
            );

            $this->assertNotNull($block);
            $this->assertSame('en', $block['inLanguage'],
                'the page was asked for in Arabic and is serving English text; the annotation says '
                . 'Arabic, which is a wrong machine claim about the language of the document');
        } finally {
            @unlink($path);
            DocumentationLibrary::forget();
            app()->setLocale('en');
        }
    }

    /**
     * The premise of the case above: for every article that DOES exist in the asked-for language,
     * the annotation agrees with it. This is the sweep that used to be the whole claim.
     */
    #[Test]
    public function test_premise_a_translated_article_is_annotated_in_its_own_language(): void
    {
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);

            foreach (DocumentationLibrary::articles($locale) as $article) {
                $block = $this->blockOfType(
                    $this->graphs('platform.docs.article', [
                        'category' => $article['category'],
                        'article' => $article['slug'],
                    ]),
                    'TechArticle'
                );

                $this->assertNotNull($block, "no block for {$article['category']}/{$article['slug']}");
                $this->assertSame($article['locale'], $block['inLanguage'],
                    "asked in `{$locale}`, `{$article['category']}/{$article['slug']}` is served in "
                    . "`{$article['locale']}` and the annotation must say so");
            }
        }
    }

    #[Test]
    public function test_the_arabic_blocks_are_arabic(): void
    {
        app()->setLocale('ar');

        $graphs = $this->graphs('platform.docs.article', ['category' => 'orders', 'article' => 'how-an-order-moves']);

        $article = $this->blockOfType($graphs, 'TechArticle');
        $crumbs = $this->blockOfType($graphs, 'BreadcrumbList');

        $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $article['headline']);

        /* THE TRAIL'S FIRST ITEM IS A UI STRING AND THE REST ARE CORPUS TITLES, so this asserts
           both halves resolve: a `__('Documentation')` that fell back to English inside an Arabic
           page is the exact failure the documentation centre already had once. */
        foreach ($crumbs['itemListElement'] as $item) {
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $item['name'],
                'a breadcrumb name is not in Arabic on an Arabic page');
        }
    }

    #[Test]
    public function test_a_breadcrumb_trail_is_whole_or_absent(): void
    {
        $crumbs = $this->blockOfType(
            $this->graphs('platform.docs.article', ['category' => 'orders', 'article' => 'how-an-order-moves']),
            'BreadcrumbList'
        );

        $positions = array_column($crumbs['itemListElement'], 'position');

        $this->assertSame([1, 2, 3], $positions,
            'the positions must be a gapless 1..n: a consumer reading 1 and 3 publishes a wrong '
            . 'hierarchy, which is why a trail with a hole is dropped whole');

        foreach ($crumbs['itemListElement'] as $item) {
            $this->assertNotSame('', trim((string) $item['name']));
            $this->assertStringStartsWith('http', (string) $item['item']);
        }
    }

    #[Test]
    public function test_an_article_that_does_not_exist_publishes_nothing(): void
    {
        /* The route parameters are request bytes. A block built from an unresolved slug would
           either carry an empty headline or echo the attacker's own string back as a machine
           claim about a document. */
        $this->assertSame([], $this->graphs('platform.docs.article', [
            'category' => 'orders', 'article' => 'no-such-article',
        ]));
        $this->assertSame([], $this->graphs('platform.docs.category', ['category' => '../../etc']));
    }

    /* ---------------------------------------------------------------------------------------------
     * THE ENCODING. The safe-shape premise lives in `UnescapedOutputCensusTest`; this is the
     * builder's own half — that the block it produces is parseable at all.
     * ------------------------------------------------------------------------------------------- */

    #[Test]
    public function test_every_block_the_site_can_publish_is_valid_json(): void
    {
        app()->setLocale('ar');

        $rendered = PlatformSiteStructuredData::render(
            $this->graphs('platform.docs.article', ['category' => 'orders', 'article' => 'how-an-order-moves'])
        );

        $this->assertSame(2, preg_match_all('~<script type="application/ld\+json">~', $rendered));

        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $rendered, $m);

        foreach ($m[1] as $json) {
            $this->assertIsArray(json_decode($json, true),
                'a published block is not valid JSON: '.json_last_error_msg());
        }
    }

    #[Test]
    public function test_a_value_json_encode_refuses_drops_its_block_rather_than_printing_false(): void
    {
        /* Malformed UTF-8 is the live case: `json_encode` returns `false`, and an unguarded
           implementation would print nothing between the tags — an empty `<script>` element that a
           consumer reads as a malformed block rather than as no block. */
        $rendered = PlatformSiteStructuredData::render([
            ['@type' => 'Organization', 'name' => "\xB1\x31"],
            ['@type' => 'Organization', 'name' => 'fine'],
        ]);

        $this->assertSame(1, preg_match_all('~<script~', $rendered),
            'a block that cannot be encoded was printed anyway');
        $this->assertStringContainsString('fine', $rendered,
            'the unencodable block took its sibling down with it');
    }
}
