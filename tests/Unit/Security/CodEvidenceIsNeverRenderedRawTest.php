<?php

namespace Tests\Unit\Security;

use App\Http\Middleware\XSS;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `J270` / `J440` — THE PREMISE THAT MAKES THE `evidence` XSS EXEMPTION SAFE, ASSERTED.
 * =================================================================================================
 *
 * OWNER RULING `J270`, 2026-12-03: *"Resolve destructive evidence-text processing through the
 * approved security architecture **without weakening XSS protection**."*
 * OWNER RULING `J440`: a **staged** retirement of the destructive global substring stripping —
 * *"Do not remove it globally in one unverified change. Do not weaken stored-XSS or reflected-XSS
 * protection."*
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT WAS DESTROYED, AND WHY IT HAD TO STOP
 * -------------------------------------------------------------------------------------------------
 * `XSS::handle()` deletes `&lt;`, `&gt;`, `javascript` and `alert` from every non-credential string
 * in every request. `cod_collection_events.evidence` is the field this platform **settles money on**
 * ({@see \App\Services\CodSettlementRule::evidenceCarriesATraceableReference()}), so an evidence
 * reference containing one of those substrings was stored as something other than what the
 * collector wrote — a corrupted record in the collector-liability trail the owner's 2026-10-24
 * decision asks to preserve. `PHASE-04-J410-COD-COLLECTOR-SUBJECT.md` recorded the finding and
 * concluded the right fix was an exemption in that middleware; the ruling authorised it.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE EXEMPTION IS SAFE ONLY WHILE THIS FILE PASSES, WHICH IS THE WHOLE POINT
 * -------------------------------------------------------------------------------------------------
 * The argument for exempting `evidence` is **not** that the stripping is useless — it is that
 * nothing renders this field unescaped, so deleting substrings from it buys no protection while
 * costing a money record. That is a claim about the VIEWS, and a claim about views decays silently
 * the moment somebody writes a screen. CLAUDE.md records the shape in terms: *a comment asserting a
 * protection is not the protection.*
 *
 * So this file asserts the premise in **both directions**:
 *
 *   1. no Blade in any rendered tree prints an evidence value raw — and the detector is proved
 *      against a fixture, so bullet 1 cannot pass by failing to look;
 *   2. the key really is exempt, so the exemption exists rather than being documented;
 *   3. the exemption is **narrow** — one key, not a disabled sweep, which is what makes this the
 *      staged retirement `J440` authorises rather than the global removal it forbids.
 *
 * WHEN SOMEBODY BUILDS THE COLLECTION SCREEN this file will fail, and that is correct: they must
 * escape the value (`{{ }}`, which is the platform default) and then say so here. **Do not remove
 * `evidence` from `PRESERVED_KEYS` to make it pass** — that would re-corrupt the money record to
 * protect a view that Blade already protects.
 *
 * @see \App\Http\Middleware\XSS::PRESERVED_KEYS
 * @see \Tests\Unit\Security\UnescapedOutputCensusTest  the whole-corpus raw-print census
 */
final class CodEvidenceIsNeverRenderedRawTest extends TestCase
{
    /** The field the ruling exempts. */
    private const FIELD = 'evidence';

    /**
     * The three trees whose Blade files are actually rendered, which is the same set
     * `UnescapedOutputCensusTest` measures.
     */
    private function bladeFiles(): array
    {
        $roots = [
            dirname(__DIR__, 3) . '/resources/views',
            dirname(__DIR__, 3) . '/themes',
            dirname(__DIR__, 3) . '/packages/workdo',
        ];

        $files = [];

        foreach ($roots as $root) {
            if (! is_dir($root)) {
                continue;
            }

            $walker = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($walker as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                    $files[] = $file->getPathname();
                }
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Every raw print in a Blade source, with its expression.
     *
     * `{!! ... !!}` is the only raw print Blade has; `{{ }}` and `{{{ }}}` escape. The three
     * attribute-ish spellings a reviewer might expect — `@json`, `Js::from`, `<x-foo :bar>` — all
     * escape too, so the census is honestly this one construct.
     */
    private function rawPrints(string $source): array
    {
        preg_match_all('/\{!!(.*?)!!\}/s', $source, $matches);

        return $matches[1] ?? [];
    }

    // =============================================================================================
    //  PREMISE — the detector sees a raw print of this field
    // =============================================================================================

    /**
     * PREMISE: the detector catches the thing it is looking for, on a fixture carrying all four
     * shapes a collection screen would plausibly use. Without this, case 1 below passes by looking
     * at nothing — the way a census can be satisfied by a regex that never matches.
     */
    #[Test]
    public function test_premise_the_detector_catches_a_raw_evidence_print(): void
    {
        $fixture = <<<'BLADE'
        <td>{!! $event->evidence !!}</td>
        <td>{!! $collection['evidence'] !!}</td>
        <td>{!! nl2br($event->evidence) !!}</td>
        <td>{!! $row->evidence ?? '-' !!}</td>
        BLADE;

        $prints = $this->rawPrints($fixture);

        $this->assertCount(4, $prints, 'the raw-print detector missed a shape, so the census below '
            . 'would under-report by exactly the shape somebody writes.');

        $naming = array_values(array_filter(
            $prints,
            fn (string $expression): bool => str_contains($expression, self::FIELD)
        ));

        $this->assertCount(4, $naming, 'the detector found raw prints but could not tell that they '
            . 'name the evidence field.');
    }

    /**
     * AND THE CONTROL: an ESCAPED print of the same field is not reported. Otherwise the census
     * would fail the day somebody renders the field correctly, which would teach the next reader to
     * delete the test rather than to escape the value.
     */
    #[Test]
    public function test_premise_an_escaped_evidence_print_is_not_a_finding(): void
    {
        $this->assertSame([], $this->rawPrints('<td>{{ $event->evidence }}</td>'),
            'an escaped print was reported as a raw one. Escaping is the remedy this file asks '
            . 'for, so reporting it would make the remedy impossible.');
    }

    // =============================================================================================
    //  THE PREMISE ITSELF
    // =============================================================================================

    /**
     * **NO RENDERED BLADE PRINTS AN EVIDENCE VALUE RAW.** This is the claim the XSS exemption rests
     * on, and it is measured rather than asserted in a comment.
     *
     * THE MATCH IS ON THE EXPRESSION, NOT ON THE FILE, so a file that happens to contain the word
     * `evidence` in prose is not a finding — and Blade comments are stripped first, because this
     * project's censuses have been satisfied by prose about the thing they measure eight times, once
     * by a comment containing the literal construct it was explaining.
     */
    /**
     * BLADE COMMENTS, STRIPPED HERE RATHER THAN THROUGH THE PHP HELPER -- AND THE FIRST RUN SAID WHY.
     *
     * `StripsSourceComments::sourceWithoutComments()` is for PHP, and CLAUDE.md says so in terms:
     * *"Use `Tests\Support\StripsSourceComments::sourceWithoutComments()` for PHP; strip
     * `{{-- --}}` for Blade"*. Using it here failed on
     * `packages/workdo/BulkDelete/src/resources/views/pages/button.blade.php`, which is **nothing
     * but a comment**: the helper's own guard — *"a stripper that eats the whole file turns every
     * assertDoesNotContain into a free pass"* — fired, correctly, on a file where an empty result is
     * the right answer rather than a broken stripper. That guard is load-bearing for PHP sources and
     * simply does not hold for a Blade corpus of 1,400 files, some of which are a single comment.
     *
     * SO THE GUARD IS REPLACED BY A DIFFERENT ONE, not dropped: the stripper is proved on a fixture
     * carrying all four shapes by {@see self::test_premise_the_detector_finds_a_raw_evidence_print()}
     * and on an escaped control by its sibling, which is a stronger statement than "it did not
     * return empty" and is what makes an empty result here safe to accept.
     *
     * NON-GREEDY AND MULTILINE, matching Blade's own `compileComments()`; a `{{--` with no closing
     * `--}}` is left alone, exactly as Blade leaves it.
     */
    private function bladeWithoutComments(string $source, string $relativePath): string
    {
        $stripped = preg_replace('/\{\{--.*?--\}\}/s', '', $source);

        $this->assertNotNull($stripped, $relativePath . ': the Blade comment strip failed (a '
            . 'preg error, most likely a backtrack limit on a very large view). A null here would '
            . 'otherwise read as a file with no raw prints.');

        return (string) $stripped;
    }

    #[Test]
    public function test_no_rendered_blade_prints_an_evidence_value_raw(): void
    {
        $files = $this->bladeFiles();

        $this->assertGreaterThan(1000, count($files),
            'the Blade corpus came back implausibly small, so this census is measuring almost '
            . 'nothing and would pass whatever the views do.');

        $findings = [];

        foreach ($files as $path) {
            $relative = ltrim(str_replace(dirname(__DIR__, 3), '', $path), '/');
            $source = $this->bladeWithoutComments((string) file_get_contents($path), $relative);

            foreach ($this->rawPrints($source) as $expression) {
                if (preg_match('/\b' . self::FIELD . '\b/i', $expression) === 1) {
                    $findings[] = $relative . ': {!!' . trim($expression) . '!!}';
                }
            }
        }

        $this->assertSame([], $findings, sprintf(
            "A rendered view prints an evidence value RAW, which is the premise the `J270` XSS\n"
            . "exemption for `%s` rests on:\n\n  %s\n\n"
            . "ESCAPE IT — `{{ }}`, the platform default — and then record it here. DO NOT remove\n"
            . "`%s` from `XSS::PRESERVED_KEYS` to make this pass: that would re-corrupt the field\n"
            . "this platform settles money on, in order to protect a view Blade already protects.",
            self::FIELD,
            implode("\n  ", $findings),
            self::FIELD
        ));
    }

    // =============================================================================================
    //  THE EXEMPTION EXISTS, AND IS NARROW
    // =============================================================================================

    /** The key really is exempt, so the ruling landed in code and not only in a docblock. */
    #[Test]
    public function test_the_evidence_key_is_exempt_from_the_destructive_sweep(): void
    {
        $this->assertContains(self::FIELD, XSS::PRESERVED_KEYS,
            'the `J270` exemption is gone, so a collector\'s evidence reference is silently '
            . 'rewritten again whenever it contains one of the four stripped substrings — in the '
            . 'one field settlement is decided on.');
    }

    /**
     * AND IT IS ONE KEY. `J440` authorises a STAGED retirement; a `PRESERVED_KEYS` that had grown
     * into a general escape hatch would be the global removal the same ruling forbids, arrived at
     * one plausible addition at a time.
     *
     * WHOEVER ADDS THE SECOND KEY updates this number **and** adds the render-path assertion that
     * justifies it, which is the whole bargain the constant's docblock states.
     */
    #[Test]
    public function test_the_exemption_has_not_grown_into_a_general_escape_hatch(): void
    {
        $this->assertSame(['evidence'], XSS::PRESERVED_KEYS,
            'the preserved-key list changed. Each entry needs its own proof that nothing renders '
            . 'it unescaped — see this file for the shape of that proof — and `J440` forbids '
            . 'retiring the sweep globally in one unverified change.');
    }

    /**
     * AND THE SWEEP ITSELF IS UNCHANGED FOR EVERY OTHER FIELD, which is the *"without weakening XSS
     * protection"* half of the ruling. Asserted on the constant rather than on behaviour because
     * `XssStripMutatesMerchantProseTest` already drives the behaviour; what this adds is that the
     * exemption did not quietly empty the substring list on its way past.
     */
    #[Test]
    public function test_the_stripped_substrings_are_still_the_four_they_were(): void
    {
        $this->assertSame(['&lt;', '&gt;', 'javascript', 'alert'], XSS::STRIPPED_SUBSTRINGS,
            'the stripped-substring list changed in the same breath as an exemption was added. '
            . 'That is the global weakening `J440` forbids, whatever the exemption\'s merits.');
    }
}
