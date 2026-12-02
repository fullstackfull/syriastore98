<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE OWNER'S BRIEF QUOTES FIGURES FROM TWO OTHER DOCUMENTS. SOMETHING HAS TO CHECK THEM.
 * =================================================================================================
 *
 * WHY THIS EXISTS, and it is this brief's own history rather than a hypothesis.
 *
 * `OWNER-DECISION-BRIEF-2026-12-01.md` is the one page the owner reads before answering. Its first
 * version asked three questions the owner had ALREADY ANSWERED on 2026-11-30 -- `J31`, `J30` and
 * `J44` -- and told them `config('kyc.document_kinds')` "ships empty, so no merchant can be
 * verified at all" when the two `store_syria` cells had carried 4 and 5 document kinds since the
 * answer was wired. It was built from the package's ENTRIES, and three of the seven dated DECIDED
 * batches record their answer only in the batch, never in the entry it answers.
 *
 * That is a reading hazard and a test cannot fix it. What a test CAN fix is the other half: the
 * brief also quotes COUNTS -- how many decisions are declared, how many are decided, how many are
 * open, how many requirement rows there are and how many are verified. Every one of those is
 * derivable from the document it describes, and `CLAUDE.md` records what happens to a derived
 * figure that nothing checks: eleven files carried a stale model-caching ratio, the per-phase
 * requirement figures were wrong by 22 recovered requirements, and the published suite counts
 * drifted three times in one day. Its rule is the one this file implements: "a duplicated figure is
 * only safe if something checks it."
 *
 * WHAT IS DELIBERATELY NOT ASSERTED. The brief also reports how many open decisions carry a
 * recommendation. Four lanes are writing recommendations into the package right now, so that figure
 * is a dated snapshot by construction and the brief says so in words. Asserting a number that is
 * SUPPOSED to move would make every lane's landing look like a documentation regression. The
 * ENGINEERING-bucket count is not asserted either, and for a stronger reason: the brief states, with
 * the measurement, that it is a floor in both directions -- three of six rows sampled from it by
 * hand were misclassified -- so pinning it would give a number the brief itself refuses to stand
 * behind.
 *
 * Both directions matter. A premise case asserts the derivation still finds decisions, so this
 * cannot pass by measuring nothing.
 */
class OwnerDecisionBriefQuotesMeasuredFiguresTest extends TestCase
{
    private const BRIEF = 'docs/development/OWNER-DECISION-BRIEF-2026-12-01.md';
    private const PACKAGE = 'docs/development/OWNER-DECISION-PACKAGE.md';
    private const MATRIX = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';

    private function read(string $relative): string
    {
        return (string) file_get_contents(base_path($relative));
    }

    /**
     * Every decision id the package declares, in either of its two shapes.
     *
     * THE TWO SHAPES ARE THE WHOLE POINT. Sections A-I and section J's table declare a decision as
     * `| **J1** | ... |`; the rest declare it as `### J14 - ...`. A census that knows only the
     * heading shape misses 27 decisions, which is exactly how the section I and section J table
     * rows went unrecommended while three separate passes over the document reported it complete.
     *
     * @return list<string>
     */
    private function declaredIds(): array
    {
        $doc = $this->read(self::PACKAGE);

        preg_match_all('/^#{3,4} +`?([A-Z]{1,2}[0-9]{1,3})`?\b/m', $doc, $headings);
        preg_match_all('/^\| +\*\*`?([A-Z]{1,2}[0-9]{1,3})`?\*\* +\|/m', $doc, $rows);

        return array_values(array_unique(array_merge($headings[1], $rows[1])));
    }

    /**
     * Ids shown decided from the document itself: a dated marker in the entry, its row, or the
     * heading of a section that declares the whole batch decided.
     *
     * @return list<string>
     */
    private function decidedIds(): array
    {
        $lines = explode("\n", $this->read(self::PACKAGE));

        $headings = [];

        foreach ($lines as $i => $line) {
            if (preg_match('/^#{2,3} /', $line) === 1) {
                $headings[] = $i;
            }
        }

        $headings[] = count($lines);
        $decided = [];

        for ($k = 0; $k < count($headings) - 1; $k++) {
            $from = $headings[$k];
            $to = $headings[$k + 1];
            $heading = $lines[$from];
            $body = implode("\n", array_slice($lines, $from, $to - $from));

            if (str_starts_with($heading, '### Already decided')) {
                continue;
            }

            if (preg_match('/DECIDED \d{4}-\d{2}-\d{2}/', $heading) === 1
                || str_contains($heading, 'ALL THREE DECIDED')) {
                preg_match_all('/`([A-Z]{1,2}[0-9]{1,3})`/', $body, $m);
                $decided = array_merge($decided, $m[1]);
            }

            if (preg_match('/^#{3} +`?([A-Z]{1,2}[0-9]{1,3})`?\b/', $heading, $own) === 1
                && preg_match('/DECIDED \d{4}-\d{2}-\d{2}/', $body) === 1) {
                $decided[] = $own[1];
            }
        }

        foreach ($lines as $line) {
            if (preg_match('/^\| +\*\*`?([A-Z]{1,2}[0-9]{1,3})`?\*\* +\|/', $line, $row) === 1
                && preg_match('/DECIDED \d{4}-\d{2}-\d{2}/', $line) === 1) {
                $decided[] = $row[1];
            }
        }

        return array_values(array_intersect(
            array_unique($decided),
            $this->declaredIds()
        ));
    }

    /** @return array<string,int> status label => row count, over the requirement matrix */
    private function requirementStatuses(): array
    {
        $lines = explode("\n", $this->read(self::MATRIX));
        $counts = [];
        $current = null;

        foreach ($lines as $line) {
            if (preg_match('/^### `[^`]+`/', $line) === 1) {
                $current = 'NONE';

                continue;
            }

            if ($current !== null && preg_match('/^\*\*Status:\s*([^*]+)\*\*/', $line, $m) === 1) {
                $label = trim($m[1]);
                $counts[$label] = ($counts[$label] ?? 0) + 1;
                $current = null;
            }
        }

        return $counts;
    }

    #[Test]
    public function test_premise_the_derivations_still_find_decisions_and_requirements(): void
    {
        $this->assertGreaterThan(100, count($this->declaredIds()),
            'The package declaration census found fewer than 100 decision ids. Either the document '
            . 'was restructured or one of the two declaration shapes has gone blind -- and a blind '
            . 'shape makes every figure below agree by measuring half the document, which is the '
            . 'failure this file exists to catch.');

        $this->assertNotEmpty($this->decidedIds(),
            'No decided ids found at all. Seven dated DECIDED batches exist, so the prover is blind.');

        $this->assertGreaterThan(300, array_sum($this->requirementStatuses()),
            'Fewer than 300 requirement rows found in the traceability matrix.');
    }

    #[Test]
    public function test_the_brief_quotes_the_packages_own_declared_decided_and_open_counts(): void
    {
        $brief = $this->read(self::BRIEF);

        $declared = count($this->declaredIds());
        $decided = count($this->decidedIds());
        $open = $declared - $decided;

        $this->assertStringContainsString('**' . $declared . '**', $brief,
            "The brief must quote the package's declared-decision count, which is now {$declared}. "
            . 'If a lane added a decision entry, the brief is stale and the owner is reading a '
            . 'smaller list than exists.');

        $this->assertStringContainsString('**' . $decided . '**', $brief,
            "The brief must quote the provably-decided count, which is now {$decided}.");

        $this->assertStringContainsString('**' . $open . '**', $brief,
            "The brief must quote the open-decision count, which is now {$open} ({$declared} "
            . "declared minus {$decided} provably decided). This is the figure that tells the owner "
            . 'how much is actually waiting on them.');
    }

    #[Test]
    public function test_the_brief_quotes_the_matrixs_own_requirement_figures(): void
    {
        $brief = $this->read(self::BRIEF);
        $statuses = $this->requirementStatuses();

        $total = array_sum($statuses);
        $verified = $statuses['VERIFIED COMPLETE'] ?? 0;
        $closed = $verified
            + ($statuses['OWNER-APPROVED DEFERRED'] ?? 0)
            + ($statuses['ACCEPTED OUT OF SCOPE'] ?? 0);
        $openRows = $total - $closed;

        $this->assertStringContainsString('**' . $total . '**', $brief,
            "The brief must quote the requirement-row total, which is now {$total}.");

        $this->assertStringContainsString('**' . $verified . '**', $brief,
            "The brief must quote the VERIFIED COMPLETE count, which is now {$verified}.");

        $this->assertStringContainsString('**' . $openRows . '**', $brief,
            "The brief must quote the open-requirement count, which is now {$openRows} ({$total} "
            . 'rows, less VERIFIED COMPLETE, OWNER-APPROVED DEFERRED and ACCEPTED OUT OF SCOPE -- '
            . 'the three labels that are closed). The directive asks exactly which requirements '
            . 'remain blocked, so this denominator is the question.');
    }
}
