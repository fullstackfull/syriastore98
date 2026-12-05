<?php

namespace App\Support\Operations;

use App\Http\Controllers\SuperAdminOperationsController;
use App\Services\SaasOperationsProbe;
use App\Services\SaasResourceProbe;
use Carbon\CarbonImmutable;

/**
 * `OPS-003` — THE THING THAT READS A FIGURE AND COMPARES IT WITH THE LINE. NO LINE LIVES HERE.
 * =================================================================================================
 *
 * The traceability row measured the alert limb's gap in one sentence: *"Nothing reads a figure,
 * compares it with a threshold, or notifies anybody, and no incident is opened automatically."*
 * This class is the first clause. {@see \App\Services\OperationalThresholdWatch} is the last one.
 * The middle clause — notifying anybody — is **not built and must not be**, by `D2`: *"Keep
 * outbound delivery disabled until approved configuration exists."*
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * IT CONTAINS NO THRESHOLD, AND THAT IS ASSERTED THE SAME WAY THE POLICY FILE'S IS
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `J42`: *"Do not invent operational or contractual SLA values."* Every line this class applies
 * comes from {@see PlatformOperationsControls::configuredThresholds()}, which reads
 * `config/platform_operations.php`, which ships empty. **With nothing configured this class
 * evaluates nothing** — not five satisfied figures, but an empty result, because a figure with no
 * line is not being judged at all and reporting it as satisfied would be the invented default the
 * ruling forbids.
 *
 * The one digit in this file is the FAILURE WINDOW, and it is not ours: it is
 * {@see SuperAdminOperationsController::FAILURE_WINDOW_HOURS}, referenced rather than restated, so
 * the rate this class judges is computed over exactly the span the operator screen says it covers.
 * That constant's own docblock records why it is not a threshold: *"It selects which failures are
 * counted, not whether the count is acceptable."*
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHY THE VERDICT IS A THREE-MEMBER VOCABULARY AND NOT A BOOLEAN
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Because a figure this deployment CANNOT MEASURE must not read as a figure that is comfortably
 * within its line, and a boolean has nowhere to put the difference. The product measures each of
 * these five conditionally: a `sync` queue has no depth at all, only MySQL and MariaDB publish a
 * connection count, and a filesystem can refuse `disk_total_space()` or answer 0 for it. In every
 * one of those cases the honest answer is *withheld, and here is why* — which is `D2`'s "truthful
 * indicators" applied to an absence. `UNMEASURABLE` is therefore never `BREACHING` and never
 * `WITHIN`, and the watch is only ever allowed to act on `BREACHING`.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * THE FIGURES COME FROM THE PROBES, NEVER FROM THE OPERATOR SCREEN'S ROWS
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * That reuse is tempting — `SaasPlatformOperations::measure()` already produces every one of these
 * with its label, its period and its source — AND IT WOULD BE A SILENT, PERMANENT DEFECT. Those
 * rows hold `number_format()`ed strings for display: `(float) '1,500'` is `1.0`, so a 1,500-job
 * backlog would be reported as within a line of 1,000 for ever, on exactly the figure somebody
 * cared enough about to set a line for. The probes are the raw numbers and are what both screens
 * are themselves built on, so reading them is reuse rather than a second measurement engine, and
 * an evaluation cannot disagree with the screen an operator checks afterwards.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * THE COMPARISON IS `>=`, AND THE REGISTERED QUESTION'S OWN WORDING DECIDES THAT
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * {@see PlatformIncidentPolicy::openDecisions()} asks *"At what measured value does each figure
 * BECOME an incident"*. The configured value is therefore the first value that counts, not the last
 * one that does not. Stating it here matters because an off-by-one on a line an operator set is
 * indistinguishable from a working alert right up to the outage, and both sides of the boundary are
 * asserted in `OperationalThresholdEvaluationTest`.
 *
 * NOTHING HERE SENDS, WRITES OR DELETES ANYTHING. It is a pure reading: no model, no mailer, no
 * incident. `OperationalThresholdWatchTest::test_the_evaluation_and_the_watch_send_nothing`
 * enumerates both files' permitted imports as a SAFE set, because a list of forbidden spellings is
 * always short by the one nobody thought of — a mailer resolved through the container, a facade
 * alias, a global helper.
 */
final class OperationalThresholdEvaluation
{
    /** The figure is at or past the line the owner set. */
    public const BREACHING = 'breaching';

    /** The figure was measured and is below the line. */
    public const WITHIN = 'within';

    /** This deployment cannot produce the figure at all, so no comparison was made. */
    public const UNMEASURABLE = 'unmeasurable';

    /** Closed, so a caller can be held to the three and a fourth cannot appear unnoticed. */
    public const VERDICTS = [self::BREACHING, self::WITHIN, self::UNMEASURABLE];

    /**
     * The span the failure RATE is computed over — the operator screen's own, not a second one.
     *
     * Referenced and not restated: `CLAUDE.md` records that a duplicated figure is only safe if
     * something checks it, and the cheapest check is not having a second copy.
     */
    public const FAILURE_WINDOW_HOURS = SuperAdminOperationsController::FAILURE_WINDOW_HOURS;

    /**
     * THE SENTINEL FOR A FIGURE IN THE VOCABULARY THAT THIS CLASS HAS NO READING FOR.
     *
     * A `match` with no default would throw, which would take an operator's cron down; a default
     * that quietly says "unmeasurable" would make a figure added to the vocabulary without a
     * reading look like a deployment limitation for ever. So it is `UNMEASURABLE` with a reason
     * nothing else produces, and
     * `OperationalThresholdEvaluationTest::test_every_figure_in_the_vocabulary_is_really_evaluated`
     * fails on it — the reachability assertion the project skill asks for, which a verdict-shape
     * assertion alone would pass vacuously.
     */
    public const NO_READING = 'This evaluation has no reading for this figure.';

    private function __construct()
    {
    }

    /**
     * Every CONFIGURED figure, read and judged. Unconfigured figures are absent, not satisfied.
     *
     * @return array<string, array{figure: string, threshold: float, unit: string, measured: float|null, verdict: string, reason: string|null, detail: string|null}>
     */
    public static function evaluate(?SaasOperationsProbe $ops = null, ?SaasResourceProbe $resources = null): array
    {
        $ops ??= new SaasOperationsProbe();
        $resources ??= new SaasResourceProbe();

        $readings = [];

        /*
         * THE READER DECIDES WHICH FIGURES EXIST, and this loop never re-asks. A threshold on a
         * figure nobody measures is refused there, once, with its own test; a second spelling of
         * that question here is how the screen and the evaluation come to disagree about what is
         * being watched.
         */
        foreach (PlatformOperationsControls::configuredThresholds() as $figure => $threshold) {
            $reading = self::read($figure, $ops, $resources);
            $measured = $reading['value'];

            $readings[$figure] = [
                'figure' => $figure,
                'threshold' => $threshold,
                'unit' => $reading['unit'],
                'measured' => $measured,
                'verdict' => match (true) {
                    $measured === null => self::UNMEASURABLE,
                    $measured >= $threshold => self::BREACHING,
                    default => self::WITHIN,
                },
                'reason' => $measured === null ? $reading['reason'] : null,
                'detail' => $reading['detail'],
            ];
        }

        return $readings;
    }

    /**
     * Only the readings that are past their line — the one subset anything is allowed to act on.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function breaches(?SaasOperationsProbe $ops = null, ?SaasResourceProbe $resources = null): array
    {
        return array_filter(
            self::evaluate($ops, $resources),
            static fn (array $reading): bool => $reading['verdict'] === self::BREACHING
        );
    }

    /**
     * @return array{value: float|null, unit: string, reason: string|null, detail: string|null}
     */
    private static function read(string $figure, SaasOperationsProbe $ops, SaasResourceProbe $resources): array
    {
        return match ($figure) {
            'queue_depth' => self::queueDepth($ops),
            'oldest_pending_job' => self::oldestPendingJob($ops),
            'failed_jobs_per_hour' => self::failureRate($ops),
            'disk_used_percent' => self::diskUsedPercent($resources),
            'database_connections_in_use' => self::connectionsInUse($ops),
            default => ['value' => null, 'unit' => '', 'reason' => self::NO_READING, 'detail' => null],
        };
    }

    /** Jobs handed over and not yet taken by a worker. */
    private static function queueDepth(SaasOperationsProbe $ops): array
    {
        $jobs = $ops->queuedJobs();

        if ($jobs === null) {
            return [
                'value' => null,
                'unit' => 'jobs',
                'reason' => self::whyNoQueue($ops),
                'detail' => null,
            ];
        }

        return ['value' => (float) $jobs['pending'], 'unit' => 'jobs', 'reason' => null, 'detail' => null];
    }

    /**
     * How long the oldest waiting job has been waiting, IN MINUTES.
     *
     * THE UNIT IS A UNIT AND NOT A VALUE. The probe answers a dispatch TIMESTAMP, and a threshold
     * has to be comparable with something, so the reading declares what it is denominated in and
     * the configured line is read in the same unit. Minutes, because an operational backlog is
     * discussed in minutes and because a line in seconds invites a four-digit number whose meaning
     * is easy to misread by a factor of sixty.
     *
     * A MEASURABLE QUEUE WITH NOTHING IN IT READS 0 AND IS `WITHIN`, NOT WITHHELD. There is no
     * oldest job because nothing is waiting, which is an answer rather than a failure to answer —
     * and the distinction is the whole point of the three-member verdict, so it is the case that
     * would be easiest to get wrong in the reassuring direction.
     */
    private static function oldestPendingJob(SaasOperationsProbe $ops): array
    {
        $jobs = $ops->queuedJobs();

        if ($jobs === null) {
            return ['value' => null, 'unit' => 'minutes', 'reason' => self::whyNoQueue($ops), 'detail' => null];
        }

        if ($jobs['oldest_pending_created_at'] === null) {
            return [
                'value' => 0.0,
                'unit' => 'minutes',
                'reason' => null,
                'detail' => __('No job is waiting, so nothing has been waiting for any length of time.'),
            ];
        }

        $waitedSeconds = max(0, CarbonImmutable::now()->getTimestamp() - (int) $jobs['oldest_pending_created_at']);

        return [
            'value' => round($waitedSeconds / 60, 2),
            'unit' => 'minutes',
            'reason' => null,
            'detail' => null,
        ];
    }

    /**
     * Recorded job failures per hour, over the window the operator screen states.
     *
     * A RATE AND NOT THE RAW COUNT, because the figure's own name in the registered question is
     * *"failed jobs per hour"*. Comparing the window's total against a per-hour line would breach
     * any line below the total and would do the arithmetic invisibly. The caveat worth knowing is
     * that a rate over a day FLATTENS A BURST: fifty failures in one minute and fifty spread over
     * the day are the same figure here, which is a property of the only failure history this
     * product keeps rather than a choice made in this file.
     */
    private static function failureRate(SaasOperationsProbe $ops): array
    {
        $failed = $ops->failedJobs(self::FAILURE_WINDOW_HOURS);

        if ($failed === null) {
            return [
                'value' => null,
                'unit' => 'failures per hour',
                'reason' => __('This deployment keeps no readable failed-job history, so no failure rate can be taken.'),
                'detail' => null,
            ];
        }

        return [
            'value' => round(((int) $failed['since']) / self::FAILURE_WINDOW_HOURS, 4),
            'unit' => 'failures per hour',
            'reason' => null,
            'detail' => __('Over the last :hours hours.', ['hours' => self::FAILURE_WINDOW_HOURS]),
        ];
    }

    /**
     * The used share of the FULLER of the two filesystems the machine screen measures.
     *
     * TWO FILESYSTEMS, ONE FIGURE NAME. `/platform/resources` measures where the application WRITES
     * and where it is INSTALLED separately and deliberately, because they are frequently the same
     * filesystem and sometimes not. `disk_used_percent` is one name in the vocabulary, so judging
     * only one of the two would leave a filling filesystem unwatched behind a line somebody had
     * set. The worse one decides and the reading NAMES IT, because "the disk is at 94%" cannot be
     * acted on without knowing which one.
     *
     * A ZERO TOTAL IS NOT A FULL DISK AND NOT AN EMPTY ONE. `disk_total_space()` answers 0 for some
     * virtual filesystems and dividing by it throws in PHP 8; of the two plausible wrong answers,
     * 0% is a false reassurance and 100% is an incident the platform would open by itself.
     */
    private static function diskUsedPercent(SaasResourceProbe $resources): array
    {
        $fullest = null;
        $fullestPath = null;

        foreach ([storage_path(), base_path()] as $path) {
            $measured = $resources->disk($path);

            if ($measured === null || (int) $measured['total'] <= 0) {
                continue;
            }

            $used = max(0, (int) $measured['total'] - (int) $measured['free']);
            $share = round($used / (int) $measured['total'] * 100, 2);

            if ($fullest === null || $share > $fullest) {
                $fullest = $share;
                $fullestPath = $path;
            }
        }

        if ($fullest === null) {
            return [
                'value' => null,
                'unit' => 'percent',
                'reason' => __('Neither the filesystem this application writes to nor the one it is installed on reported a usable total size on this host.'),
                'detail' => null,
            ];
        }

        return [
            'value' => $fullest,
            'unit' => 'percent',
            'reason' => null,
            'detail' => __('The fuller of the two filesystems measured: :path', ['path' => (string) $fullestPath]),
        ];
    }

    /** Every client connection open to the engine. Only MySQL and MariaDB publish it. */
    private static function connectionsInUse(SaasOperationsProbe $ops): array
    {
        $connections = $ops->databaseConnectionsInUse();

        if ($connections === null) {
            return [
                'value' => null,
                'unit' => 'connections',
                'reason' => __('This deployment\'s database engine (:driver) publishes no connection count that can be read here.', [
                    'driver' => $ops->databaseDriver() ?? __('unknown'),
                ]),
                'detail' => null,
            ];
        }

        return ['value' => (float) $connections, 'unit' => 'connections', 'reason' => null, 'detail' => null];
    }

    /**
     * Why there is no queue figure — stated from the configured driver rather than guessed.
     *
     * DELIBERATELY NOT A SECOND COPY of the operations screen's own two sentences about this, which
     * are private to `SaasPlatformOperations` and are written for somebody reading a page of
     * figures. This one is written for an incident's diagnostics and for a command's output, and it
     * says the one thing both audiences need: the figure was not taken, and which driver is the
     * reason.
     */
    private static function whyNoQueue(SaasOperationsProbe $ops): string
    {
        $driver = $ops->queueDriver();

        if ($driver === SaasOperationsProbe::QUEUE_DRIVER_SYNC) {
            return __('This deployment runs jobs inline (the sync driver), so there is no queue to measure.');
        }

        return __('This deployment\'s queue (:driver) keeps no backlog a database query can count.', [
            'driver' => $driver ?? __('non-database'),
        ]);
    }
}
