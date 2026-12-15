<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P03-M0-01` — THE M0 PROVENANCE RECORD, AND THE ONE THING IT MUST NEVER TURN INTO.
 * =================================================================================================
 *
 * `PHASE-03-EXECUTION-PREP.md` §M0 names three decisions and says of them, verbatim, that they
 * *"are not engineering choices and should be taken before the first commit, not during 03-A."*
 * All three were in fact taken **during** execution, **by engineering**.
 * `PHASE-03-DECISION-PROVENANCE.md` records that, with each decision's actual basis and whether
 * anybody with authority ever ruled on it.
 *
 * THE FAILURE THIS GUARDS IS NOT STALENESS — IT IS FORGERY, and it is one careless edit away. The
 * document's whole value is the distinction it draws in §0:
 *
 *   * a **decision register** entry says *the owner decided X on date D*, and is authority;
 *   * a **provenance record** entry says *X is what the product does, here is the basis, and here
 *     is whether anybody with authority ever ruled on it* — and is a question put to the owner.
 *
 * Minting a `D-` id in the product's sequence, or writing "DECIDED" into the owner-ruling column,
 * would make this file the authority for three decisions its author had no standing to take. That
 * is precisely what `CLAUDE.md` §4.1 forbids — *"every deferral grounded in an actual owner
 * decision; an engineering report deferring something is not one"* — and it would close
 * `P03-M0-01` on nothing. So the absence of a `D-` id is asserted as a POSITIVE requirement rather
 * than left to good intentions.
 *
 * AND THE SECOND HALF IS THE ORDINARY STALENESS. This requirement's traceability row read *"There
 * is no Phase 03 decision register, so none of the three has a dated decision record"* and its
 * `Next action` asked for the register to be opened — for as long as the document existed beside
 * it. A lane dispatched from that bullet writes it a second time. Same shape as `P03-E-02`'s row
 * against `PHASE-03-PERFORMANCE-TARGETS.md`, found in the same pass, which is why both are now
 * asserted rather than only corrected.
 */
class Phase03DecisionProvenanceTest extends TestCase
{
    private const RECORD = 'docs/development/phase-3/PHASE-03-DECISION-PROVENANCE.md';

    private const MATRIX = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $path = self::root() . '/' . $relative;
        $this->assertFileExists($path, "premise: {$relative} does not exist, so nothing was measured.");

        return (string) preg_replace('/<!--.*?-->/s', '', (string) file_get_contents($path));
    }

    /**
     * §1's at-a-glance table, keyed by decision number.
     *
     * @return array<int,array{question:string,ruling:string}>
     */
    private function decisions(): array
    {
        $doc = $this->read(self::RECORD);

        $rows = [];

        preg_match_all(
            '/^\|\s*([123])\s*\|\s*(.+?)\s*\|\s*(.+?)\s*\|\s*(.+?)\s*\|\s*(.+?)\s*\|\s*$/m',
            $doc,
            $all,
            PREG_SET_ORDER
        );

        foreach ($all as $m) {
            $rows[(int) $m[1]] = ['question' => $m[2], 'ruling' => $m[5]];
        }

        return $rows;
    }

    /* ============================================================== all three, with their rulings */

    /**
     * ALL THREE ARE RECORDED. The requirement is literally *"the three decisions above are
     * recorded"*, so a document carrying two of them satisfies nothing, and two of the three are
     * the ones with no owner trace at all — i.e. exactly the ones a tidy-up would drop.
     */
    #[Test]
    public function test_all_three_m0_decisions_are_recorded(): void
    {
        $rows = $this->decisions();

        $this->assertSame([1, 2, 3], array_keys($rows),
            'premise: the provenance record\'s §1 table no longer carries exactly three numbered '
            . 'decisions. §M0 names three; a record of fewer is not the record the requirement '
            . 'asks for.');

        foreach ([1 => 'dark mode', 2 => 'publish machinery', 3 => 'documentation search'] as $n => $subject) {
            $this->assertNotSame('', trim($rows[$n]['question']),
                "decision {$n} ({$subject}) has no question text.");
        }
    }

    /**
     * EVERY DECISION STATES WHETHER THE OWNER RULED ON IT, AND NONE CLAIMS THEY DID.
     *
     * The owner-ruling column is the whole point of the document. Two of three read `NONE` and one
     * reads `PARTIAL`; an edit that upgraded any of them to a ruling would be asserting an owner
     * decision that has not happened, which is the forgery §0 exists to refuse.
     */
    #[Test]
    public function test_no_decision_claims_an_owner_ruling_that_has_not_happened(): void
    {
        foreach ($this->decisions() as $n => $row) {
            $this->assertMatchesRegularExpression('/\*\*(NONE|PARTIAL)\*\*/', $row['ruling'], sprintf(
                "decision %d's owner-ruling cell reads `%s`, which is neither NONE nor PARTIAL. "
                . 'If the owner has ruled, that ruling belongs in the product\'s decision register '
                . 'with a `D-` id and a date, and this row should cite it — not assert it here. '
                . 'See `J75`.',
                $n,
                $row['ruling']
            ));
        }
    }

    /**
     * NO `D-` ID IS MINTED. An id in the product's sequence means *an owner decided this*, and
     * writing one here would make an engineering document the authority for three choices nobody
     * with standing has taken. The document says `D-43` is reserved and unwritten and that the next
     * free id is `D-44`; NAMING a future id is fine, ASSIGNING one to a decision is not.
     */
    #[Test]
    public function test_the_record_mints_no_decision_id(): void
    {
        $doc = $this->read(self::RECORD);

        /* The dangerous shape is an id ADJACENT TO a decision in the at-a-glance table, which is
           what would read as authority. The prose may discuss `D-43`/`D-44` freely — and must, to
           explain why none is minted — so the table is where this is checked. */
        foreach ($this->decisions() as $n => $row) {
            $this->assertDoesNotMatchRegularExpression('/\bD-\d+\b/', $row['ruling'], sprintf(
                "decision %d's owner-ruling cell carries a `D-` id. An id in that sequence asserts "
                . 'that somebody with authority decided; none has. This is the one edit that would '
                . 'turn a provenance record into a forged decision register.',
                $n
            ));
        }

        $this->assertMatchesRegularExpression(
            '/No decision id is minted here|No `D-` id has been minted/i',
            $doc,
            'the record no longer states that it mints no decision id. That sentence is the '
            . 'document declaring what kind of thing it is, and §0 turns on it.'
        );
    }

    /* ================================================== the row and the document cannot disagree */

    /**
     * THE TRACEABILITY ROW NAMES THE RECORD AND THE OWNER QUESTION. The row asked for the register
     * to be opened for as long as it existed, which is how a lane is dispatched to rebuild
     * finished work.
     */
    #[Test]
    public function test_the_traceability_row_names_the_record_and_the_owner_question(): void
    {
        $doc = $this->read(self::MATRIX);

        $this->assertSame(1, preg_match('/^### `P03-M0-01`.*?(?=^### `)/ms', $doc, $m),
            'premise: the matrix has no `P03-M0-01` section, so nothing was read out of it.');

        $row = $m[0];

        $this->assertSame(1, preg_match('/^- \*\*Evidence:\*\*.*$/m', $row, $evidence),
            "premise: `P03-M0-01`'s row has no `Evidence` bullet.");

        $this->assertStringContainsString('PHASE-03-DECISION-PROVENANCE.md', $evidence[0],
            "`P03-M0-01`'s `Evidence` bullet does not name the record that discharges its "
            . 'engineering. The row said "There is no Phase 03 decision register" for as long as '
            . 'the record existed beside it.');

        /* SCOPED TO `Next action`, for the reason the mutation battery established on
           `P03-E-02`'s twin of this case: the row names `J75` four times, so a whole-row
           assertion is satisfied by any one of the copies and says nothing about the bullet a
           reader is dispatched from. `Next action` is that bullet — it is the field this lane's
           own brief singles out as having mis-dispatched lanes six times in one day. */
        $this->assertSame(1, preg_match('/^- \*\*Next action:\*\*.*$/m', $row, $next),
            "premise: `P03-M0-01`'s row has no `Next action` bullet.");

        $this->assertStringContainsString('J75', $next[0],
            "`P03-M0-01`'s `Next action` does not name `J75`. The only thing left in this "
            . 'requirement is an owner ratification, and a next action that does not name the '
            . 'question reads as outstanding engineering — which is how a lane gets sent to '
            . 'rebuild a record that already exists.');
    }
}
