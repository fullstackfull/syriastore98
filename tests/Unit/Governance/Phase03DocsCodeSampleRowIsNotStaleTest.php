<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P03-D-03` — THE ROW SAID THE DOCUMENTATION CORPUS HAS NO CODE SAMPLES. IT HAS FOUR FILES OF THEM.
 * =================================================================================================
 *
 * MEASURED 2026-12-02. `P03-D-03` is *"Preserve correct Arabic typography, RTL layout, navigation,
 * code samples and English LTR reading direction"*, and its `Actual behaviour` read, in capitals:
 *
 *     CODE SAMPLES ARE UNEXERCISED: `grep -rln '```' resources/docs/` returns no file -- the corpus
 *     contains zero code blocks, so bidirectional code rendering has never been exercised in either
 *     language.
 *
 * That command now returns **four** files — the English and Arabic copies of two articles — and
 * `app/Support/Docs/DocumentationRenderer.php` carries thirty lines of docblock about the case,
 * three substitutions that isolate it (`<pre><code`, a bare `<pre>`, and inline `<code>`), and
 * **eight assertions across four cases** in `PlatformDocsArticleRenderTest`, in both locales.
 *
 * SO THE ROW WAS THE LAST THING STILL SAYING IT WAS NOT DONE — and the disposition document for the
 * same requirement already knew, which is the part worth a test. `PHASE-03-BLOCKED-DISPOSITIONS.md`
 * §7 records `P03-D-03` as *"Owner item: native Arabic review. **Code samples closed by
 * `GAP-106`**"*. Two governance documents about one requirement, one current and one stale, with
 * nothing comparing them.
 *
 * AND THE INSTRUMENT WAS VERIFIED RATHER THAN TRUSTED, because the thing this project keeps finding
 * is a test that passes for the wrong reason. The fenced-block substitution was removed from the
 * renderer and the suite re-run: `a code block is direction isolated in both languages` went red in
 * **both** data sets while `inline code is direction isolated too` stayed green — which is correct,
 * since inline code is a separate regex, and is what shows the two mechanisms are independently
 * covered rather than one assertion satisfying both. 50 passed before, 2 failed / 48 passed with the
 * isolation removed, 50 passed again on restore.
 *
 * A `curl` IS NOT THE INSTRUMENT HERE AND SAID THE REASSURING THING. `curl` with a `LANGUAGE`
 * cookie returned HTTP 200 and `<pre dir="ltr"><code dir="ltr" class="language-csv">` — but
 * **`dir="rtl"` appeared nowhere on the page**: 5 occurrences of `dir="ltr"` and 0 of `dir="rtl"`,
 * because the locale switch is driven in-browser, so that probe never rendered the Arabic page at
 * all. The same probe misled this lane once before, on storefront direction. The Feature test is the
 * instrument: its `page('ar', …)` helper asserts `dir="rtl"` is in the document before it looks at
 * anything else.
 *
 * WHAT THIS TEST DOES NOT CLAIM. The row stays `PARTIALLY IMPLEMENTED`: native Arabic typography
 * review is a native-speaker judgement, it has not happened, and it is the owner's. Only the
 * code-sample limb is closed.
 */
class Phase03DocsCodeSampleRowIsNotStaleTest extends TestCase
{
    private const MATRIX = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';
    private const CORPUS = 'resources/docs';

    /** The Feature test that proves the rendering, which the row has to point a reader at. */
    private const INSTRUMENT = 'PlatformDocsArticleRenderTest';

    /** @return array<string,array{0:string}> */
    public static function locales(): array
    {
        return ['en' => ['en'], 'ar' => ['ar']];
    }

    private function row(): string
    {
        $doc = (string) file_get_contents(base_path(self::MATRIX));

        $this->assertSame(1, preg_match('/^### `P03-D-03`.*?(?=^### `)/ms', $doc, $m),
            'premise: the matrix has no `P03-D-03` section, so nothing was read out of it.');

        return $m[0];
    }

    /** Files under one locale of the corpus that contain a fenced code block. */
    private function filesWithFencedCode(string $locale): array
    {
        $root = base_path(self::CORPUS . '/' . $locale);
        $found = [];

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'md'
                && str_contains((string) file_get_contents($file->getPathname()), '```')) {
                $found[] = str_replace(base_path() . '/', '', $file->getPathname());
            }
        }

        sort($found);

        return $found;
    }

    /**
     * THE PREMISE, IN BOTH LOCALES. A corpus that loses its code blocks makes the row's closure
     * false again, and this is what would say so.
     */
    #[Test]
    #[DataProvider('locales')]
    public function test_the_corpus_really_contains_a_code_sample_in_this_locale(string $locale): void
    {
        $files = $this->filesWithFencedCode($locale);

        $this->assertNotEmpty($files, sprintf(
            'No file under %s/%s contains a fenced code block, so `P03-D-03`\'s code-sample limb '
            . 'has nothing to exercise and its closure is no longer true. The limb exists because '
            . 'a left-to-right code sample inside a right-to-left page is the one genuinely hard '
            . 'rendering case in a bilingual documentation centre, and for 32 articles the corpus '
            . 'contained nothing to find it with while the stylesheet carried `.ss-ps-prose pre` '
            . 'rules for content that did not exist.',
            self::CORPUS,
            $locale
        ));
    }

    /**
     * AND THE ROW MUST NOT STILL STATE THE CLOSED LIMB AS AN OPEN GAP.
     *
     * The `Gap` field is the one a reader quotes, and this project keeps superseded prose on
     * purpose — so this looks at that FIELD rather than at the whole row, which is where a
     * statement of CURRENT state lives.
     */
    #[Test]
    public function test_the_rows_gap_field_no_longer_calls_the_code_samples_untested(): void
    {
        $row = $this->row();

        $this->assertSame(1, preg_match('/^- \*\*Gap:\*\*(.*)$/m', $row, $m),
            'premise: `P03-D-03` carries no `Gap:` field, so nothing was read out of it.');

        /* ONLY THE CURRENT HALF OF THE FIELD IS SCANNED, AND THE FIRST DRAFT OF THIS CASE DID NOT
           DO THAT -- it failed on the corrected row, because the correction QUOTES the sentence it
           supersedes. Keeping superseded prose is this matrix's deliberate practice and
           `P03-E-02`'s Gap field already spells the marker: *"Superseded text, kept: …"*. So the
           field is truncated at that marker and the CURRENT statement is what gets checked.

           THAT IS NOT A LOOPHOLE, because the marker has to be earned: text after it is a
           quotation introduced as superseded, and a row that simply pasted the marker in front of a
           live claim would be making the claim in the quotation, where a reader reads it as
           history. The alternative -- forbidding the phrase anywhere in the row -- would forbid
           recording what the gap WAS, which is the practice CLAUDE.md credits with keeping this
           matrix honest. */
        $gap = strtolower($m[1]);

        foreach (['superseded text, kept', 'superseded text:', 'it read:'] as $marker) {
            $at = strpos($gap, $marker);

            if ($at !== false) {
                $gap = substr($gap, 0, $at);
                break;
            }
        }

        $stale = str_contains($gap, 'code') && (
            str_contains($gap, 'untested')
            || str_contains($gap, 'unexercised')
            || str_contains($gap, 'no article contains')
        );

        $this->assertFalse($stale, sprintf(
            "`P03-D-03`'s Gap field still records the code-sample limb as open:\n  %s\n\n"
            . "Measured: %d file(s) under %s carry a fenced code block, the renderer isolates "
            . "them in three places, and %s proves it in BOTH locales -- verified by removing the "
            . "substitution and watching both data sets redden. PHASE-03-BLOCKED-DISPOSITIONS.md "
            . "§7 has recorded this limb as closed by `GAP-106` since 2026-11-26, so the two "
            . "governance documents disagreed and nothing compared them. What is genuinely open on "
            . "this row is the native Arabic typography review, which is the owner's.",
            trim($m[1]),
            count($this->filesWithFencedCode('en')) + count($this->filesWithFencedCode('ar')),
            self::CORPUS,
            self::INSTRUMENT
        ));
    }

    /** And the row has to point a reader at the proof, or the closure is an assertion of faith. */
    #[Test]
    public function test_the_row_names_the_instrument_that_proves_the_rendering(): void
    {
        $this->assertStringContainsString(self::INSTRUMENT, $this->row(), sprintf(
            '`P03-D-03` does not name `%s`, so a reader told the code-sample limb is closed has no '
            . 'way to check it. This is the same ratchet `Phase03PerformanceTargetsTest` applies to '
            . '`P03-E-02`, and for the same reason: a row that does not cite its evidence is how a '
            . 'lane gets dispatched to build something that already exists.',
            self::INSTRUMENT
        ));
    }
}
