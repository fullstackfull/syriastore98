<?php

namespace Tests\Feature\Documentation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * GAP-105 (P03-D-02) — THE TROUBLESHOOTING CATEGORY AND ITS ROLE BADGES, ON THE REAL ROUTES.
 * =================================================================================================
 *
 * `DocumentationAudienceTest` proves the vocabulary and censuses the corpus. Neither of those is
 * delivery. CLAUDE.md's standing rule is that a requirement is not met because a service, table or
 * file exists, and the brief is blunter still: **a screen reachable only by typing its URI is not
 * delivered — that defect has already shipped twice here.** So this file asserts three things a
 * reader actually gets:
 *
 *   1. THE CATEGORY IS REACHABLE BY CLICKING. The docs index must carry a real anchor to
 *      `/platform/docs/troubleshooting`, in both languages. Categories are globbed from
 *      `resources/docs/<locale>/`, so this is a claim about what the index renders, not about
 *      routing — and it is the difference between "the files are committed" and "a merchant with a
 *      broken shop can find them".
 *   2. THE BADGE IS ON THE PAGE AND IN THE LISTING, in the reader's own language. A role-based
 *      how-to a reader cannot tell is for them is not role-based.
 *   3. THE DIRECTION REALLY FLIPPED. Every case asserts `dir` on the document, because an Arabic
 *      case that silently rendered LTR would report the LTR answer twice — the trap
 *      `StorefrontKeyboardMeasurementTest` records for the storefront, in the same shape here.
 *
 * THE LOCALE IS SET THE WAY THE PRODUCT SETS IT. The platform site takes its language from the
 * `LANGUAGE` session value / cookie (`LanguageController`), which is what `PlatformDocsArticleRenderTest`
 * drives; translating by calling `App::setLocale()` in the test body would prove the translation
 * file and not the page.
 */
class TroubleshootingRoleBadgesRenderTest extends TestCase
{
    private const CATEGORY = '/platform/docs/troubleshooting';

    private const STAFF_ARTICLE = self::CATEGORY . '/a-colleague-cannot-reach-a-screen';

    private const OWNER_ARTICLE = self::CATEGORY . '/the-shop-does-not-look-right';

    /** @return array<string, array{0: string, 1: string}> locale => [locale, expected dir] */
    public static function locales(): array
    {
        return ['en' => ['en', 'ltr'], 'ar' => ['ar', 'rtl']];
    }

    private function page(string $locale, string $expectedDir, string $path): string
    {
        $response = $this->withSession(['LANGUAGE' => $locale])->get($path);

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            '%s answered %d in %s. A redirect that has been followed is also a page, so anything '
            . 'read from a non-200 here is a reading of some other screen.',
            $path, $response->getStatusCode(), $locale
        ));

        $html = (string) $response->getContent();

        $this->assertStringContainsString('dir="' . $expectedDir . '"', $html, sprintf(
            '%s did not come back as dir="%s" in %s, so an RTL reading from it would be an LTR '
            . 'reading in disguise.',
            $path, $expectedDir, $locale
        ));

        return $html;
    }

    private function document(string $html): \DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($document);
    }

    /** The visible text of every `.ss-ps-tag` chip on the page. */
    private function badgesOf(string $html): array
    {
        $out = [];

        foreach ($this->document($html)->query('//*[contains(@class, "ss-ps-tag")]') as $element) {
            $out[] = trim($element->textContent);
        }

        return $out;
    }

    /** The expected badge text, read from the language file the page will use. */
    private function label(string $locale, string $key): string
    {
        $rows = json_decode(file_get_contents(base_path('resources/lang/' . $locale . '.json')), true);

        $this->assertIsArray($rows);
        $this->assertArrayHasKey($key, $rows, "{$locale}.json has no row for '{$key}'.");

        return (string) $rows[$key];
    }

    /*
    |--------------------------------------------------------------------------
    | 1 — reachable by clicking, which is what "delivered" means
    |--------------------------------------------------------------------------
    */

    #[Test]
    #[DataProvider('locales')]
    public function test_the_documentation_index_links_to_the_troubleshooting_category(
        string $locale,
        string $dir
    ): void {
        $html = $this->page($locale, $dir, '/platform/docs');

        $hrefs = [];

        foreach ($this->document($html)->query('//a[@href]') as $anchor) {
            $hrefs[] = $anchor->getAttribute('href');
        }

        $matching = array_filter(
            $hrefs,
            static fn (string $href): bool => str_ends_with(rtrim($href, '/'), self::CATEGORY)
        );

        $this->assertNotEmpty($matching, sprintf(
            'The %s documentation index carries no anchor to %s, so the category is reachable only '
            . 'by typing the URI — which this project has twice shipped as "delivered" and is not. '
            . 'Anchors found: %d.',
            $locale, self::CATEGORY, count($hrefs)
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | 2 — the badge, in the reader's language, on the page and in the listing
    |--------------------------------------------------------------------------
    */

    #[Test]
    #[DataProvider('locales')]
    public function test_the_staff_article_carries_the_staff_badge(string $locale, string $dir): void
    {
        $badges = $this->badgesOf($this->page($locale, $dir, self::STAFF_ARTICLE));

        $this->assertContains($this->label($locale, 'For staff'), $badges, sprintf(
            'The %s staff troubleshooting article drew no "For staff" chip. A role-based how-to a '
            . 'reader cannot tell is for them is not role-based. Chips found: %s.',
            $locale, json_encode($badges, JSON_UNESCAPED_UNICODE)
        ));
    }

    #[Test]
    #[DataProvider('locales')]
    public function test_the_owner_article_carries_the_owner_badge(string $locale, string $dir): void
    {
        $badges = $this->badgesOf($this->page($locale, $dir, self::OWNER_ARTICLE));

        $this->assertContains($this->label($locale, 'For the shop owner'), $badges, sprintf(
            'The %s owner troubleshooting article drew no "For the shop owner" chip. Chips found: %s.',
            $locale, json_encode($badges, JSON_UNESCAPED_UNICODE)
        ));
    }

    #[Test]
    #[DataProvider('locales')]
    public function test_the_category_listing_shows_both_roles(string $locale, string $dir): void
    {
        $badges = $this->badgesOf($this->page($locale, $dir, self::CATEGORY));

        foreach (['For the shop owner', 'For staff'] as $key) {
            $this->assertContains($this->label($locale, $key), $badges, sprintf(
                'The %s troubleshooting LISTING does not show the "%s" role, so a reader has to '
                . 'open articles to find out which are for them. Chips found: %s.',
                $locale, $key, json_encode($badges, JSON_UNESCAPED_UNICODE)
            ));
        }
    }

    /**
     * An article written for everybody draws NO chip.
     *
     * The direction that keeps the badge informative: if `everyone` drew a chip too, every page of
     * the centre would carry one and the structure would say nothing. `Start here` is the article
     * that declares `audience: everyone`.
     */
    #[Test]
    #[DataProvider('locales')]
    public function test_an_article_for_everybody_draws_no_role_chip(string $locale, string $dir): void
    {
        $badges = $this->badgesOf($this->page($locale, $dir, self::CATEGORY . '/start-here'));

        /* ASSERTED AS "NO CHIP AT ALL", NOT AS "NOT THESE TWO LABELS", AND THE DIFFERENCE WAS
           MEASURED. Written the second way this case PASSED with `isNamed()` mutated to accept
           `everyone` -- mutation 4 of `mutate-p03-d02-docs-roles.py`, reported SURVIVED -- because
           `labelKeyFor('everyone')` is null and `__(null)` renders an EMPTY chip: a styled, empty,
           bordered box on the page that neither named label matches. An empty chip is a visible
           defect, so the assertion has to be on the count. */
        $this->assertSame([], $badges, sprintf(
            'The %s "Start here" article declares `audience: everyone` and drew %d role chip(s): '
            . '%s. `everyone` is the ABSENCE of a role; a chip on every page of the centre carries '
            . 'no information, and an EMPTY chip is a box with nothing in it.',
            $locale, count($badges), json_encode($badges, JSON_UNESCAPED_UNICODE)
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | 3 — the hard bilingual case: LTR code inside an RTL page, proved by rendering
    |--------------------------------------------------------------------------
    */

    /**
     * P03-D-03's clause, re-proved on the article this change adds rather than assumed from the
     * one GAP-106 added.
     *
     * The CSV heading line is almost entirely NEUTRAL characters — Latin letters and commas, no
     * strong right-to-left run — so inside an Arabic page the bidirectional algorithm is free to
     * lay its segments out right-to-left, and a reader who copied the reordered line would get
     * something that does not parse. `DocumentationRenderer::isolateCode()` is what resets the
     * embedding level; this asserts the attribute is on the element the reader gets, in the
     * document that is served, rather than on the renderer's output in isolation.
     */
    #[Test]
    #[DataProvider('locales')]
    public function test_the_code_sample_is_direction_isolated_on_the_served_page(
        string $locale,
        string $dir
    ): void {
        $html = $this->page($locale, $dir, self::CATEGORY . '/an-import-or-export-failed');

        $blocks = $this->document($html)->query('//pre/code');

        $this->assertGreaterThan(0, $blocks->length, sprintf(
            'The %s page served no `<pre><code>` at all, so the bidirectional case this article '
            . 'exists to exercise was never rendered.',
            $locale
        ));

        $found = false;

        foreach ($blocks as $code) {
            if (! str_contains($code->textContent, 'Product Name')) {
                continue;
            }

            $found = true;

            $this->assertSame('ltr', $code->getAttribute('dir'), sprintf(
                'The CSV sample on the %s page carries dir="%s". Inside an RTL page an unisolated '
                . 'run of neutral characters is laid out right-to-left and cannot be copied.',
                $locale, $code->getAttribute('dir') ?: '(none)'
            ));

            $this->assertSame('ltr', $code->parentNode->getAttribute('dir'),
                'The `<pre>` wrapper must be isolated too; the `<code>` alone leaves the block\'s '
                . 'own alignment to the page direction.');
        }

        $this->assertTrue($found, sprintf(
            'The %s page has code blocks but none holding the CSV heading, so this case matched '
            . 'nothing and proves nothing.',
            $locale
        ));
    }
}
