<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A ROW MUST CARRY ONE `Gap`, ONE `Responsible` AND ONE `Next action` — BECAUSE A SECOND ONE IS READ
 * BY WHICHEVER READER GETS THERE FIRST, AND BOTH CAN BE STALE.
 * =================================================================================================
 *
 * WHAT THIS MEASURES, AND IT COST TWO DISPATCHES OF COMPLETED WORK. On 2026-12-13 a lane working
 * `CUST-005` found the row carrying **two** full `Gap` / `Responsible` / `Next action` sets. Neither
 * was a draft: each was written at a different time, each was current when written, and **each had
 * gone stale in exactly the half the other had fixed**.
 *
 *   - one `Gap` said *"Answer `J19`"* -- answered and built on 2026-12-06;
 *   - the other said *"measure whether `Wishlist`'s handlers carry their own store predicate"* --
 *     measured on 2026-12-06, and the measurement is in the row.
 *
 * So a coordinator reading top-down dispatched the first, a coordinator reading bottom-up dispatched
 * the second, and **both dispatches were for work already delivered**. `CUST-003` was the same shape
 * one notch worse: its earlier `Gap` recorded `GAP-356` as **CLOSED 2026-11-30** (which the register
 * confirms, with code evidence and a 5-of-5 mutation roster) while its later `Gap` opened with
 * ***"(a) A live defect, OPEN: `GAP-356`"***. A clause-by-clause comparison showed the later bullet
 * was a strict stale SUBSET of the earlier one -- and its `Responsible` still read *"Phase 03 for
 * `GAP-356`"*, naming engineering for a defect closed a fortnight earlier.
 *
 * ------------------------------------------------------------------------------------------------
 *  SOMETHING *WAS* WATCHING, AND MEASURING ITS REACH IS THE POINT
 * ------------------------------------------------------------------------------------------------
 *
 * The tempting sentence is "nothing was watching". It is false, and the true version is sharper.
 * {@see DischargedNextActionsStayDischargedTest::test_no_gated_row_hides_a_second_next_action_bullet_from_this_gate()}
 * already forbids a hidden second `Next action` -- it was built on 2026-12-01 after `P04-P7-01` hid
 * a live residual in its first bullet -- but it is scoped to the rows in that file's own `DISCHARGED`
 * table, **16 of 392**, and to **one of the three** decision fields. Measured today: of the four rows
 * that have carried a duplicate decision bullet, **not one is in that table**, and the two that did
 * real damage duplicated `Gap`, which no gate reads at all.
 *
 * That is the lesson worth carrying rather than the anecdote: a guard can be correct, mutation-proved
 * and still cover 4% of the population, and its green run says nothing whatever about the other 96%.
 * This file is the same rule over **every** row and **all three** decision fields.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHY THESE THREE FIELDS AND NOT ALL TEN -- A MEASUREMENT, NOT A PREFERENCE
 * ------------------------------------------------------------------------------------------------
 *
 * A row carries ten bullet kinds. Three of them DISPATCH OR ASSIGN WORK (`Gap`, `Responsible`,
 * `Next action`); the rest describe or evidence it. Measured over all 392 rows on 2026-12-13:
 *
 *   | field                 | rows carrying it | rows carrying MORE THAN ONE |
 *   |-----------------------|------------------|-----------------------------|
 *   | `Implementation`      | 293              | **4**                       |
 *   | `Evidence`            | 336              | **6**                       |
 *   | `Gap`                 | 287              | 0 (was 2 before this change)  |
 *   | `Responsible`         | 390              | 0 (was 2 before this change)  |
 *   | `Next action`         | 389              | 2, both declared below        |
 *   | the other five        | 244-392          | 0                           |
 *
 * **`Implementation` and `Evidence` repeat ON PURPOSE** -- a row that was built in two slices lists
 * each slice's files and each slice's proof, and `P03-B-02`, `P03-E-01`, `P2.5-E-03` and `P2.5-E-07`
 * all read correctly that way. Extending this gate to them would report six findings and every one
 * would be house style, which is how a census gets switched off. So the scope is the three fields
 * where a duplicate is a CONTRADICTION rather than a list, and
 * {@see test_premise_the_house_style_fields_really_do_repeat_in_this_population()} pins that
 * measurement so a later reader tightening the gate meets the reason first.
 *
 * ------------------------------------------------------------------------------------------------
 *  THE ROW'S SCOPE ENDS AT **ANY** HEADING, AND GETTING THAT WRONG INVENTS FINDINGS
 * ------------------------------------------------------------------------------------------------
 *
 * The first draft of this census scoped a row from its `### ` heading to the next `### ` heading,
 * which is what the two sibling censuses in this directory do. It reported **four** affected rows.
 * Two were real and two were fabricated by the scope rule:
 *
 *   - `P06-08` is followed by `#### Reading the twenty-two Phase 06 family rows below`, a PREMISE
 *     note that deliberately carries no `Status:` line and is not a row -- but it carries its own
 *     `Gap`, `Responsible` and `Next action`, so a `### `-only scope hands all three to `P06-08` and
 *     reports a triple duplicate on a row that is clean;
 *   - `ORD-008` is followed by `### `CHAN-001` … `CHAN-004` — 04-G. Sales channels (FAMILY-LEVEL
 *     group)`, a real row whose heading does not fit the `### `ID` — ` shape every census here keys
 *     on, so its three bullets are handed to `ORD-008` the same way.
 *
 * Both directions are asserted on the real document by
 * {@see test_premise_a_row_ends_at_any_heading_and_the_loose_rule_fabricates_findings()}: the strict
 * scope must report exactly the declared two, and the loose scope must report `P06-08` and `ORD-008`
 * as well. If the document is ever restructured so the loose rule stops fabricating them, that test
 * fails and asks for this docblock to be re-derived rather than leaving a rule nobody can justify.
 *
 * **THE FAMILY-LEVEL HEADING IS A KNOWN, BOUNDED HOLE AND IS ASSERTED AS ONE.** Keying rows on
 * `### `ID` — ` keeps this census's id set identical to the sibling gates' (392 rows), which matters
 * more than reaching one extra row -- two censuses that disagree about what a row IS are worse than
 * one with a stated gap. So the `CHAN-001 … CHAN-004` group is not censused, and
 * {@see test_premise_exactly_one_requirement_heading_is_outside_this_census()} asserts that it is the
 * ONLY such heading and that it carries one of each decision field today. A second one appearing, or
 * that one growing a duplicate, fails this file instead of passing quietly.
 *
 * ------------------------------------------------------------------------------------------------
 *  THE EXEMPTION IS A MEASUREMENT, NOT A LICENCE
 * ------------------------------------------------------------------------------------------------
 *
 * Two rows carry two `Next action` bullets deliberately: the earlier one is kept as a RECORD of a
 * dependency that has since been discharged, and the later one governs. That reading is the
 * project's standing convention -- `DischargedNextActionsStayDischargedTest::nextAction()` uses
 * `end()`, and `P05-17`'s own bullet says so in as many words.
 *
 * **A declared exemption therefore carries a verbatim QUOTE, and the quote is checked against the
 * document: it must occur in the LAST bullet and in none of the earlier ones.** A reason column
 * alone would be a licence -- anybody can write a reason. A quote that has to be in the governing
 * bullet means the ROW has to announce which bullet governs, and if somebody rewrites that sentence
 * out, this gate fails and the exemption has to be re-argued.
 *
 * Reading the two before declaring them showed they announce themselves DIFFERENTLY, which is why
 * there is no marker regex here: `P05-17` says *"THIS is the governing bullet"* in those words, and
 * `P05-19` supersedes by CONTENT -- its later bullet opens *"(2) is DONE and ratcheted"*, naming the
 * earlier bullet's own classification item as discharged. A pattern tuned to the first would have
 * failed the second, and a pattern loose enough for both would match ordinary prose. So the quote is
 * written out per entry, which is the same safe-set discipline CLAUDE.md prescribes one level down.
 *
 * ------------------------------------------------------------------------------------------------
 *  BOTH DIRECTIONS
 * ------------------------------------------------------------------------------------------------
 *
 *   1. an undeclared duplicate appears -> fail;
 *   2. a declared duplicate is consolidated and the entry left behind -> fail, so the table cannot
 *      fill up with entries that excuse nothing;
 *   3. a declared entry whose quote has left the governing bullet, or has appeared in an earlier
 *      one, -> fail;
 *   4. the parse stops reading -> the premise tests fail on the floors rather than reporting a
 *      clean population.
 *
 * DO NOT ADD AN ENTRY TO SILENCE A RED RUN. Consolidate the row, as `CUST-003` and `CUST-005` were:
 * fold the live clauses into one bullet, keep the superseded wording verbatim where it still records
 * something, and say in the surviving bullet what the removed one claimed. An entry here is only for
 * a row that keeps an earlier bullet as a deliberate record AND says which bullet governs.
 */
class RowsCarryOneDecisionBulletPerFieldTest extends TestCase
{
    private const DOCUMENT = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';

    /**
     * The three bullets that dispatch or assign work. See the docblock for the measurement that
     * decided this set, and {@see test_premise_the_house_style_fields_really_do_repeat_in_this_population()}
     * for the one that keeps `Implementation` and `Evidence` out of it.
     */
    private const DECISION_FIELDS = ['Gap', 'Responsible', 'Next action'];

    /**
     * FLOORS, NOT FIGURES. Measured 2026-12-13: 392 rows, `Gap` on 287, `Responsible` on 390,
     * `Next action` on 389. Each floor sits well below its measurement because the job of these is
     * to catch a parse that has STOPPED READING, not to restate a count that moves with every
     * merge — CLAUDE.md records suite totals drifting by 139, 6 and 156 inside one session.
     */
    private const MIN_ROWS = 340;

    /** @var array<string,int> */
    private const MIN_ROWS_CARRYING = [
        'Gap' => 240,
        'Responsible' => 330,
        'Next action' => 330,
    ];

    /**
     * THE SAFE SET: row => field => the quote that must appear in the GOVERNING (last) bullet and
     * in none of the earlier ones, plus the reason a human established by reading both bullets.
     *
     * @var array<string, array<string, array{quote: string, reason: string}>>
     */
    private const DECLARED = [
        /*
         * `P05-17` -- the Phase 05 chart-body row. Its FIRST `Next action` dispatched "stand up the
         * MySQL dev fixture", classified on 2026-12-01 as a DEPENDENCY rather than an owner
         * decision. Its SECOND records that the dependency is discharged (MariaDB 10.11.14 was
         * installed and merely stopped; `service mariadb start` plus one `CREATE DATABASE` and
         * `php artisan migrate` gives 162 tables, exit 0) and states the three smaller things that
         * remain.
         *
         * The earlier bullet is kept because it carries the classification and the reasoning that
         * produced it, and the later bullet says in as many words that it is the one that governs
         * -- it even explains why, naming `DischargedNextActionsStayDischargedTest`'s `end()`.
         * Consolidating it would destroy a record of how the dependency was classified; that is the
         * distinction between this and `CUST-005`, where neither bullet recorded anything the other
         * did not and both were stale.
         */
        'P05-17' => ['Next action' => [
            'quote' => 'THIS is the governing bullet',
            'reason' => 'the earlier bullet is kept as the record of the 2026-12-01 DEPENDENCY classification; the later one discharges it and says, in those words, that it governs',
        ]],

        /*
         * `P05-19` -- the analytics producer-census row, and it announces itself DIFFERENTLY, which
         * is the measurement that killed the idea of a marker regex here.
         *
         * Its first `Next action` classified the remainder into three kinds and said item (2), the
         * one-pass metric review, was "the only buildable item here". Its second opens "(2) is DONE
         * and ratcheted", which supersedes the first BY CONTENT rather than by announcing itself:
         * the earlier bullet's own numbering is what the later one discharges. A reader applying the
         * standing last-wins convention gets the right answer; a reader going top-down would
         * dispatch a metric review that is finished.
         *
         * Declared rather than consolidated because the three-way classification in the earlier
         * bullet is the reasoning that routed (3) to the owner, and it is cited from elsewhere.
         */
        'P05-19' => ['Next action' => [
            'quote' => '**(2) is DONE and ratcheted.**',
            'reason' => 'the earlier bullet is kept as the record of the three-kind classification; the later one discharges its item (2) by name, which is how it supersedes',
        ]],
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * The document, with HTML comments removed.
     *
     * Markdown has no comment syntax of its own, so `<!-- -->` is the one place a note could hide,
     * and a note is exactly where somebody would park a second `Gap` while editing. Removed rather
     * than read, for the reason CLAUDE.md gives eight times over.
     */
    private static function document(): string
    {
        $path = self::root() . '/' . self::DOCUMENT;

        self::assertFileExists($path, self::DOCUMENT . ' is missing, so this census has no subject.');

        return (string) preg_replace('{<!--.*?-->}s', '', (string) file_get_contents($path));
    }

    /**
     * Every row: id => its body text.
     *
     * A row starts at its `### `ID` — ` heading — the same shape the sibling censuses key on, so
     * this file's id set is identical to theirs — and ends at the next heading of ANY level when
     * `$endAtAnyHeading` is true. The false alternative is kept as a parameter rather than deleted
     * because it is what the premise test drives to prove the rule is load-bearing.
     *
     * @return array<string, string>
     */
    private static function rowsIn(string $document, bool $endAtAnyHeading = true): array
    {
        $lines = explode("\n", $document);

        $rows = [];
        $current = null;
        $body = [];

        foreach ($lines as $line) {
            if (preg_match('{^### `([^`]+)` — }', $line, $m) === 1) {
                if ($current !== null) {
                    $rows[$current] = implode("\n", $body);
                }

                $current = $m[1];
                $body = [];

                continue;
            }

            if ($current !== null && $endAtAnyHeading && preg_match('{^#{1,6} }', $line) === 1) {
                $rows[$current] = implode("\n", $body);
                $current = null;
                $body = [];

                continue;
            }

            if ($current !== null) {
                $body[] = $line;
            }
        }

        if ($current !== null) {
            $rows[$current] = implode("\n", $body);
        }

        return $rows;
    }

    /**
     * Every `- **<field>:**` bullet of one row, each spanning to the next bullet.
     *
     * @return list<string>
     */
    private static function bulletsOf(string $body, string $field): array
    {
        preg_match_all(
            '{^- \*\*' . preg_quote($field, '}') . ':\*\*.*?(?=^- \*\*|\z)}ms',
            $body,
            $m
        );

        return $m[0];
    }

    /**
     * row => field => count, for every row carrying more than one bullet of a decision field.
     *
     * @param  array<string, string>  $rows
     * @return array<string, array<string, int>>
     */
    private static function duplicatesIn(array $rows): array
    {
        $found = [];

        foreach ($rows as $id => $body) {
            foreach (self::DECISION_FIELDS as $field) {
                $count = count(self::bulletsOf($body, $field));

                if ($count > 1) {
                    $found[$id][$field] = $count;
                }
            }
        }

        return $found;
    }

    #[Test]
    public function test_premise_the_document_parses_into_rows_that_carry_decision_bullets(): void
    {
        $rows = self::rowsIn(self::document());

        $this->assertGreaterThanOrEqual(self::MIN_ROWS, count($rows), sprintf(
            'Only %d rows parsed out of %s. The heading shape this census keys on is `### `ID` — `; '
            . 'if the document was restructured, re-derive the parse rather than lowering the floor — '
            . 'a census that has stopped reading reports a clean population.',
            count($rows),
            self::DOCUMENT
        ));

        foreach (self::MIN_ROWS_CARRYING as $field => $floor) {
            $carrying = 0;

            foreach ($rows as $body) {
                if (self::bulletsOf($body, $field) !== []) {
                    $carrying++;
                }
            }

            $this->assertGreaterThanOrEqual($floor, $carrying, sprintf(
                'Only %d of %d rows carry a `- **%s:**` bullet. The bullet matcher has stopped '
                . 'finding them, so every "no duplicates" assertion below is vacuous.',
                $carrying,
                count($rows),
                $field
            ));
        }
    }

    #[Test]
    public function test_no_row_carries_two_decision_bullets_of_one_field_outside_the_declared_set(): void
    {
        $offenders = [];

        foreach (self::duplicatesIn(self::rowsIn(self::document())) as $id => $fields) {
            foreach ($fields as $field => $count) {
                if (! isset(self::DECLARED[$id][$field])) {
                    $offenders[] = sprintf('`%s` carries %d `%s` bullets', $id, $count, $field);
                }
            }
        }

        sort($offenders);

        $this->assertSame([], $offenders, sprintf(
            "These rows carry more than one of a bullet that DISPATCHES OR ASSIGNS WORK, so which "
            . "one a reader acts on depends on which way they read the row:\n  %s\n\n"
            . "That is not hypothetical. `CUST-005` carried two `Gap` bullets, each stale in the half "
            . "the other had fixed, and both were dispatched as live work on 2026-12-13; `CUST-003` "
            . "carried a later `Gap` calling `GAP-356` an OPEN live defect three clauses after the "
            . "earlier one recorded it CLOSED 2026-11-30.\n\n"
            . "CONSOLIDATE THE ROW — fold the live clauses into one bullet, keep superseded wording "
            . "verbatim where it still records something, and say in the surviving bullet what the "
            . "removed one claimed. Add to DECLARED only if the earlier bullet is a deliberate "
            . "record AND the later one says which bullet governs.",
            implode("\n  ", $offenders)
        ));
    }

    #[Test]
    public function test_every_declared_duplicate_still_exists(): void
    {
        $rows = self::rowsIn(self::document());
        $settled = [];

        foreach (self::DECLARED as $id => $fields) {
            foreach (array_keys($fields) as $field) {
                $this->assertArrayHasKey($id, $rows, sprintf(
                    '`%s` is declared here and is no longer a row in %s.', $id, self::DOCUMENT
                ));

                if (count(self::bulletsOf($rows[$id], $field)) <= 1) {
                    $settled[] = sprintf('`%s` / %s', $id, $field);
                }
            }
        }

        $this->assertSame([], $settled, 'These entries declare a duplicate that no longer exists, so '
            . 'they now excuse nothing and the row is read in full: delete them. A declared set that '
            . 'keeps dead entries is how it becomes a place to park things. ' . implode(', ', $settled));
    }

    #[Test]
    public function test_every_declared_duplicate_names_its_governing_bullet(): void
    {
        $rows = self::rowsIn(self::document());

        foreach (self::DECLARED as $id => $fields) {
            foreach ($fields as $field => $entry) {
                $bullets = self::bulletsOf($rows[$id] ?? '', $field);

                $this->assertGreaterThan(1, count($bullets), sprintf(
                    'PREMISE: `%s` does not carry more than one `%s` bullet.', $id, $field
                ));

                $governing = (string) array_pop($bullets);

                $this->assertStringContainsString($entry['quote'], $governing, sprintf(
                    "`%s`'s declared quote is not in its LAST `%s` bullet:\n  %s\n\n"
                    . 'The exemption rests on the ROW saying which bullet governs. If the sentence '
                    . 'was rewritten, re-read both bullets and re-argue the entry — do not re-point '
                    . 'the quote at whatever the bullet says now.',
                    $id,
                    $field,
                    $entry['quote']
                ));

                foreach ($bullets as $index => $earlier) {
                    $this->assertStringNotContainsString($entry['quote'], $earlier, sprintf(
                        "`%s`'s declared quote also appears in its %s `%s` bullet (#%d), so it does "
                        . 'not identify which bullet governs and the exemption proves nothing. Quote '
                        . 'a sentence that only the governing bullet carries.',
                        $id,
                        'earlier',
                        $field,
                        $index + 1
                    ));
                }
            }
        }
    }

    #[Test]
    public function test_every_declared_duplicate_states_a_reason(): void
    {
        foreach (self::DECLARED as $id => $fields) {
            foreach ($fields as $field => $entry) {
                $this->assertGreaterThan(40, strlen($entry['reason']), sprintf(
                    '`%s` / %s is declared with no real reason. The reason is what a reviewer checks '
                    . 'when somebody wants to add an entry; a placeholder makes the declared set a '
                    . 'licence.',
                    $id,
                    $field
                ));
            }
        }
    }

    /**
     * THE SCOPE RULE, ON THE REAL DOCUMENT, IN BOTH DIRECTIONS.
     *
     * The loose rule — a row runs to the next `### ` heading — fabricates two findings, and this
     * test drives it to prove it. See the docblock for why each is fabricated.
     */
    #[Test]
    public function test_premise_a_row_ends_at_any_heading_and_the_loose_rule_fabricates_findings(): void
    {
        $document = self::document();

        $strict = array_keys(self::duplicatesIn(self::rowsIn($document, true)));
        $loose = array_keys(self::duplicatesIn(self::rowsIn($document, false)));

        sort($strict);
        sort($loose);

        $this->assertSame(array_keys(self::DECLARED), $strict, 'With a row scoped to the next '
            . 'heading of ANY level, the only rows with a duplicate decision bullet must be the '
            . 'declared ones. ' . implode(', ', $strict));

        foreach (['P06-08', 'ORD-008'] as $fabricated) {
            $this->assertContains($fabricated, $loose, sprintf(
                '`%s` is no longer reported as a duplicate by the LOOSE scope rule. That rule is kept '
                . 'here only to prove the strict one is load-bearing: `P06-08` is followed by a '
                . '`#### ` premise note carrying its own three bullets, and `ORD-008` by the '
                . '`CHAN-001 … CHAN-004` family heading. If the document no longer has that shape, '
                . "re-derive this file's docblock rather than deleting the assertion — the next "
                . 'person to write a census over this document will otherwise make the same mistake.',
                $fabricated
            ));
        }

        $this->assertSame(
            ['ORD-008', 'P05-17', 'P05-19', 'P06-08'],
            $loose,
            'The loose scope rule reports a set other than the two declared rows plus the two it '
            . 'fabricates. ' . implode(', ', $loose)
        );
    }

    /**
     * `Implementation` AND `Evidence` REALLY DO REPEAT, WHICH IS WHY THEY ARE OUT OF SCOPE.
     *
     * If this ever reads zero, the exclusion has stopped costing anything and the two fields could
     * be folded in — but find that out from a measurement, not from a guess.
     */
    #[Test]
    public function test_premise_the_house_style_fields_really_do_repeat_in_this_population(): void
    {
        $rows = self::rowsIn(self::document());

        foreach (['Implementation' => 3, 'Evidence' => 4] as $field => $floor) {
            $repeating = [];

            foreach ($rows as $id => $body) {
                if (count(self::bulletsOf($body, $field)) > 1) {
                    $repeating[] = $id;
                }
            }

            $this->assertGreaterThanOrEqual($floor, count($repeating), sprintf(
                'Only %d rows carry more than one `%s` bullet (measured 4 and 6 on 2026-12-13). '
                . 'Either the parse has stopped reading or the house style has changed; if the '
                . 'latter, these fields can join DECISION_FIELDS. %s',
                count($repeating),
                $field,
                implode(', ', $repeating)
            ));
        }
    }

    /**
     * THE ONE REQUIREMENT HEADING THIS CENSUS DOES NOT REACH, ASSERTED AS A BOUNDED HOLE.
     */
    #[Test]
    public function test_premise_exactly_one_requirement_heading_is_outside_this_census(): void
    {
        $document = self::document();

        preg_match_all('{^### `[^`]+`.*$}m', $document, $all);
        $missed = array_values(array_filter(
            $all[0],
            static fn (string $heading): bool => preg_match('{^### `[^`]+` — }', $heading) !== 1
        ));

        $this->assertCount(1, $missed, 'The number of `### `ID`` headings outside the `### `ID` — ` '
            . 'shape this census keys on has changed. Each one is a requirement row no duplicate-'
            . "bullet assertion reaches, so this is a coverage hole, not a formatting detail:\n  "
            . implode("\n  ", $missed));

        $this->assertStringContainsString('CHAN-001', $missed[0]);
        $this->assertStringContainsString('CHAN-004', $missed[0]);

        /* The hole is bounded only while that row itself carries one of each. */
        $offset = strpos($document, $missed[0]);
        $this->assertIsInt($offset);
        $after = substr($document, $offset + strlen($missed[0]));
        $body = (string) (preg_split('{^#{1,6} }m', $after)[0] ?? '');

        foreach (self::DECISION_FIELDS as $field) {
            $this->assertCount(1, self::bulletsOf($body, $field), sprintf(
                'The un-censused `%s` row now carries a number of `%s` bullets other than one. This '
                . 'census cannot see it, so the check has to live here: consolidate that row.',
                'CHAN-001 … CHAN-004',
                $field
            ));
        }
    }

    /**
     * THE DETECTOR FIRES. Without this the suite cannot tell "no duplicates" from "nothing read".
     */
    #[Test]
    public function test_the_detector_fires_on_an_injected_duplicate(): void
    {
        $document = self::document();
        $rows = self::rowsIn($document);

        $this->assertArrayHasKey('CUST-005', $rows, 'PREMISE: the row this control injects into is gone.');

        $injected = str_replace(
            '- **Responsible:**',
            "- **Gap:** injected by test_the_detector_fires_on_an_injected_duplicate.\n- **Responsible:**",
            $document
        );

        $found = self::duplicatesIn(self::rowsIn($injected));

        $this->assertArrayHasKey('CUST-005', $found,
            'A second `Gap` bullet was injected into every row of a copy of the document and the '
            . 'census did not report `CUST-005`. The detector is blind, so its clean run on the real '
            . 'document means nothing.');
        $this->assertSame(2, $found['CUST-005']['Gap'] ?? 0);

        /* And the real document is clean at the same row, which is the other half of the control. */
        $this->assertArrayNotHasKey('CUST-005', self::duplicatesIn($rows));
    }
}
