<?php

namespace Tests\Feature\Operations;

use App\Services\OperationalThresholdWatch;
use App\Support\Operations\IncidentSeverity;
use App\Support\Operations\PlatformOperationsControls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `OPS-003` — THE RAIL THAT RUNS THE WATCH, AND THE CADENCE THAT IS NOT THIS SLICE'S TO CHOOSE.
 * =================================================================================================
 *
 * A command, on the pattern `analytics:check-metric-thresholds` already set for `ANA-009`'s
 * merchant-facing half: the command holds no policy, asks the reader what is configured, and hands
 * each breach to the existing writer.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * IT IS NOT SCHEDULED, AND THERE IS A PRECEDENT FOR WHY NOT
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * HOW OFTEN A PLATFORM CHECKS ITSELF IS AN OPERATIONS DECISION. `routes/console.php` records that
 * the KYC expiry sweep went nine days unscheduled on exactly that ground and was scheduled only
 * once the owner authorised a daily cadence in writing. The same argument holds here and more
 * sharply, because the tick rate interacts with what gets filed: too frequent and a flapping figure
 * is a stream of records, and the cost-of-guessing note against the thresholds question says that a
 * log an operator learns to ignore is not recoverable by changing the number later.
 *
 * SO THE COMMAND EXISTS AND NOTHING CALLS IT ON A TIMER.
 * {@see self::test_the_command_is_not_on_the_schedule} asserts the absence, in the direction that
 * fails if somebody adds one without reading this: a scheduled check is also the one change that
 * would make {@see \App\Support\Operations\PlatformIncidentPolicy::isAlertingConfigured()}'s own
 * docblock untrue, since it states there is no scheduled check watching an operational figure.
 */
final class WatchPlatformThresholdsCommandTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const SIGNATURE = 'platform:watch-thresholds';

    /** With nothing configured it says so, exits cleanly, and writes nothing. */
    public function test_with_nothing_configured_it_reports_that_and_writes_nothing(): void
    {
        $this->assertSame([], PlatformOperationsControls::configuredThresholds());

        $this->artisan(self::SIGNATURE)
            ->expectsOutputToContain('No threshold')
            ->assertExitCode(0);

        $this->assertSame(0, (int) DB::table('platform_incidents')->count());
    }

    /**
     * WITH A LINE AND NO SEVERITY IT REPORTS THE BREACH AND FILES NOTHING — over the real probes,
     * so a figure this suite cannot measure stays unmeasurable and the run is still clean.
     */
    public function test_with_a_line_and_no_severity_it_files_nothing(): void
    {
        config(['platform_operations.thresholds' => ['disk_used_percent' => 1]]);

        $this->artisan(self::SIGNATURE)->assertExitCode(0);

        $this->assertSame(0, (int) DB::table('platform_incidents')->count(),
            'the command filed an incident at a severity nobody configured');
    }

    /** With both answers it files one incident, and a second run files nothing further. */
    public function test_with_both_answers_it_files_one_incident_and_is_idempotent(): void
    {
        config(['platform_operations.thresholds' => [
            'disk_used_percent' => ['value' => 0, 'severity' => IncidentSeverity::MINOR],
        ]]);

        $this->artisan(self::SIGNATURE)->assertExitCode(0);

        $this->assertSame(1, (int) DB::table('platform_incidents')->count(),
            'a configured line and severity over a measurable figure filed no incident — either the '
            . 'command is not wired to the watch, or this host could not measure the disk at all');

        $this->artisan(self::SIGNATURE)->assertExitCode(0);

        $this->assertSame(1, (int) DB::table('platform_incidents')->count(),
            'a second run filed a second incident for a breach that was already live');
    }

    /**
     * THE COMMAND IS ON NO SCHEDULE. Keyed on the signature over the comment-stripped source, so
     * this file's own prose about the schedule cannot satisfy or break it.
     */
    public function test_the_command_is_not_on_the_schedule(): void
    {
        $console = $this->sourceWithoutComments('routes/console.php');

        $this->assertStringNotContainsString(self::SIGNATURE, $console, sprintf(
            'the [%s] command has been put on a schedule. How often a platform checks itself is an '
            . 'operations decision: `routes/console.php` records the KYC sweep waiting nine days '
            . 'for the owner to authorise a cadence in writing, and a scheduled check also makes '
            . '`PlatformIncidentPolicy::isAlertingConfigured()`\'s docblock untrue, since it states '
            . 'that nothing on a timer watches an operational figure. If a cadence has now been '
            . 'authorised, this assertion is the place that records it.',
            self::SIGNATURE
        ));
    }

    /**
     * THE COMMAND HOLDS NO POLICY OF ITS OWN: it names no severity, no figure, and reads every
     * answer through the reader and the evaluation.
     *
     * AND NOT BY A DIGIT CENSUS, which is the instrument the configuration file uses and which is
     * the wrong one here. That file works because it is nothing but values, so any digit in it is an
     * answer; a command contains a format width, a counter's initial `0` and the requirement id in
     * its own description, none of which is an operational value. The first form of this case
     * reported all four and would have pushed somebody into obfuscating `$opened = 0`.
     */
    public function test_the_command_holds_no_operational_value(): void
    {
        $code = $this->sourceWithoutComments('app/Console/Commands/WatchPlatformThresholds.php');

        foreach (IncidentSeverity::all() as $severity) {
            $this->assertStringNotContainsString("'" . $severity . "'", $code,
                'the command names a severity, which is the owner\'s answer and belongs in configuration');
        }

        foreach (PlatformOperationsControls::thresholdFigures() as $figure) {
            $this->assertStringNotContainsString($figure, $code, sprintf(
                'the command names the [%s] figure. It must treat the five alike and take the set '
                . 'from the reader, or a figure can be watched on one path and not another.',
                $figure
            ));
        }

        $this->assertStringContainsString('PlatformOperationsControls::configuredThresholds(', $code,
            'the command no longer asks the reader what is configured');
        $this->assertStringContainsString('OperationalThresholdEvaluation::evaluate(', $code,
            'the command no longer takes its figures from the evaluation');
    }

    /**
     * IT IS THE WATCH'S ONLY CALLER IN `app/`, so there is one automatic writer and not two.
     *
     * WALKED RECURSIVELY, AND THE FIRST FORM OF THIS CASE WAS THE EXACT CENSUS FAILURE THIS PROJECT
     * KEEPS RECORDING. It read `glob('app/ * * / *.php') + glob('app/ * * / * * / *.php')`, and `+`
     * on two arrays merges by KEY: every element of the second whose integer key already existed in
     * the first was silently discarded, so the command's own directory was never looked at. The
     * census reported ZERO callers of a class it was pointed at, and the only reason it was caught
     * is that zero was not the number this case expects — a census asserting "no more than one"
     * would have passed while reading almost nothing.
     */
    public function test_the_watch_has_exactly_one_caller(): void
    {
        $callers = [];
        $scanned = 0;

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app')));

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');
            $scanned++;

            if (str_contains($this->sourceWithoutComments($relative), OperationalThresholdWatch::class)
                && ! str_ends_with($relative, 'OperationalThresholdWatch.php')) {
                $callers[] = $relative;
            }
        }

        $this->assertGreaterThan(500, $scanned,
            'the walk read only ' . $scanned . ' files of app/, so a second caller could hide in the rest');

        $this->assertSame(['app/Console/Commands/WatchPlatformThresholds.php'], $callers,
            'the watch has gained a second caller, or lost its only one. One automatic writer of the '
            . 'incident record is auditable; two are a question about which of them filed a record.');
    }
}
