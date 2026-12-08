<?php

namespace Tests\Unit\Operations;

use App\Services\SaasOperationsProbe;
use App\Services\SaasResourceProbe;
use App\Support\Operations\OperationalThresholdEvaluation;
use App\Support\Operations\PlatformOperationsControls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `OPS-003` — THE ALERT LIMB'S FIRST CLAUSE: SOMETHING READS A FIGURE AND COMPARES IT WITH A LINE.
 * =================================================================================================
 *
 * The traceability row measured the gap as *"Nothing reads a figure, compares it with a threshold,
 * or notifies anybody"*. This file is the first half of that sentence, made executable.
 *
 * IT CONTAINS NO THRESHOLD OF ITS OWN THAT SURVIVES THE TEST. Every number below is set by the
 * test, inside the test, to drive a comparison — `J42` forbids a shipped operational value and
 * `test_nothing_is_evaluated_against_the_shipped_configuration` asserts the shipped answer is
 * nothing at all. A number in a test case is an input, not the platform's rule.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * THE THREE WAYS THIS COULD PASS WITHOUT MEASURING ANYTHING, AND THE CASE THAT CATCHES EACH
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *  1. **It could return `[]` for everything.** The shipped configuration IS empty, so a body of
 *     `return [];` passes the honest cases. `test_every_figure_in_the_vocabulary_is_really_evaluated`
 *     configures each of the five in turn and insists on a verdict for each — so a rename, a
 *     dropped branch or a vacuous body shows up as a missing figure rather than as a green run.
 *
 *  2. **It could read the OPERATOR SCREEN's rows instead of the probe.** Those values are
 *     `number_format()`ed strings: `(float) '1,500'` is `1.0`, so a queue of 1,500 jobs would read
 *     as within a threshold of 1,000 — a silent, permanent miss on exactly the figure an operator
 *     set a line for. `test_the_comparison_reads_the_raw_figure_and_not_the_screens_formatted_string`
 *     fails on that implementation and passes on no other.
 *
 *  3. **It could report an UNMEASURABLE figure as satisfied.** This is the dangerous direction and
 *     it is the whole reason the verdict is a three-member vocabulary rather than a boolean: the
 *     suite runs `QUEUE_CONNECTION=sync`, where there is no queue to have a depth, and "0 jobs
 *     waiting, within your threshold" would be a reassurance about a figure nobody took. Four cases
 *     drive it — the sync queue, a non-MySQL connection count, a filesystem that will not answer,
 *     and a filesystem reporting a zero total.
 *
 * AND THE BOUNDARY IS DECIDED BY THE REGISTERED QUESTION'S OWN WORDING, not by this file's taste.
 * `PlatformIncidentPolicy::openDecisions()['thresholds']` asks *"At what measured value does each
 * figure BECOME an incident"*, so the configured value is the first value that counts: the
 * comparison is `>=`. Both sides of it are asserted, because an off-by-one on a line an operator
 * set is indistinguishable from a working alert until the outage.
 */
final class OperationalThresholdEvaluationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A queue probe answering whatever the case needs, for the figures the suite's own `sync` queue
     * cannot produce.
     *
     * A SUBCLASS AND NOT A MOCK, which is the pattern `PlatformOperationsMeasurementTest` already
     * uses: the real class's own `queueDriver()` and table checks stay in play for every method the
     * case does not override, so a fake cannot accidentally make a figure measurable that the
     * deployment could not measure.
     */
    private function opsProbe(array $overrides): SaasOperationsProbe
    {
        return new class($overrides) extends SaasOperationsProbe
        {
            public function __construct(private array $o)
            {
            }

            public function queuedJobs(): ?array
            {
                return array_key_exists('queuedJobs', $this->o) ? $this->o['queuedJobs'] : parent::queuedJobs();
            }

            public function failedJobs(int $sinceHours = 24): ?array
            {
                return array_key_exists('failedJobs', $this->o) ? $this->o['failedJobs'] : parent::failedJobs($sinceHours);
            }

            public function databaseConnectionsInUse(): ?int
            {
                return array_key_exists('connections', $this->o) ? $this->o['connections'] : parent::databaseConnectionsInUse();
            }
        };
    }

    /** A resource probe whose two filesystems answer whatever the case needs. */
    private function diskProbe(array $byPath): SaasResourceProbe
    {
        return new class($byPath) extends SaasResourceProbe
        {
            public function __construct(private array $byPath)
            {
            }

            public function disk(string $path): ?array
            {
                /*
                 * EXACT MATCH, and the reason is a near-miss this fake had first: `base_path()` is
                 * a PREFIX of `storage_path()`, so a `str_starts_with` fake answers the storage
                 * path with the install path's figures depending only on array order.
                 */
                foreach ($this->byPath as $needle => $answer) {
                    if ($needle === '*' || $needle === $path) {
                        return $answer;
                    }
                }

                return null;
            }
        };
    }

    private function evaluate(array $thresholds, array $ops = [], array $disks = ['*' => null]): array
    {
        config(['platform_operations.thresholds' => $thresholds]);

        return OperationalThresholdEvaluation::evaluate($this->opsProbe($ops), $this->diskProbe($disks));
    }

    /*
     * ---- the shipped answer, and the vacuous-body guard --------------------------------------- */

    /**
     * WITH NOTHING CONFIGURED, NOTHING IS EVALUATED — and note it is an empty result, not five
     * `within` rows. A figure with no line cannot be satisfied or breached; it is not being judged
     * at all, and saying "within" of it would be the invented default `J42` forbids.
     */
    public function test_nothing_is_evaluated_against_the_shipped_configuration(): void
    {
        $this->assertSame([], PlatformOperationsControls::configuredThresholds(),
            'the shipped configuration has grown a threshold; `J42` forbids one');

        $this->assertSame([], OperationalThresholdEvaluation::evaluate(),
            'something was evaluated with no threshold configured anywhere');
    }

    /** One configured figure is evaluated and the other four are absent, not reported as satisfied. */
    public function test_a_figure_with_no_threshold_is_absent_rather_than_within(): void
    {
        $readings = $this->evaluate(['queue_depth' => 5], ['queuedJobs' => ['pending' => 1, 'reserved' => 0, 'oldest_pending_created_at' => null]]);

        $this->assertSame(['queue_depth'], array_keys($readings));
    }

    /**
     * EVERY FIGURE IN THE VOCABULARY IS REALLY REACHED. The reachability assertion the project skill
     * asks for: without it a rename or a dropped `match` arm leaves a figure silently unevaluated
     * while every other case still passes.
     */
    public function test_every_figure_in_the_vocabulary_is_really_evaluated(): void
    {
        foreach (PlatformOperationsControls::THRESHOLD_FIGURES as $figure) {
            $readings = $this->evaluate([$figure => 1]);

            $this->assertArrayHasKey($figure, $readings,
                "[{$figure}] is in the vocabulary of figures a threshold may be set for and the "
                . 'evaluation does not produce a reading for it, so a line set on it is never applied');

            $this->assertContains($readings[$figure]['verdict'], OperationalThresholdEvaluation::VERDICTS,
                "[{$figure}] produced a verdict outside the closed vocabulary");

            /*
             * AND THE VERDICT-SHAPE ASSERTION ALONE WOULD PASS VACUOUSLY. A `default` arm answering
             * "unmeasurable" for a figure nobody wrote a reading for satisfies the two assertions
             * above and makes the figure look like a deployment limitation for ever, so the
             * sentinel reason is named and refused here.
             */
            $this->assertNotSame(OperationalThresholdEvaluation::NO_READING, $readings[$figure]['reason'],
                "[{$figure}] is in the vocabulary and nothing reads it: the evaluation fell through "
                . 'to its no-reading sentinel, which an operator would read as "this host cannot '
                . 'measure that"');

            $this->assertSame(1.0, $readings[$figure]['threshold']);
        }
    }

    /*
     * ---- the comparison itself ---------------------------------------------------------------- */

    /** At the configured value the figure HAS become an incident: the registered question's wording. */
    public function test_a_figure_at_its_threshold_breaches(): void
    {
        $readings = $this->evaluate(
            ['queue_depth' => 10],
            ['queuedJobs' => ['pending' => 10, 'reserved' => 0, 'oldest_pending_created_at' => null]]
        );

        $this->assertSame(OperationalThresholdEvaluation::BREACHING, $readings['queue_depth']['verdict']);
        $this->assertSame(10.0, $readings['queue_depth']['measured']);
    }

    public function test_a_figure_below_its_threshold_is_within(): void
    {
        $readings = $this->evaluate(
            ['queue_depth' => 10],
            ['queuedJobs' => ['pending' => 9, 'reserved' => 0, 'oldest_pending_created_at' => null]]
        );

        $this->assertSame(OperationalThresholdEvaluation::WITHIN, $readings['queue_depth']['verdict']);
        $this->assertSame(9.0, $readings['queue_depth']['measured']);
        $this->assertNull($readings['queue_depth']['reason']);
    }

    /**
     * THE RAW FIGURE, NOT THE SCREEN'S STRING. `number_format(1500)` is `'1,500'` and `(float)` of
     * that is `1.0`. An evaluation built on the operator screen's rows — which is the obvious reuse,
     * since those rows already carry the figure, its period and its source — would report this
     * 1,500-job backlog as comfortably within a line of 1,000 and would do it silently for ever.
     */
    public function test_the_comparison_reads_the_raw_figure_and_not_the_screens_formatted_string(): void
    {
        $readings = $this->evaluate(
            ['queue_depth' => 1000],
            ['queuedJobs' => ['pending' => 1500, 'reserved' => 0, 'oldest_pending_created_at' => null]]
        );

        $this->assertSame(1500.0, $readings['queue_depth']['measured'],
            'the measured figure has been through a thousands separator');
        $this->assertSame(OperationalThresholdEvaluation::BREACHING, $readings['queue_depth']['verdict']);
    }

    /*
     * ---- what cannot be measured is never satisfied ------------------------------------------- */

    /**
     * THE CASE THE WHOLE THREE-MEMBER VERDICT EXISTS FOR. The suite runs `QUEUE_CONNECTION=sync`, so
     * the real probe answers null — a deployment with no queue, where a job runs inside the request
     * that dispatched it. "0 waiting, within your line" is a reassurance about a figure nobody took.
     */
    public function test_a_queue_that_cannot_be_measured_is_unmeasurable_and_never_within(): void
    {
        config(['platform_operations.thresholds' => ['queue_depth' => 1]]);

        $readings = OperationalThresholdEvaluation::evaluate(new SaasOperationsProbe(), new SaasResourceProbe());

        $this->assertSame(OperationalThresholdEvaluation::UNMEASURABLE, $readings['queue_depth']['verdict'],
            'the sync deployment reported a queue depth verdict as though it had a queue');
        $this->assertNull($readings['queue_depth']['measured']);
        $this->assertNotNull($readings['queue_depth']['reason'],
            'a withheld figure must say why, or an operator cannot tell it from a satisfied one');
    }

    /** An empty but MEASURABLE queue has no oldest job, and that is `within` rather than withheld. */
    public function test_an_empty_measurable_queue_is_within_its_oldest_job_threshold(): void
    {
        $readings = $this->evaluate(
            ['oldest_pending_job' => 60],
            ['queuedJobs' => ['pending' => 0, 'reserved' => 0, 'oldest_pending_created_at' => null]]
        );

        $this->assertSame(OperationalThresholdEvaluation::WITHIN, $readings['oldest_pending_job']['verdict'],
            'a measurable queue with nothing in it was reported as unmeasurable');
        $this->assertSame(0.0, $readings['oldest_pending_job']['measured']);
    }

    /** The oldest waiting job is judged by its AGE in minutes, which is the unit the reading declares. */
    public function test_the_oldest_waiting_jobs_age_is_measured_in_minutes(): void
    {
        $readings = $this->evaluate(
            ['oldest_pending_job' => 60],
            ['queuedJobs' => ['pending' => 1, 'reserved' => 0, 'oldest_pending_created_at' => time() - (90 * 60)]]
        );

        $this->assertSame(OperationalThresholdEvaluation::BREACHING, $readings['oldest_pending_job']['verdict']);
        $this->assertGreaterThanOrEqual(89.0, $readings['oldest_pending_job']['measured']);
        $this->assertLessThanOrEqual(91.0, $readings['oldest_pending_job']['measured']);
        $this->assertSame('minutes', $readings['oldest_pending_job']['unit']);
    }

    /**
     * THE FAILURE FIGURE IS A RATE AND THE WINDOW IS THE SCREEN'S OWN. 48 failures over the stated
     * 24-hour window is 2 an hour. Comparing the raw 48 against a per-hour line would breach any
     * line under 48 and is the arithmetic an operator cannot see from the result.
     */
    public function test_the_failure_figure_is_a_rate_over_the_stated_window(): void
    {
        $ops = ['failedJobs' => ['since' => 48, 'total' => 400, 'newest_failed_at' => null]];

        $breaching = $this->evaluate(['failed_jobs_per_hour' => 2], $ops);
        $this->assertSame(2.0, $breaching['failed_jobs_per_hour']['measured']);
        $this->assertSame(OperationalThresholdEvaluation::BREACHING, $breaching['failed_jobs_per_hour']['verdict']);

        $within = $this->evaluate(['failed_jobs_per_hour' => 3], $ops);
        $this->assertSame(OperationalThresholdEvaluation::WITHIN, $within['failed_jobs_per_hour']['verdict']);
    }

    /** Only MySQL and MariaDB publish a connection count; on anything else the figure is withheld. */
    public function test_a_connection_count_no_engine_publishes_is_unmeasurable(): void
    {
        $readings = $this->evaluate(['database_connections_in_use' => 1], ['connections' => null]);

        $this->assertSame(OperationalThresholdEvaluation::UNMEASURABLE,
            $readings['database_connections_in_use']['verdict']);
        $this->assertNotNull($readings['database_connections_in_use']['reason']);
    }

    public function test_a_published_connection_count_is_compared(): void
    {
        $readings = $this->evaluate(['database_connections_in_use' => 100], ['connections' => 140]);

        $this->assertSame(140.0, $readings['database_connections_in_use']['measured']);
        $this->assertSame(OperationalThresholdEvaluation::BREACHING,
            $readings['database_connections_in_use']['verdict']);
    }

    /*
     * ---- the disk, which is two filesystems and one figure ------------------------------------ */

    /**
     * TWO FILESYSTEMS, ONE LINE, AND THE WORSE ONE DECIDES. `/platform/resources` measures both the
     * path the application WRITES to and the path it is INSTALLED in, separately and deliberately,
     * because they are frequently the same filesystem and sometimes not. `disk_used_percent` is one
     * figure name, so judging only one of the two would leave a filling filesystem unwatched behind
     * a line somebody had set — and the reading says WHICH path it came from, because "the disk is
     * at 94%" is not actionable without it.
     */
    public function test_the_disk_reading_is_the_fuller_of_the_two_filesystems_and_names_it(): void
    {
        $readings = $this->evaluate(
            ['disk_used_percent' => 90],
            [],
            [
                storage_path() => ['total' => 100, 'free' => 50],   // 50% used
                base_path() => ['total' => 100, 'free' => 6],       // 94% used
            ]
        );

        $this->assertSame(94.0, $readings['disk_used_percent']['measured'],
            'the disk figure did not take the fuller of the two filesystems');
        $this->assertSame(OperationalThresholdEvaluation::BREACHING, $readings['disk_used_percent']['verdict']);
        $this->assertStringContainsString(base_path(), (string) $readings['disk_used_percent']['detail'],
            'the reading does not say which filesystem it came from');
    }

    /**
     * A FILESYSTEM REPORTING A ZERO TOTAL IS UNMEASURABLE, NOT EMPTY AND NOT FULL.
     *
     * `disk_total_space()` answers 0 for some virtual filesystems and dividing by it throws in
     * PHP 8. Both of the plausible wrong answers are wrong in a direction that matters: 0% is a
     * reassurance and 100% is an incident the platform would open by itself.
     */
    public function test_a_filesystem_with_a_zero_total_is_unmeasurable(): void
    {
        $readings = $this->evaluate(['disk_used_percent' => 90], [], ['*' => ['total' => 0, 'free' => 0]]);

        $this->assertSame(OperationalThresholdEvaluation::UNMEASURABLE, $readings['disk_used_percent']['verdict']);
        $this->assertNull($readings['disk_used_percent']['measured']);
    }

    /** A filesystem that will not answer at all is withheld, with the reason. */
    public function test_a_filesystem_that_does_not_answer_is_unmeasurable(): void
    {
        $readings = $this->evaluate(['disk_used_percent' => 90], [], ['*' => null]);

        $this->assertSame(OperationalThresholdEvaluation::UNMEASURABLE, $readings['disk_used_percent']['verdict']);
        $this->assertNotNull($readings['disk_used_percent']['reason']);
    }

    /*
     * ---- what the reader refuses, the evaluation never sees ----------------------------------- */

    /**
     * A THRESHOLD ON A FIGURE NOBODY MEASURES IS NOT EVALUATED, because the reader refuses it first.
     * This is the one case that must not be re-derived here: a second spelling of "is this figure
     * real" in the evaluator is how the screen and the evaluation come to disagree.
     */
    public function test_a_threshold_on_a_figure_nobody_measures_is_not_evaluated(): void
    {
        $readings = $this->evaluate(['a_figure_nobody_measures' => 1, 'queue_depth' => 1]);

        $this->assertSame(['queue_depth'], array_keys($readings));
    }

    /** `breaches()` is the subset, and it is the only thing the watch is allowed to act on. */
    public function test_breaches_are_the_breaching_subset_only(): void
    {
        config(['platform_operations.thresholds' => [
            'queue_depth' => 10,
            'database_connections_in_use' => 1000,
            'disk_used_percent' => 90,
        ]]);

        $breaches = OperationalThresholdEvaluation::breaches(
            $this->opsProbe([
                'queuedJobs' => ['pending' => 10, 'reserved' => 0, 'oldest_pending_created_at' => null],
                'connections' => 4,
            ]),
            $this->diskProbe(['*' => null])
        );

        $this->assertSame(['queue_depth'], array_keys($breaches),
            'breaches() returned something that was within its line or could not be measured at all');
    }
}
