<?php

namespace Tests\Unit\Metrics;

use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * P05-02 (1) — `ReportController` NO LONGER COMPUTES MONEY INLINE, ASSERTED IN BOTH DIRECTIONS.
 * =================================================================================================
 *
 * The requirement's fifth clause is "No controller computes money inline". **It is met as of
 * 2026-12-16**, and this file is what keeps it met. The last thirty `+= (float)` accumulations --
 * fifteen in `order_reports_chart()` and fifteen in `order_reports_chart_data()`, five period arms
 * apiece -- moved onto `App\Support\Reports\OrderChartMoneySeries`, which applies the rules that
 * were already applied in those loops and changes no figure: the move is pinned to the cent, in all
 * ten (handler, arm) pairs, by `tests/Feature/Reports/OrderChartMoneyCharacterisationTest`.
 *
 * THIS FILE STATED THE OPPOSITE UNTIL THEN, AND HALF OF WHAT IT STATED HAD BEEN STALE SINCE
 * 2026-12-01. It read *"every surviving `+= (float)` accumulation sits inside two handlers that
 * carry MySQL-only date functions, so the suite answers HTTP 500 on both and no Feature test can
 * drive them"*. The `GAP-221` dialect rewrite removed all 43 of those constructs that day and
 * INVERTED the case below which asserted it -- but not this docblock, so the prose went on
 * describing a suite-blind surface that `ChartReportsSuiteReachabilityTest` had been driving for a
 * fortnight. A docblock is not a ratchet; only the cases are.
 *
 * `tests/Support/Security/bin/verify-p0502-inline-chart-money-on-mysql.php` measures what the two
 * handlers compute on a real MariaDB, and remains the value-preserving baseline the relocation was
 * measured against.
 *
 * WHAT THIS FILE NOW GUARDS, AND WHY THE SECOND HALF IS THE LOAD-BEARING ONE.
 *
 *   * NO HANDLER IN THE FILE ACCUMULATES MONEY INLINE -- the clause itself, over every body rather
 *     than a named list, because a list is short by whichever handler is added next.
 *   * THE FOUR FIGURES ARE STILL COMPUTED, AND BY THE ACCUMULATOR. An absence census is satisfied
 *     by code that computes NOTHING: deleting the four money figures outright would make the first
 *     case greener than moving them did. So the second case counts the accumulator's call sites per
 *     arm, which is this repository's rule of enumerating the SAFE set rather than hunting the
 *     dangerous spelling.
 *
 * It is engine-independent (it reads source, not SQL), so it costs the suite nothing.
 *
 * IT ALSO OWNS THE FIGURE. CLAUDE.md records eleven docblocks that carried a stale model-caching
 * number with nothing asserting them; the P05-02 row quotes this count, so the last case here
 * measures the row against the code rather than letting the two drift. The script computes its own
 * count and hardcodes none, so there are exactly two places the number appears and this test reads
 * both.
 *
 * COMMENTS ARE STRIPPED BY PHP'S OWN TOKENIZER. This controller's comments discuss `MONTH(`,
 * `+= (float)` and `payment_status` at length — including the paragraphs explaining this very
 * census — and CLAUDE.md §3 records eight occasions where a census was satisfied or broken by prose
 * about the thing it measures.
 */
final class InlineMoneyAccumulationCensusTest extends TestCase
{
    use StripsSourceComments;

    private const CONTROLLER = 'app/Http/Controllers/ReportController.php';

    private const DOC = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';

    /** The two handlers that hold them all, and that the MySQL script drives. */
    private const SUBJECTS = ['order_reports_chart', 'order_reports_chart_data'];

    /** The two CLAUDE.md names as suite-reachable; they must stay free of both. */
    private const SUITE_REACHABLE = ['order_category_reports', 'order_brand_reports'];

    /**
     * **THIS WAS A LIST OF DANGEROUS SPELLINGS AND IT WAS SHORT BY SIX.** `F5` of the independent
     * review, 2026-12-01.
     *
     * It read `['MONTH(', 'YEAR(', 'DATE_FORMAT(', 'DAYNAME(', 'SUBSTRING_INDEX(']`, and this
     * class's own docblock claimed the safe set had been inverted -- but that inversion was on the
     * **handler** axis ("all of them"), not on the **construct** axis. `DATEDIFF(` was absent, and
     * it is NOT hypothetical: `tests/Support/Security/bin/verify-report-chart-bodies-on-mysql.php`
     * counts `DATEDIFF(` among the constructs it measured in these very handlers. `WEEK(`,
     * `QUARTER(`, `DAYOFWEEK(`, `STR_TO_DATE(` and `GROUP_CONCAT(` were absent too. A reintroduced
     * `DATEDIFF(` would have answered HTTP 500 under SQLite and left this census GREEN -- silently
     * undoing `GAP-221`, which is the thing this census was built to protect.
     *
     * SO THE CONSTRUCT AXIS IS NOW INVERTED AS WELL. `mysqlOnlyConstructsIn()` reads the SQL STRING
     * LITERALS out of a method body and flags every `UPPERCASE(` call that is not in this
     * SQLite-safe list. An unthought-of spelling is therefore caught BY DEFAULT, which is CLAUDE.md's
     * rule: *"when a census hunts for something dangerous, enumerate the safe set instead."*
     *
     * Only string literals are read, so a PHP identifier or class constant in the body cannot
     * false-positive. SQLite's own function set, plus the SQL keywords that are followed by `(`.
     */
    private const SQLITE_SAFE = [
        // aggregates
        'COUNT', 'SUM', 'AVG', 'MIN', 'MAX', 'TOTAL',
        /* `GROUP_CONCAT` IS DELIBERATELY NOT HERE, although SQLite does have `group_concat()`.
           MySQL's form takes `ORDER BY ... SEPARATOR ...` inside the parentheses and SQLite's does
           not, so the function name is portable and the construct is not. Flagging it asks a human
           which form was written, which is the right answer for a name that is safe in one dialect
           and a 500 in the other. */
        // scalar functions SQLite has
        'ABS', 'ROUND', 'COALESCE', 'IFNULL', 'NULLIF', 'LENGTH', 'LOWER', 'UPPER', 'TRIM',
        'LTRIM', 'RTRIM', 'REPLACE', 'SUBSTR', 'INSTR', 'CAST', 'IIF', 'HEX', 'RANDOM',
        // date handling SQLite does have
        'DATE', 'TIME', 'DATETIME', 'JULIANDAY', 'STRFTIME', 'UNIXEPOCH',
        // SQL keywords that appear as `KEYWORD(`
        'IN', 'VALUES', 'ON', 'AND', 'OR', 'NOT', 'EXISTS', 'CASE', 'WHEN', 'THEN', 'ELSE', 'END',
        'DISTINCT', 'AS', 'BY', 'ORDER', 'GROUP', 'SELECT', 'FROM', 'WHERE', 'OVER', 'PARTITION',
    ];

    /**
     * Every `UPPERCASE(` call inside this body's SQL string literals that SQLite does not have.
     *
     * @return list<string>
     */
    private function mysqlOnlyConstructsIn(string $body): array
    {
        $found = [];

        /* String literals only. A PHP identifier cannot reach this, so `DB::raw` and class
           constants are out of scope by construction rather than by exemption. */
        preg_match_all('/\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)"/', $body, $literals, PREG_SET_ORDER);

        foreach ($literals as $literal) {
            $text = $literal[2] ?? '';
            if ($text === '') { $text = $literal[1] ?? ''; }
            if ($text === '') { continue; }

            preg_match_all('/\b([A-Z][A-Z0-9_]{1,})\s*\(/', $text, $calls);

            foreach ($calls[1] as $call) {
                if (! in_array($call, self::SQLITE_SAFE, true)) {
                    $found[] = $call . '(';
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Every method body of the comment-stripped controller, brace-matched.
     *
     * @return array<string, string>
     */
    private function methodBodies(): array
    {
        $code = $this->sourceWithoutComments(base_path(self::CONTROLLER));

        preg_match_all(
            '/\n\s*(?:public|private|protected)\s+(?:static\s+)?function\s+(\w+)/',
            $code,
            $found,
            PREG_OFFSET_CAPTURE
        );

        $bodies = [];

        foreach ($found[1] as $index => [$name, $_offset]) {
            $open = strpos($code, '{', $found[0][$index][1]);

            if ($open === false) {
                continue;
            }

            $depth = 0;

            for ($position = $open, $length = strlen($code); $position < $length; $position++) {
                if ($code[$position] === '{') {
                    $depth++;
                } elseif ($code[$position] === '}') {
                    $depth--;

                    if ($depth === 0) {
                        $bodies[$name] = substr($code, $open, $position - $open + 1);
                        break;
                    }
                }
            }
        }

        return $bodies;
    }

    /** @return array<string, int> method => how many `+= (float)` it holds */
    private function accumulations(): array
    {
        $counts = [];

        foreach ($this->methodBodies() as $name => $body) {
            $found = preg_match_all('/\+=\s*\(float\)/', $body);

            if ($found > 0) {
                $counts[$name] = $found;
            }
        }

        return $counts;
    }

    public function test_the_premise_that_the_census_read_the_controller_at_all(): void
    {
        $bodies = $this->methodBodies();

        $this->assertGreaterThan(20, count($bodies),
            'the brace matcher found almost no methods, so every count below is meaningless.');

        foreach (array_merge(self::SUBJECTS, self::SUITE_REACHABLE) as $name) {
            $this->assertArrayHasKey($name, $bodies, sprintf(
                'ReportController::%s was not found. It has been renamed or removed, and both the '
                . 'P05-02 row and verify-p0502-inline-chart-money-on-mysql.php name it.', $name
            ));
        }
    }

    public function test_no_handler_outside_the_two_chart_handlers_accumulates_money_inline(): void
    {
        $elsewhere = array_diff_key($this->accumulations(), array_flip(self::SUBJECTS));

        $this->assertSame([], $elsewhere, sprintf(
            'ReportController now computes money inline OUTSIDE the two chart handlers: %s. '
            . 'Those two were the last sites in the file and their arithmetic moved onto '
            . 'App\\Support\\Reports\\OrderChartMoneySeries; a new site anywhere else is P05-02(1) '
            . 'reopening on a surface no evidence covers. Accumulate through that class, which '
            . 'already carries the currency decision and the coupon basis — do not start a third '
            . 'copy of the arithmetic, and do not relax this census.',
            json_encode($elsewhere)
        ));
    }

    /**
     * NEITHER CHART HANDLER ACCUMULATES MONEY INLINE ANY MORE, AND BOTH STAY SUITE-REACHABLE.
     *
     * THIS CASE HAS NOW BEEN INVERTED TWICE, AND BOTH INVERSIONS WERE ITS OWN INSTRUCTIONS BEING
     * CARRIED OUT RATHER THAN EDITS TO GET GREEN.
     *
     * FIRST, on 2026-12-01: it read `..._and_cannot_be_reached_by_the_suite` and required each
     * handler to contain at least one MySQL-only construct, with the failure message *"so it may
     * now be reachable by the suite — which would mean its money figures can carry ordinary Feature
     * evidence instead of a standalone script. Measure it and move the evidence."* The `GAP-221`
     * dialect rewrite removed all 43 `MONTH()`/`YEAR()` projections, the month is read by
     * `ReportController::monthOf()`, and the evidence moved to `ChartReportsSuiteReachabilityTest`.
     *
     * SECOND, on 2026-12-16: it required each handler to HOLD its accumulations, and said in terms
     * *"If the figures were moved to the metric layer, that is P05-02(1) closing — update the row,
     * this census and the MySQL script in one change rather than leaving a census asserting the old
     * shape."* They moved, onto `App\Support\Reports\OrderChartMoneySeries`, so the census asserts
     * the new fact: **zero** inline accumulations, measured over every body in the file, which is
     * strictly stronger than the per-handler claim it replaces.
     *
     * THE SUITE-REACHABILITY HALF IS UNCHANGED and is still the half that fails on a regression: a
     * dialect-only construct coming back would make `ChartReportsSuiteReachabilityTest` and
     * `OrderChartMoneyCharacterisationTest` answer HTTP 500 instead of a figure.
     *
     * READ THIS CASE WITH THE ONE BELOW IT. On its own, "zero accumulations" is also what deleting
     * the four money figures would produce.
     */
    public function test_neither_chart_handler_accumulates_money_inline_and_both_stay_suite_reachable(): void
    {
        $counts = $this->accumulations();
        $bodies = $this->methodBodies();

        $this->assertSame([], $counts, sprintf(
            'ReportController computes money inline again, in %s. P05-02(1) was closed on '
            . '2026-12-16 by moving the last thirty `+= (float)` statements onto '
            . 'App\\Support\\Reports\\OrderChartMoneySeries, with every figure pinned to the cent by '
            . 'tests/Feature/Reports/OrderChartMoneyCharacterisationTest. Accumulate through that '
            . 'class instead; if a new figure genuinely needs arithmetic the class does not have, '
            . 'add it THERE and extend the characterisation test, rather than reopening the clause '
            . 'in a controller.',
            json_encode($counts)
        ));

        foreach (self::SUBJECTS as $name) {
            $this->assertSame([], $this->mysqlOnlyConstructsIn($bodies[$name]), sprintf(
                'ReportController::%s uses a construct SQLite does not have again, so it has '
                . 'stopped being reachable by the suite and `ChartReportsSuiteReachabilityTest` is '
                . 'now answering HTTP 500 rather than a figure. Removing that dependency was '
                . 'GAP-221\'s "change that removes the blindness permanently"; putting it back '
                . 'undoes it. If the construct named IS available in SQLite, add it to '
                . 'SQLITE_SAFE -- after checking, not to get green.',
                $name
            ));
        }
    }

    /**
     * THE FOUR MONEY FIGURES ARE STILL COMPUTED, AND THE ACCUMULATOR IS WHERE.
     * =============================================================================================
     *
     * THIS IS THE CASE THAT MAKES THE ONE ABOVE MEAN SOMETHING. "No `+= (float)` in this file" is a
     * statement about an ABSENCE, and the cheapest way to satisfy it is to stop computing the money
     * at all: delete the four figures and the census above goes green, the screens print `0.00`, and
     * nothing in this file objects. CLAUDE.md's rule for a census hunting a dangerous spelling is to
     * enumerate the SAFE set instead, so this counts the safe shape per arm.
     *
     * FIVE PERIOD ARMS APIECE, AND THE COUNTS ARE PER ARM RATHER THAN "AT LEAST ONE". An arm that
     * silently stopped reading the accumulator would answer zeroes on one screen for one period --
     * the kind of defect a status assertion photographs as a working page, and the reason
     * `OrderReportChartsCoverOneOrderSetTest` and the characterisation test drive every arm.
     *
     * `summingOrders` FOUR TIMES AND `summingBuckets` ONCE, in each handler, is not decoration: the
     * `seven-day` arm totals each date and then adds the dates up, and the other four keep one
     * running total over every order. Floating-point addition is not associative, so those are two
     * different numbers -- `OrderChartMoneySeries`' docblock carries the measurement. If a later
     * change collapses the two constructors, this count moves and says so.
     *
     * COMMENTS ARE STRIPPED, which matters here more than anywhere else in this file: the handlers'
     * own prose names `OrderChartMoneySeries` and `summingBuckets()` while explaining them, and a
     * raw `substr_count` over the unstripped bodies reads 10 where the code has 5 -- measured, on
     * this very change.
     */
    public function test_the_four_money_figures_are_computed_by_the_accumulator_in_every_arm(): void
    {
        $bodies = $this->methodBodies();

        /* figure => how many times each handler must read it: one per period arm for a total, and
           one per series loop for a bucket (the custom-range arm has two, for its empty case). */
        $expected = [
            'OrderChartMoneySeries::' => 5,
            'OrderChartMoneySeries::summingOrders(' => 4,
            'OrderChartMoneySeries::summingBuckets(' => 1,
            '$money->accumulate(' => 5,
            '$money->totalGross()' => 5,
            '$money->totalNet()' => 5,
            '$money->totalCoupon()' => 5,
            '$money->totalShipping()' => 5,
            '$money->gross(' => 6,
            '$money->net(' => 6,
            '$money->coupon(' => 6,
            '$money->shipping(' => 6,
            '$money->averageGross(' => 6,
            '$money->averageNet(' => 6,
        ];

        foreach (self::SUBJECTS as $name) {
            foreach ($expected as $call => $times) {
                $this->assertSame($times, substr_count($bodies[$name], $call), sprintf(
                    'ReportController::%s reads `%s` a different number of times than the five '
                    . 'period arms need. Either an arm has stopped getting its money from '
                    . 'OrderChartMoneySeries — which is a screen answering 0.00 for one period, not '
                    . 'a compile error — or an arm was added or removed. Drive every arm with '
                    . 'OrderChartMoneyCharacterisationTest and update this count deliberately; do '
                    . 'not loosen it to "at least one", which is what let a whole arm go unmeasured '
                    . 'before.',
                    $name, $call
                ));
            }
        }
    }

    /**
     * NO HANDLER IN THE CONTROLLER CARRIES A MySQL-ONLY CONSTRUCT ANY MORE.
     *
     * The whole file, not the four handlers two other cases name. CLAUDE.md §3 records this
     * controller as the canonical suite-blind surface — *"MOST of `ReportController` cannot run
     * under the suite"* — and as of 2026-12-01 none of it is: `top_product`'s `SUBSTRING_INDEX`
     * cross join went in the `ANA-002` top-sales rewrite, `order_product_reports`' two constructs
     * went with its own re-point, and the last 43 went with the chart handlers.
     *
     * ASSERTED OVER EVERY BODY RATHER THAN A NAMED LIST, because a list of handlers to check is
     * short by whichever one is added next, and CLAUDE.md's rule for a census hunting something
     * dangerous is to enumerate the SAFE set instead. Here the safe set is "all of them".
     */
    public function test_no_handler_in_the_controller_carries_a_mysql_only_construct(): void
    {
        $offenders = [];

        foreach ($this->methodBodies() as $name => $body) {
            foreach ($this->mysqlOnlyConstructsIn($body) as $construct) {
                $offenders[] = $name.' uses '.$construct;
            }
        }

        $this->assertSame([], $offenders, sprintf(
            "ReportController has become unreachable by the suite again, in %d place(s): %s\n"
            . 'A MySQL-only construct here means that handler answers HTTP 500 on SQLite, which is '
            . 'how CLAUDE.md records 3,660 lines with an 18-site date-boundary bug surviving 9,112 '
            . 'tests. Read the month in PHP (ReportController::monthOf()) or the date part off the '
            . 'column, and prove the figures unchanged on MariaDB with '
            . 'verify-report-chart-dialect-equivalence-on-mysql.php before trusting the rewrite.',
            count($offenders), json_encode($offenders)
        ));
    }

    /**
     * THE TWO CLAUDE.md NAMES AS SUITE-REACHABLE REALLY ARE FREE OF BOTH, and this direction matters
     * because the P05-02 row cites it: the single raw grep hit for an accumulation in that range is
     * a COMMENT about the formula, which is the census-reads-comments trap in its own right.
     */
    public function test_the_two_suite_reachable_handlers_hold_neither_an_accumulation_nor_a_mysql_only_construct(): void
    {
        $counts = $this->accumulations();
        $bodies = $this->methodBodies();

        foreach (self::SUITE_REACHABLE as $name) {
            $this->assertArrayNotHasKey($name, $counts, sprintf(
                'ReportController::%s now accumulates money inline. It IS reachable by the suite, so '
                . 'that figure can and must be covered by a Feature test rather than by a script.',
                $name
            ));

            $this->assertSame([], $this->mysqlOnlyConstructsIn($bodies[$name]), sprintf(
                'ReportController::%s now uses a construct SQLite does not have, so it has stopped '
                . 'being suite-reachable — the property CLAUDE.md §1 records for exactly these two '
                . 'handlers.', $name
            ));
        }
    }

    /**
     * **THE DETECTOR CAN FAIL.** Without this, every `assertSame([], ...)` above is a free pass if
     * the literal-matching regex ever stops matching, and CLAUDE.md records a census whose first
     * run *"printed a perfect score and meant nothing"*.
     *
     * Each fixture is a string literal as it would appear in a `selectRaw`, so the detector is
     * driven on exactly the shape it reads in the controller. The six names `F5` found missing are
     * all here, so the gap that review found cannot reopen silently.
     */
    public function test_the_construct_detector_catches_every_name_f5_found_missing_and_passes_the_safe_ones(): void
    {
        $mustCatch = [
            'DATEDIFF' => '$q->selectRaw("DATEDIFF(NOW(), order_date) as age");',
            'MONTH' => '$q->selectRaw(\'MONTH(order_date) as month\');',
            'YEAR' => '$q->selectRaw(\'YEAR(order_date) as y\');',
            'DATE_FORMAT' => '$q->selectRaw("DATE_FORMAT(order_date, \'%Y\') as y");',
            'DAYNAME' => '$q->selectRaw(\'DAYNAME(order_date) as d\');',
            'SUBSTRING_INDEX' => '$q->selectRaw(\'SUBSTRING_INDEX(x, ",", 1) as f\');',
            'WEEK' => '$q->selectRaw(\'WEEK(order_date) as w\');',
            'QUARTER' => '$q->selectRaw(\'QUARTER(order_date) as q\');',
            'DAYOFWEEK' => '$q->selectRaw(\'DAYOFWEEK(order_date) as d\');',
            'STR_TO_DATE' => '$q->selectRaw(\'STR_TO_DATE(x, "%Y") as d\');',
            'GROUP_CONCAT' => '$q->selectRaw(\'GROUP_CONCAT(name SEPARATOR ",") as n\');',
        ];

        foreach ($mustCatch as $name => $body) {
            $this->assertContains($name . '(', $this->mysqlOnlyConstructsIn($body), sprintf(
                'the detector did not flag %s(, so a handler could reintroduce it and leave this '
                . 'census green while answering HTTP 500 under the suite. That is exactly the hole '
                . 'the F5 review found in the spelling list this replaced.',
                $name
            ));
        }

        $mustPass = [
            '$q->selectRaw(\'COUNT(id) as c, SUM(final_price) as t\');',
            '$q->selectRaw(\'DATE(order_date) as d\');',
            '$q->selectRaw(\'COALESCE(ROUND(AVG(final_price), 2), 0) as a\');',
            '$q->whereRaw(\'LOWER(TRIM(name)) = ?\', [$n]);',
            // A PHP identifier must not false-positive: only string literals are read.
            '$total += (float) $row->final_price; DB::raw($x); self::MAX_ROWS;',
        ];

        foreach ($mustPass as $body) {
            $this->assertSame([], $this->mysqlOnlyConstructsIn($body), sprintf(
                'the detector flagged a SQLite-safe body, so it would fail the suite for correct '
                . 'code: %s',
                $body
            ));
        }
    }

    /**
     * THE FIGURE THE P05-02 ROW QUOTES IS MEASURED AGAINST THE CODE.
     *
     * A duplicated number is only safe if something checks it. The row states how many inline
     * accumulations the file holds; this reads the row's own section and refuses a disagreement in
     * either direction — **including the disagreement that matters now, which is the row still
     * claiming a residual after the residual reached zero.**
     *
     * THE `assertGreaterThan(0, $total, 'premise: there are accumulations to count.')` THAT STOOD
     * HERE IS GONE, and that is a measurement changing rather than a guard being relaxed: zero IS
     * the measurement as of 2026-12-16. What it really guarded — "the matcher broke and this census
     * is reading nothing" — is now guarded twice over and better, by
     * `::test_the_premise_that_the_census_read_the_controller_at_all` (which needs more than twenty
     * bodies and all four named handlers) and by
     * `::test_the_four_money_figures_are_computed_by_the_accumulator_in_every_arm` (whose fourteen
     * per-handler counts all collapse to 0 if `methodBodies()` stops working).
     */
    public function test_the_traceability_row_states_the_number_this_census_measures(): void
    {
        $total = array_sum($this->accumulations());

        $document = (string) file_get_contents(base_path(self::DOC));
        $start = strpos($document, '### `P05-02`');

        $this->assertNotFalse($start, 'the P05-02 row is no longer in the traceability matrix.');

        $end = strpos($document, "\n### ", $start + 1);
        $section = substr($document, $start, $end === false ? null : $end - $start);

        /*
         * ANCHORED ON THE ROW'S *CURRENT* CLAIM, not on any number near the word "accumulation",
         * and a mutation is why. This row deliberately PRESERVES its own refuted history -- it
         * records a measurement of 55 accumulations and its own correction to 32 -- so a census
         * demanding that every number beside "accumulation" equal the measured count would fail on
         * the history, and one demanding that the count merely appear SOMEWHERE in the section
         * survived the mutation that changed it in one place (measured: the second sentence still
         * said 32). The live claim therefore has a spelling of its own -- `**N** inline
         * `+= (float)` accumulations` -- which no historical sentence uses, and this asserts that
         * it occurs exactly once and agrees with the code.
         */
        preg_match_all('/\*\*(\d+)\*\* inline `\+= \(float\)` accumulations/', $section, $claims);

        $this->assertCount(1, $claims[1], sprintf(
            'the P05-02 row states its live accumulation figure %d times, not once. The phrase '
            . '"**N** inline `+= (float)` accumulations" is the row\'s current claim and is the one '
            . 'this census owns; a second copy is a figure nothing checks, and none means the row '
            . 'no longer states what the code does.',
            count($claims[1])
        ));

        $this->assertSame($total, (int) $claims[1][0], sprintf(
            'ReportController holds %d inline `+= (float)` accumulations and the P05-02 row says '
            . '%s. The row and the code have drifted — the failure CLAUDE.md records for eleven '
            . 'stale docblocks that nothing asserted. Update the row, and the sentence naming which '
            . 'handlers they sit in, in the same change.',
            $total,
            $claims[1][0]
        ));
    }
}
