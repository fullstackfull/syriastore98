<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\TestCase;

/**
 * A GAP-REGISTER ROW WHOSE LEAD SAYS `OPEN` AND WHOSE CELL LATER SAYS SOMETHING HAPPENED.
 *
 * WHY THIS EXISTS, and it is not hygiene. On 2026-12-17 two lanes were dispatched against rows that
 * engineering had already closed. `GAP-921` read *"OPEN — NO MERCHANT SURFACE FOR PER-CHANNEL
 * VISIBILITY, PUBLICATION OR PRICING, AND NONE FOR THE IMPORT LEDGER"* with next action *"A UI
 * PHASE"*; all four screens had landed on `cae648e62` (2026-12-04) and `aac58de33` (2026-12-06), and
 * `P04-CH-01`'s own matrix row had named the same controller and the same ten routes on 2026-12-13.
 * One of `GAP-1045`'s three named surfaces was likewise already built on BOTH halves. In each case
 * the only thing that stopped a rebuild was the lane's own first measurement, which is a discipline
 * and not a control. The register is reliable about WHETHER something was a defect and unreliable
 * about whether it STILL is, and the status word at the head of the cell is where that shows.
 *
 * THE DERIVATION IS DELIBERATELY VOCABULARY-FREE, and two earlier attempts were not:
 *
 *   - asking for a later `**CLOSED`, `**RESOLVED` or `**FIXED` bold headline found FIVE rows and
 *     MISSED `GAP-1045`, whose lane had written `**PART-CLOSED`. A dangerous-spellings list short
 *     by the one nobody thought of — produced minutes after writing the section that records that
 *     hazard, which is the most honest argument for this shape there is;
 *   - asking for the bare WORD `CLOSED` anywhere in the cell found SEVENTEEN and over-reported by
 *     twelve, because a cell routinely records that ANOTHER row was closed (`GAP-305` about
 *     `GAP-261`, `GAP-297` about `GAP-179`), or that this one was deliberately NOT closed
 *     (`GAP-522`'s *"WHY IT WAS NOT CLOSED"*, `GAP-961`'s *"WHY IT IS NOT FIXED HERE"*), or merely
 *     uses the English word (`GAP-300`'s *"ONE FIXED COLOUR"*).
 *
 * So the question asked here is STRUCTURAL: does a bold run AFTER the lead carry an ISO date. A
 * dated headline in a cell is a record of something that happened to the row. It over-reports — six
 * of the fourteen are rows whose lead is accurate and whose dated line is about something else —
 * and that is the intended direction: a false positive costs one read, a false negative costs a
 * rebuilt feature.
 *
 * ASSERTED IN BOTH DIRECTIONS. An undeclared row of this shape fails, and a declared row that no
 * longer has the shape fails too, so the table cannot outlive the rows it describes.
 *
 * THE FIXTURE'S IDS ARE `FIXTURE-n` AND NOT INVENTED `GAP-` ONES, AND THAT IS NOT COSMETIC.
 * (The id the first draft used is not written here, because writing it would reproduce the very
 * citation this paragraph says was wrong -- `CitedGapIdsAreRegisteredTest`'s own docblock
 * records having had to be reworded for exactly that reason, and this file reddened it a second
 * time from a sentence explaining the first.) The first draft
 * used invented gap ids, and `CitedGapIdsAreRegisteredTest` -- correctly -- went red: a `GAP-<n>`
 * written anywhere in first-party source is a promise that a register row explains it, and nine
 * invented ones in a fixture are nine broken promises. The fix was NOT to spell them so that census
 * cannot see them, which is the evasion this repository forbids. The row walk below is therefore
 * keyed on an id FAMILY (`[A-Z][A-Z0-9]*-\d+`) rather than on `GAP-`, so the fixture and the real
 * register go through ONE code path -- a second walk for the fixture would be the duplicated-scanner
 * hazard, and the duplicate was wrong AND passing the last time this project made one. A premise
 * case asserts that every id the walk derives from the real register is in fact a `GAP-` id, so a
 * new family arriving in column one is read by somebody rather than silently censused.
 *
 * NO LINE NUMBER AND NO ROW COUNT IS WRITTEN HERE. The register's row count is asserted by
 * `GapRegisterConsistencyTest` against its own rows and quoted once in `PROJECT-STATE.md`; a third
 * copy in this file would be the duplicated-figure hazard this repository records eleven times.
 */
class GapRegisterStaleLeadCensusTest extends TestCase
{
    /** The two verdicts a declared row may carry. A third spelling is a silent new category. */
    private const VERDICTS = ['do-not-dispatch', 'read-the-cell'];

    private function root(): string
    {
        /* This extends PHPUnit's own TestCase, so there is no container and `base_path()` fatals
           with a message about `app()->basePath()` that names nothing in this file. */
        return dirname(__DIR__, 3);
    }

    private function register(): string
    {
        $path = $this->root() . '/docs/development/MASTER-PLAN-GAP-REGISTER.md';
        $this->assertFileExists($path, 'The gap register has moved. Re-point this census.');

        return (string) file_get_contents($path);
    }

    /**
     * Every `| \`GAP-n\` | …` row whose MEASURED/claim cell opens with a bold `OPEN …` headline and
     * then carries a later bold run holding an ISO date.
     *
     * @return array<string, string> gap id => the first such dated headline, trimmed
     */
    private function derive(string $register): array
    {
        $out = [];

        foreach (explode("\n", $register) as $line) {
            if (preg_match('/^\| `([A-Z][A-Z0-9]*-\d+)`/', $line, $id) !== 1) {
                continue;
            }

            $cells = explode(' | ', rtrim($line, "\n"));
            if (count($cells) < 4) {
                continue;
            }

            $body = $cells[3];

            /* A body that does NOT open with `**` has either been struck through (`~~**OPEN …`) or
               never carried a bold headline. Both are outside this census: a struck-through lead is
               precisely the repair this census asks for. */
            if (! str_starts_with($body, '**')) {
                continue;
            }

            $close = strpos($body, '**', 2);
            if ($close === false) {
                continue;
            }

            $leadEnd = $close + 2;
            if (preg_match('/^\*\*OPEN\b/', substr($body, 0, $leadEnd)) !== 1) {
                continue;
            }

            if (preg_match_all('/\*\*([^*]{1,400}?)\*\*/', $body, $runs, PREG_OFFSET_CAPTURE) === false) {
                continue;
            }

            foreach ($runs[1] as $run) {
                [$text, $offset] = $run;

                if ($offset < $leadEnd) {
                    continue;
                }

                if (preg_match('/20\d\d-\d\d-\d\d/', $text) === 1) {
                    $out[$id[1]] = trim($text);
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * The header table's declarations.
     *
     * @return array<string, string> gap id => verdict
     */
    private function declared(string $register): array
    {
        $out = [];

        foreach (explode("\n", $register) as $line) {
            if (preg_match('/^> \| `([A-Z][A-Z0-9]*-\d+)` \| .* \| `([a-z-]+)` \|\s*$/', $line, $m) === 1) {
                $out[$m[1]] = $m[2];
            }
        }

        return $out;
    }

    public function test_premise_the_census_reads_a_populated_register_and_a_populated_declaration(): void
    {
        $register = $this->register();

        $rows = preg_match_all('/^\| `[A-Z][A-Z0-9]*-\d+`/m', $register);
        $this->assertGreaterThan(500, $rows, 'Fewer GAP rows than this register has ever held — the '
            . 'row pattern has gone blind, and a blind pattern derives an empty set and passes.');

        $this->assertNotSame([], $this->declared($register), 'The header declaration table is empty '
            . 'or its pattern no longer matches. Either would make every assertion below vacuous.');
    }

    public function test_premise_every_id_the_family_agnostic_walk_derives_is_a_gap_id(): void
    {
        /* The walk is keyed on an id FAMILY so the fixture need not invent gap ids (see the
           docblock). On the real register that must still resolve to `GAP-` and nothing else: a
           second family in column one would be censused silently, and its rows judged by a
           convention written for this one. */
        $register = $this->register();

        $families = [];
        foreach (explode("\n", $register) as $line) {
            if (preg_match('/^\| `([A-Z][A-Z0-9]*)-\d+`/', $line, $m) === 1) {
                $families[$m[1]] = true;
            }
        }

        $this->assertSame(['GAP'], array_keys($families), sprintf(
            'The register now opens rows with more than one id family (%s). Decide whether the '
            . 'stale-lead convention applies to the new one before widening this premise.',
            implode(', ', array_keys($families))
        ));
    }

    public function test_every_row_that_leads_with_open_and_carries_a_later_dated_headline_is_declared(): void
    {
        $register = $this->register();
        $derived = $this->derive($register);
        $declared = $this->declared($register);

        $this->assertNotSame([], $derived, 'The derivation found no row of this shape at all. That '
            . 'is possible in principle and has never been true of this register, so suspect the '
            . 'derivation before believing it.');

        $undeclared = array_diff(array_keys($derived), array_keys($declared));

        $detail = [];
        foreach ($undeclared as $id) {
            $detail[] = $id . ' -> "' . mb_substr($derived[$id], 0, 90) . '"';
        }

        $this->assertSame([], array_values($undeclared), sprintf(
            "These gap rows open with a bold OPEN headline and then carry a later dated headline in "
            . "the same cell, and are NOT declared in the register's header table:\n  %s\n\n"
            . 'A dispatcher who reads only the lead will rebuild work that is already done — that '
            . "happened twice on 2026-12-17. Read the whole cell, then add the row to the table "
            . 'with `do-not-dispatch` (the engineering is done) or `read-the-cell` (still open, but '
            . 'the lead has been amended). Do NOT satisfy this by deleting the dated headline.',
            implode("\n  ", $detail)
        ));
    }

    public function test_no_declared_row_has_lost_the_shape_the_declaration_describes(): void
    {
        $register = $this->register();
        $derived = $this->derive($register);
        $declared = $this->declared($register);

        $stale = array_diff(array_keys($declared), array_keys($derived));

        $this->assertSame([], array_values($stale), sprintf(
            'These rows are declared in the header table but no longer have the shape it describes: '
            . "%s. Either the row's lead was struck through (good — delete its line from the table, "
            . 'do not update it) or the dated headline was removed (suspicious — a dated record of '
            . 'what happened to a row should not vanish).',
            implode(', ', $stale)
        ));
    }

    public function test_every_declared_verdict_is_one_of_the_two_controlled_words(): void
    {
        $declared = $this->declared($this->register());

        foreach ($declared as $id => $verdict) {
            $this->assertContains($verdict, self::VERDICTS, sprintf(
                '%s carries the verdict `%s`, which is not one of the two the table defines (%s). A '
                . 'third spelling is a new category nobody declared.',
                $id,
                $verdict,
                implode(', ', self::VERDICTS)
            ));
        }
    }

    /**
     * The derivation, driven over a fixture rather than only over the register.
     *
     * Four rows that MUST be reported and five that must NOT — including the two spellings that
     * defeated the earlier attempts (`PART-CLOSED`, and a cell that merely mentions another row's
     * closure), a struck-through lead, and an undated bold headline.
     */
    public function test_the_derivation_is_driven_over_a_fixture_in_both_directions(): void
    {
        $fixture = implode("\n", [
            '# fixture',
            '',
            '> | `FIXTURE-1` | x | `do-not-dispatch` |',
            '> | `FIXTURE-2` | x | `do-not-dispatch` |',
            '> | `FIXTURE-3` | x | `read-the-cell` |',
            '> | `FIXTURE-4` | x | `read-the-cell` |',
            '',
            /* reported: a plain dated closure headline */
            '| `FIXTURE-1` | `R` | 04 | **OPEN — a thing.** prose. **CLOSED 2026-12-14.** more. | next |',
            /* reported: the spelling that defeated attempt one */
            '| `FIXTURE-2` | `R` | 04 | **OPEN — a thing.** prose. **PART-CLOSED 2026-12-16 by halves.** | next |',
            /* reported: a dated headline that is not a closure word at all */
            '| `FIXTURE-3` | `R` | 04 | **OPEN — a thing.** prose. **BUILT 2026-12-06, and wider.** | next |',
            /* reported: a dated headline about ANOTHER row — over-reporting, on purpose */
            '| `FIXTURE-4` | `R` | 04 | **OPEN — a thing.** prose. **THIRD INSTANCE 2026-11-25: `GAP-261`.** | next |',
            /* NOT reported: no later bold run at all */
            '| `FIXTURE-5` | `R` | 04 | **OPEN — a thing.** prose with a date 2026-12-14 but no headline. | next |',
            /* NOT reported: a later bold headline carrying no date */
            '| `FIXTURE-6` | `R` | 04 | **OPEN — a thing.** prose. **WHY IT WAS NOT CLOSED:** because. | next |',
            /* NOT reported: the lead is struck through, which is the repair */
            '| `FIXTURE-7` | `R` | 04 | ~~**OPEN — a thing.**~~ **CLOSED 2026-12-14.** | next |',
            /* NOT reported: the lead is not an OPEN claim */
            '| `FIXTURE-8` | `R` | 04 | **VERIFIED COMPLETE.** prose. **CLOSED 2026-12-14.** | next |',
            /* NOT reported: a status-shape row, which has no measured cell in this position */
            '| `FIXTURE-9` | `R` | 04 | OPEN | what remains | next |',
        ]);

        $derived = $this->derive($fixture);

        $this->assertSame(
            ['FIXTURE-1', 'FIXTURE-2', 'FIXTURE-3', 'FIXTURE-4'],
            array_keys($derived),
            'The fixture pins both directions of the derivation. A change here means the census now '
            . 'reports a different population than the header table was written against.'
        );

        $this->assertStringContainsString('PART-CLOSED', $derived['FIXTURE-2'],
            'The reported headline should be the dated run itself, so the table can quote it.');

        $this->assertSame(
            ['FIXTURE-1' => 'do-not-dispatch', 'FIXTURE-2' => 'do-not-dispatch',
             'FIXTURE-3' => 'read-the-cell', 'FIXTURE-4' => 'read-the-cell'],
            $this->declared($fixture),
            'The declaration reader must take the id and the verdict out of a header table row.'
        );
    }
}
