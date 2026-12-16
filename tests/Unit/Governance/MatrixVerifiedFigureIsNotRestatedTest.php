<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\TestCase;

/**
 * THE VERIFIED-REQUIREMENT FIGURE IS STATED ONCE PER DOCUMENT, AND THAT ONCE IS THE ASSERTED ONE.
 * =================================================================================================
 *
 * `MasterPlanTraceabilityCountsTest` already pins ONE sentence in each of the three consumer
 * documents against `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s own rows:
 *
 *   - `CLAUDE.md`                                 §5's `<total> requirements, **<verified> verified complete, ...`
 *   - `docs/development/PROJECT-STATE.md`         `**Current figures (gate-enforced): ...**`
 *   - `docs/development/FINAL-CLOSURE-PACKAGE.md` `**Totals: <total> recovered · <verified> verified complete ...**`
 *
 * WHAT NOTHING PINNED WAS THE SECOND COPY, AND ON 2026-12-16 THERE WERE FOUR OF THEM -- three in
 * `PROJECT-STATE.md` and one in `FINAL-CLOSURE-PACKAGE.md`, all stale, in the document CLAUDE.md
 * tells a transferred session to read FIRST. The owner's own directive of that date had to carry the
 * correction as a numbered item: *"PROJECT-STATE.md contains a stale count of 218 verified
 * requirements."* That is the failure CLAUDE.md §4 names in one line -- **a duplicated figure is only
 * safe if something checks it** -- arriving in the file whose job is to tell the next session where
 * the project stands.
 *
 * THE WORST OF THE FOUR WAS WRONG AT THE MOMENT IT WAS WRITTEN, not merely later. The 2026-12-16
 * handoff block said *"unchanged at 218 of 394 verified"* on a tree whose matrix already read
 * **220**: `402cc18c2` (`PRICE-003`) is an ancestor of the very commit that wrote the sentence, and
 * `3d8aee762` (`PRICE-002`) had moved it to 219 the day before. The word "unchanged" was true of
 * that head's OWN work -- no status moved in it -- and false of the figure, and the number came from
 * copying the previous block rather than from reading the matrix. A restatement does not have to rot
 * to be wrong; it can be born wrong, and the only thing that separates the two cases is whether
 * anything re-reads the source.
 *
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE -- CLAUDE.md §3's rule, because a list of
 * dangerous spellings is always short by the one nobody thought of. The safe set here has exactly
 * one member per document: the sentence the sibling test reads. Any OTHER place in these documents
 * that states today's verified figure is a restatement by construction, whatever its wording.
 *
 * A PAST FIGURE IS NOT A RESTATEMENT AND IS DELIBERATELY ADMITTED. `PROJECT-STATE.md` records
 * `209 VERIFIED COMPLETE` and `203 verified complete` in dated blocks, and the corrected sentences
 * quote the stale **218** and **219** to say what went wrong. Those are records of a measurement on
 * a date -- the same distinction `DialectCensusFigureIsNotRestatedTest` draws for the report-dialect
 * counts, and deleting them would destroy the history that explains why this ratchet exists. Only a
 * figure equal to TODAY'S is forbidden outside the asserted sentence, because only that one reads as
 * current and will rot silently; a figure that differs is self-evidently history and the prose around
 * it says so.
 *
 * THE RATCHET THEREFORE TIGHTENS ITSELF. When the matrix next moves, yesterday's figure stops
 * matching and becomes admissible history, and the new figure is admissible in exactly one place --
 * so the document can never again hold two sentences that both claim to be current.
 */
class MatrixVerifiedFigureIsNotRestatedTest extends TestCase
{
    /**
     * The one admissible sentence per document: the spelling
     * `MasterPlanTraceabilityCountsTest` asserts against the matrix's rows.
     *
     * Keyed by repository-relative path. The value is a regex matching the WHOLE asserted
     * sentence, so that the figure inside it is excluded from the census along with its context
     * rather than by position.
     *
     * @var array<string, string>
     */
    private const ASSERTED_SENTENCE = [
        'CLAUDE.md' => '/\d+ requirements, \*\*\d+ verified complete, \d+ not, \+\d+ recovered and untracked = \d+ open\*\*/',
        'docs/development/PROJECT-STATE.md' => '/\*\*Current figures \(gate-enforced\): \d+ known requirements, \d+ verified complete, \d+ not\.\*\*/',
        'docs/development/FINAL-CLOSURE-PACKAGE.md' => '/\*\*Totals:\s*\d+ recovered\s*\x{00B7}\s*\d+ verified complete\s*\x{00B7}\s*\d+ not complete\.\*\*/u',
    ];

    /**
     * Every way these documents have ever spelled the pair, plus the bare count on its own.
     *
     * This list is allowed to be a list of SPELLINGS, unlike a safe set, because it only decides
     * WHERE to look; what makes an occurrence a failure is the figure matching today's, which no
     * unthought-of spelling can evade -- a spelling this misses merely goes unreported, it cannot
     * be wrongly reported.
     *
     * @var list<string>
     */
    private const PAIR_SHAPES = [
        '/\b(\d{2,4}) of \d{2,4} verified\b/i',
        '/\b\d{2,4} known requirements, (\d{2,4}) verified complete/i',
        '/\b\d{2,4} (?:requirements )?recovered[^.\n]{0,40}?(\d{2,4}) verified complete/i',
        '/\*\*(\d{2,4}) VERIFIED COMPLETE\b/',
        '/\b(\d{2,4}) verified complete\b/i',
        '/\bmatrix records \*\*(\d{2,4})\b/i',
    ];

    /** The matrix's own headline, which is itself asserted against its rows by the sibling test. */
    private function currentVerifiedFigure(): int
    {
        $matrix = (string) file_get_contents(
            dirname(__DIR__, 3).'/docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md'
        );

        $this->assertSame(
            1,
            preg_match('/\*\*(\d+) requirements recovered\. (\d+) VERIFIED COMPLETE\./', $matrix, $m),
            'PREMISE: the matrix no longer states its headline in the form this test reads. '
            .'MasterPlanTraceabilityCountsTest asserts that headline against the rows; if its shape '
            .'changed, change both.'
        );

        return (int) $m[2];
    }

    /** PREMISE: each document really does carry the asserted sentence, or the census excludes nothing. */
    public function test_premise_every_document_carries_the_one_asserted_sentence(): void
    {
        foreach (self::ASSERTED_SENTENCE as $path => $pattern) {
            $body = (string) file_get_contents(dirname(__DIR__, 3).'/'.$path);

            $this->assertSame(
                1,
                preg_match_all($pattern, $body),
                sprintf(
                    'PREMISE: %s must carry the test-asserted figure sentence exactly once. If it '
                    .'now spells it differently, update ASSERTED_SENTENCE here AND '
                    .'MasterPlanTraceabilityCountsTest, which reads the same sentence.',
                    $path
                )
            );
        }
    }

    /**
     * THE RATCHET. Outside the asserted sentence, today's figure may not appear.
     */
    public function test_todays_verified_figure_is_stated_once_per_document(): void
    {
        $today = $this->currentVerifiedFigure();
        $offences = [];

        foreach (self::ASSERTED_SENTENCE as $path => $assertedPattern) {
            $body = (string) file_get_contents(dirname(__DIR__, 3).'/'.$path);

            // Remove the admissible sentence, so what remains is every OTHER statement of the pair.
            $rest = (string) preg_replace($assertedPattern, '', $body);

            foreach (self::PAIR_SHAPES as $shape) {
                if (preg_match_all($shape, $rest, $hits, PREG_SET_ORDER) === 0) {
                    continue;
                }

                foreach ($hits as $hit) {
                    if ((int) $hit[1] !== $today) {
                        continue;   // a PAST figure: a dated record, deliberately admitted.
                    }

                    $offences[] = sprintf('%s: %s', $path, trim($hit[0]));
                }
            }
        }

        $this->assertSame(
            [],
            $offences,
            sprintf(
                "The current verified figure (%d) is restated outside the one sentence a test "
                ."asserts against the matrix's rows. A second copy that is correct today is the "
                ."hazard -- it rots silently, and on 2026-12-16 four of them were stale at once in "
                ."the first file a transferred session reads. Delete the copy and point at the "
                ."asserted sentence; do NOT update it. A figure that DIFFERS from today's is "
                ."admitted as a dated record.\n  %s",
                $today,
                implode("\n  ", $offences)
            )
        );
    }
}
