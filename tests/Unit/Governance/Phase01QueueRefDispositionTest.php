<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\TestCase;

/**
 * P01-A3 — THE RATCHET THE 8 → 11 DRIFT NEEDED AND DID NOT HAVE.
 * =================================================================================================
 *
 * Acceptance criterion A3 is *"Every corrective task is linked to the work it corrects"*, shown by
 * *"ledger `queue_refs` and the issue cross-links"*. The Final Decision Report marked it FAIL with
 * **8** ledger rows carrying no `queue_refs` and called the fix cheap. It was not done, and by the
 * time the traceability matrix re-measured it there were **11** — so the number grew *after* being
 * marked FAIL, in a document nothing was checking.
 *
 * THE CRITERION IS MET, AND THE MEASUREMENT IS WHY RATHER THAN THE LABEL. All 109 rows carry an
 * issue number, all 98 corrective rows carry `queue_refs`, and the 11 that carry none **correct no
 * queue row at all** — every one was found by this phase's own review of other work, so it
 * originated a queue entry instead of closing one. The per-row evidence is
 * `docs/development/phase-1/PHASE-01-A3-QUEUE-REF-DISPOSITIONS.md`, and A3's own next action
 * permits exactly that: *"Add `queue_refs` to the 11 named rows, **or record for each that it
 * corrects no queue row**."*
 *
 * WHAT THIS FILE IS FOR IS THE NEXT ONE, NOT THE ELEVEN. A twelfth row with an empty `queue_refs`
 * fails here, so it is admitted only by being written down with what found it; and a row that was
 * dispositioned and later gains a real reference fails here too, because the document would then be
 * describing a row that no longer needs it. Both directions, because the drift this replaces was
 * invisible in both.
 *
 * WHY THE EMPTY LIST IS LEFT EMPTY. Writing `"none"` or `"n/a"` into `queue_refs` would make the
 * field mean two things at once and force every consumer to know which strings are not references.
 * What was missing was never a value; it was a recorded disposition.
 *
 * A UNIT TEST with no framework boot: it reads one JSON file and one Markdown file.
 */
final class Phase01QueueRefDispositionTest extends TestCase
{
    private const LEDGER = 'docs/development/phase-1/phase-01-tasks.json';

    private const DOC = 'docs/development/phase-1/PHASE-01-A3-QUEUE-REF-DISPOSITIONS.md';

    private const EXPECTED_ROWS = 109;

    private const EXPECTED_WITH_REFS = 98;

    /** The eleven, sorted. Every one is an ORIGINATING task, not a corrective one. */
    private const WITHOUT_REFS = [
        'P1-INV-21',
        'P1-INV-22',
        'P1-INV-23',
        'P1-INV-24',
        'P1-INV-25',
        'P1-ORD-15',
        'P1-SEC-07',
        'P1-SEC-33',
        'P1-SEC-34',
        'P1-SEC-35',
        'P1-TST-01',
    ];

    private function path(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        $decoded = json_decode((string) file_get_contents($this->path(self::LEDGER)), true);

        $this->assertIsArray($decoded, 'the Phase 01 ledger is not readable JSON');
        $this->assertArrayHasKey('tasks', $decoded,
            'the ledger no longer carries a `tasks` list, so every count below measures nothing');
        $this->assertIsArray($decoded['tasks']);

        return $decoded['tasks'];
    }

    public function test_the_premise_that_the_ledger_can_be_read_and_is_the_size_it_was_measured_at(): void
    {
        $rows = $this->rows();

        $this->assertCount(self::EXPECTED_ROWS, $rows,
            'The Phase 01 ledger has changed size. Every figure in '
            . self::DOC . ' was taken over ' . self::EXPECTED_ROWS . ' rows; re-measure before '
            . 'adjusting any of them.');
    }

    /**
     * THE HALF OF A3 THAT ALWAYS HELD, asserted so that it keeps holding. The Final Decision
     * Report's own text says the issue cross-link half was fine; nothing checked it.
     */
    public function test_every_ledger_row_carries_its_issue_cross_link(): void
    {
        $without = [];

        foreach ($this->rows() as $row) {
            if (empty($row['issue'])) {
                $without[] = (string) ($row['id'] ?? '(no id)');
            }
        }

        $this->assertSame([], $without,
            'A3 requires the issue cross-link on every row. These carry none: '
            . implode(', ', $without));
    }

    public function test_the_rows_with_no_queue_refs_are_exactly_the_dispositioned_eleven(): void
    {
        $without = [];
        $with = 0;

        foreach ($this->rows() as $row) {
            if (empty($row['queue_refs'])) {
                $without[] = (string) ($row['id'] ?? '(no id)');

                continue;
            }

            $with++;
        }

        sort($without);
        $expected = self::WITHOUT_REFS;
        sort($expected);

        $this->assertSame($expected, $without, sprintf(
            "The set of ledger rows with no `queue_refs` has changed.\n"
            . "  newly empty: %s\n  no longer empty: %s\n"
            . 'A row that corrects a queue entry needs its `queue_refs`; a row that corrects none '
            . 'needs a line in %s saying what found it. This test exists because the count drifted '
            . '8 -> 11 after A3 was marked FAIL and nothing noticed.',
            json_encode(array_values(array_diff($without, $expected))),
            json_encode(array_values(array_diff($expected, $without))),
            self::DOC
        ));

        $this->assertSame(self::EXPECTED_WITH_REFS, $with,
            'The number of rows carrying `queue_refs` has changed; ' . self::DOC . ' states '
            . self::EXPECTED_WITH_REFS . '.');
    }

    /**
     * THE DOCUMENT AND THE LEDGER NAME THE SAME ELEVEN, in both directions — a disposition document
     * that silently stops covering a row is the same failure as a row that silently stops being
     * dispositioned.
     */
    public function test_the_disposition_document_names_every_one_of_them_and_no_others(): void
    {
        $doc = (string) file_get_contents($this->path(self::DOC));

        $this->assertNotSame('', $doc, 'the disposition document is empty or missing');

        foreach (self::WITHOUT_REFS as $id) {
            $this->assertStringContainsString('`' . $id . '`', $doc,
                "{$id} has an empty `queue_refs` and is not dispositioned in " . self::DOC);
        }

        /*
         * THE CONVERSE, and it is scoped to the ONE TABLE rather than the whole document on
         * purpose: the prose names `P1-INV-01`, `P1-INV-12`, `P1-SEC-04`, `P1-SEC-06`, `P1-SEC-28`
         * and `P1-ORD-01` as the tasks whose reviews FOUND these eleven, and those are not
         * dispositioned rows. A document-wide census would read them as claims. CLAUDE.md records
         * that an assertion over a whole file answers "does this string exist anywhere", which is
         * the wrong question.
         */
        $start = strpos($doc, '| row | found by | corrects an S-row? |');

        $this->assertNotFalse($start,
            'the per-row table\'s header is gone, so the converse direction below cannot be scoped '
            . 'to it and would read the surrounding prose as claims');

        $table = substr($doc, $start);
        $end = strpos($table, "\n\n");
        $table = $end === false ? $table : substr($table, 0, $end);

        preg_match_all('/^\| `(P1-[A-Z]+-\d+)` \|/m', $table, $matches);

        $claimed = $matches[1];
        sort($claimed);
        $expected = self::WITHOUT_REFS;
        sort($expected);

        $this->assertSame($expected, $claimed,
            'The disposition table lists a different set of rows from the ledger\'s empty ones. '
            . 'A row dispositioned here that no longer needs it is as misleading as one that needs '
            . 'it and is absent.');
    }
}
