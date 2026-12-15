<?php

namespace App\Services;

use App\Models\PlatformIncident;
use App\Support\Operations\IncidentState;
use App\Support\Operations\OperationalThresholdEvaluation;
use App\Support\Operations\PlatformOperationsControls;

/**
 * `OPS-003` — THE PLATFORM OPENS AN INCIDENT ABOUT ITSELF, AND ONLY WHEN THE OWNER HAS SAID SO.
 * =================================================================================================
 *
 * The last clause of the alert limb's gap: *"no incident is opened automatically"*. It is now
 * possible, and it is possible on exactly two owner-supplied answers and no defaults.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * TWO ANSWERS, BOTH THE OWNER'S, AND A HALF-ANSWERED QUESTION WRITES NOTHING
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   1. **the line** — `platform_operations.thresholds[<figure>]`, empty as shipped; and
 *   2. **the severity** — the same entry's `severity`, absent as shipped.
 *
 * With neither, this class reads figures and writes nothing. With the LINE ALONE it still writes
 * nothing and reports {@see self::NO_SEVERITY_CONFIGURED}: a configured line with no severity beside
 * it is a figure that is watched and shown, because filing a record would mean choosing what kind
 * of incident it is, and `IncidentSeverity` attaches no default to anything on purpose. `J42`:
 * *"Do not invent operational or contractual SLA values. Preserve conservative defaults until
 * configured."* The conservative default for a half-answered question is silence.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * IT IS NOT A NOTIFICATION, AND THAT IS A RULING AND NOT AN OMISSION
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `D2`: *"Keep outbound delivery disabled until approved configuration exists."* No address is
 * read, no channel is resolved and nothing leaves the host. What an auto-opened incident does is
 * APPEAR, on `/platform/incidents`, where an operator already looks — so the answer to *"who is
 * told"* is still nobody, and {@see PlatformIncidentPolicy::isAlertingConfigured()} and
 * {@see PlatformOperationsControls::deliveryIsWired()} are both still hard-coded `false`,
 * correctly. `OperationalThresholdWatchTest` holds both, and enumerates this file's imports as a
 * SAFE set so that a mailer reached through the container or a facade alias cannot slip in.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * REUSE, NOT A SECOND ENGINE — IN ALL THREE DIRECTIONS
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   - the FIGURES come from the two existing probes, through
 *     {@see OperationalThresholdEvaluation}, so an incident cannot disagree with the screen an
 *     operator checks after reading it;
 *   - the WRITE goes through {@see PlatformIncidentLog}, which stays the only writer of the
 *     incident record and still writes an audit event for every verb — this class gains no
 *     privileged path and has no `update` or `delete` of its own;
 *   - the SNAPSHOT is stored in the shape `superadmin/platform_incidents/show` already walks
 *     (`producer => group => rows`, each row with a label, a value and a period), so an auto-opened
 *     incident renders on the existing screen with no view change. That screen SKIPS any group
 *     whose shape it does not recognise, silently and by design, so the wrong shape here would be
 *     invisible rather than broken — which is why the test drives the real page over HTTP.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * ONE LIVE INCIDENT PER FIGURE, AND THE OTHER HALF OF THAT RULE MATTERS MORE
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A breach that is still breaching on the next run opens nothing further: the cost of guessing
 * recorded against the thresholds question is that *"too low and every nightly import is a critical
 * incident, which trains an operator to ignore the log"*, and a watch that files one record per tick
 * does that whatever the line is set to. The deduplication is therefore on a LIVE incident for that
 * figure, never on "has this figure ever opened one" — the second shape would go permanently quiet
 * after the first outage was tidied up, which is the failure that looks like success.
 *
 * NOT AN AUTHORIZATION BOUNDARY, and it has no principal at all: `opened_by` is null, because the
 * platform opened it and attributing it to whichever operator happened to run the command would be
 * a false record. `PlatformIncident::openedByName()` is already null-safe and the screens already
 * print "Not recorded" for it.
 */
final class OperationalThresholdWatch
{
    /** An incident was opened for this figure, at the configured severity. */
    public const OPENED = 'opened';

    /** This figure already has a live incident, so nothing further was written. */
    public const ALREADY_OPEN = 'already_open';

    /** The line is set and the severity is not, so the breach is reported and nothing is filed. */
    public const NO_SEVERITY_CONFIGURED = 'no_severity_configured';

    /** Where the snapshot this class writes lives inside `platform_incidents.diagnostics`. */
    public const SNAPSHOT_PRODUCER = 'threshold_watch';

    /**
     * The group the measurement rows sit in.
     *
     * The show screen prints this as the group's heading, and SKIPS the sibling scalar keys beside
     * it because it ignores anything that is not an array of rows — which is how the figure's name
     * can be stored for this class to deduplicate on without appearing as a row an operator reads.
     */
    public const SNAPSHOT_GROUP = 'the figure that crossed its configured line';

    public function __construct(private readonly PlatformIncidentLog $log = new PlatformIncidentLog())
    {
    }

    /**
     * Read every configured figure, and act on the breaching ones only.
     *
     * `$readings` LETS A CALLER THAT HAS ALREADY MEASURED HAND ITS OWN PASS IN, and the reason is
     * coherence rather than cost. The command prints every reading and then acts; measuring twice
     * means the printed verdict and the filed record are statements about two different moments,
     * so a figure that crossed between them produces output saying `within` beside an incident
     * that was opened. One pass cannot disagree with itself. Omitted, this measures its own.
     *
     * @param  array<string, array<string, mixed>>|null $readings every reading from ONE pass, not only the breaches
     * @return list<array{figure: string, outcome: string, severity: string|null, measured: float|null, threshold: float, incident_id: int|null}>
     */
    public function run(?SaasOperationsProbe $ops = null, ?SaasResourceProbe $resources = null, ?array $readings = null): array
    {
        $outcomes = [];

        /*
         * `breaches()` AND NOT `evaluate()`. The filter is the control: a figure that is within its
         * line, and — far more importantly — one this deployment cannot measure at all, must never
         * reach the code below. An incident the platform opened about its own blindness is worse
         * than no incident, because it trains an operator to stop reading the log.
         *
         * A HANDED-IN PASS IS FILTERED HERE BY THE SAME RULE rather than trusted to have been
         * filtered already: the caller is asked for EVERY reading precisely so that it can print
         * them, so "the caller passed only breaches" is an assumption this class must not make.
         */
        $breaching = $readings === null
            ? OperationalThresholdEvaluation::breaches($ops, $resources)
            : array_filter(
                $readings,
                static fn (array $reading): bool
                    => ($reading['verdict'] ?? null) === OperationalThresholdEvaluation::BREACHING
            );

        foreach ($breaching as $figure => $reading) {
            $severity = PlatformOperationsControls::incidentSeverityFor($figure);

            if ($severity === null) {
                $outcomes[] = $this->outcome($figure, self::NO_SEVERITY_CONFIGURED, null, $reading, null);

                continue;
            }

            $existing = $this->liveIncidentFor($figure);

            if ($existing !== null) {
                $outcomes[] = $this->outcome($figure, self::ALREADY_OPEN, $severity, $reading, (int) $existing->id);

                continue;
            }

            $incident = $this->log->open(
                $this->title($figure, $reading),
                $severity,
                $this->summary($figure, $reading),
                null,
                null,
                $this->snapshot($figure, $reading),
            );

            $outcomes[] = $this->outcome($figure, self::OPENED, $severity, $reading, (int) $incident->id);
        }

        return $outcomes;
    }

    /**
     * The live incident this watch already opened for this figure, if there is one.
     *
     * THE FIGURE COMES OUT OF THE STORED SNAPSHOT AND IS FILTERED IN PHP. There is no column for
     * it, and adding one would be a migration against a table whose history must not be rewritten,
     * for a question that can be answered from what is already stored. The live set is small by
     * construction — an operations log with many simultaneously-live incidents is an outage, not a
     * scaling problem — and `PlatformIncident` is NOT `Cachable`, so this read sees what was
     * written rather than a pre-write row.
     */
    private function liveIncidentFor(string $figure): ?PlatformIncident
    {
        $live = PlatformIncident::query()
            ->whereIn('status', array_values(array_filter(
                IncidentState::all(),
                static fn (string $state): bool => IncidentState::isLive($state)
            )))
            ->get();

        foreach ($live as $incident) {
            $diagnostics = $incident->diagnostics;

            if (! is_array($diagnostics)) {
                continue;
            }

            $producer = $diagnostics[self::SNAPSHOT_PRODUCER] ?? null;

            if (is_array($producer) && ($producer['figure'] ?? null) === $figure) {
                return $incident;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $reading */
    private function title(string $figure, array $reading): string
    {
        return __(':figure has reached its configured threshold: :measured against :threshold :unit', [
            'figure' => $figure,
            'measured' => $this->figureAsText($reading['measured']),
            'threshold' => $this->figureAsText($reading['threshold']),
            'unit' => (string) $reading['unit'],
        ]);
    }

    /**
     * @param array<string, mixed> $reading
     */
    private function summary(string $figure, array $reading): string
    {
        $summary = __('This incident was opened by the platform itself, because :figure was measured at or past the threshold configured for it. Nothing was sent to anybody: no recipient or channel has been approved and no delivery is built, so this record is the whole of it.', [
            'figure' => $figure,
        ]);

        if (is_string($reading['detail']) && $reading['detail'] !== '') {
            $summary .= ' ' . $reading['detail'];
        }

        return $summary;
    }

    /**
     * What was measured at the moment this was filed, in the shape the show screen reads.
     *
     * @param array<string, mixed> $reading
     * @return array<string, mixed>
     */
    private function snapshot(string $figure, array $reading): array
    {
        return [
            self::SNAPSHOT_PRODUCER => [
                /*
                 * A SCALAR SIBLING OF THE ROW GROUP, deliberately: the show screen's walk skips any
                 * entry that is not an array of rows, so this is how the figure is recorded for
                 * deduplication without becoming a row that says nothing to an operator reading it.
                 */
                'figure' => $figure,
                self::SNAPSHOT_GROUP => [
                    [
                        'label' => __('Measured'),
                        'value' => $this->figureAsText($reading['measured']),
                        'period' => __('now'),
                        'hint' => __('Read from the running system at the moment this incident was filed, not since.'),
                        'source' => __('the operations and resources probes'),
                        'reason' => null,
                    ],
                    [
                        'label' => __('Configured threshold'),
                        'value' => $this->figureAsText($reading['threshold']),
                        'period' => __('as configured'),
                        'hint' => __('The value at which this figure becomes an incident, as set in the platform operations configuration.'),
                        'source' => PlatformOperationsControls::configurationKeyFor('thresholds'),
                        'reason' => null,
                    ],
                    [
                        'label' => __('Unit'),
                        'value' => (string) $reading['unit'],
                        'period' => __('as measured'),
                        'hint' => __('Both figures above are in this unit.'),
                        'source' => __('the figure\'s own definition'),
                        'reason' => null,
                    ],
                ],
            ],
        ];
    }

    /**
     * A figure as text, with no thousands separator.
     *
     * NO SEPARATOR ANYWHERE NEAR A COMPARISON. Nothing compares these — they are the stored
     * snapshot — but `number_format()`'s default separator is what would make a re-read of this
     * snapshot parse `1,500` as `1`, and the evaluation's own docblock records that reading a
     * formatted figure back as a number is the silent, permanent defect this feature could have.
     */
    private function figureAsText(float|int|null $figure): string
    {
        if ($figure === null) {
            return '';
        }

        return rtrim(rtrim(number_format((float) $figure, 4, '.', ''), '0'), '.') ?: '0';
    }

    /**
     * @param array<string, mixed> $reading
     * @return array{figure: string, outcome: string, severity: string|null, measured: float|null, threshold: float, incident_id: int|null}
     */
    private function outcome(string $figure, string $outcome, ?string $severity, array $reading, ?int $incidentId): array
    {
        return [
            'figure' => $figure,
            'outcome' => $outcome,
            'severity' => $severity,
            'measured' => $reading['measured'],
            'threshold' => $reading['threshold'],
            'incident_id' => $incidentId,
        ];
    }
}
