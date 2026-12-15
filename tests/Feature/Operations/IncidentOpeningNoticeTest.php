<?php

namespace Tests\Feature\Operations;

use App\Models\User;
use App\Support\Operations\IncidentSeverity;
use App\Support\Operations\PlatformIncidentPolicy;
use App\Support\Operations\PlatformOperationsControls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `OPS-003` — TWO SCREENS SAY NOTHING OPENS AN INCIDENT BY ITSELF. KEEP THAT TRUE.
 * =================================================================================================
 *
 * THIS IS THE SAME DEFECT `PlatformIncidentPolicy::noAlertingNotice()` EXISTS BECAUSE OF, ONE LAYER
 * OUT, AND THIS LANE INTRODUCED IT. That method's docblock records what happened when `J42` made a
 * threshold configurable: *"the moment it does, 'No threshold is applied to any figure here' is
 * FALSE on three screens, with nothing going red"* — because the sentence was a CONSTANT while the
 * state behind it had become variable. Building the watch did it again: two surfaces state
 *
 *   - `platform_incidents/index`: *"Nothing opens an incident by itself. There is no threshold
 *     anywhere in this product…"*
 *   - the operator dashboard's link: *"Written by hand: nothing opens an incident by itself."*
 *
 * and both become false for a figure whose line AND severity the owner has recorded. Nothing in the
 * suite noticed, because the shipped configuration is empty and so every existing assertion was
 * driven on the branch that is still true.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * SO BOTH BRANCHES ARE DRIVEN, AND THE THIRD STATE IS THE ONE THAT MATTERS
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A one-branch test cannot tell a function of the state from a constant — that is this method's own
 * recorded lesson. And the question these sentences answer is NOT *"is a threshold configured"*: a
 * line with no severity beside it opens nothing, so a notice keyed on `isConfigured('thresholds')`
 * would start claiming the platform files its own incidents while it still could not file one.
 * There are three states and the two outer ones must read alike:
 *
 *   nothing configured        → nothing opens one by itself   (and the words must not change,
 *                               because the shipped product is what they describe)
 *   a line and no severity    → nothing opens one by itself
 *   a line AND a severity     → the platform may open one, and the sentence says so
 *
 * ONE READER, TWO SENTENCES. `noAlertingNotice()` exists because the same sentence turned out to
 * have two copies that had drifted; these two are different sentences for different places, so they
 * are two methods, and the CONDITION behind them is one reader call shared by both.
 */
final class IncidentOpeningNoticeTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LOG_URI = '/platform/incidents';

    /** The exact words today's product uses, which must survive unchanged on the unconfigured branch. */
    private const SHIPPED_LOG_PHRASE = 'Nothing opens an incident by itself';

    private const SHIPPED_DASHBOARD_PHRASE = 'nothing opens an incident by itself';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    private function operator(): User
    {
        $operator = $this->makePlatformAdmin();

        // `CLAUDE.md`: several handlers read the platform admin through a cached key.
        Cache::forget('admin_details');

        return User::find($operator->id);
    }

    private function logBody(): string
    {
        return (string) $this->actingAs($this->operator())->get(self::LOG_URI)->assertOk()->getContent();
    }

    private function dashboardBody(): string
    {
        return (string) $this->actingAs($this->operator())->get('/dashboard')->assertOk()->getContent();
    }

    private function configureBoth(): void
    {
        config(['platform_operations.thresholds' => [
            'queue_depth' => ['value' => 1, 'severity' => IncidentSeverity::MINOR],
        ]]);
    }

    /*
     * ---- the reader's own answer --------------------------------------------------------------- */

    /** Nothing can open an incident by itself in the shipped product. */
    public function test_nothing_can_open_an_incident_as_shipped(): void
    {
        $this->assertFalse(PlatformOperationsControls::anythingCanOpenAnIncident());
        $this->assertSame([], PlatformOperationsControls::figuresThatCanOpenAnIncident());
    }

    /**
     * A LINE WITH NO SEVERITY STILL CANNOT OPEN ONE, and this is the case a notice keyed on
     * "is a threshold configured" gets wrong.
     */
    public function test_a_line_without_a_severity_cannot_open_one(): void
    {
        config(['platform_operations.thresholds' => ['queue_depth' => 1]]);

        $this->assertTrue(PlatformOperationsControls::isConfigured('thresholds'),
            'premise: a threshold IS configured, which is exactly the state that must not flip the notice');
        $this->assertFalse(PlatformOperationsControls::anythingCanOpenAnIncident(),
            'a line with no severity beside it was reported as able to open an incident');
    }

    /** Both halves present: that figure, and only that figure, can open one. */
    public function test_a_line_and_a_severity_together_can_open_one(): void
    {
        $this->configureBoth();

        $this->assertTrue(PlatformOperationsControls::anythingCanOpenAnIncident());
        $this->assertSame(['queue_depth'], PlatformOperationsControls::figuresThatCanOpenAnIncident());
    }

    /*
     * ---- the two sentences, both branches ------------------------------------------------------ */

    /** The shipped words are unchanged, in the policy and on the screen. */
    public function test_the_shipped_branch_says_what_it_has_always_said(): void
    {
        $this->assertStringContainsString(self::SHIPPED_LOG_PHRASE, PlatformIncidentPolicy::howIncidentsAreOpenedNotice());
        $this->assertStringContainsString(self::SHIPPED_LOG_PHRASE, $this->logBody());
        $this->assertStringContainsString(self::SHIPPED_DASHBOARD_PHRASE, $this->dashboardBody());
    }

    /** A line with no severity does not change either sentence, because it changes no fact. */
    public function test_a_line_without_a_severity_leaves_both_sentences_alone(): void
    {
        config(['platform_operations.thresholds' => ['queue_depth' => 1]]);

        $this->assertStringContainsString(self::SHIPPED_LOG_PHRASE, $this->logBody());
        $this->assertStringContainsString(self::SHIPPED_DASHBOARD_PHRASE, $this->dashboardBody());
    }

    /**
     * ONCE BOTH ANSWERS EXIST, NEITHER SENTENCE MAY GO ON CLAIMING NOTHING OPENS ONE BY ITSELF —
     * and each must still say that nothing is SENT, which no configuration changes.
     */
    public function test_the_configured_branch_stops_claiming_nothing_opens_one(): void
    {
        $this->configureBoth();

        $notice = PlatformIncidentPolicy::howIncidentsAreOpenedNotice();
        $summary = PlatformIncidentPolicy::howIncidentsAreOpenedSummary();

        foreach ([$notice, $summary] as $sentence) {
            $this->assertStringNotContainsStringIgnoringCase(self::SHIPPED_DASHBOARD_PHRASE, $sentence,
                'a configured figure can open an incident and the sentence still says nothing does');
            $this->assertStringContainsString('sent', $sentence,
                'the half that no configuration changes — that nothing is sent to anybody — has been '
                . 'dropped from the configured branch, which is the half `D2` is about');
        }

        $log = $this->logBody();
        $dashboard = $this->dashboardBody();

        $this->assertStringNotContainsStringIgnoringCase(self::SHIPPED_DASHBOARD_PHRASE, $log,
            'the incident log still tells an operator that nothing opens an incident by itself');
        $this->assertStringNotContainsStringIgnoringCase(self::SHIPPED_DASHBOARD_PHRASE, $dashboard,
            'the operator dashboard still describes the log as written by hand');

        // Reachability: both screens really rendered, so the absences above are not absences of page.
        $this->assertStringContainsString('What this log is for', $log);
        $this->assertStringContainsString('Platform incidents', $dashboard);
    }

    /** Both sentences come from the policy, so a screen cannot grow a third copy that drifts. */
    public function test_neither_screen_holds_its_own_copy_of_either_sentence(): void
    {
        foreach ([
            'resources/views/superadmin/platform_incidents/index.blade.php',
            'resources/views/superadmin/dashboard.blade.php',
        ] as $view) {
            $source = preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents(base_path($view)));

            $this->assertStringNotContainsString(self::SHIPPED_LOG_PHRASE, (string) $source, sprintf(
                '%s holds a literal copy of a sentence whose truth depends on the configuration. '
                . 'That is the drift `PlatformIncidentPolicy::noAlertingNotice()` was created to '
                . 'stop after the same sentence turned out to exist in two places.',
                $view
            ));
        }
    }
}
