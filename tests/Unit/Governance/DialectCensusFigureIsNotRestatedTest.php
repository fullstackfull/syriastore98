<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\TestCase;

/**
 * CLAUDE.md: THE REPORT-DIALECT FIGURES ARE **HISTORICAL** — "do not quote them as current".
 * =================================================================================================
 *
 * `ReportController` once held MySQL-only date constructs in `selectRaw` that SQLite does not
 * implement, so the handlers using them answered HTTP 500 in a Feature test and the suite was blind
 * to 3,660 lines. **They were removed on 2026-12-01**: CLAUDE.md §1 records `MONTH(`, `YEAR(`,
 * `DATE_FORMAT(` and `DAYNAME(` at ZERO in that file once comments are stripped, and
 * `ChartReportsSuiteReachabilityTest` drives all three chart handlers on SQLite.
 *
 * NOTHING ASSERTED THE ABSENCE, AND ON 2026-12-13 TWO `app/` FILES WERE STILL QUOTING THE RETIRED
 * FIGURES AS A STANDING FACT -- in the most load-bearing position a stale figure can occupy: the
 * paragraph explaining WHY a surface was built outside that controller, which a reader deciding
 * where to put the next report handler acts on. `MerchantAnalyticsController` said the class
 * *"cannot run under the Feature suite for MOST of its handlers"* and gave the counts;
 * `SupportAccessGapReport` cited them while arguing for decoding JSON in PHP. Both arguments
 * survive on their other grounds, which is why the remedy was to re-ground them rather than delete
 * them -- but the dialect premise is dead and a reader believing it would conclude a handler is
 * untestable when a Feature test now reaches it. Exactly the shape CLAUDE.md §4 names: **a
 * duplicated figure is only safe if something checks it.**
 *
 * SCOPED TO `app/`, DELIBERATELY, AND THE REASON IS THE OPPOSITE OF LAZINESS. Measured across the
 * whole tree: the retired counts appear in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`,
 * `MASTER-PLAN-GAP-REGISTER.md`, a dated measurement document, a dated lane report and a phase
 * final report. Those are RECORDS OF A MEASUREMENT ON A DATE and deleting them would destroy the
 * history that explains why the hazard class exists -- `PHASE-05-MKT-ANA-MEASUREMENT-2026-11-17.md`
 * saying "36 MONTH(" is a true statement about 2026-11-17. A docblock in `app/` has no date and is
 * read as present tense, so that is where the claim misleads and that is what this ratchet holds.
 *
 * THE CENSUS READS ONLY COMMENTS, which inverts this project's usual rule for the same reason
 * `CachableFigureIsNotRestatedTest` does: a restated figure can only live in a comment, and the
 * function names themselves are legitimate in code. The tokenizer keeps everything else out.
 *
 * AND IT IS A COUNT BOUND TO THE CONSTRUCT, not a count near the subject. A bare digit in a window
 * around the word `ReportController` would flag every line citation in every docblock that mentions
 * it; the retired spellings have in common that a number sits immediately before a named SQL date
 * function or before the phrase that generalises them.
 */
class DialectCensusFigureIsNotRestatedTest extends TestCase
{
    /**
     * A COUNT IMMEDIATELY BEFORE THE THING IT COUNTS.
     *
     * Backticks and the opening parenthesis are both optional because the real restatements spelled
     * it four ways between them -- ``37 `MONTH(` ``, `36 MONTH(`, `10 YEAR(` and
     * `21 MySQL-only constructs`.
     *
     * @var list<string>
     */
    private const COUNT_SHAPES = [
        '/\b\d{1,3}\s*`?(MONTH|YEAR|DATE_FORMAT|DAYNAME)\s*\(/i',
        '/\b\d{1,3}\s+MySQL-only\s+construct/i',
        '/\b\d{1,3}\s+(?:raw\s+)?`?selectRaw/i',
    ];

    /** @return array<string, list<string>> every comment in `app/`, keyed by file */
    private function commentsUnderApp(): array
    {
        $root = dirname(__DIR__, 3).'/app';
        $found = [];

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $comments = [];

            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                    $comments[] = $token[1];
                }
            }

            if ($comments !== []) {
                $found[str_replace($root.'/', 'app/', $file->getPathname())] = $comments;
            }
        }

        return $found;
    }

    /** @return list<string> every restatement in one comment, in the order found */
    private function restatementsIn(string $comment): array
    {
        $hits = [];

        foreach (self::COUNT_SHAPES as $shape) {
            if (preg_match_all($shape, $comment, $m) > 0) {
                foreach ($m[0] as $hit) {
                    $hits[] = trim($hit);
                }
            }
        }

        return $hits;
    }

    /** THE PREMISE, both halves: the walk reaches `app/` and the pattern really discriminates. */
    public function test_premise_the_census_reads_app_and_its_pattern_discriminates(): void
    {
        $this->assertGreaterThan(300, count($this->commentsUnderApp()), 'The walk over app/ is broken.');

        /* The two real restatements this ratchet was written for, verbatim from the files it
           corrected, so a revert cannot pass. */
        $this->assertNotSame([], $this->restatementsIn(
            ' * **cannot run under the Feature suite for MOST of its handlers**: 37 `MONTH(` and 10 `YEAR(` in `selectRaw`'
        ), 'The detector must catch the sentence it was written for.');

        $this->assertNotSame([], $this->restatementsIn(
            ' * unrunnable - CLAUDE.md records 37 `MONTH(`/10 `YEAR(` calls making most of `ReportController`'
        ), 'The second restatement spelled it with a slash and no space; the detector must not care.');

        $this->assertNotSame([], $this->restatementsIn(
            ' * `order_brand_reports` holds 21 MySQL-only constructs and cannot be driven.'
        ), 'The generalising phrase is the same claim without a function name.');

        /* THE REPLACEMENT WORDING MUST PASS, or this ratchet forbids its own remedy. */
        $this->assertSame([], $this->restatementsIn(
            ' * Those constructs are GONE as of 2026-12-01; CLAUDE.md s1 owns the figures and marks'
            .' them historical, so do not quote them from here.'
        ), 'The corrected wording must be allowed.');

        /* A LINE CITATION IS NOT A CONSTRUCT COUNT, which is how a wider pattern would have gone
           wrong -- every docblock in `app/` carries numbers. */
        foreach ([
            ' * `ReportController::order_reports_chart()` renders the tile at its line 1566.',
            ' * 40 inline `+= (float)` accumulations across two handlers (InlineMoneyAccumulationCensusTest).',
            ' * narrowed uniformly across 15 sites, of which 3 were dead code.',
        ] as $notThisCensus) {
            $this->assertSame([], $this->restatementsIn($notThisCensus),
                'Not this census; it must stay out of scope: '.trim($notThisCensus));
        }
    }

    /** THE RATCHET. */
    public function test_no_comment_in_app_restates_the_retired_dialect_figures(): void
    {
        $offences = [];

        foreach ($this->commentsUnderApp() as $file => $comments) {
            foreach ($comments as $comment) {
                foreach ($this->restatementsIn($comment) as $hit) {
                    $offences[] = $file.' -- '.$hit;
                }
            }
        }

        $this->assertSame([], $offences, implode("\n", array_merge(
            ['A comment in `app/` quotes the retired report-dialect census as a current fact.'],
            ['CLAUDE.md s1 marks those figures HISTORICAL: the constructs were removed on 2026-12-01'],
            ['and `ChartReportsSuiteReachabilityTest` drives the handlers on SQLite. Re-ground the'],
            ['argument on what is still true instead of restating a count:'],
            $offences
        )));
    }
}
