<?php

namespace Tests\Unit\Ci;

use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * THE ROSTER'S CRASH DETECTOR MUST SEE EVERY RENDERER THIS REPOSITORY CAN PRODUCE.
 * =================================================================================================
 *
 * `run-mysql-verifications.sh` cannot trust a harness's exit status: every one of those scripts
 * calls `$kernel->bootstrap()`, which installs a `set_exception_handler`, so an uncaught throwable
 * is RENDERED and the process ends at status 0 with every assertion after the crash skipped. The
 * runner therefore also scans the log for a rendered-throwable banner -- and the banner's SHAPE
 * depends on which renderer is installed, which is a property of the MACHINE and not of the failure.
 *
 * WHY THIS TEST EXISTS, MEASURED 2026-12-17 (`GAP-1439`): the same crash read FAIL locally and PASS in CI on one
 * commit. `verify-dashboard-top-sales-scope-on-mysql` died on `Unknown column
 * 'orders.delivered_status'` at check 6 of 13. Locally, with `nunomaduro/collision` installed, the
 * render carries `Illuminate\Database\QueryException` alone on a line and the runner said FAIL.
 * In CI, Collision was absent -- it is `require-dev` -- so Laravel fell back to Symfony's
 * `Application::renderThrowable()`, whose banner is `In <file> line <n>:` above a padded message box
 * and which prints NO bare class-name line anywhere. The runner's single pattern matched nothing and
 * it printed `PASS`, certifying 5 of 13 checks with no summary line in the log.
 *
 * SO THE DETECTOR IS A DANGEROUS-SPELLINGS LIST, which this project records as always being short by
 * the spelling nobody thought of -- and the runner's own comment says so, about the previous time it
 * was short (unqualified class names, missing `Illuminate\Database\QueryException`). What CAN be
 * asserted here is this: whatever renderers are installed in the environment that runs this suite,
 * the shipped patterns recognise each of their outputs.
 *
 * THIS DOCBLOCK ALSO SAID THE STRUCTURAL FIX WAS "GENUINELY UNAVAILABLE", AND THAT WAS WRONG --
 * corrected 2026-12-17, hours after it was written, by measuring instead of reasoning. It argued
 * that requiring a "N checks, M failures" summary could not be done "because the roster's scripts
 * share no output format". The premise is true: 78 print that shape, 38 use other wording, 4 print
 * an ALL-PASS banner, 13 print nothing. The conclusion does not follow, because the question a
 * runner needs answered is not whether they agree with EACH OTHER -- it is whether THIS harness
 * printed ITS OWN ending, which is per-harness and needs no agreement at all. The runner now has
 * that criterion and `MysqlRosterCompletionDetectionTest` guards it; an explicit `exit(0)` in the
 * roster's first harness read PASS before it and FAIL after. Kept here as written-and-corrected
 * rather than deleted, because "the scripts share no format, so nothing can be required" is a
 * plausible inference that someone will draw again.
 *
 * THE PATTERNS ARE READ OUT OF THE SHELL SCRIPT, NOT COPIED HERE. A second copy of a figure is this
 * repository's most-recorded hazard, and a detector test holding its own copy of the detector would
 * pass while the shipped runner was blind. `grep -E -f` is handed the extracted patterns and run
 * against real rendered output, so the test exercises the same tool with the same patterns the
 * roster uses.
 */
final class MysqlRosterThrowableDetectionTest extends TestCase
{
    private const RUNNER = 'tests/Support/Security/bin/run-mysql-verifications.sh';

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * The two `grep -qE '...'` patterns on the runner's throwable-detection branch, verbatim.
     *
     * Keyed on the branch rather than on the whole file: the runner runs other `grep -qE` calls
     * (the `[FAIL]` assertion scan, the skip detection) whose patterns are not crash banners and
     * must not be credited here.
     *
     * @return list<string>
     */
    private function shippedPatterns(): array
    {
        $script = file_get_contents(self::repoRoot().'/'.self::RUNNER);
        $this->assertIsString($script, self::RUNNER.' is unreadable');

        // KEYED ON THE BRANCH'S OWN REASON STRING, not on its position. The runner runs other
        // `grep -qE` calls whose patterns are not crash banners -- the `[FAIL]` assertion scan and
        // the two-condition skip detection -- and an earlier draft of this test keyed on "the first
        // `elif grep -qE`" and silently extracted the `[FAIL]` pattern instead, which is the same
        // mistake as keying an inventory on a line number.
        $reason = 'an uncaught throwable was rendered';

        $this->assertStringContainsString(
            $reason,
            $script,
            'the runner no longer states this reason, so this test cannot find the branch it guards. '
            .'Re-key it on the new wording rather than loosening the match'
        );

        // From the `elif` that opens the branch, up to the `; then` that closes its condition.
        $branches = preg_split('/\n(?=  (?:el)?if )/', $script);
        $condition = null;

        foreach ($branches as $branch) {
            if (! str_contains($branch, $reason)) {
                continue;
            }

            $head = explode('; then', $branch, 2);
            $this->assertCount(
                2,
                $head,
                'the branch holding "'.$reason.'" has no `; then`, so its condition cannot be read'
            );
            $condition = $head[0];
            break;
        }

        $this->assertNotNull(
            $condition,
            'no `if`/`elif` branch sets the reason "'.$reason.'"'
        );

        preg_match_all("/'([^']+)'/", (string) $condition, $pm);
        $patterns = $pm[1];

        $this->assertGreaterThanOrEqual(
            2,
            count($patterns),
            'the throwable branch carries fewer than two patterns. Collision and Symfony print '
            .'different banners and neither matches the other, so dropping one makes the roster '
            .'blind on half the machines it runs on -- see this file\'s header'
        );

        return $patterns;
    }

    /** Does any shipped pattern fire on this text? Uses the real `grep -E`, as the runner does. */
    private function detectedAsCrash(string $text): bool
    {
        $dir = sys_get_temp_dir().'/roster-detect-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700, true);

        try {
            file_put_contents($dir.'/patterns.txt', implode("\n", $this->shippedPatterns())."\n");
            file_put_contents($dir.'/subject.log', $text);

            $status = 1;
            $out = [];
            exec(
                'grep -E -q -f '.escapeshellarg($dir.'/patterns.txt')
                .' '.escapeshellarg($dir.'/subject.log').' 2>&1',
                $out,
                $status
            );

            $this->assertLessThanOrEqual(
                1,
                $status,
                'grep itself failed (status '.$status.'): '.implode("\n", $out)
            );

            return $status === 0;
        } finally {
            @unlink($dir.'/patterns.txt');
            @unlink($dir.'/subject.log');
            @rmdir($dir);
        }
    }

    private function throwable(): QueryException
    {
        return new QueryException(
            'ogr_a',
            'select `product_id` from `orders` where `orders`.`delivered_status` = ?',
            ['2'],
            new \PDOException(
                "SQLSTATE[42S22]: Column not found: 1054 Unknown column "
                ."'orders.delivered_status' in 'WHERE'"
            )
        );
    }

    private function renderToString(callable $render): string
    {
        $stream = fopen('php://memory', 'w+');
        $render(new StreamOutput($stream, StreamOutput::VERBOSITY_NORMAL, false));
        rewind($stream);
        $text = stream_get_contents($stream);
        fclose($stream);

        $this->assertNotSame('', trim((string) $text), 'the renderer wrote nothing');

        return (string) $text;
    }

    public function test_the_symfony_renderer_output_is_recognised_as_a_crash(): void
    {
        $rendered = $this->renderToString(
            fn (StreamOutput $o) => (new ConsoleApplication)->renderThrowable($this->throwable(), $o)
        );

        // The shape itself, so a reader can see WHY the single old pattern missed it.
        $this->assertMatchesRegularExpression(
            '/^In .+ line \d+:$/m',
            $rendered,
            "Symfony's banner is no longer `In <file> line <n>:`; re-measure the runner's pattern"
        );
        $this->assertDoesNotMatchRegularExpression(
            '/^[ \t]*[A-Za-z_\\\\][A-Za-z0-9_\\\\]*(Exception|Error)[ \t]*$/m',
            $rendered,
            'Symfony now prints a bare class-name line. That would make the OLD pattern sufficient, '
            .'which is a good outcome -- re-measure and simplify the runner rather than keeping a '
            .'claim this test no longer supports'
        );

        $this->assertTrue(
            $this->detectedAsCrash($rendered),
            'the roster would print PASS for a harness that crashed under Symfony\'s renderer, '
            .'which is exactly the CI failure recorded in this file\'s header'
        );
    }

    public function test_the_collision_renderer_output_is_recognised_as_a_crash(): void
    {
        $this->assertTrue(
            class_exists(\NunoMaduro\Collision\Writer::class),
            'Collision is absent, so this environment renders only the Symfony shape. Collision is a '
            .'`require-dev` package and so is PHPUnit, so any environment able to run this suite '
            .'should have it -- investigate rather than skipping, because a skip would break the '
            .'declared outcome set'
        );

        // EXACTLY the path `Handler::renderForConsole()` takes when Collision is installed, copied
        // from NunoMaduro\Collision\Adapters\Laravel\ExceptionHandler::renderForConsole(). Laravel's
        // own handler always calls Symfony's renderer; Collision replaces the bound handler in its
        // service provider, so driving `Writer` by hand would be a third path neither machine takes.
        // `Provider::register()` installs Whoops' error AND exception handlers process-wide and
        // never removes them, which PHPUnit reports as a RISKY test -- not a failure, and this
        // repository records a class of defect that surfaced as nine risky tests rather than a
        // fatal error, so a risky result is not treated as a pass here. Both are restored below.
        $rendered = $this->renderToString(function (StreamOutput $o) {
            try {
                $handler = (new \NunoMaduro\Collision\Provider())
                    ->register()
                    ->getHandler()
                    ->setOutput($o);

                $handler->setInspector(new \Whoops\Exception\Inspector($this->throwable()));
                $handler->handle();
            } finally {
                restore_exception_handler();
                restore_error_handler();
            }
        });

        $this->assertMatchesRegularExpression(
            '/^[ \t]*[A-Za-z_\\\\][A-Za-z0-9_\\\\]*(Exception|Error)[ \t]*$/m',
            $rendered,
            "Collision no longer prints a bare class-name line; re-measure the runner's first pattern"
        );

        $this->assertTrue(
            $this->detectedAsCrash($rendered),
            'the roster would print PASS for a harness that crashed under Collision\'s renderer'
        );
    }

    public function test_a_clean_roster_log_is_not_mistaken_for_a_crash(): void
    {
        // The control the runner's own author used: a committed all-PASS roster run.
        $controls = [
            'docs/development/phase-1/evidence/mysql-roster-2026-12-01.log',
            'docs/development/phase-1/evidence/MYSQL-ROSTER-2026-12-04-run5.log',
            'docs/development/phase-1/evidence/REFPREC-MYSQL-2026-12-05.log',
        ];

        $checked = 0;

        foreach ($controls as $relative) {
            $path = self::repoRoot().'/'.$relative;

            if (! is_file($path)) {
                continue;
            }

            $checked++;

            $this->assertFalse(
                $this->detectedAsCrash((string) file_get_contents($path)),
                $relative.' is a run in which every harness passed, and the crash detector fires on '
                .'it. A false positive turns a green roster red and teaches the next reader to relax '
                .'the pattern, which is how the detector went blind in the first place'
            );
        }

        $this->assertGreaterThan(
            0,
            $checked,
            'none of the committed reference roster logs is present, so this control asserted '
            .'nothing. Name a log that exists rather than deleting the control'
        );
    }
}
