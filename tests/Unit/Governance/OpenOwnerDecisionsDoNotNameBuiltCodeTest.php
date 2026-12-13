<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A GOVERNANCE DOCUMENT MUST NOT CLAIM A CLAUSE IS BLOCKED WHILE ITS IMPLEMENTATION IS ON DISK.
 * =================================================================================================
 *
 * THE DEFECT THIS EXISTS FOR, MEASURED THREE TIMES ON ONE DECISION. `J38` (`CUST-003`) has three
 * clauses — an orthographic Arabic fold, a curated synonym dictionary, and dynamic filters. Each was
 * built under the owner's delegation, and **not one of the three build commits touched a governance
 * file**: verified with `git show --stat` on `dfad8c525`, `2a2765503` and `55d4901f3`. So
 * `OWNER-DECISION-PACKAGE.md` and `MASTER-PLAN-GAP-REGISTER.md` went on saying
 * `Blocks: IMPLEMENTATION` for work that had shipped.
 *
 * THE COST IS NOT COSMETIC AND THE THIRD INSTANCE PROVED IT. The register's own `GAP-190` row already
 * records the first instance and draws the lesson — *"a stale row is worse than a wrong one, since it
 * sends a reader to re-scope work that exists"* — and then the row went stale again, twice, in the
 * paragraph that says so. On 2026-12-13 a Phase 03 lane was briefed from that row to *"build the
 * dynamic storefront filters, end to end, in all four layout copies and both directions"* and found
 * `App\Support\Storefront\ProductFacets` already built, applied at both web doors, rendered, and
 * covered by 52 passing tests. A lane's whole task was scoped from a sentence that was a week out of
 * date.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE PAIRS ARE ENUMERATED RATHER THAN DISCOVERED
 * -------------------------------------------------------------------------------------------------
 * There is no general way to ask a Markdown sentence which class would satisfy it, and a census that
 * tried would be the dangerous-spellings shape `CLAUDE.md` warns about — *"a list of dangerous
 * spellings is always short by the one nobody thought of"*. So this does the opposite of guessing: it
 * states, as data, the pairs somebody has actually read — a clause, the class that implements it, and
 * the marker the document uses to call it blocked — and it is checked in BOTH directions, so a pair
 * cannot pass vacuously.
 *
 * ADDING A ROW IS THE WAY TO EXTEND THIS. Deleting one, or loosening a marker to make a run green, is
 * the forbidden use: the red run IS the report that a document needs reading.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IT DOES NOT CLAIM
 * -------------------------------------------------------------------------------------------------
 * That a class on disk satisfies the requirement — a navigation aid is not proof, as this project's
 * own architecture-graph note says. It claims the narrower, checkable thing: a document may not call a
 * clause BLOCKED ON IMPLEMENTATION while the implementation it was blocking exists. Whether what
 * shipped is the right answer stays an owner question, which is why both amended entries still carry
 * what remains genuinely theirs.
 */
final class OpenOwnerDecisionsDoNotNameBuiltCodeTest extends TestCase
{
    private const REPO = __DIR__ . '/../../..';

    private const DECISIONS = 'docs/development/OWNER-DECISION-PACKAGE.md';
    private const REGISTER = 'docs/development/MASTER-PLAN-GAP-REGISTER.md';

    /**
     * Each clause somebody has read, with the class that implements it.
     *
     * `blocked_marker` is the phrase the documents use to say a clause still blocks implementation.
     * It must NOT appear beside the clause's name once `class` is on disk. `built_marker` is what the
     * document must say instead, so the correction cannot be made by deleting the sentence.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function clauses(): array
    {
        return [
            // clause                     implementing class                                  built_marker
            'CUST-003 dynamic filters' => [
                'App/Support/Storefront/ProductFacets.php',
                'ProductFacets',
                'فلاتر ديناميكية',
            ],
            'CUST-003 synonym dictionary' => [
                'App/Support/Search/SynonymRegistry.php',
                'SynonymRegistry',
                'مرادفات',
            ],
            'CUST-003 orthographic fold' => [
                'App/Support/Search/ArabicSearchText.php',
                'ArabicSearchText',
                /* The document's own name for this clause. The CLASS is asserted separately, on the
                   register row; the marker has to be the words the `Blocks:` line really uses, or
                   the ratchet measures a phrasing nobody writes. */
                'orthographic',
            ],
        ];
    }

    private function read(string $relative): string
    {
        $path = self::REPO . '/' . $relative;

        $this->assertFileExists($path, $relative . ' is not on disk');

        return (string) file_get_contents($path);
    }

    /*
    |--------------------------------------------------------------------------
    | PREMISES — a ratchet whose inputs are missing passes vacuously
    |--------------------------------------------------------------------------
    */

    public function test_premise_both_governance_documents_are_present_and_discuss_this_decision(): void
    {
        foreach ([self::DECISIONS, self::REGISTER] as $document) {
            $text = $this->read($document);

            $this->assertStringContainsString('J38', $text, sprintf(
                '%s no longer mentions `J38`. If the decision was renamed, re-point this file; if it '
                . 'was closed, the pairs below should be re-read rather than silently unchecked.',
                $document
            ));
            $this->assertStringContainsString('CUST-003', $text);
        }
    }

    /**
     * THE DIRECTION NOBODY WRITES, AND IT IS THE ONE THAT KEEPS THE OTHER HONEST.
     *
     * Every pair names a class. If one were deleted or moved, the "is it still called blocked?" case
     * below would pass for the wrong reason — nothing is built, so nothing is wrongly described —
     * while the documents went on saying it shipped.
     */
    #[DataProvider('clauses')]
    public function test_every_declared_clause_still_has_the_implementation_it_names(
        string $file,
        string $class,
        string $builtMarker
    ): void {
        $path = self::REPO . '/app/' . substr($file, strlen('App/'));

        $this->assertFileExists($path, sprintf(
            '`%s` is gone. Either the clause was reverted — in which case BOTH governance entries must '
            . 'say so again — or the class moved and this row needs re-pointing. It must not be '
            . 'deleted to make the run green.', $file
        ));

        $source = (string) file_get_contents($path);

        $this->assertStringContainsString('class ' . $class, $source, sprintf(
            '`%s` no longer declares `%s`, so the pair names a file rather than an implementation.',
            $file, $class
        ));

        $this->assertStringContainsString('CUST-003', $source, sprintf(
            '`%s` no longer cites the requirement it implements, so nothing on disk connects the code '
            . 'to the decision this file reconciles it against.', $class
        ));

        $this->assertNotSame('', $builtMarker);
    }

    /**
     * THE CLAIM ITSELF: `Blocks: IMPLEMENTATION` may not name a clause that is built.
     *
     * The assertion is scoped to the `Blocks:` LINE rather than to the whole document — the entry
     * discusses every clause at length and a document-wide search would answer *"is this phrase
     * anywhere"*, which is the scoping error `CLAUDE.md` records a 7,000-line stylesheet assertion
     * making.
     */
    public function test_the_blocks_line_does_not_name_a_clause_whose_code_is_on_disk(): void
    {
        $text = $this->read(self::DECISIONS);

        $open = strpos($text, '### J38');
        $this->assertNotFalse($open, 'the `J38` entry is gone from the decision package.');

        $entry = substr($text, (int) $open);
        if (($next = strpos($entry, "\n### ")) !== false) {
            $entry = substr($entry, 0, $next);
        }

        $lines = array_values(array_filter(
            preg_split('/\R/', $entry) ?: [],
            static fn ($line) => str_contains((string) $line, 'Blocks: IMPLEMENTATION')
        ));

        $this->assertCount(1, $lines,
            'the `J38` entry does not carry exactly one `Blocks: IMPLEMENTATION` line, so this case '
            . 'does not know which sentence states the block.');

        /* The sentence runs past the line break, so take the paragraph the marker opens. */
        $position = strpos($entry, 'Blocks: IMPLEMENTATION');
        $paragraph = substr($entry, (int) $position);
        if (($end = strpos($paragraph, "\n\n")) !== false) {
            $paragraph = substr($paragraph, 0, $end);
        }

        /*
         * THE ASSERTION IS ON THE FIRST SENTENCE, AND THE FIRST DRAFT OF THIS FILE WAS NOT — IT
         * FAILED AGAINST ITS OWN CORRECTION.
         *
         * The amended paragraph says *"no longer «فلاتر ديناميكية»"*, so a paragraph-wide
         * `assertStringNotContainsString` reports the marker present and calls a correct entry
         * stale. That is `CLAUDE.md`'s census-reads-prose trap arriving inside the ratchet written
         * to stop a governance document going stale: measured on the first run.
         *
         * So the CONVENTION is asserted instead, and it is a convention worth having: the FIRST
         * SENTENCE of the `Blocks:` paragraph states what is blocked, and everything after it is
         * the record of what no longer is. A built clause may therefore not appear in the first
         * sentence, and MUST appear after it behind the words "no longer" — two assertions, both
         * positive in form, neither satisfiable by prose about the other.
         */
        $end = strpos($paragraph, '. ');
        $this->assertNotFalse($end,
            'the `Blocks: IMPLEMENTATION` paragraph has no sentence boundary, so this case cannot '
            . 'tell the claim from the record of what is no longer claimed. Keep the convention: '
            . 'first sentence states what is blocked.');

        $claim = substr($paragraph, 0, (int) $end + 1);
        $record = substr($paragraph, (int) $end + 1);

        $this->assertNotSame('', trim($record),
            'premise: the paragraph carries a record after its claim, so the "no longer" assertions '
            . 'below are reading something.');

        foreach (self::clauses() as $name => [$file, $class, $builtMarker]) {
            $this->assertFileExists(self::REPO . '/app/' . substr($file, strlen('App/')));

            $this->assertStringNotContainsString($builtMarker, $claim, sprintf(
                "the `Blocks: IMPLEMENTATION` claim still names %s (\"%s\"), whose implementation "
                . "`%s` is on disk. THREE build commits for this decision touched no governance "
                . "file, and the third sent a lane to re-scope work that exists. Amend the entry "
                . "with what was built and narrow the claim to what is genuinely still the owner's; "
                . "do not delete this row.\n\nThe claim reads:\n\n  %s",
                $name, $builtMarker, $class, trim($claim)
            ));

            $this->assertMatchesRegularExpression(
                '/no longer[^.]{0,200}' . preg_quote($builtMarker, '/') . '/ui',
                $record,
                sprintf(
                    'the `Blocks:` paragraph does not record that %s ("%s") is no longer blocked. '
                    . 'The absence from the claim above is satisfied by deleting the clause, which '
                    . 'loses the fact that it shipped; the entry has to SAY so. Implementation: `%s`.',
                    $name, $builtMarker, $class
                )
            );
        }
    }

    /**
     * AND THE REGISTER ROW MUST SAY SO TOO, because that is the document a lane is briefed from.
     *
     * `GAP-190` is where the 2026-12-13 re-scope came from. The decision package being correct while
     * the register row still reads "the filter half entirely" is exactly the state that caused it, so
     * both are checked rather than the canonical one only.
     */
    #[DataProvider('clauses')]
    public function test_the_register_row_records_each_built_clause(
        string $file,
        string $class,
        string $builtMarker
    ): void {
        $text = $this->read(self::REGISTER);

        $open = strpos($text, '| `GAP-190` |');
        $this->assertNotFalse($open, '`GAP-190` is gone from the register.');

        $row = substr($text, (int) $open);
        if (($end = strpos($row, "\n| `")) !== false) {
            $row = substr($row, 0, $end);
        }

        $this->assertStringContainsString($class, $row, sprintf(
            '`GAP-190` does not name `%s`, the class that implements one of `CUST-003`\'s three '
            . 'clauses. The row is what a lane is briefed from: if it does not say the clause is '
            . 'built, the next lane will be told to build it again, which is what happened on '
            . '2026-12-13. Record it with its evidence.', $class
        ));

        $this->assertNotSame('', $file . $builtMarker);
    }
}
