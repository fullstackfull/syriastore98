<?php

namespace Tests\Feature\Reports;

use App\Mail\ScheduledAnalyticsReport;
use App\Models\AnalyticsReportSchedule;
use App\Services\Reports\ScheduledReportRunner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-003` (d) — PAUSE AND RESUME A SCHEDULED REPORT.
 * =================================================================================================
 *
 * WHAT WAS WRONG. `analytics_report_schedules.is_active` has existed since ANA-003 and
 * `ScheduledReportRunner::runDue()` has always filtered on it, so the ENGINE could stop a schedule
 * from the day it shipped. No screen and no action ever set the column after creation: the only
 * control the merchant had was *Stop*, which DELETES the row. A merchant going on holiday, or
 * wanting to silence a daily report for a week, had to destroy the name, the period and the
 * cadence they had chosen and rebuild them afterwards from memory. The requirement row records it
 * as *"IMPLEMENTED BUT UNREACHABLE — which for this requirement is ABSENT"*.
 *
 * SO THE TESTS ARE ABOUT BEHAVIOUR, NOT ABOUT A COLUMN. Asserting `is_active === false` would pass
 * against a handler that writes the flag onto a row nothing reads. Every case here drives the
 * RUNNER either side of the change and asserts what it did or did not send, and the resume case
 * asserts the CONFIGURATION SURVIVED — which is the whole difference between pausing and the
 * delete that stands in for it today.
 *
 * ASSERT THROUGH `DB::table()`. `AnalyticsReportSchedule` is not in `config/tenancy.php`'s
 * `scoped_models`, so a bare `find()` reaches every tenant's rows and an "it did not change"
 * assertion would be about whichever row the id named. The raw read also sidesteps the
 * `Cachable` hazard for anybody who later makes the model cached.
 *
 * REFUSALS ARE KEYED ON THEIR REASON. A gateless handler's own "not found" branch is also a 302,
 * so a 302 from a missing row and a 302 from an ownership refusal are the same status and opposite
 * facts; the cross-tenant case asserts the flash AND that the victim's row is untouched AND that
 * the runner still sends it.
 *
 * MAIL IS FAKED so a send is a fact about the mailable rather than about MIME parts, the same
 * choice `ScheduledAnalyticsReportTest` makes and for the same reason.
 */
final class SchedulePauseAndResumeTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const SCREEN = '/analytics';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        Mail::fake();
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-20 09:00:00');
    }

    /** A schedule owned by this user in this store, DUE now. Ownership is set as properties, never filled. */
    private function schedule($owner, $store, array $attributes = []): AnalyticsReportSchedule
    {
        $row = new AnalyticsReportSchedule();
        $row->fill(array_merge([
            'name' => 'Weekly numbers',
            'period_key' => 'last_7_days',
            'frequency' => AnalyticsReportSchedule::FREQ_WEEKLY,
            'is_active' => true,
        ], $attributes));

        $row->store_id = $store->id;
        $row->created_by = $owner->id;
        $row->recipient_email = $owner->email;
        $row->next_due_at = $attributes['next_due_at'] ?? null;
        $row->save();

        return $row->fresh();
    }

    private function runner(): ScheduledReportRunner
    {
        return app(ScheduledReportRunner::class);
    }

    private function sentCount(): int
    {
        return Mail::sent(ScheduledAnalyticsReport::class)->count();
    }

    /** The row as the database holds it, with no model, no scope and no cache between. */
    private function rawRow(int $id): ?object
    {
        return DB::table('analytics_report_schedules')->where('id', $id)->first();
    }

    private function setActive($actor, int $id, int $active)
    {
        return $this->actingAs($actor->fresh())->post('/analytics/schedules/'.$id.'/active', [
            'active' => (string) $active,
        ]);
    }

    /**
     * THE PREMISE EVERY CASE BELOW RESTS ON: the runner really sends this schedule, so "it was not
     * sent" after a pause is a measurement and not a fixture that could never have fired.
     */
    public function test_premise_an_active_schedule_is_sent_by_the_runner(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->schedule($merchant, $store);

        $this->runner()->runDue($this->now());

        $this->assertSame(1, $this->sentCount(), 'premise: the fixture schedule is not sendable, so nothing below measures a pause');
    }

    public function test_pausing_stops_the_runner_sending_it(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $schedule = $this->schedule($merchant, $store);

        $response = $this->setActive($merchant, (int) $schedule->id, 0);

        $this->assertTrue($response->isRedirect(), 'the pause did not redirect back to the screen');
        $this->assertSame(__('Scheduled report paused.'), session('success'),
            'the pause did not confirm what it did (session error: '.json_encode(session('error')).')');

        $this->assertSame(0, (int) $this->rawRow((int) $schedule->id)->is_active, 'the row is still active');

        $this->runner()->runDue($this->now());

        $this->assertSame(0, $this->sentCount(), 'a paused schedule was still sent');
    }

    /**
     * THE POINT OF PAUSING RATHER THAN DELETING: the configuration comes back. A handler that
     * implemented pause by deleting and resume by re-creating would pass a flag assertion and fail
     * this one.
     */
    public function test_resuming_restores_the_send_and_the_configuration_is_unchanged(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $schedule = $this->schedule($merchant, $store, [
            'name' => 'Monday morning numbers',
            'period_key' => 'last_7_days',
            'frequency' => AnalyticsReportSchedule::FREQ_MONTHLY,
        ]);

        $before = $this->rawRow((int) $schedule->id);

        $this->setActive($merchant, (int) $schedule->id, 0);
        $response = $this->setActive($merchant, (int) $schedule->id, 1);

        $this->assertSame(__('Scheduled report resumed.'), session('success'), 'the resume did not confirm what it did');

        $after = $this->rawRow((int) $schedule->id);

        $this->assertSame(1, (int) $after->is_active, 'the row did not come back');

        foreach (['id', 'name', 'period_key', 'period_from', 'period_to', 'frequency', 'recipient_email', 'store_id', 'created_by'] as $column) {
            $this->assertSame($before->{$column}, $after->{$column},
                "pausing and resuming changed `{$column}`, so the configuration did not survive");
        }

        $this->runner()->runDue($this->now());

        $this->assertSame(1, $this->sentCount(), 'a resumed schedule was not sent');
    }

    /** Pressing pause twice is the same instruction twice, not an error and not a toggle back on. */
    public function test_pausing_an_already_paused_schedule_leaves_it_paused(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $schedule = $this->schedule($merchant, $store);

        $this->setActive($merchant, (int) $schedule->id, 0);
        $this->setActive($merchant, (int) $schedule->id, 0);

        $this->assertSame(0, (int) $this->rawRow((int) $schedule->id)->is_active,
            'a second pause turned the schedule back on, so the control is a blind toggle');

        $this->runner()->runDue($this->now());

        $this->assertSame(0, $this->sentCount(), 'a twice-paused schedule was sent');
    }

    /**
     * OWNERSHIP. `analytics_report_schedules` is in no global scope, so a bare `find()` here would
     * let one merchant silence another's report by guessing an id — the pattern CLAUDE.md names as
     * the most productive defect class in this codebase.
     */
    public function test_a_merchant_cannot_pause_another_stores_schedule(): void
    {
        [$mine] = $this->makeTenant();
        [$theirs, $theirStore] = $this->makeTenant();

        $victim = $this->schedule($theirs, $theirStore);

        $response = $this->setActive($mine, (int) $victim->id, 0);

        $this->assertTrue($response->isRedirect(), 'the cross-tenant attempt did not redirect');
        $this->assertSame(__('Scheduled report not found.'), session('error'),
            'the refusal did not give the reason only the ownership predicate produces');

        $this->assertSame(1, (int) $this->rawRow((int) $victim->id)->is_active,
            'one merchant paused another store\'s scheduled report');

        $this->runner()->runDue($this->now());

        $this->assertSame(1, $this->sentCount(), 'the victim\'s report stopped being sent');
    }

    /**
     * A COLLEAGUE IN THE SAME STORE IS NOT THE OWNER EITHER. `forCurrentPrincipal()` scopes to the
     * store AND to the employee, because a schedule is one person's standing request and its
     * recipient is that person's own address.
     */
    public function test_a_colleague_in_the_same_store_cannot_pause_another_employees_schedule(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $colleague = $this->makeStaff($merchant);
        $this->grantPermission($colleague, 'Manage Reports');

        $victim = $this->schedule($merchant, $store);

        $response = $this->setActive($colleague, (int) $victim->id, 0);

        $this->assertSame(__('Scheduled report not found.'), session('error'),
            'a colleague\'s refusal did not come from the ownership predicate');
        $this->assertSame(1, (int) $this->rawRow((int) $victim->id)->is_active,
            'a colleague paused another employee\'s scheduled report');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The screen
     * ---------------------------------------------------------------------------------------------
     */

    /** Raw body with whitespace collapsed — `strip_tags()` eats this layout's inline scripts. */
    private function body($response): string
    {
        return (string) preg_replace('/\s+/', ' ', (string) $response->getContent());
    }

    /**
     * Is `$word` the whole text of some element on the page?
     *
     * A PLAIN `str_contains` IS THE WRONG ORACLE IN BOTH DIRECTIONS HERE, which the first run of
     * this file showed: the button's text is on its own source line, so the collapsed body reads
     * `> Pause <` and `>Pause<` finds nothing — a control that IS on the page read as absent. And
     * a bare `Pause` would be satisfied by the `Pausing keeps the name…` sentence two elements
     * below, so the ABSENCE half would be permanently false. The boundaries are the tags.
     */
    private function offersControl(string $word, string $body): bool
    {
        return (bool) preg_match('/>\s*'.preg_quote($word, '/').'\s*</u', $body);
    }

    public function test_the_screen_offers_pause_for_an_active_schedule_and_resume_for_a_paused_one(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $schedule = $this->schedule($merchant, $store);

        $active = $this->body($this->actingAs($merchant->fresh())->get(self::SCREEN));

        $this->assertStringContainsString('/analytics/schedules/'.$schedule->id.'/active', $active,
            'the schedule row carries no pause control at all');
        $this->assertTrue($this->offersControl(__('Pause'), $active), 'an active schedule is not offered Pause');
        $this->assertFalse($this->offersControl(__('Resume'), $active), 'an active schedule is offered Resume');

        $this->setActive($merchant, (int) $schedule->id, 0);

        $paused = $this->body($this->actingAs($merchant->fresh())->get(self::SCREEN));

        $this->assertTrue($this->offersControl(__('Resume'), $paused), 'a paused schedule is not offered Resume');
        $this->assertFalse($this->offersControl(__('Pause'), $paused), 'a paused schedule is still offered Pause');
    }

    /**
     * THE REQUIREMENT'S OWN WORDS: *"a paused state shown in the Last sent column so a dormant row
     * does not read as live"*. Both halves are asserted, because the sentence is only a disclosure
     * if the ACTIVE row does not carry it too.
     */
    public function test_the_last_sent_column_tells_a_paused_schedule_from_one_that_has_simply_not_fired(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $schedule = $this->schedule($merchant, $store);

        $neverFired = $this->body($this->actingAs($merchant->fresh())->get(self::SCREEN));

        $this->assertStringContainsString(__('Never sent yet'), $neverFired,
            'premise: an unfired schedule says so, which is the state a paused one must be distinguishable from');
        $this->assertStringNotContainsString(__('Paused — not being sent'), $neverFired,
            'an active schedule that has never fired is described as paused');

        $this->setActive($merchant, (int) $schedule->id, 0);

        $pausedBody = $this->body($this->actingAs($merchant->fresh())->get(self::SCREEN));

        $this->assertStringContainsString(__('Paused — not being sent'), $pausedBody,
            'a paused schedule is indistinguishable from one that has simply not fired yet');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The door
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_staff_member_with_no_report_permission_cannot_pause(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $schedule = $this->schedule($merchant, $store);

        $outsider = $this->makeStaff($merchant);
        $this->assertFalse($outsider->isAbleTo('Manage Reports'), 'premise: the staff member holds no report permission');

        $this->setActive($outsider, (int) $schedule->id, 0);

        $this->assertSame(1, (int) $this->rawRow((int) $schedule->id)->is_active,
            'a staff member who may not read the figures paused a report about them');
    }

    public function test_the_action_is_named_in_the_report_permission_map(): void
    {
        $this->assertArrayHasKey(
            'setScheduleActive',
            \App\Http\Middleware\ReportPermission::ACTIONS,
            'the pause action leans on the map\'s fail-closed fallback rather than naming its permission, '
            .'which is a gate nobody can find by reading the map'
        );
    }

    public function test_the_controls_words_exist_in_arabic(): void
    {
        $english = json_decode((string) file_get_contents(base_path('resources/lang/en.json')), true);
        $arabic = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        foreach ([
            'Pause',
            'Resume',
            'Paused — not being sent',
            'Scheduled report paused.',
            'Scheduled report resumed.',
            'Pausing keeps the name, the period and the cadence; stopping deletes them.',
        ] as $key) {
            $this->assertArrayHasKey($key, $english, "the English file has no key for: {$key}");
            $this->assertArrayHasKey($key, $arabic, "an Arabic merchant would be shown English for: {$key}");
            $this->assertNotSame('', trim((string) $arabic[$key]), "the Arabic key is empty for: {$key}");
            $this->assertNotSame($english[$key], $arabic[$key], "the Arabic key is the English string for: {$key}");
        }
    }
}
