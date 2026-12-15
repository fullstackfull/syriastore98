<?php

namespace Tests\Feature\Analytics;

use App\Support\Metrics\MerchantAnalyticsFigures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * ANA-008(d) — A MERCHANT CAN READ WHERE EACH OF THEIR OWN FIGURES CAME FROM.
 * =================================================================================================
 *
 * The recovered requirement is «توثيق تعريفات المؤشرات ومصادرها» — document metric definitions AND
 * THEIR SOURCES. Its clause (d) is the requirement's unmet half and it says so in terms: the clause
 * was written as *"not one rendered string in the product says which table, column or record a
 * figure comes from"*, and was then corrected to name ONE — the operator's platform-revenue screen
 * — with the correction's own words being *"what that does NOT close is this clause's own scope.
 * The clause says merchant-reachable, and that screen is operator-only behind
 * `PlatformOperatorOnly`, so no merchant can read a source statement anywhere."* This is that half.
 *
 * WHAT THIS TEST IS FOR, AND WHY THE DOCUMENT IS HALF OF IT. `MetricDefinitionsAreDocumentedTest`
 * already pins that §13 and §22–§27 exist and that each names a method that really computes it.
 * What nothing checked is whether the sentence a MERCHANT reads names the same records as the
 * section that defines the figure — and that is the drift that matters here, because the two are
 * written by different people at different times and both read as authoritative. So the agreement
 * is asserted against the document's own `**Source.**` paragraphs, parsed out of the section, rather
 * than against a second copy of them held in this file: a hardcoded expectation would go stale
 * exactly as silently as the thing it is guarding.
 *
 * THE SENTENCES LIVE IN THE FIGURES CLASS AND ARE ASSERTED THROUGH THE RENDERED PAGE. Both halves
 * are needed and neither is sufficient. Asking the class alone would pass for a map no view reads —
 * which is the shape `ANA-003`(d) records as *"implemented but unreachable, which for this
 * requirement is ABSENT"*. Reading the page alone would pass for a sentence hardcoded in the Blade,
 * which is the drift the class-side authorship exists to prevent. So one case drives the class, one
 * drives the page, and one asserts they are the same strings.
 *
 * ARABIC IS ITS OWN CASE AND IS NOT A SPOT CHECK. A missing `__()` key renders the ENGLISH string
 * with HTTP 200 and no log line, so a case that only asserts the page is 200 in Arabic proves
 * nothing at all. The Arabic case reads the key through `__($key, [], 'ar')` and additionally
 * asserts the ENGLISH sentence is ABSENT from the Arabic page, which is the only assertion that
 * distinguishes a translated string from an untranslated one.
 *
 * `APP_DEBUG` IS FORCED OFF, per `CLAUDE.md`: the debug bar injects its own badges into a rendered
 * page and a census over the body counts them.
 */
final class AnalyticsFiguresStateTheirSourceTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/analytics';

    private const DOC = 'docs/development/phase-5/PHASE-05-METRIC-DEFINITIONS.md';

    /**
     * Every count on this screen that must say where it was read from, mapped to the numbered
     * section of the definitions document that defines it.
     *
     * The keys are the figures class's own, and `conversion` is deliberately included even though
     * §13 states that nothing joins its two records: a figure assembled from two unjoined counts
     * needs its source statement MORE than one read from a single table, not less.
     *
     * @var array<string, string>
     */
    private const SOURCED = [
        'orders' => '22',
        'visits' => '23',
        'conversion' => '13',
        'customers' => '24',
        'devices' => '25',
        'channels' => '26',
        'sources' => '27',
    ];

    /**
     * `retention` carries a source on the screen and has NO section of its own in §22–§27 — it is
     * defined in §12, which is a `Metric`-layer section rather than a presenter one, so it is
     * exercised by the rendering and string cases and excluded from the record-agreement case.
     * Named here rather than omitted silently, because an unexplained absence from a map is
     * indistinguishable from a figure somebody forgot.
     */
    private const SOURCED_OUTSIDE_THE_PRESENTER_SECTIONS = ['retention'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /** The rendered page, whitespace collapsed. Never `strip_tags()` — see `CLAUDE.md`. */
    private function body(string $language = 'en'): string
    {
        [$merchant] = $this->makeTenant();
        $merchant->language = $language;
        $merchant->save();

        $request = $this->actingAs($merchant->fresh());

        if ($language !== 'en') {
            $request = $request->withCookie('LANGUAGE', $language);
        }

        $response = $request->get(self::URI);

        $this->assertSame(200, $response->getStatusCode(),
            self::URI . ' did not render for the store owner (HTTP ' . $response->getStatusCode()
            . '), so nothing below measured the page it is about.');

        return (string) preg_replace('/\s+/', ' ', str_replace(
            ["\u{2066}", "\u{2069}"],
            '',
            (string) $response->getContent()
        ));
    }

    /** @return array<string,string> */
    private function sources(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $figures = MerchantAnalyticsFigures::forStore((int) $store->id, 'USD');

        $this->assertArrayHasKey('figureSources', $figures,
            'MerchantAnalyticsFigures::forStore() returns no `figureSources` map, so no figure on the '
            . 'merchant analytics screen can state where it was read from. ANA-008(d).');

        return $figures['figureSources'];
    }

    /** One numbered section of the definitions document, scoped to that section. */
    private function section(string $number): string
    {
        $doc = (string) file_get_contents(base_path(self::DOC));

        preg_match('/^## ' . $number . '\. .*?(?=^## \d|\z)/ms', $doc, $body);

        $this->assertNotEmpty($body[0] ?? '',
            self::DOC . ' has no section ' . $number . '.');

        return $body[0];
    }

    /**
     * The backticked record names in a section's `**Source.**` paragraph — the records the document
     * says the figure is read from.
     *
     * @return list<string>
     */
    private function recordsTheDocumentNames(string $number): array
    {
        /*
         * TO THE NEXT BOLD LEAD-IN, NOT TO THE NEXT BLANK LINE. §13's `**Source.**` opens *"Two
         * records that nothing joins:"* and then names them in a MARKDOWN TABLE, so a parse that
         * stops at the first blank line reads a sentence that contains no record at all and reports
         * the screen as disagreeing with a section it agrees with. Measured: the first version of
         * this helper returned an empty record list for §13 alone and for no other section, which
         * is the shape of a parser bug rather than of a real disagreement -- a census that finds
         * nothing is the one to suspect first.
         */
        preg_match('/\*\*Source[^*]*\.\*\*(.*?)(?=\n\*\*|\Z)/s', $this->section($number), $paragraph);

        $this->assertNotEmpty($paragraph[1] ?? '',
            'Section ' . $number . ' of ' . self::DOC . ' has no `**Source.**` paragraph, so there '
            . 'is nothing for the screen to agree with. ANA-008 asks for the definition AND the '
            . 'source.');

        preg_match_all('/`([a-z_]+(?:\.[a-z_]+)?)`/', (string) $paragraph[1], $names);

        return array_values(array_unique($names[1]));
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 1. The sentences exist, and they exist where they cannot drift from the query
     * ---------------------------------------------------------------------------------------------
     */

    #[Test]
    public function test_every_count_on_the_screen_carries_a_source_sentence(): void
    {
        $sources = $this->sources();
        $expected = array_merge(
            array_keys(self::SOURCED),
            self::SOURCED_OUTSIDE_THE_PRESENTER_SECTIONS
        );

        foreach ($expected as $key) {
            $this->assertArrayHasKey($key, $sources,
                "The figure `{$key}` has no source sentence, so a merchant reading it cannot tell "
                . 'which records it came from.');

            $this->assertNotSame('', trim($sources[$key]),
                "The source sentence for `{$key}` is empty, which renders as a blank definition "
                . 'entry: worse than none, because the screen offers an answer and gives none.');
        }
    }

    /**
     * The sentences are authored beside the queries. A source written in the Blade is a second
     * claim about a query, free to drift from it.
     */
    #[Test]
    public function test_the_view_holds_no_source_sentence_of_its_own(): void
    {
        $view = (string) file_get_contents(base_path('resources/views/analytics/index.blade.php'));

        $this->assertStringNotContainsString("__('Source:", $view,
            'resources/views/analytics/index.blade.php authors a source sentence itself. Every one '
            . 'must come from MerchantAnalyticsFigures::forStore()\'s `sources` map, so the sentence '
            . 'and the query it describes cannot drift apart.');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 2. The merchant can actually read them
     * ---------------------------------------------------------------------------------------------
     */

    #[Test]
    public function test_the_screen_renders_every_source_sentence(): void
    {
        $body = $this->body();

        $this->assertStringContainsString(__('Where these figures come from'), $body,
            'The merchant analytics screen carries no source block at all. Until this shipped the '
            . 'only one in the product was the operator\'s, behind PlatformOperatorOnly, which is '
            . 'what ANA-008(d) records as the requirement\'s unmet half.');

        foreach ($this->sources() as $key => $sentence) {
            $this->assertStringContainsString(
                (string) preg_replace('/\s+/', ' ', e($sentence)),
                $body,
                "The source sentence for `{$key}` is in the figures class and is not on the page. "
                . 'A capability no screen exposes is, for this requirement, absent.'
            );
        }
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 3. The screen and the document name the same records
     * ---------------------------------------------------------------------------------------------
     */

    #[Test]
    public function test_the_screen_and_the_document_name_the_same_records(): void
    {
        $sources = $this->sources();
        $disagreements = [];

        foreach (self::SOURCED as $key => $section) {
            $sentence = strtolower($sources[$key]);
            $named = $this->recordsTheDocumentNames($section);

            /*
             * THE TEST IS THAT THE SCREEN NAMES AT LEAST ONE OF THE SECTION'S RECORDS, not all of
             * them, and the asymmetry is deliberate rather than lenient. A section's `**Source.**`
             * paragraph also names the control that makes the read safe -- `store_id`, `order_date`,
             * `created_at`, `scoped_models` -- and a merchant-facing sentence that recited every one
             * would be a schema tour rather than a provenance statement. What it must not do is name
             * a DIFFERENT record from the one the document defines the figure against, which is the
             * disagreement this case exists to catch, and the document's own leading record is the
             * table in every one of these seven sections.
             */
            $matched = array_filter($named, static function (string $record) use ($sentence): bool {
                if (str_contains($sentence, strtolower($record))) {
                    return true;
                }

                /*
                 * A DOTTED RECORD IS SATISFIED BY NAMING BOTH ITS PARTS. The document writes
                 * `shetabit_visits.device`; a sentence that names the table and the column
                 * separately is naming the same record and must not be reported as a disagreement.
                 * The AND is what keeps this from being a free pass: naming the table alone, or a
                 * column of some other table, still fails.
                 */
                if (! str_contains($record, '.')) {
                    return false;
                }

                [$table, $column] = explode('.', strtolower($record), 2);

                return str_contains($sentence, $table) && str_contains($sentence, $column);
            });

            if ($matched === []) {
                $disagreements[] = sprintf(
                    '`%s`: the screen says "%s" and §%s names %s — no record in common',
                    $key,
                    $sources[$key],
                    $section,
                    implode(', ', array_map(static fn ($r) => '`' . $r . '`', $named))
                );
            }
        }

        $this->assertSame([], $disagreements,
            "The merchant screen and the definitions document disagree about where a figure comes "
            . "from. A document that contradicts the product is worse than no document, because it "
            . "is the one a reader trusts:\n  " . implode("\n  ", $disagreements));
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 4. Arabic
     * ---------------------------------------------------------------------------------------------
     */

    #[Test]
    public function test_every_source_sentence_has_a_real_arabic_translation(): void
    {
        $english = (array) json_decode(
            (string) file_get_contents(base_path('resources/lang/en.json')),
            true
        );
        $arabic = (array) json_decode(
            (string) file_get_contents(base_path('resources/lang/ar.json')),
            true
        );

        $missing = [];

        foreach (array_keys($this->sources()) as $key) {
            $sentence = $this->sources()[$key];

            foreach ([['en.json', $english], ['ar.json', $arabic]] as [$file, $catalogue]) {
                if (! array_key_exists($sentence, $catalogue)) {
                    $missing[] = $file . ' has no entry for the `' . $key . '` source sentence';
                }
            }

            if (array_key_exists($sentence, $arabic) && $arabic[$sentence] === $sentence) {
                $missing[] = 'ar.json carries the ENGLISH text for the `' . $key . '` source '
                    . 'sentence, which renders as English on an Arabic page';
            }
        }

        $this->assertSame([], $missing,
            "A missing translation key renders the ENGLISH string with HTTP 200 and no log line, "
            . "so only this list says so:\n  " . implode("\n  ", $missing));
    }

    #[Test]
    public function test_the_screen_renders_the_source_block_in_arabic(): void
    {
        $body = $this->body('ar');

        $heading = __('Where these figures come from', [], 'ar');

        $this->assertNotSame('Where these figures come from', $heading,
            'ar.json has no entry for the source block heading, so the Arabic page would show the '
            . 'English one with HTTP 200 and nothing in the log.');

        $this->assertStringContainsString($heading, $body,
            'The Arabic page does not carry the Arabic source-block heading.');

        $this->assertStringNotContainsString('Where these figures come from', $body,
            'The Arabic page carries the ENGLISH source-block heading, which is what an untranslated '
            . 'string looks like — and it renders with HTTP 200, so only this assertion sees it.');
    }
}
