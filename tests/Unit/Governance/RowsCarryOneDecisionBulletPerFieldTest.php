<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A ROW'S REPEATED `Gap`, `Responsible` AND `Next action` BULLETS MUST BE ORDERABLE BY A READER —
 * BECAUSE AN UNORDERED SECOND ONE IS READ BY WHICHEVER READER GETS THERE FIRST, AND BOTH CAN BE
 * STALE.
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
 * `Next action`); the rest describe or evidence it. RE-MEASURED over all 392 rows on 2026-12-13
 * with the qualifier-aware matcher (the figures in brackets are what the narrow one reported, and
 * the gap between the two columns is the hole this file was handed):
 *
 *   | field                 | rows carrying it | rows carrying MORE THAN ONE          |
 *   |-----------------------|------------------|--------------------------------------|
 *   | `Implementation`      | 294 (293)        | **5** (4)                             |
 *   | `Evidence`            | 354 (336)        | **11** (6)                            |
 *   | `Gap`                 | 291 (287)        | 5, all chained and marked (0)         |
 *   | `Responsible`         | 391 (390)        | 0 (0)                                 |
 *   | `Next action`         | 392 (389)        | 11, two of them declared below (2)     |
 *   | the other five        | 244-392          | 0                                     |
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
 *  THE MATCHER WAS BLIND TO THE DOCUMENT'S OWN HOUSE STYLE, AND THE FLOORS HID IT
 * ------------------------------------------------------------------------------------------------
 *
 * The first version of this census keyed a bullet on `- **<Field>:**` — a colon straight after the
 * name. The document also writes `- **Next action (superseded 2026-12-06):**`,
 * `- **Responsible (restated 2026-12-06):**`, `- **Gap, RE-MEASURED 2026-11-30 (...):**` and
 * `- **Next action, UPDATED 2026-12-13 — ...**`. Every one of those was invisible, and the census
 * reported a clean population while **seventeen row/field pairs repeated a decision bullet** and it
 * could see two. Found by an independent re-measurement that replicated this parser in another
 * language before trusting anything it said; the hole is not visible from inside the census,
 * because a matcher that matches nothing reports nothing.
 *
 * THE FLOORS ARE THE SECOND HALF OF THE STORY AND THE MORE USEFUL LESSON. `MIN_ROWS_CARRYING` sat
 * at 240 / 330 / 330 against a real 287 / 390 / 389 — slack of about sixty on two of three — and
 * that slack is exactly why three BROKEN markers (rows re-headed `- **Next action — SUPERSEDED…**`
 * with no colon at all) passed unnoticed on the day they were written. A floor whose job is to
 * catch a parse that has stopped reading cannot do it if it is sixty below the truth: the parse can
 * lose sixty rows and still clear it. They were raised WITH the widening and not before it —
 * tightening them while the matcher was narrow would have pinned a figure wrong by fifteen rows.
 *
 * WHAT WIDENING REVEALED WAS MOSTLY HOUSE STYLE, AND THAT CHANGED THE RULE RATHER THAN THE SAFE
 * SET. Of the fifteen rows that repeat a decision field, thirteen are a CHAIN: an original bullet
 * plus one or more later ones, each marked with its date, its lane, or the word that says it
 * restates or re-measures the first. Collapsing those would destroy the record of a measurement
 * changing — the very reason `P05-17` and `P05-19` were declared rather than consolidated. So the
 * rule is now about whether a reader can ORDER the bullets, not about how many there are; see
 * {@see duplicatesIn()} for the two shapes that remain findings and for `PRD-005`, which was in the
 * second of them. Declaring thirteen house-style rows by hand would have been thirteen verbatim
 * quotes to maintain, and a quote is a key that rots.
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
     * FLOORS, NOT FIGURES. Re-measured 2026-12-13 with the qualifier-aware matcher: 392 rows,
     * `Gap` on 291, `Responsible` on 391, `Next action` on 392 — against 287 / 390 / 389 under the
     * narrow one. Each floor sits below its measurement because the job of these is to catch a
     * parse that has STOPPED READING, not to restate a count that moves with every merge —
     * CLAUDE.md records suite totals drifting by 139, 6 and 156 inside one session.
     *
     * THEY WERE RAISED WITH THE MATCHER AND NOT BEFORE IT, which was the whole of the second
     * finding handed to this file. At 240 / 330 / 330 the slack was about sixty on two of three,
     * and that slack is why three BROKEN field markers — rows re-headed `- **Next action —
     * SUPERSEDED…**` instead of `- **Next action:** …` — were invisible while this census passed.
     * Tightening them while the matcher was still narrow would have pinned a figure wrong by
     * fifteen rows, so the order mattered: widen, re-measure, then raise.
     */
    private const MIN_ROWS = 340;

    /** @var array<string,int> */
    private const MIN_ROWS_CARRYING = [
        'Gap' => 280,
        'Responsible' => 380,
        'Next action' => 380,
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
            'reason' => 'the earlier bullet is kept as the record of the 2026-12-01 DEPENDENCY classification; the later one discharges it and says, in those words, that it governs. A THIRD, dated bullet was added since (lane ANA-B, 2026-12-01) and refutes residual (1) of the governing one by measurement; it is distinguished by its own marker and amends rather than replaces, so the declared pair is still the two plain bullets',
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
            'reason' => 'the earlier bullet is kept as the record of the three-kind classification; the later one discharges its item (2) by name, which is how it supersedes. Its THIRD bullet (lane ANA-B, 2026-12-01) opens by saying the bullet above HOLDS at that head and adds an execution record, so it confirms the governing bullet rather than displacing it',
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
     * WHAT MAY FOLLOW A FIELD NAME INSIDE ITS MARKER -- MEASURED, NOT GUESSED.
     *
     * The first version of this census keyed on `- **<Field>:**`, a colon straight after the name,
     * AND THAT MADE IT BLIND TO THE DOCUMENT'S OWN HOUSE STYLE IN BOTH DIRECTIONS. Measured over
     * every bolded line-opening marker in the document (482 distinct), the three fields are written
     * four ways: `Gap:` (289), `Gap (restated 2026-12-06):` and eight more parenthetical variants,
     * `Gap, RE-MEASURED 2026-11-30 (...):` and `Next action, UPDATED 2026-12-13 — ...`.
     *
     * The ZERO direction: `PRD-002`, `PRD-005` and `PRICE-007` read as carrying NO `Next action`
     * at all, and `PRD-005` and `SAAS-004` as carrying no `Responsible`. Every one of them does.
     * The DUPLICATE direction is the one that matters: fifteen rows carry more than one bullet of
     * one field that the narrow matcher never saw.
     *
     * So the continuation is a SAFE SET read off the document: a colon, a comma, a full stop or a
     * semicolon immediately after the name, or -- after optional space -- an opening parenthesis or
     * a dash. A letter may NOT follow, which is what keeps a hypothetical `- **Gap analysis:**`
     * from being read as a `Gap` bullet; a dangerous-spellings list would have let it through.
     */
    private const FIELD_QUALIFIER = '(?:[:,.;]|\s*[—(\-])';

    /**
     * Every bullet of one field in one row, each spanning to the next bullet.
     *
     * @return list<string>
     */
    private static function bulletsOf(string $body, string $field): array
    {
        preg_match_all(
            '{^- \*\*' . preg_quote($field, '}') . self::FIELD_QUALIFIER . '[^*\n]*\*\*.*?(?=^- \*\*|\z)}ms',
            $body,
            $m
        );

        return $m[0];
    }

    /**
     * THE ORIGINAL NARROW MATCHER, kept for one premise test and used nowhere else.
     *
     * Deleted, the widening above becomes an unfalsifiable claim: nothing would show that a plain
     * colon is not enough. The same reason `rowsIn()` keeps its `$endAtAnyHeading` parameter.
     *
     * @return list<string>
     */
    private static function narrowBulletsOf(string $body, string $field): array
    {
        preg_match_all(
            '{^- \*\*' . preg_quote($field, '}') . ':\*\*.*?(?=^- \*\*|\z)}ms',
            $body,
            $m
        );

        return $m[0];
    }

    /** The bolded marker of one bullet, field name and qualifier together. */
    private static function markerOf(string $bullet): string
    {
        return preg_match('{^- \*\*([^*\n]*)\*\*}', $bullet, $m) === 1 ? $m[1] : '';
    }

    /**
     * THE WORDS A QUALIFIER MAY EARN ITS PLACE WITH, read off the document's own markers.
     *
     * A qualifier distinguishes one bullet from another only if it says WHEN or WHY it was written.
     * Every qualified marker in the document carries an ISO date, or one of these words, or both.
     * Anything else -- `- **Gap (see below):**` -- is not a distinction a reader can act on and is
     * reported, which is the safe-set default rather than a guessed blacklist.
     *
     * @var list<string>
     */
    private const QUALIFIER_WORDS = [
        'RESTATED', 'RE-MEASURED', 'SUPERSEDED', 'CORRECTED',
        'NARROWED', 'EARLIER', 'UPDATED', 'RECONCILED', 'LANE',
    ];

    /** Does this marker's qualifier say when or why it was written? */
    private static function qualifierDistinguishes(string $marker, string $field): bool
    {
        $tail = substr($marker, strlen($field));

        if (trim($tail, ": \t") === '') {
            return false;   // a plain `- **Field:**`, indistinguishable from the next one
        }

        if (preg_match('/\d{4}-\d{2}-\d{2}/', $tail) === 1) {
            return true;
        }

        foreach (self::QUALIFIER_WORDS as $word) {
            if (stripos($tail, $word) !== false) {
                return true;
            }
        }

        return false;
    }

    /** Does this marker announce the bullet as the superseded one? */
    private static function saysSuperseded(string $marker): bool
    {
        return stripos($marker, 'supersed') !== false || stripos($marker, 'earlier') !== false;
    }

    /**
     * row => field => why it is a finding, for every row whose repeated decision bullets a reader
     * cannot order.
     *
     * TWO RULES, AND THE SECOND IS WHY THIS IS NOT A COUNT. Reading all fifteen rows that repeat a
     * decision field under the widened matcher showed thirteen of them are a CHAIN: one original
     * bullet and one or more later ones, each marked with its date, its lane, or the word that says
     * it restates or re-measures the first. That is how this document records a measurement
     * changing, and collapsing it would destroy the record -- which is the same reason `P05-17` and
     * `P05-19` were declared rather than consolidated when this file was written. What makes a
     * repeat DANGEROUS is not that it exists; it is that a reader cannot tell which bullet to act
     * on. So:
     *
     *   (a) UNDISTINGUISHED -- two bullets whose markers are identical, or more than one carrying a
     *       bare `- **Field:**`. This is the `CUST-005` shape exactly: two `Gap` bullets, each
     *       stale in the half the other had fixed, both dispatched as live work on 2026-12-13.
     *
     *   (b) SUPERSEDED LAST -- the final bullet of the field announces itself as the superseded
     *       one. The project's standing convention is last-wins
     *       ({@see DischargedNextActionsStayDischargedTest::nextAction()} calls `end()`), so a row
     *       in that order hands every mechanical reader the bullet its own marker disowns.
     *       `PRD-005` was in exactly that state when this rule was written: a governing
     *       `Next action (2026-12-06)` FIRST and `Next action (earlier, superseded in part)` LAST,
     *       with eleven lines of evidence bullet between them so the inversion did not read as one.
     *       Fixed by moving the superseded bullet above the governing one, which is the order every
     *       other chained row in the document already uses.
     *
     * @param  array<string, string>  $rows
     * @return array<string, array<string, string>>
     */
    private static function duplicatesIn(array $rows): array
    {
        $found = [];

        foreach ($rows as $id => $body) {
            foreach (self::DECISION_FIELDS as $field) {
                $bullets = self::bulletsOf($body, $field);

                if (count($bullets) < 2) {
                    continue;
                }

                $markers = array_map(static fn (string $b): string => self::markerOf($b), $bullets);
                $plain = array_filter(
                    $markers,
                    static fn (string $m): bool => ! self::qualifierDistinguishes($m, $field)
                );

                if (count($plain) > 1 || count(array_unique($markers)) !== count($markers)) {
                    $found[$id][$field] = sprintf(
                        '%d bullets, %d of them written `- **%s:**` with nothing to tell them apart',
                        count($bullets),
                        count($plain),
                        $field
                    );

                    continue;
                }

                if (self::saysSuperseded((string) end($markers))) {
                    $found[$id][$field] = sprintf(
                        'the LAST of %d bullets is the one marked superseded (`%s`), and every '
                        . 'mechanical reader of this document takes the last',
                        count($bullets),
                        end($markers)
                    );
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
            foreach ($fields as $field => $why) {
                if (! isset(self::DECLARED[$id][$field])) {
                    $offenders[] = sprintf('`%s` / %s — %s', $id, $field, $why);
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
            . "TWO SHAPES, TWO REMEDIES — read the reason beside each row.\n"
            . "  * `with nothing to tell them apart` — CONSOLIDATE: fold the live clauses into one "
            . "bullet, keep superseded wording verbatim where it still records something, and say "
            . "in the surviving bullet what the removed one claimed, as `CUST-003` and `CUST-005` "
            . "were. Add to DECLARED only if the earlier bullet is a deliberate record AND the "
            . "later one says which bullet governs.\n"
            . "  * `marked superseded` — REORDER: move the superseded bullet ABOVE the governing "
            . "one, which is the order every other chained row already uses. Do not rewrite either "
            . "bullet; the texts are both wanted, in the other order.",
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

                /*
                 * THE LAST *PLAIN* BULLET, NOT THE LAST BULLET, and the distinction was forced by a
                 * measurement rather than chosen. Both declared rows have since grown a THIRD
                 * `Next action`, dated and lane-attributed, which the narrow matcher could not see:
                 * `P05-17`'s refutes residual (1) of the governing bullet, and `P05-19`'s opens
                 * "THE BULLET ABOVE HOLDS AT THIS HEAD" and adds an execution record. Neither
                 * replaces the bullet this entry declares, and both are distinguished by their own
                 * markers, so the pair this exemption is about is still the two plain ones. Asking
                 * for the quote in the last bullet OVERALL would have failed both declarations and
                 * invited exactly the wrong repair — re-pointing a quote at whatever the newest
                 * bullet happens to say.
                 */
                $bullets = array_values(array_filter(
                    $bullets,
                    static fn (string $b): bool => ! self::qualifierDistinguishes(self::markerOf($b), $field)
                ));

                $this->assertGreaterThan(1, count($bullets), sprintf(
                    'PREMISE: `%s` no longer carries more than one PLAIN `%s` bullet, so the '
                    . 'exemption is about a repeat that no longer exists in that form.',
                    $id,
                    $field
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
     * The loose rule — a row runs to the next `### ` heading — fabricates THREE findings (two until
     * 2026-12-13, when a second family-level group heading landed after `SUPPORT-005`), and this
     * test drives it to prove it. See the docblock for why each is fabricated. The strict set is
     * unmoved by that arrival, which is the half that matters: the new finding exists only under
     * the rule this file keeps in order to refute it.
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

        foreach (['P06-08', 'ORD-008', 'SUPPORT-005'] as $fabricated) {
            $this->assertContains($fabricated, $loose, sprintf(
                '`%s` is no longer reported as a duplicate by the LOOSE scope rule. That rule is kept '
                . 'here only to prove the strict one is load-bearing: `P06-08` is followed by a '
                . '`#### ` premise note carrying its own three bullets, and `ORD-008` by the '
                . '`CHAN-001 … CHAN-004` family heading -- and `SUPPORT-005`, from 2026-12-13, by '
                . "lane j-support's `IAM-001 … IAM-004` family heading, which is the SAME shape "
                . 'arriving a second time and the reason the bounded-hole premise below now asserts '
                . 'a shape rather than a count. If the document no longer has that shape, '
                . "re-derive this file's docblock rather than deleting the assertion — the next "
                . 'person to write a census over this document will otherwise make the same mistake.',
                $fabricated
            ));
        }

        $this->assertSame(
            ['ORD-008', 'P05-17', 'P05-19', 'P06-08', 'SUPPORT-005'],
            $loose,
            'The loose scope rule reports a set other than the two declared rows plus the three it '
            . 'fabricates. ' . implode(', ', $loose)
        );
    }

    /**
     * THE QUALIFIER-AWARE MATCHER IS LOAD-BEARING, IN BOTH DIRECTIONS, ON THE REAL DOCUMENT.
     *
     * The narrow pattern is kept here and nowhere else, driven to prove what it could not see. If
     * the document is ever rewritten so every marker is a plain `- **Field:**` again, this test
     * fails and asks for the matcher to be re-derived rather than leaving a widening nobody can
     * justify — the same discipline as the loose scope rule two tests up.
     */
    #[Test]
    public function test_premise_the_qualifier_aware_matcher_sees_what_the_narrow_one_could_not(): void
    {
        $rows = self::rowsIn(self::document());

        /* (1) THE ZERO DIRECTION, by name. Each of these rows DOES carry the field; the narrow
           matcher reported it as carrying none, which is a census reading a row as silent on the
           very question it exists to ask. */
        $invisible = [
            'Gap' => ['P04-P7-01', 'P05-16', 'OPS-003', 'SUPPORT-001'],
            'Responsible' => ['PRD-005'],
            'Next action' => ['PRD-002', 'PRD-005', 'PRICE-007'],
        ];

        foreach ($invisible as $field => $ids) {
            foreach ($ids as $id) {
                $this->assertArrayHasKey($id, $rows, sprintf('`%s` is no longer a row.', $id));

                $this->assertNotSame([], self::bulletsOf($rows[$id], $field), sprintf(
                    'PREMISE: `%s` does not carry a `%s` bullet even to the widened matcher.',
                    $id,
                    $field
                ));

                $this->assertSame([], self::narrowBulletsOf($rows[$id], $field), sprintf(
                    '`%s` / %s is no longer invisible to the NARROW matcher. This list is the '
                    . 'evidence that the widening was necessary; if the row was rewritten to a plain '
                    . '`- **%s:**` marker, re-measure the list rather than deleting the entry.',
                    $id,
                    $field,
                    $field
                ));
            }
        }

        /* (2) THE DUPLICATE DIRECTION: the repeats the narrow matcher could not see at all. Fifteen
           rows carry more than one bullet of one decision field under the widened matcher; two did
           under the narrow one. The floor is deliberately well below fifteen — the count moves with
           every merge — but it must not fall to the two the narrow matcher found. */
        $repeating = 0;

        foreach ($rows as $body) {
            foreach (self::DECISION_FIELDS as $field) {
                if (count(self::bulletsOf($body, $field)) > 1) {
                    $repeating++;
                }
            }
        }

        $this->assertGreaterThanOrEqual(8, $repeating, sprintf(
            'Only %d row/field pairs repeat a decision bullet. Measured 2026-12-13: seventeen, of '
            . 'which the narrow matcher saw two. If the document really has been consolidated that '
            . 'far, re-measure this floor; if the matcher has stopped matching, every clean run '
            . 'above is vacuous.',
            $repeating
        ));
    }

    /**
     * THE SUPERSEDED-LAST RULE FIRES, AND THE REAL DOCUMENT IS CLEAN OF IT.
     *
     * `PRD-005` was the row that produced this rule: a governing `Next action (2026-12-06)` first
     * and `Next action (earlier, superseded in part)` last, eleven lines apart, so every reader
     * applying the project's last-wins convention took the bullet its own marker disowns. The fix
     * was to put the superseded one above the governing one. This injects the inversion back into a
     * COPY and requires it to be reported — otherwise the clean run on the fixed document would be
     * evidence of nothing.
     */
    #[Test]
    public function test_the_superseded_last_rule_fires_on_an_injected_inversion(): void
    {
        $rows = self::rowsIn(self::document());

        $this->assertArrayHasKey('PRD-005', $rows, '`PRD-005` is no longer a row.');

        $bullets = self::bulletsOf($rows['PRD-005'], 'Next action');

        $this->assertCount(2, $bullets, 'PREMISE: `PRD-005` no longer carries exactly the two '
            . '`Next action` bullets this control inverts. Re-read the row.');

        $this->assertTrue(self::saysSuperseded(self::markerOf($bullets[0])),
            'PREMISE: `PRD-005`\'s FIRST `Next action` is no longer the superseded one, so there is '
            . 'nothing here to invert and the rule below is being proved against the wrong row.');

        $inverted = ['PRD-005' => $bullets[1] . "\n" . $bullets[0]];
        $found = self::duplicatesIn($inverted);

        $this->assertArrayHasKey('PRD-005', $found,
            'With the superseded bullet put back LAST, the census did not report the row. The rule '
            . 'is inert, so its clean run on the real document means nothing.');

        $this->assertStringContainsString('marked superseded', (string) $found['PRD-005']['Next action'],
            'The inversion was reported for a different reason than the one this rule exists for.');

        /* The other half of the control: in the real order the row is clean. */
        $this->assertArrayNotHasKey('PRD-005', self::duplicatesIn($rows));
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
     * THE REQUIREMENT HEADINGS THIS CENSUS DOES NOT REACH, ASSERTED AS A BOUNDED HOLE.
     *
     * THIS READ "THE ONE" UNTIL 2026-12-13 AND THERE ARE NOW TWO, WHICH IS WHY THE SHAPE IS NOW
     * ASSERTED RATHER THAN THE COUNT. The census keys a row on `### `ID` — `, one id per heading.
     * A FAMILY-LEVEL group names a RANGE (`### `CHAN-001` … `CHAN-004` — `), so the per-id key it
     * needs does not exist and the row is unreachable by construction. Lane j-support added the
     * second one (`IAM-001` … `IAM-004`, 06-G enterprise identity) and this premise went red,
     * correctly: a count of 1 could only have been raised to 2, which says nothing about what the
     * second one IS, and the compensating check below would have gone on reading the first row
     * twice while the new one carried nothing.
     *
     * So the hole is now stated as its SHAPE -- every unreached heading must be a family-level
     * group -- and the one-bullet-per-field check runs over EVERY one of them rather than over
     * `$missed[0]` alone. A heading that is neither the per-id shape nor a family group still
     * fails, and a third family group is admitted only by somebody adding its id here. The hole
     * may grow; it may not grow silently.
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

        foreach ($missed as $heading) {
            $this->assertSame(1, preg_match('{^### `[^`]+` … `[^`]+` — }u', $heading), 'A `### `ID`` '
                . 'heading is outside the `### `ID` — ` shape this census keys on AND is not a '
                . 'family-level group either, so it is a requirement row no duplicate-bullet '
                . "assertion reaches and nothing here compensates for it:\n  " . $heading);
        }

        $families = array_map(
            static fn (string $heading): string => (string) preg_replace('{^### `([^`]+)`.*$}u', '$1', $heading),
            $missed
        );
        sort($families);

        $this->assertSame(['CHAN-001', 'IAM-001'], $families, 'The set of family-level groups this '
            . 'census cannot reach has changed. Each is a real coverage hole compensated for only by '
            . "the per-field check below, so a new one is admitted here deliberately or not at all:\n  "
            . implode("\n  ", $missed));

        /* The hole is bounded only while each of those rows itself carries one of each. */
        foreach ($missed as $heading) {
            $offset = strpos($document, $heading);
            $this->assertIsInt($offset);
            $after = substr($document, $offset + strlen($heading));
            $body = (string) (preg_split('{^#{1,6} }m', $after)[0] ?? '');

            foreach (self::DECISION_FIELDS as $field) {
                $this->assertCount(1, self::bulletsOf($body, $field), sprintf(
                    'The un-censused `%s` row now carries a number of `%s` bullets other than one. This '
                    . 'census cannot see it, so the check has to live here: consolidate that row.',
                    trim(str_replace(['### ', '`'], '', explode(' — ', $heading)[0])),
                    $field
                ));
            }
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
        /* THE REASON, NOT A COUNT: the finding now says WHY, and the injected pair is the
           undistinguished shape — two bare `- **Gap:**` markers — which is the one that did the
           real damage. Asserting the text keeps this control honest about which rule fired; a
           count would pass just as well if the superseded-last rule had fired by accident. */
        $this->assertStringContainsString(
            'with nothing to tell them apart',
            (string) ($found['CUST-005']['Gap'] ?? ''),
            'The injected pair was reported for the wrong reason.'
        );

        /* And the real document is clean at the same row, which is the other half of the control. */
        $this->assertArrayNotHasKey('CUST-005', self::duplicatesIn($rows));
    }
}
