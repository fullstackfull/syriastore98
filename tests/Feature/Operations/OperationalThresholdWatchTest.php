<?php

namespace Tests\Feature\Operations;

use App\Models\PlatformIncident;
use App\Services\OperationalThresholdWatch;
use App\Services\PlatformIncidentLog;
use App\Services\SaasOperationsProbe;
use App\Services\SaasResourceProbe;
use App\Support\Operations\IncidentSeverity;
use App\Support\Operations\IncidentState;
use App\Support\Operations\OperationalThresholdEvaluation;
use App\Support\Operations\PlatformIncidentPolicy;
use App\Support\Operations\PlatformOperationsControls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `OPS-003` — THE LAST CLAUSE OF THE ALERT LIMB: AN INCIDENT THE PLATFORM OPENS BY ITSELF.
 * =================================================================================================
 *
 * The gap sentence was *"Nothing reads a figure, compares it with a threshold, or notifies anybody,
 * and no incident is opened automatically."* `OperationalThresholdEvaluationTest` covers the first
 * clause. This file covers the last one, and it covers the DELIBERATE ABSENCE of the middle one.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * THE TWO INPUTS ARE THE OWNER'S AND NEITHER IS INVENTED, WHICH IS THE PROPERTY UNDER TEST
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `J42`: *"Do not invent operational or contractual SLA values. Preserve conservative defaults
 * until configured."* Opening an incident needs two answers and both are the owner's:
 *
 *   1. **the line** — at what measured value the figure becomes an incident; and
 *   2. **the severity** — what kind of incident it is.
 *
 * SO A THRESHOLD ON ITS OWN OPENS NOTHING. That is the case that matters most here
 * ({@see self::test_a_breach_with_no_configured_severity_opens_no_incident}): a configured line with
 * no severity beside it is a figure that is WATCHED and SHOWN and that the platform will not file a
 * record about, because filing one would mean choosing its severity, and `IncidentSeverity`
 * deliberately carries none by default. The most conservative reading of a half-answered question
 * is to do nothing, and this is where that is written down.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * AND NOTHING IS SENT, STILL, BY RULING
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `D2`: *"Keep outbound delivery disabled until approved configuration exists."* Opening an incident
 * is a record, not a notification: it appears on `/platform/incidents`, where an operator sees it,
 * and no address is read, no channel is resolved and nothing leaves the host.
 * {@see self::test_the_two_tripwires_on_delivery_are_untouched} holds both hard-coded `false`s, and
 * {@see self::test_the_evaluation_and_the_watch_send_nothing} enumerates both new files' imports as
 * a SAFE set — `CLAUDE.md` records that a census hunting for dangerous spellings is always short by
 * the one nobody thought of, so anything not on the list fails by default.
 */
final class OperationalThresholdWatchTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /** A probe answering a fixed queue depth, so a breach can be driven on a `sync` test suite. */
    private function probeWithQueueDepth(int $pending): SaasOperationsProbe
    {
        return new class($pending) extends SaasOperationsProbe
        {
            public function __construct(private int $pending)
            {
            }

            public function queuedJobs(): ?array
            {
                return ['pending' => $this->pending, 'reserved' => 0, 'oldest_pending_created_at' => null];
            }
        };
    }

    private function watch(int $pending = 50): array
    {
        return (new OperationalThresholdWatch())->run(
            $this->probeWithQueueDepth($pending),
            new SaasResourceProbe()
        );
    }

    private function incidents(): int
    {
        return (int) DB::table('platform_incidents')->count();
    }

    /*
     * ---- the shipped answer -------------------------------------------------------------------- */

    /** With nothing configured the watch runs, reports nothing, and writes nothing. */
    public function test_nothing_is_opened_against_the_shipped_configuration(): void
    {
        $this->assertSame([], PlatformOperationsControls::configuredThresholds());

        $outcomes = $this->watch();

        $this->assertSame([], $outcomes);
        $this->assertSame(0, $this->incidents());
        $this->assertSame(0, (int) DB::table('platform_incident_events')->count());
    }

    /*
     * ---- the owner boundary, made executable --------------------------------------------------- */

    /**
     * A LINE WITH NO SEVERITY BESIDE IT OPENS NOTHING, AND SAYS SO.
     *
     * This is the half of the requirement that is still the owner's, and the test is here rather
     * than the behaviour being left to be read off the code: a reader who assumed a sensible default
     * would be assuming this project chose a severity for them.
     */
    public function test_a_breach_with_no_configured_severity_opens_no_incident(): void
    {
        config(['platform_operations.thresholds' => ['queue_depth' => 10]]);

        $outcomes = $this->watch(50);

        $this->assertSame(
            [OperationalThresholdWatch::NO_SEVERITY_CONFIGURED],
            array_column($outcomes, 'outcome'),
            'a breach with no configured severity did something other than decline to open an incident'
        );
        $this->assertSame(0, $this->incidents(),
            'an incident was opened at a severity nobody chose');
    }

    /**
     * BOTH ANSWERS PRESENT: one incident, through the existing log, with its first event, carrying
     * the measurement that caused it.
     */
    public function test_a_breach_with_both_answers_opens_exactly_one_incident_through_the_log(): void
    {
        config(['platform_operations.thresholds' => [
            'queue_depth' => ['value' => 10, 'severity' => IncidentSeverity::MAJOR],
        ]]);

        $outcomes = $this->watch(50);

        $this->assertSame([OperationalThresholdWatch::OPENED], array_column($outcomes, 'outcome'));
        $this->assertSame(1, $this->incidents());

        $row = (array) DB::table('platform_incidents')->first();

        $this->assertSame(IncidentSeverity::MAJOR, $row['severity'],
            'the incident was not opened at the configured severity');
        $this->assertSame(IncidentState::OPEN, $row['status']);
        $this->assertNull($row['opened_by'],
            'the platform opened this incident and attributing it to a person would be a false record');
        $this->assertStringContainsString('queue_depth', (string) $row['title']);

        // The audit trail: opening writes exactly one event, as it does for an operator.
        $this->assertSame(1, (int) DB::table('platform_incident_events')->where('incident_id', $row['id'])->count());

        /*
         * THE SNAPSHOT IS IN THE SHAPE THE EXISTING SHOW SCREEN ALREADY READS, so an auto-opened
         * incident needs no view change at all — which is why this asserts the structure and not
         * just that something was stored.
         */
        $diagnostics = json_decode((string) $row['diagnostics'], true);

        $this->assertSame('queue_depth', $diagnostics[OperationalThresholdWatch::SNAPSHOT_PRODUCER]['figure'],
            'the snapshot does not name the figure, so the watch cannot tell its own incidents apart');

        $rows = $diagnostics[OperationalThresholdWatch::SNAPSHOT_PRODUCER][OperationalThresholdWatch::SNAPSHOT_GROUP];

        foreach ($rows as $measurement) {
            $this->assertArrayHasKey('label', $measurement, 'the show screen skips a row with no label');
            $this->assertArrayHasKey('value', $measurement, 'the show screen skips a row with no value');
        }

        $values = array_column($rows, 'value', 'label');

        $this->assertContains('50', $values, 'the measured figure is not in the snapshot');
        $this->assertContains('10', $values, 'the threshold that was crossed is not in the snapshot');
    }

    /** A breach that is still breaching on the next run does not open a second incident. */
    public function test_a_second_run_while_the_incident_is_live_opens_nothing_further(): void
    {
        config(['platform_operations.thresholds' => [
            'queue_depth' => ['value' => 10, 'severity' => IncidentSeverity::MAJOR],
        ]]);

        $this->watch(50);
        $outcomes = $this->watch(60);

        $this->assertSame([OperationalThresholdWatch::ALREADY_OPEN], array_column($outcomes, 'outcome'));
        $this->assertSame(1, $this->incidents(),
            'a persistent breach opened a second incident, which is how an operations log becomes unreadable');
    }

    /**
     * ONCE THE INCIDENT IS RESOLVED A LATER BREACH OPENS A NEW ONE.
     *
     * The other half of the deduplication, and the one that fails silently: a watch keyed on "has
     * this figure EVER opened an incident" would go quiet for ever after the first outage was
     * tidied up.
     */
    public function test_a_resolved_incident_does_not_suppress_the_next_breach(): void
    {
        config(['platform_operations.thresholds' => [
            'queue_depth' => ['value' => 10, 'severity' => IncidentSeverity::MAJOR],
        ]]);

        $this->watch(50);

        $incident = PlatformIncident::query()->firstOrFail();
        $log = new PlatformIncidentLog();
        $log->transition($incident, IncidentState::ACKNOWLEDGED);
        $log->transition($incident->refresh(), IncidentState::MITIGATED);
        $log->transition($incident->refresh(), IncidentState::RESOLVED);

        $outcomes = $this->watch(50);

        $this->assertSame([OperationalThresholdWatch::OPENED], array_column($outcomes, 'outcome'));
        $this->assertSame(2, $this->incidents());
    }

    /** A figure inside its line opens nothing, and reports that it was within. */
    public function test_a_figure_within_its_line_opens_nothing(): void
    {
        config(['platform_operations.thresholds' => [
            'queue_depth' => ['value' => 100, 'severity' => IncidentSeverity::MAJOR],
        ]]);

        $outcomes = $this->watch(5);

        $this->assertSame([], $outcomes, 'a figure within its line was reported as something to act on');
        $this->assertSame(0, $this->incidents());
    }

    /**
     * A FIGURE THIS DEPLOYMENT CANNOT MEASURE OPENS NOTHING.
     *
     * The dangerous direction: an unreadable figure must not become an incident, because an
     * incident the platform opened about its own blindness trains an operator to ignore the log.
     * Driven on the real probe, where the suite's `sync` queue genuinely has no depth.
     */
    public function test_an_unmeasurable_figure_opens_nothing(): void
    {
        config(['platform_operations.thresholds' => [
            'queue_depth' => ['value' => 1, 'severity' => IncidentSeverity::CRITICAL],
        ]]);

        $outcomes = (new OperationalThresholdWatch())->run(new SaasOperationsProbe(), new SaasResourceProbe());

        $this->assertSame([], $outcomes);
        $this->assertSame(0, $this->incidents());
    }

    /** An unknown severity in the configuration is refused, and the breach opens nothing. */
    public function test_a_severity_outside_the_vocabulary_opens_nothing(): void
    {
        config(['platform_operations.thresholds' => [
            'queue_depth' => ['value' => 10, 'severity' => 'catastrophic'],
        ]]);

        $outcomes = $this->watch(50);

        $this->assertSame([OperationalThresholdWatch::NO_SEVERITY_CONFIGURED], array_column($outcomes, 'outcome'));
        $this->assertSame(0, $this->incidents());
    }

    /*
     * ---- the auto-opened incident is visible, which is the only "notification" there is -------- */

    /**
     * THE OPERATOR SEES IT ON THE EXISTING SCREEN, WITH NO VIEW CHANGE.
     *
     * Reachability, and the answer to "who is told": nobody is told, and the record is on the page
     * an operator already reads. It is asserted over HTTP because the snapshot is rendered by a
     * Blade block that walks the stored JSON defensively and SKIPS anything whose shape it does not
     * recognise — so a snapshot the watch writes in the wrong shape would be invisible on the
     * screen and would still pass every assertion made against the database.
     */
    public function test_the_auto_opened_incident_renders_on_the_operators_screen(): void
    {
        config(['platform_operations.thresholds' => [
            'queue_depth' => ['value' => 10, 'severity' => IncidentSeverity::MAJOR],
        ]]);

        $this->watch(50);

        $incident = PlatformIncident::query()->firstOrFail();
        $operator = $this->makePlatformAdmin();

        $response = $this->actingAs($operator->fresh())->get('/platform/incidents/' . $incident->id);

        $response->assertStatus(200);

        $body = preg_replace('/\s+/', ' ', (string) $response->getContent());

        $this->assertStringContainsString('ss-incident-detail-end', (string) $body,
            'the incident detail screen did not render, so this case proves nothing about the snapshot');
        $this->assertStringContainsString(OperationalThresholdWatch::SNAPSHOT_GROUP, (string) $body,
            'the watch snapshot was stored in a shape the existing screen skips, so it is invisible');
    }

    /*
     * ---- the tripwires and the safe set -------------------------------------------------------- */

    /**
     * BOTH DELIVERY TRIPWIRES ARE STILL HARD `false`, and this is the case that keeps the operator
     * screens' sentence honest: opening a record is not sending an alert, and nothing in this slice
     * wired a transport.
     */
    public function test_the_two_tripwires_on_delivery_are_untouched(): void
    {
        $this->assertFalse(PlatformIncidentPolicy::isAlertingConfigured(),
            'something now claims this platform alerts somebody');
        $this->assertFalse(PlatformOperationsControls::deliveryIsWired(),
            'a transport has been wired without the approved configuration `D2` requires');
    }

    /**
     * NEITHER NEW FILE CAN SEND OR DELETE, enumerated as a SAFE set of imports.
     *
     * The inversion `CLAUDE.md` asks for: a list of forbidden spellings is always short by the one
     * nobody thought of — a mailer resolved through the container, a facade alias, a notification
     * class — so anything not on this list fails and somebody reads it.
     */
    public function test_the_evaluation_and_the_watch_send_nothing(): void
    {
        $permitted = [
            // the evaluation
            'App\Http\Controllers\SuperAdminOperationsController',
            'App\Services\SaasOperationsProbe',
            'App\Services\SaasResourceProbe',
            'Carbon\CarbonImmutable',
            // the watch
            'App\Models\PlatformIncident',
            'App\Support\Operations\IncidentSeverity',
            'App\Support\Operations\IncidentState',
            'App\Support\Operations\OperationalThresholdEvaluation',
            'App\Support\Operations\PlatformOperationsControls',
            'App\Services\PlatformIncidentLog',
        ];

        foreach ([
            'app/Support/Operations/OperationalThresholdEvaluation.php',
            'app/Services/OperationalThresholdWatch.php',
        ] as $file) {
            $code = $this->sourceWithoutComments($file);

            preg_match_all('/^use\s+([^;]+);/m', $code, $matches);

            foreach ($matches[1] as $import) {
                $this->assertContains(trim($import), $permitted, sprintf(
                    '%s imports [%s], which is not on the permitted set. These two files read '
                    . 'figures and write the incident record; they must not be able to deliver '
                    . 'anything (`D2`) or remove anything (`J42` asked for retention controls, not '
                    . 'a retention job).',
                    $file,
                    trim($import)
                ));
            }

            foreach (['Mail::', 'Notification::', 'notify(', '->delete(', 'forceDelete', 'truncate('] as $spelling) {
                $this->assertStringNotContainsString($spelling, $code,
                    "{$file} contains [{$spelling}]");
            }
        }
    }

    /*
     * ---- one measurement pass, so the output cannot disagree with the record ------------------- */

    /**
     * A HANDED-IN PASS IS WHAT IS ACTED ON, so a caller that prints its readings and then acts is
     * making two statements about ONE moment.
     *
     * Driven by handing in a reading the live system would not produce: the probe here measures a
     * breach, the handed pass says `within`, and nothing is filed. Without this the optional
     * argument could be ignored entirely and every other case would still pass.
     */
    public function test_a_handed_in_reading_is_what_the_watch_acts_on(): void
    {
        config(['platform_operations.thresholds' => [
            'queue_depth' => ['value' => 10, 'severity' => IncidentSeverity::MAJOR],
        ]]);

        $wouldBreach = OperationalThresholdEvaluation::evaluate($this->probeWithQueueDepth(50), new SaasResourceProbe());

        $this->assertSame(OperationalThresholdEvaluation::BREACHING, $wouldBreach['queue_depth']['verdict'],
            'premise: the live reading really is a breach, so the handed pass is what makes the difference');

        $asIfWithin = $wouldBreach;
        $asIfWithin['queue_depth']['verdict'] = OperationalThresholdEvaluation::WITHIN;

        $outcomes = (new OperationalThresholdWatch())->run(
            $this->probeWithQueueDepth(50),
            new SaasResourceProbe(),
            $asIfWithin
        );

        $this->assertSame([], $outcomes, 'the watch re-measured instead of using the pass it was handed');
        $this->assertSame(0, $this->incidents());
    }

    /**
     * AND A HANDED-IN PASS IS STILL FILTERED HERE. The caller is asked for EVERY reading so that it
     * can print them, so "it passed only breaches" is an assumption this class must not make: an
     * `unmeasurable` reading handed in must file nothing.
     */
    public function test_a_handed_in_pass_is_filtered_rather_than_trusted(): void
    {
        config(['platform_operations.thresholds' => [
            'queue_depth' => ['value' => 10, 'severity' => IncidentSeverity::MAJOR],
        ]]);

        $readings = OperationalThresholdEvaluation::evaluate(new SaasOperationsProbe(), new SaasResourceProbe());

        $this->assertSame(OperationalThresholdEvaluation::UNMEASURABLE, $readings['queue_depth']['verdict'],
            'premise: this suite runs a sync queue, so the reading handed in is an unmeasurable one');

        $outcomes = (new OperationalThresholdWatch())->run(null, null, $readings);

        $this->assertSame([], $outcomes, 'an unmeasurable reading handed in was acted on');
        $this->assertSame(0, $this->incidents());
    }

    /** The command measures once and hands that pass on, rather than making the watch measure again. */
    public function test_the_command_hands_its_own_single_pass_to_the_watch(): void
    {
        $code = $this->sourceWithoutComments('app/Console/Commands/WatchPlatformThresholds.php');

        $this->assertSame(1, substr_count($code, 'OperationalThresholdEvaluation::evaluate('),
            'the command measures more than once, so what it prints and what it files are '
            . 'statements about different moments');
        $this->assertStringContainsString('$watch->run(null, null, $readings)', $code,
            'the command does not hand its own pass to the watch, so the watch measures again');
    }

    /** The evaluation is the only source of a verdict the watch acts on, and only one verdict counts. */
    public function test_the_watch_acts_on_breaches_only(): void
    {
        $code = $this->sourceWithoutComments('app/Services/OperationalThresholdWatch.php');

        $this->assertStringContainsString('OperationalThresholdEvaluation::breaches(', $code,
            'the watch no longer takes its readings from the evaluation\'s breaching subset, so it '
            . 'may be judging figures itself or acting on an unmeasurable one');
        $this->assertStringNotContainsString(OperationalThresholdEvaluation::WITHIN, $code);
        $this->assertStringNotContainsString(OperationalThresholdEvaluation::UNMEASURABLE, $code);
    }
}
