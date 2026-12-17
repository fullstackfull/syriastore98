<?php

namespace Tests\Unit\Ci;

use PHPUnit\Framework\TestCase;

/**
 * THE ROSTER MUST NOT PRINT `PASS` FOR A HARNESS THAT STOPPED BEFORE IT FINISHED.
 * =================================================================================================
 *
 * `run-mysql-verifications.sh` cannot trust a harness's exit status -- every one of those scripts
 * calls `$kernel->bootstrap()`, which installs a `set_exception_handler`, so an uncaught throwable
 * is RENDERED and the process ends at status 0 with every assertion after the crash never run.
 * `GAP-1439` is the measured instance: a harness died at check 6 of 13 and CI printed `PASS`.
 *
 * THE FIX FOR THAT WAS A RENDERED-THROWABLE SCAN, AND IT LEAVES A HOLE THE RUNNER DECLARED:
 * a script that stops WITHOUT the renderer -- an explicit `exit`, a `die()`, a fatal before the
 * handler is installed -- still reads as PASS. Both the runner's own comment and
 * `MysqlRosterThrowableDetectionTest`'s docblock said the structural answer, requiring a summary,
 * *"is genuinely unavailable: the roster's scripts share no output format"*.
 *
 * -------------------------------------------------------------------------------------------------
 * THAT CONCLUSION WAS TOO STRONG, AND THE MEASUREMENT IS WHY THIS FILE EXISTS (2026-12-17)
 * -------------------------------------------------------------------------------------------------
 *
 * The PREMISE is true: the roster's harnesses do not share one output format. Censused over source
 * with comments stripped, 78 print `N checks, M failures`, 38 mention checks in other wording, 4
 * print an ALL-PASS banner and 13 print no summary at all. But the CONCLUSION does not follow,
 * because the question a runner needs answered is not "do they share a format" -- it is "did THIS
 * harness print ITS OWN ending". Keyed that way the criterion is per-harness and self-maintaining:
 *
 *     a harness whose source declares a `$checks` counter must print that counter.
 *
 * Measured against the 131 per-harness logs of a full all-PASS roster run (133 on disk, 2 exempt as
 * needing a production restore): **108 harnesses declare the counter and 108 of their logs carry a
 * recognised summary -- zero false failures.** And the detection is real rather than nominal: cut
 * each of those 108 logs short and the criterion catches the truncation 108/108 at 25% and at 50%,
 * 104/108 at 75%, 95/108 at 90%. The `GAP-1439` crash died around 46% of its log.
 *
 * WHY THE WIDE `[0-9]+ checks?` PATTERN IS SAFE HERE, which was measured and not assumed: a pattern
 * that wide could be satisfied by a harness ANNOUNCING its check count before doing the work, which
 * would make the criterion vacuous. Zero of the 131 logs match anywhere in their first third.
 *
 * AND THE RISK DIRECTION IS THE SAFE ONE, which is the whole reason this criterion can be added
 * where the `[FAIL]` grep could not be widened. The runner's own comment refused to broaden that
 * grep because forty-three scripts write to these logs and a wider FAILURE pattern could fail a
 * passing script for a word in its prose. This criterion requires a POSITIVE marker, so prose can
 * only satisfy it falsely -- a false PASS, which is the state the runner is already in -- and can
 * never fail a passing harness. It is a strengthening of a weak point, not a proof of completion.
 *
 * THE STRUCTURAL ANSWER IS STILL A SHARED TERMINATOR, and the four shapes below are a recogniser of
 * the roster AS IT STANDS -- three of them were found only by running the first draft against all
 * 108 logs, which is this project's standing lesson about enumerating shapes arriving once more
 * (`24 checks about the INSTRUMENT, 0 failed`, `PASS 13/13`, `ALL CHECKS PASSED -- 31 checks`).
 * A harness whose shape is not recognised fails LOUDLY and the message names both remedies.
 *
 * THE PATTERNS AND THE EXEMPTIONS ARE READ OUT OF THE SHELL SCRIPT, NOT COPIED HERE. A second copy
 * of a detector would pass while the shipped runner was blind -- the hazard this repository records
 * more often than any other.
 */
final class MysqlRosterCompletionDetectionTest extends TestCase
{
    private const RUNNER = 'tests/Support/Security/bin/run-mysql-verifications.sh';

    private const BIN = 'tests/Support/Security/bin';

    /** The real endings observed in a full all-PASS roster run, one per recognised shape. */
    private const REAL_SUMMARY_LINES = [
        'N checks, M failures' => '13 checks, 0 failures',
        'N checks, M failed' => '18 checks, 0 failed',
        'N checks, M failure(s)' => '6 checks, 0 failure(s)',
        'prose between the counts' => '24 checks about the INSTRUMENT, 0 failed',
        'two-column form' => 'checks: 12   failures: 0',
        'ratio form' => 'PASS 13/13',
        'banner form' => 'ALL CHECKS PASSED -- 31 checks',
    ];

    /** Output from a run that stopped partway: no harness ending anywhere in it. */
    private const TRUNCATED = <<<'LOG'
    -- schema --
      ok    the orders table was created
      ok    cost_price is present
    -- the query --
    LOG;

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * The entries of a named bash array in the runner, however it is written.
     *
     * TOLERANT OF BOTH FORMS ON PURPOSE. The first draft of this test keyed on the multi-line shape
     * and an empty array written inline (`=()`) made it capture everything up to some LATER
     * line-start `)`, so it reported `)` itself as an exempted harness -- a recogniser keyed on one
     * spelling of valid bash, which is the hazard this file's docblock is about, reproduced in this
     * file's own extractor. Returns the raw lines, comments included, so a caller can assert on the
     * reason as well as the name.
     *
     * @return list<string>
     */
    private static function arrayLines(string $name): array
    {
        $lines = explode("\n", self::runner());
        $out = [];
        $inside = false;

        foreach ($lines as $line) {
            if (! $inside) {
                if (preg_match('/^declare\s+-a\s+'.preg_quote($name, '/').'=\((.*)$/', $line, $m) !== 1) {
                    continue;
                }

                /* `=()` on one line: declared and empty, with nothing to collect. */
                if (preg_match('/^\s*\)\s*(#.*)?$/', $m[1]) === 1) {
                    return [];
                }

                $inside = true;
                $rest = trim($m[1]);

                if ($rest !== '') {
                    $out[] = $rest;
                }

                continue;
            }

            if (preg_match('/^\s*\)/', $line) === 1) {
                return $out;
            }

            if (trim($line) !== '') {
                $out[] = $line;
            }
        }

        if ($inside) {
            self::fail('The '.$name.' array in '.self::RUNNER.' is never closed.');
        }

        self::fail(
            'The runner declares no '.$name.' array. The completion criterion needs it: the markers '
            .'to recognise a harness ending, and a named escape hatch with a reason per entry so a '
            .'harness that legitimately prints no count is recorded rather than silently tolerated.'
        );
    }

    private static function runner(): string
    {
        $script = file_get_contents(self::repoRoot().'/'.self::RUNNER);

        if (! is_string($script)) {
            self::fail(self::RUNNER.' is unreadable');
        }

        return $script;
    }

    /**
     * The completion patterns, read out of the runner's own array rather than restated.
     *
     * The array is `COMPLETION_MARKERS=( ... )`, one extended-regex per line, each followed by a
     * `#` comment naming the harness whose real output it was derived from.
     */
    private static function completionPatterns(): array
    {
        $script = self::runner();

        if (preg_match('/^declare\s+-a\s+COMPLETION_MARKERS=\((.*?)^\)/ms', $script, $m) !== 1) {
            self::fail(
                'The runner declares no COMPLETION_MARKERS array, so nothing requires a harness to '
                .'print its own ending and a script that exits early still reads as PASS.'
            );
        }

        $patterns = [];

        foreach (explode("\n", $m[1]) as $line) {
            $line = trim(preg_replace('/\s+#.*$/', '', $line));

            if ($line === '') {
                continue;
            }

            $patterns[] = trim($line, "'\"");
        }

        return $patterns;
    }

    /** Runs the shipped patterns with the shipped tool, never a PHP re-implementation of them. */
    private function matchesCompletion(string $log): bool
    {
        $patternFile = tempnam(sys_get_temp_dir(), 'completionpat');
        $logFile = tempnam(sys_get_temp_dir(), 'completionlog');

        try {
            file_put_contents($patternFile, implode("\n", self::completionPatterns())."\n");
            file_put_contents($logFile, $log);

            exec(
                'grep -E -q -f '.escapeshellarg($patternFile).' '.escapeshellarg($logFile),
                $out,
                $status
            );

            return $status === 0;
        } finally {
            @unlink($patternFile);
            @unlink($logFile);
        }
    }

    public function test_the_runner_declares_a_completion_marker_for_every_observed_shape(): void
    {
        $patterns = self::completionPatterns();

        $this->assertGreaterThanOrEqual(
            4,
            count($patterns),
            'The roster run that validated this criterion needed four patterns to recognise all 108 '
            .'harnesses that count their own checks. Fewer than four means a shape was dropped, and a '
            .'dropped shape is a harness whose early exit reads as PASS. Found: '
            .implode(' | ', $patterns)
        );
    }

    public function test_every_real_harness_ending_is_recognised(): void
    {
        foreach (self::REAL_SUMMARY_LINES as $shape => $line) {
            $this->assertTrue(
                $this->matchesCompletion("some earlier output\n".$line."\n"),
                'The shipped COMPLETION_MARKERS do not recognise the '.$shape.' ending ('.$line.'). '
                .'That shape was taken from a real passing log, so a harness printing it would be '
                .'failed by the runner on a run where nothing went wrong.'
            );
        }
    }

    public function test_output_that_stopped_partway_is_not_recognised_as_complete(): void
    {
        $this->assertFalse(
            $this->matchesCompletion(self::TRUNCATED),
            'The shipped COMPLETION_MARKERS match output that holds no harness ending at all, so the '
            .'criterion is vacuous and a script that exits partway still reads as PASS -- the exact '
            .'residual this criterion exists to close.'
        );
    }

    /**
     * THE OTHER DIRECTION: an exemption must name a harness that exists.
     *
     * A phantom exemption is the failure nobody looks for -- delete a harness, leave its name in the
     * array, and the roster reports itself complete while the exemption guards nothing. The roster's
     * own completeness test records this for its production-restore array; the same holds here.
     */
    public function test_no_completion_exemption_names_a_harness_that_no_longer_exists(): void
    {
        foreach (self::arrayLines('PRINTS_NO_SUMMARY') as $line) {
            $label = trim(preg_replace('/\s*#.*$/', '', $line), " \t'\"");

            $this->assertFileExists(
                self::repoRoot().'/'.self::BIN.'/'.$label.'.php',
                'The runner exempts `'.$label.'` from the completion check, but no such harness is on '
                .'disk. A phantom exemption guards nothing and hides the next real one.'
            );
        }

        /* Reached with an EMPTY array too, and that is the point: the array must EXIST. An empty one
           is the measured state -- all 108 harnesses that count their checks print the count -- and
           is not a licence to park the next unrecognised harness in it. */
        $this->addToAssertionCount(1);
    }

    /**
     * Each exemption carries a reason, because an unexplained one is indistinguishable from a
     * harness somebody could not be bothered to fix.
     */
    public function test_every_completion_exemption_states_a_reason(): void
    {
        foreach (self::arrayLines('PRINTS_NO_SUMMARY') as $line) {
            $this->assertMatchesRegularExpression(
                '/\S\s+#\s*\S/',
                $line,
                'This completion exemption states no reason: '.trim($line)
            );
        }

        $this->addToAssertionCount(1);
    }
}
