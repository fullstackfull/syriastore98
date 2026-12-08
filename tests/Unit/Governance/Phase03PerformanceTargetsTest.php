<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P03-E-02` — THE PERFORMANCE TARGETS DOCUMENT, AND EVERY CURRENT-STATE FIGURE IN IT IS DERIVED.
 * =================================================================================================
 *
 * `P03-E-02`'s acceptance criterion is one sentence and it is a warning rather than a formality:
 * *"Performance targets are set after M1's baseline. A target invented before a measurement is a
 * wish."* `PHASE-03-PERFORMANCE-TARGETS.md` is the answer to it — nine targets, T1–T9, each set
 * against a measured figure, two of them written down FAILING.
 *
 * WHY THIS TEST, AND IT IS NOT A STYLE CHECK. The document had **already gone stale inside itself
 * before anything asserted it**: §2's T7 row recorded *"those 104 were fixed and the figure is now
 * 8"*, while §3, 70 lines further down, said of the same six defects *"None is fixed."* Both
 * sentences were in the committed file. That is `CLAUDE.md` §4's duplicated-figure hazard — *a
 * duplicated figure is only safe if something checks it* — arriving inside the one document in
 * Phase 03 whose job is to stop figures drifting.
 *
 * AND THE SECOND STALENESS WAS ONE LEVEL UP. The traceability row for this requirement still read
 * *"NO PROJECT TARGETS WERE EVER SET — grep for 'target' across M1, M2, M7 and the final report
 * returns only unrelated uses"* for as long as the targets document existed beside it. A lane
 * dispatched from that row would have written the document a second time. So this file asserts the
 * ROW and the DOCUMENT agree, not just that the document is self-consistent.
 *
 * WHAT IT DOES. Each figure in §2.1 names the transcript it is read from; this test opens that
 * transcript and asserts the figure, in BOTH directions — a figure that drifts from its transcript
 * reddens, and so does a transcript that moves while the figure stands still. The pattern is
 * {@see \Tests\Feature\Storefront\StorefrontKeyboardMeasurementTest::test_the_declared_remainder_matches_the_committed_harness_transcript()},
 * which caught `order-inversions` sitting at 26 in a declaration while the harness reported 80.
 *
 * WHAT IT DELIBERATELY DOES NOT DO. It does not check T1–T6. Those need a dev server and a browser,
 * so a run of them is dated evidence rather than a standing figure, and asserting a number nobody
 * can reproduce from a checkout is how a document acquires a figure that can only be wrong.
 */
class Phase03PerformanceTargetsTest extends TestCase
{
    private const TARGETS = 'docs/development/phase-3/PHASE-03-PERFORMANCE-TARGETS.md';

    private const MATRIX = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';

    /** §2.1 writes its paths as `evidence/<dir>/<file>`, relative to the targets document. */
    private const EVIDENCE_BASE = 'docs/development/phase-3/';

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $path = self::root() . '/' . $relative;
        $this->assertFileExists($path, "premise: {$relative} does not exist, so nothing was measured.");

        /* HTML comments out: prose ABOUT a figure inside a comment must not satisfy a census
           looking for it. Eight instances of that trap are recorded in CLAUDE.md §3. */
        return (string) preg_replace('/<!--.*?-->/s', '', (string) file_get_contents($path));
    }

    /* ============================================================================ the nine exist */

    /**
     * ALL NINE TARGETS ARE DECLARED. The requirement names LCP, CLS, INP, accessibility and
     * rendering correctness; a document that quietly dropped one would still read as a targets
     * document, which is why the count is asserted rather than eyeballed.
     */
    #[Test]
    public function test_all_nine_targets_are_declared(): void
    {
        $doc = $this->read(self::TARGETS);

        $found = [];

        if (preg_match_all('/^\|\s*\*\*(T[1-9])\*\*\s*\|/m', $doc, $m)) {
            $found = array_values(array_unique($m[1]));
        }

        sort($found);

        $this->assertSame(
            ['T1', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'T8', 'T9'],
            $found,
            'the targets table in §2 no longer declares exactly T1..T9. A target that is withdrawn '
            . 'is a decision and should say so in the document; a target that is renumbered breaks '
            . 'every citation of it elsewhere.'
        );
    }

    /* ============================================== every current-state figure, against its run */

    /**
     * THE RATCHET. §2.1 names a transcript beside each figure; this reads the transcript.
     */
    #[Test]
    public function test_every_current_state_figure_is_what_its_transcript_reports(): void
    {
        $rows = $this->currentStateRows();

        $this->assertSame(
            ['T7', 'T8', 'T9'],
            array_keys($rows),
            'premise: §2.1 no longer carries exactly the three measurable targets. If a target '
            . 'became measurable from a committed run, add it here and to this assertion in the '
            . 'same change; if one stopped being measurable, say why in the document.'
        );

        foreach ($rows as $target => $row) {
            $transcript = self::root() . '/' . self::EVIDENCE_BASE . $row['transcript'];

            $this->assertFileExists($transcript, sprintf(
                "§2.1 reads %s's state from `%s`, which does not exist. A figure whose evidence is "
                . 'missing is an assertion, not a measurement.',
                $target,
                $row['transcript']
            ));

            $text = (string) file_get_contents($transcript);
            $measured = $this->measure($target, $text, $row['transcript']);

            $this->assertSame($measured, $row['figures'], sprintf(
                "%s's declared state is not what its transcript reports.\n"
                . "  transcript %s\n  declared   %s\n"
                . 'Re-run the harness, commit the run, and update BOTH -- never one.',
                $target,
                json_encode($measured),
                json_encode($row['figures'])
            ));
        }
    }

    /**
     * A TARGET THE PROJECT IS FAILING MUST SAY SO IN §2 AS WELL AS §2.1, because §2 is the table a
     * reader quotes. The two disagreeing is the defect this file was written for.
     */
    #[Test]
    public function test_a_failing_target_is_declared_failing_in_the_targets_table_too(): void
    {
        $doc = $this->read(self::TARGETS);
        $rows = $this->currentStateRows();

        foreach ($rows as $target => $row) {
            if ($row['verdict'] !== 'FAILING') {
                continue;
            }

            $this->assertSame(1, preg_match(
                '/^\|\s*\*\*' . $target . '\*\*.*$/m',
                $doc,
                $m
            ), "premise: §2 has no row for {$target}.");

            /* CASE-SENSITIVE, AND THE CASE IS THE WHOLE ASSERTION. The document's convention is
               that a target the project is failing carries the token `FAILING` in capitals, as
               §2.1's verdict column does. A case-INSENSITIVE match was the first version of this
               line and the mutation battery proved it hollow: deleting "CURRENTLY FAILING" from
               §2's T7 row left the later clause "T7 is therefore still failing" to satisfy it, so
               the emphasis a reader scans for could be removed with the test still green. Prose
               may say "still failing" as often as it likes; the DECLARATION is the capitalised
               token, and that is what this checks. */
            $this->assertStringContainsString(
                'FAILING',
                $m[0],
                sprintf(
                    '§2.1 records %s as FAILING and §2\'s own row for it does not carry the '
                    . 'capitalised token. Those two cells are the same fact in two places, and '
                    . 'this document already shipped once with them disagreeing (§3).',
                    $target
                )
            );
        }
    }

    /* ======================================================================= the INP limb */

    /**
     * INP IS DEFERRED, THE RECEIVING PHASE IS NAMED, AND THE DEFERRAL IS NOT DRESSED AS A DECISION.
     *
     * `CLAUDE.md` §4.1: *"every deferral grounded in an actual owner decision; an engineering
     * report deferring something is not one."* A later edit that quietly upgraded this paragraph's
     * wording to "deferred" without an owner ruling would close `P03-E-02` on nothing, so the
     * disclaimer and the owner question that carries it are both asserted.
     */
    #[Test]
    public function test_the_inp_deferral_names_its_phase_and_says_it_is_not_an_owner_decision(): void
    {
        $doc = $this->read(self::TARGETS);

        $this->assertStringContainsString('Phase 05', $doc,
            'the INP deferral no longer names the phase that receives it. "Deferred" with no '
            . 'receiving phase is the silent omission `P03-ACC-05` exists to prevent.');

        $this->assertMatchesRegularExpression(
            '/engineering recommendation, not an owner decision/i',
            $doc,
            'the INP deferral no longer states that it is a recommendation rather than an owner '
            . 'decision. It is not one: see `J160`.'
        );

        $this->assertStringContainsString('J160', $doc,
            'the INP deferral no longer names the owner question that carries it. The point of '
            . '`J160` is that this deferral was written down and never put to the owner; a '
            . 'document that records the deferral without the question reinstates exactly that.');
    }

    /* ================================================== the row and the document cannot disagree */

    /**
     * THE TRACEABILITY ROW MUST NAME THIS DOCUMENT, IN ITS `Evidence` BULLET. It read *"NO PROJECT
     * TARGETS WERE EVER SET"* while the document sat beside it, and a lane dispatched from that
     * bullet would have written it again. This is the same class
     * `DischargedNextActionsStayDischargedTest` guards one bullet lower down.
     *
     * SCOPED TO `Evidence` RATHER THAN TO THE WHOLE ROW, and the mutation battery is why. The row
     * names the document in two places — once in the narrative and once as evidence — so a
     * whole-row assertion passes while either mention is deleted, which is a census satisfied by a
     * copy rather than by the fact. The `Evidence` bullet is where a reader looks for what backs a
     * claim, so that is the one that has to carry it.
     */
    #[Test]
    public function test_the_traceability_row_for_this_requirement_names_the_targets_document(): void
    {
        $row = $this->rowFor('P03-E-02');

        $this->assertSame(1, preg_match('/^- \*\*Evidence:\*\*.*$/m', $row, $evidence),
            "premise: `P03-E-02`'s row has no `Evidence` bullet, so nothing was read out of it.");

        $this->assertStringContainsString('PHASE-03-PERFORMANCE-TARGETS.md', $evidence[0],
            "`P03-E-02`'s `Evidence` bullet does not name the document that discharges its "
            . 'engineering. The row said "NO PROJECT TARGETS WERE EVER SET" for as long as the '
            . 'targets document existed, which is how a reconciliation pass dispatches a lane to '
            . 'rebuild finished work.');

        $this->assertStringContainsString('J160', $row,
            "`P03-E-02`'s row does not name `J160`. The only thing left in this requirement is an "
            . 'owner decision about INP, and a row that does not name it reads as outstanding '
            . 'engineering.');
    }

    /* ================================================================================= plumbing */

    /**
     * §2.1's table, keyed by target.
     *
     * @return array<string,array{verdict:string,figures:array<string,int>,transcript:string}>
     */
    private function currentStateRows(): array
    {
        $doc = $this->read(self::TARGETS);

        /* RE-POINTED DELIBERATELY ON 2026-12-02, which is what the message below asks for. The
           anchor was `**T7'S 8 ARE`, a sentence about a figure -- so the reader was tied to T7
           still being 8, and when T7 became 0 the new paragraph happened to begin with the same
           six characters. An anchor that survives by coincidence is worse than one that breaks:
           the next edit would have silently truncated the table. The table's own trailing blank
           line plus the first bolded paragraph after it is structural, so this matches the rows
           and stops at the first `**` paragraph following them. */
        $this->assertSame(1, preg_match(
            '/^### 2\.1 Current state(.*?)(?=^\*\*T7)/ms',
            $doc,
            $section
        ), 'premise: §2.1 of the targets document is not in the expected shape, so no figure was '
            . 'read out of it. If the section was restructured, re-point this reader deliberately '
            . 'rather than deleting the case.');

        $rows = [];

        preg_match_all(
            '/^\|\s*\*\*(T[1-9])\*\*[^|]*\|\s*\*\*(FAILING|MET)\*\*\s*\|([^|]*)\|\s*`([^`]+)`\s*\|/m',
            $section[1],
            $all,
            PREG_SET_ORDER
        );

        foreach ($all as $m) {
            preg_match_all('/\*\*(\d+)\*\*/', $m[3], $figures);

            $rows[$m[1]] = [
                'verdict' => $m[2],
                /* EVERY bolded number in the cell, in order. T9 carries two (0 failures over 84
                   pages) and reading only the first would let the page count drift silently --
                   which is how a figure measured over 60 pages went on being quoted after the set
                   grew to 84. */
                'figures' => array_map('intval', $figures[1]),
                'transcript' => trim($m[4]),
            ];
        }

        return $rows;
    }

    /**
     * What a transcript reports for one target.
     *
     * @return array<int,int>
     */
    private function measure(string $target, string $text, string $name): array
    {
        if ($target === 'T7') {
            /* THE LOAD COUNT IS PART OF THE FIGURE, AND IT WAS NOT UNTIL 2026-12-02.
               T9 already reads two numbers for exactly this reason, recorded in its own comment:
               *"reading only the first would let the page count drift silently -- which is how a
               figure measured over 60 pages went on being quoted after the set grew to 84."* T7
               had the same exposure and worse consequences, because **every** Phase 03 axe figure
               before 2026-12-02 was a NARROWED run: M2's 0 was 4 routes, `P03-A-03`'s 8 was 2
               stores of 5, and a bare `0` is indistinguishable between a 48-load arm and the
               232-load five-store sweep. So the transcript's own load count is read and §2.1 must
               declare it. `null` when the transcript carries no such line, which keeps the older
               single-figure transcripts readable rather than failing a premise on them. */
            $loads = preg_match('/^\s*(\d+) page load\(s\)/m', $text, $l) === 1
                ? (int) $l[1]
                : null;

            if (str_contains($text, 'no violations of the rules axe can automate')) {
                return $loads === null ? [0] : [0, $loads];
            }

            /* The rule table: `  rule (impact)   rows   nodes   where`. Summed, so a second rule
               appearing cannot hide behind the first. */
            $this->assertGreaterThan(0, preg_match_all(
                '/^\s+\S+ \((?:critical|serious|moderate|minor)\)\s+\d+\s+(\d+)\s/m',
                $text,
                $m
            ), "premise: {$name} has no axe rule table and does not report a clean run, so nothing "
                . 'was read out of it.');

            $nodes = array_sum(array_map('intval', $m[1]));

            return $loads === null ? [$nodes] : [$nodes, $loads];
        }

        if ($target === 'T8') {
            $this->assertSame(1, preg_match('/^FINDINGS\s+.*?\bweak-indicator=(\d+)/m', $text, $m),
                "premise: {$name} has no FINDINGS summary line, so nothing was read out of it.");

            return [(int) $m[1]];
        }

        /* T9: "<n> checks on <pages> pages (...). <failures> premise/structural failure(s)" */
        $this->assertSame(1, preg_match(
            '/^\d+ checks on (\d+) pages .*?\. (\d+) premise\/structural failure/m',
            $text,
            $m
        ), "premise: {$name} has no run-summary line in the expected shape.");

        return [(int) $m[2], (int) $m[1]];
    }

    /** One requirement's section of the traceability matrix. */
    private function rowFor(string $id): string
    {
        $doc = $this->read(self::MATRIX);

        $this->assertSame(1, preg_match(
            '/^### `' . preg_quote($id, '/') . '`.*?(?=^### `)/ms',
            $doc,
            $m
        ), "premise: the matrix has no `{$id}` section, so nothing was read out of it.");

        return $m[0];
    }
}
