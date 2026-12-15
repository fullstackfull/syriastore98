<?php

namespace Tests\Feature\Documentation;

use App\Support\Docs\DocumentationLibrary;
use App\Support\TimelineMoment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * GAP-108 (P03-D-05) — EVERY ARTICLE, IN BOTH LANGUAGES, AS A READER ACTUALLY RECEIVES IT.
 * =================================================================================================
 *
 * The row's next action, verbatim: "Add a version or last-reviewed field to front matter, RENDER
 * IT, and pin it with a test that EVERY ARTICLE carries one." Three existing files cover the first
 * clause and parts of the third; this one closes the gap between them, which is the word
 * **rendered** applied to the word **every**.
 *
 * WHAT WAS ALREADY PINNED, MEASURED 2026-11-30 BY READING AND RUNNING ALL FOUR:
 *
 *   - `DocumentationArticleFreshnessTest` walks all 32 FILES in both locales and requires an
 *     `updated` key on each, then requires the LIBRARY to expose one for every article it indexes.
 *     Front matter and index only.
 *   - the same file asserts the article view's SOURCE carries `<time datetime="…">`, the label and
 *     the empty guard. The template, not a page.
 *   - `DocumentationReleaseLabelTest` asserts the same view's source for the optional `version`
 *     clause, and re-measures that this application still has no release identifier to populate it
 *     from.
 *   - `ArticleFreshnessLabelRendersPerLocaleTest` is the only one that renders a PAGE, and it
 *     renders ONE: `getting-started/create-your-account`, in each locale. It is the file that
 *     proved the Arabic localisation, and it covers 1 of 16 articles.
 *
 * SO THE CHAIN WAS: every file has a date · the index carries it · the template would render it ·
 * one page does. The step nothing asserted is the one the row asks for — that the other fifteen
 * articles, in both languages, actually put a date in front of a reader. A template assertion
 * cannot answer it: a view renders inside a layout, behind a controller, after a locale resolver,
 * and any of the three can drop a field that the template is perfectly willing to print. This file
 * drives the real route for all 32 pages and reads the result as a DOM.
 *
 * WHY A DOM AND NOT A SUBSTRING. `assertStringContainsString('2026-11-25', $html)` would pass on a
 * page where the date appears only in a `<meta>` tag, a JSON blob or a comment — none of which a
 * reader sees. The element is located by XPath, its `datetime` attribute and its VISIBLE TEXT are
 * read separately, and the two are asserted against different expected values on purpose: they are
 * the machine's copy and the reader's copy, and the whole point of the 2026-11-26 localisation was
 * that they stopped being the same string.
 *
 * NOTHING HERE IS A HARD-CODED DATE. Every shipped article carries the same `updated` value today
 * (the day the field was introduced), so a test naming `2026-11-25` would keep passing for years
 * after the corpus moved on, and would fail for the wrong reason the first time one article was
 * revised. The expected `datetime` is read from the file's own front matter and the expected
 * visible text is computed from it through the same locale rule the product uses.
 *
 * THE PROVIDER WALKS THE FILES, NOT `articles($locale)`. `DocumentationLibrary::article()` falls
 * back to English for a missing Arabic file, so iterating the library's Arabic list can hand back
 * English articles and report an Arabic corpus it never read. `test_the_census_found_both_halves`
 * is the premise that says it found two real halves of equal size.
 */
class ArticleFreshnessLabelRendersForEveryArticleTest extends TestCase
{
    use RefreshDatabase;

    /** The front-matter key, written once. */
    private const KEY = 'updated';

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

    /**
     * Every article page the centre serves: one case per FILE, so 16 articles become 32 cases.
     *
     * @return array<string, array{0: string, 1: string, 2: string}> locale, URI, ISO date
     */
    public static function articlePages(): array
    {
        $root = dirname(__DIR__, 3) . '/' . DocumentationLibrary::ROOT;
        $strip = static fn (string $name): string => (string) preg_replace('/^\d+[-_]/', '', $name);

        $out = [];

        foreach (DocumentationLibrary::LOCALES as $locale) {
            foreach (glob($root . '/' . $locale . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                $category = $strip(basename($dir));

                foreach (glob($dir . '/*.md') ?: [] as $file) {
                    if (basename($file) === '_category.md') {
                        continue;
                    }

                    $slug = $strip(pathinfo($file, PATHINFO_FILENAME));
                    $meta = DocumentationLibrary::readFrontMatter($file);

                    $out[$locale . ' ' . $category . '/' . $slug] = [
                        $locale,
                        '/platform/docs/' . $category . '/' . $slug,
                        (string) ($meta[self::KEY] ?? ''),
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * THE PREMISE. A provider that found nothing produces a green run with zero cases, which reads
     * exactly like a corpus in which every page is correct — and a provider that found only
     * English would report an Arabic corpus nobody rendered.
     */
    #[Test]
    public function test_the_census_found_both_halves(): void
    {
        $cases = self::articlePages();

        $en = count(array_filter(array_keys($cases), static fn ($k) => str_starts_with($k, 'en ')));
        $ar = count(array_filter(array_keys($cases), static fn ($k) => str_starts_with($k, 'ar ')));

        $this->assertGreaterThan(10, $en, 'The census found almost no English article pages.');
        $this->assertGreaterThan(10, $ar, 'The census found almost no Arabic article pages.');
        $this->assertSame($en, $ar,
            "The census covers {$en} English pages and {$ar} Arabic ones. An Arabic page nobody "
            . 'renders is an Arabic page nobody checks.');
    }

    /**
     * THE SECOND PREMISE, AND THE ONE THAT MAKES THE ARABIC CASES MEAN ANYTHING.
     *
     * If the two locales produced the same visible string, every Arabic case below would be
     * satisfied by a page that rendered the English date — which is precisely the defect the
     * 2026-11-26 localisation fixed, and precisely the state this file must be able to detect
     * again. Asserted against the formatter rather than against a literal, so it stays true when
     * the corpus date moves.
     */
    #[Test]
    public function test_the_two_locales_really_format_a_date_differently(): void
    {
        [, , $iso] = array_values(self::articlePages())[0];

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $iso,
            'PREMISE: the first article carries no ISO date, so there is nothing to format.');

        $this->assertNotSame($this->expectedVisibleDate('en', $iso), $this->expectedVisibleDate('ar', $iso),
            'The English and Arabic renderings of the same date are identical, so an Arabic page '
            . 'showing the English date would satisfy every assertion in this file.');

        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $this->expectedVisibleDate('ar', $iso),
            'PREMISE: the expected Arabic date carries no Arabic character, so the Arabic cases '
            . 'would pass against an English rendering.');

        /* AND THE ONE FACT THIS FILE CANNOT OTHERWISE SEE, PINNED ONCE WITH AN INDEPENDENT
           INSTRUMENT. The per-article cases compute their expected value THROUGH
           `TimelineMoment::formatDate`, deliberately -- a second copy of the format in a test
           agrees with the product until one of them changes, and then the test asserts the old
           product. The cost is measured rather than assumed: a mutation replacing `ar_SY` with
           `ar` in `TimelineMoment::locale()` SURVIVED all 32 cases, because both sides of the
           comparison moved together.

           `ar` is not a cosmetic difference. It gives the transliterated Gregorian month names
           (`نوفمبر`) and `ar_SY` gives the Levantine ones a Syrian merchant actually writes
           (`تشرين الثاني`) -- which is the reason `TimelineMoment` names the Syrian variant at
           all, and the reason the help pages of a product called Store Syria should not quietly
           fall back to the generic form. Carbon is asked directly here, so this assertion does not
           move when the application's locale rule does. */
        $levantine = \Carbon\Carbon::parse($iso)->locale('ar_SY')->translatedFormat('d M Y');

        $this->assertSame($levantine, $this->expectedVisibleDate('ar', $iso),
            'An Arabic reader is being shown `' . $this->expectedVisibleDate('ar', $iso)
            . "` where the Levantine form is `{$levantine}`. `App\\Support\\TimelineMoment::locale()`"
            . ' resolves an `ar*` locale to `ar_SY` for exactly this reason; if that rule has '
            . 'changed, every per-article case below moved with it and none of them can say so.');
    }

    /**
     * EVERY ARTICLE PAGE, IN THE READER'S OWN LANGUAGE, READ AS A DOM.
     *
     * Four separate facts, because they fail separately and for different reasons:
     *   - the element is THERE (the row's "a reader knows"),
     *   - its `datetime` is this article's own ISO value (the machine's copy),
     *   - its visible text is that value in the READER's language (the reader's copy),
     *   - and on an Arabic page the visible text is NOT the bare ISO string, which is the one
     *     assertion that fails if the localisation is reverted.
     */
    #[Test]
    #[DataProvider('articlePages')]
    public function test_the_freshness_label_is_on_the_page_in_the_readers_language(
        string $locale,
        string $uri,
        string $iso
    ): void {
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $iso,
            "PREMISE: {$uri} declares `" . self::KEY . ": {$iso}`, which is not an ISO date, so "
            . 'this case would be measuring a front-matter defect rather than the rendering. '
            . '`DocumentationArticleFreshnessTest` owns that half.');

        $response = $this->withSession(['LANGUAGE' => $locale])->get($uri);

        $response->assertOk();

        $time = $this->soleTimeElement($locale, $uri, $response->getContent());

        $this->assertSame($iso, $time['datetime'],
            "{$locale} {$uri}: the <time> element's `datetime` is `{$time['datetime']}` and the "
            . "article's front matter says `{$iso}`. The machine-readable value must be this "
            . "article's own date, not another article's and not a formatted string.");

        $expected = $this->expectedVisibleDate($locale, $iso);

        $this->assertSame($expected, $time['text'],
            "{$locale} {$uri}: a reader sees `{$time['text']}` where the date should read "
            . "`{$expected}`. `App\\Support\\TimelineMoment::formatDate()` is what the view calls, "
            . 'and it resolves `ar` to `ar_SY` so a Syrian merchant gets the Levantine month name '
            . 'rather than the transliterated Gregorian one.');

        if ($locale === 'ar') {
            /* THE DIRECTION THAT FAILS. An Arabic page printing the ISO string satisfies the
               `datetime` assertion and nothing else; this says so in its own words rather than
               leaving it to the equality above, because an equality failure on two date strings
               does not tell the reader of the failure WHY it matters. */
            $this->assertNotSame($iso, $time['text'],
                "{$locale} {$uri}: the Arabic page shows the bare ISO date `{$iso}` as its "
                . 'visible text. A reader of an Arabic help page is being shown a machine value '
                . 'instead of a date in their language (GAP-108).');
        }

        $this->assertStringContainsString($this->expectedLabel($locale), $response->getContent(),
            "{$locale} {$uri}: the date is rendered without the reader's own \"Last Updated\" "
            . 'label, so they see a bare date and have to guess what it means.');
    }

    /**
     * The one `<time>` element of the page, with its attribute and its text read separately.
     *
     * EXACTLY ONE, and the count is asserted rather than the first match taken: a second `<time>`
     * arriving from the layout or a future block would make every assertion here depend on
     * document order, which is the kind of dependency that holds until somebody reorders a
     * template.
     *
     * @return array{datetime: string, text: string}
     */
    private function soleTimeElement(string $locale, string $uri, string $html): array
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);

        /* The platform layout declares `<meta charset="utf-8">`, and the hint is repeated here so
           that reading an element's TEXT -- which this file does and the link census does not --
           cannot depend on libxml's guess for a page whose date is `25 تشرين الثاني 2026`. */
        $document->loadHTML('<?xml encoding="utf-8" ?>' . $html);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $found = (new \DOMXPath($document))->query('//time');
        $count = $found === false ? 0 : $found->length;

        $this->assertSame(1, $count,
            "{$locale} {$uri}: the page carries {$count} <time> elements, expected exactly 1. "
            . 'Zero means a reader cannot tell how old this article is, which is the whole of '
            . 'GAP-108; more than one means this measurement no longer knows which it is reading.');

        /** @var \DOMElement $element */
        $element = $found->item(0);

        return [
            'datetime' => $element->getAttribute('datetime'),
            'text'     => trim($element->textContent),
        ];
    }

    /**
     * The date as the product itself would format it for this reader.
     *
     * Computed through `TimelineMoment` under the locale actually in force, rather than reproduced
     * here: a second implementation of the format would agree with the first until one of them
     * changed, and then this file would be asserting the old product.
     */
    private function expectedVisibleDate(string $locale, string $iso): string
    {
        return $this->underLocale($locale, static fn () => TimelineMoment::formatDate($iso));
    }

    /** The "Last Updated" label as this reader's language file writes it. */
    private function expectedLabel(string $locale): string
    {
        return $this->underLocale($locale, static fn () => __('Last Updated'));
    }

    /** @return string */
    private function underLocale(string $locale, callable $callback): string
    {
        $was = app()->getLocale();

        try {
            app()->setLocale($locale);

            return (string) $callback();
        } finally {
            app()->setLocale($was);
        }
    }
}
