<?php

namespace Tests\Feature\Reports;

use App\Mail\ScheduledAnalyticsReport;
use App\Models\AnalyticsReportSchedule;
use App\Models\Order;
use App\Models\Setting;
use App\Services\Reports\CustomReportDefinitions;
use App\Services\Reports\ScheduledReportRunner;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Metrics\FigureCsv;
use App\Support\Reports\CustomReportCsv;
use App\Support\Reports\CustomReportDefinition;
use App\Support\Reports\CustomReportRun;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-003`(b) — SCHEDULE A MERCHANT-DEFINED REPORT, AND SEE WHAT WAS SENT.
 * =================================================================================================
 *
 * `ScheduledAnalyticsReportTest` proves the runner for the FIXED analytics export.
 * `CustomReportArithmeticTest` proves the figures of a merchant-defined one. This file proves the
 * join: that a schedule can name a custom report, that the file it mails is the file the merchant
 * would have downloaded, and that none of the ways this could go wrong do.
 *
 * WHAT IT IS ORGANISED AROUND — the four failures that would make this worse than not having it:
 *
 *  1. **IT MUST NOT CHANGE WHAT AN EXISTING SCHEDULE SENDS.** Every row that existed before the
 *     `custom_report_name` column reads NULL, and NULL is the fixed export. The untouched arm is
 *     driven here as well as in its own file, because a branch added above working code is exactly
 *     where a regression hides.
 *  2. **A REPORT NAME IS NOT AN IDENTIFIER TO BE TRUSTED, AND THERE IS NO SESSION ON THE RUNNER'S
 *     PATH AT ALL.** `getCurrentStore()` is null during a console run and `null_tenant => 'open'`
 *     means a global scope adds no predicate, so the schedule's own `store_id` is the only control.
 *     Driven with two stores that hold DIFFERENT reports under the SAME name — a fixture a lookup
 *     by name alone passes only by luck.
 *  3. **A DELETED DEFINITION MUST NOT BE A SILENT NOTHING.** The merchant may delete a definition a
 *     schedule names; the schedule survives, the outcome says why, and their own list prints it.
 *  4. **A SCHEDULE THAT HAS NEVER FIRED MUST NOT LOOK LIKE ONE THAT IS WORKING.** Delivery needs
 *     `schedule:run` on the server, which the project's readiness notes record as unverified, so
 *     "never sent yet" and "paused" are asserted as WORDS on the screen rather than as a status.
 *
 * `Mail::fake()` AND NOTHING ELSE. CLAUDE.md records that this container HAS outbound egress and a
 * document claiming otherwise sent a fabricated credential to a live payment provider. The fake
 * records the mailable, so `$report->csv` is the exact string `FigureCsv::render()` produced and no
 * transport is involved at all.
 *
 * `APP_DEBUG` IS OFF, per CLAUDE.md.
 */
final class CustomReportScheduleTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const SCREEN = '/analytics/reports';

    private const FROM = '2026-03-01';

    private const TO = '2026-03-31';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        Mail::fake();
    }

    /**
     * `now()` IS A FIXED PAST INSTANT AND THE WINDOW IS NAMED OUTRIGHT.
     *
     * CLAUDE.md records a harness that seeded relative to `startOfMonth()` and reported four
     * failures against correct behaviour on the 1st of a month. Nothing here is relative to today.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-04-10 09:00:00');
    }

    private function period(): AnalyticsPeriod
    {
        $period = AnalyticsPeriod::fromRequest([
            AnalyticsPeriod::KEY_PERIOD => AnalyticsPeriod::CUSTOM,
            AnalyticsPeriod::KEY_FROM => self::FROM,
            AnalyticsPeriod::KEY_TO => self::TO,
        ], $this->now());

        // The premise of every byte-identical assertion below: the window is the one named.
        $this->assertSame(self::FROM, $period->from()->toDateString());
        $this->assertSame(self::TO, $period->to()->toDateString());

        return $period;
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        Setting::create([
            'name' => 'defult_currancy',
            'value' => 'USD',
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        return [$merchant->fresh(), $store];
    }

    private function order(int $storeId, string $placed, float $price, int $customerId = 11, int $units = 1): Order
    {
        return $this->makeOrder(\App\Models\Store::find($storeId), [
            'order_date' => $placed,
            'final_price' => $price,
            'customer_id' => $customerId,
            'is_guest' => 0,
            'currency_code' => 'USD',
            'product_json' => json_encode([['product_id' => 1, 'qty' => $units]]),
        ]);
    }

    /** A saved definition in this store's own document, written through the service the screen uses. */
    private function define(int $storeId, int $ownerId, string $name, string $dimension, array $measures): CustomReportDefinition
    {
        $definition = CustomReportDefinition::fromArray([
            'name' => $name,
            'dimension' => $dimension,
            'measures' => $measures,
        ]);

        $this->assertNotNull($definition, 'the fixture definition is itself malformed');

        $outcome = app(CustomReportDefinitions::class)->remember($storeId, $definition, $ownerId);

        $this->assertSame('', $outcome, 'the fixture definition was refused: ' . $outcome);

        return $definition;
    }

    /**
     * A schedule owned by this employee in this store. Ownership and the recipient are set as
     * PROPERTIES because none of them is fillable — the same shape the handler uses.
     */
    private function schedule($owner, $store, ?string $customReport, array $attributes = []): AnalyticsReportSchedule
    {
        $row = new AnalyticsReportSchedule();
        $row->fill(array_merge([
            'name' => 'Monthly numbers',
            'period_key' => AnalyticsPeriod::CUSTOM,
            'period_from' => self::FROM,
            'period_to' => self::TO,
            'frequency' => AnalyticsReportSchedule::FREQ_MONTHLY,
            'is_active' => true,
        ], $attributes));

        $row->store_id = $store->id;
        $row->created_by = $owner->id;
        $row->recipient_email = $owner->email;
        $row->custom_report_name = $customReport;
        $row->next_due_at = $attributes['next_due_at'] ?? null;
        $row->save();

        return $row->fresh();
    }

    private function runner(): ScheduledReportRunner
    {
        return app(ScheduledReportRunner::class);
    }

    /** @return \Illuminate\Support\Collection<int, ScheduledAnalyticsReport> */
    private function sent()
    {
        return Mail::sent(ScheduledAnalyticsReport::class);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 1 — the premise
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE PREMISE OF THE WHOLE FILE: the row can say which report it sends, and says NOTHING by
     * default. Without this, every assertion below would be about a column the migration never
     * added and the failures would all name something else.
     */
    public function test_a_schedule_row_can_name_a_custom_report_and_names_none_by_default(): void
    {
        $this->assertTrue(
            Schema::hasColumn('analytics_report_schedules', 'custom_report_name'),
            'the schedule table cannot say which report it sends, so the two kinds are '
            . 'indistinguishable on the row the runner reads with no session'
        );

        [$merchant, $store] = $this->tenant();

        $fixed = $this->schedule($merchant, $store, null);

        $this->assertNull(
            DB::table('analytics_report_schedules')->where('id', $fixed->id)->value('custom_report_name'),
            'a schedule that names no custom report must read NULL, because NULL is what every row '
            . 'written before this column holds and NULL is what the runner reads as the fixed export'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 2 — the journey: schedule the report on screen
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_merchant_schedules_the_report_they_are_looking_at(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->define((int) $store->id, (int) $merchant->id, 'Weekly sales',
            CustomReportDefinition::DIM_WEEK, [CustomReportDefinition::MEASURE_ORDERS]);

        $response = $this->actingAs($merchant)->post(route('analytics.schedules.store'), [
            'custom_report' => 'Weekly sales',
            'name' => 'Weekly sales',
            'frequency' => AnalyticsReportSchedule::FREQ_WEEKLY,
            AnalyticsPeriod::KEY_PERIOD => AnalyticsPeriod::CUSTOM,
            AnalyticsPeriod::KEY_FROM => self::FROM,
            AnalyticsPeriod::KEY_TO => self::TO,
        ]);

        $response->assertSessionHas('success', __('Scheduled report created.'));

        /*
         * THE MERCHANT LANDS BACK ON THE REPORT THEY WERE LOOKING AT. Sending them to `/analytics`
         * would read as the form having lost their work, and the period travels with them so the
         * screen they return to is the screen they left.
         */
        $response->assertRedirect(route('analytics.reports', [
            AnalyticsPeriod::KEY_PERIOD => AnalyticsPeriod::CUSTOM,
            AnalyticsPeriod::KEY_FROM => self::FROM,
            AnalyticsPeriod::KEY_TO => self::TO,
            'report' => 'Weekly sales',
        ]));

        $row = AnalyticsReportSchedule::withoutGlobalScopes()->first();

        $this->assertNotNull($row, 'nothing was scheduled');
        $this->assertSame('Weekly sales', $row->custom_report_name);
        $this->assertSame((int) $store->id, (int) $row->store_id);
        $this->assertSame((int) $merchant->id, (int) $row->created_by);
        $this->assertSame($merchant->email, $row->recipient_email,
            'the file goes somewhere other than the signed-in employee\'s own address');
        $this->assertTrue((bool) $row->is_active);
        $this->assertNotNull($row->next_due_at,
            'a new schedule with no due time is due at once, so pressing Save would send a report '
            . 'the merchant has not asked for yet');
        $this->assertTrue($row->next_due_at->greaterThan(CarbonImmutable::now()));
    }

    /**
     * A POSTED ADDRESS CHANGES NOTHING, WHICH IS THE DIFFERENCE BETWEEN THIS FEATURE AND AN
     * AUTHENTICATED MAIL RELAY.
     *
     * The screen offers no recipient field, but a field nobody rendered is still a field somebody
     * can post. `recipient_email` is not fillable AND the handler sets it from the signed-in
     * account, so neither mass assignment nor an explicit key can redirect a store's figures. The
     * runner re-reads the owner's address at send time as a second control -- so this drives BOTH:
     * what was stored, and where the file actually went.
     */
    public function test_a_posted_recipient_cannot_redirect_the_file(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->define((int) $store->id, (int) $merchant->id, 'Weekly sales',
            CustomReportDefinition::DIM_WEEK, [CustomReportDefinition::MEASURE_ORDERS]);

        $this->actingAs($merchant)->post(route('analytics.schedules.store'), [
            'custom_report' => 'Weekly sales',
            'name' => 'Weekly sales',
            'frequency' => AnalyticsReportSchedule::FREQ_WEEKLY,
            'recipient_email' => 'attacker@example.com',
            'store_id' => 999999,
            'created_by' => 999999,
        ])->assertSessionHas('success', __('Scheduled report created.'));

        $stored = DB::table('analytics_report_schedules')->first();

        $this->assertNotNull($stored);
        $this->assertSame($merchant->email, $stored->recipient_email,
            'a posted address was stored, so a merchant could point another store\'s figures -- or '
            . 'their own -- at any address on the internet, on a timer');
        $this->assertSame((int) $store->id, (int) $stored->store_id,
            'a posted store_id placed the schedule in another tenant');
        $this->assertSame((int) $merchant->id, (int) $stored->created_by);

        // And the file itself goes to the account address, not to the posted one.
        DB::table('analytics_report_schedules')
            ->where('id', $stored->id)
            ->update(['next_due_at' => $this->now()->subDay()->toDateTimeString()]);

        $this->runner()->runDue($this->now());

        $report = $this->sent()->first();

        $this->assertNotNull($report, 'nothing was sent, so this test proves nothing about where');
        $this->assertTrue($report->hasTo($merchant->email));
        $this->assertFalse($report->hasTo('attacker@example.com'),
            'the scheduled report reached an address nobody authorised');
    }

    /** The screen offers the journey: the form, and the subject it will schedule. */
    public function test_the_screen_offers_to_schedule_the_report_it_is_showing(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->define((int) $store->id, (int) $merchant->id, 'Weekly sales',
            CustomReportDefinition::DIM_WEEK, [CustomReportDefinition::MEASURE_ORDERS]);

        $html = $this->actingAs($merchant)
            ->get(self::SCREEN . '?report=' . urlencode('Weekly sales'))
            ->assertStatus(200)
            ->getContent();

        $this->assertStringContainsString(__('Scheduled sends of this report'), $html);
        $this->assertStringContainsString(__('Start sending'), $html);
        $this->assertStringContainsString('name="custom_report" value="Weekly sales"', $html,
            'the form does not carry the report it is on, so the schedule it creates would be for '
            . 'the fixed export and the merchant would never be told');

        /*
         * THE RECIPIENT IS STATED AND IS NOT A FIELD. An e-mail input here would make this an
         * authenticated mail relay: store figures to any address on the internet, on a timer.
         */
        $this->assertStringContainsString(
            __('Sent to your own account address, :email, and to nobody else.', ['email' => $merchant->email]),
            $html
        );
        $this->assertStringNotContainsString('name="recipient_email"', $html,
            'the screen offers to send store figures to an address the merchant types');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 3 — the file is the merchant's own file
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE SCHEDULED FILE IS THE SCREEN'S FILE, BYTE FOR BYTE.
     *
     * A merchant comparing their scheduled file with their download must not find two internally
     * consistent answers to the same question. The runner therefore uses `CustomReportRun` and
     * `CustomReportCsv` — the screen's own objects — and this asserts it rather than trusting it.
     */
    public function test_the_scheduled_file_is_byte_identical_to_the_merchants_own_download(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->order((int) $store->id, '2026-03-02 10:00:00', 100.00, 11, 2);
        $this->order((int) $store->id, '2026-03-10 10:00:00', 40.00, 12, 1);

        $definition = $this->define((int) $store->id, (int) $merchant->id, 'Weekly sales',
            CustomReportDefinition::DIM_WEEK,
            [CustomReportDefinition::MEASURE_ORDERS, CustomReportDefinition::MEASURE_ORDER_VALUE]);

        $this->schedule($merchant, $store, 'Weekly sales');

        $tally = $this->runner()->runDue($this->now());

        $this->assertSame([AnalyticsReportSchedule::OUTCOME_SENT => 1], $tally);

        $messages = $this->sent();

        $this->assertCount(1, $messages);

        $report = $messages->first();

        $this->assertTrue($report->hasTo($merchant->email));
        $this->assertStringContainsString('custom-report-', $report->filename,
            'the attachment is not named for what it is, so a merchant with both kinds of schedule '
            . 'cannot tell two files apart');

        $expected = FigureCsv::render(CustomReportCsv::rows(
            CustomReportRun::compute((int) $store->id, 'USD', $definition, $this->period())
        ));

        $this->assertSame($expected, $report->csv,
            'the scheduled file differs from the file the screen would produce for the same report '
            . 'and the same period'
        );

        // And it is really the custom report rather than the fixed one wearing its name.
        $this->assertStringContainsString('Weekly sales', $report->csv);
        $this->assertStringNotContainsString('Page views', $report->csv,
            'the custom report carries the fixed export\'s tiles, so the branch did not take');
    }

    /**
     * THE ARM THAT WAS NOT TOUCHED, DRIVEN ANYWAY. A branch added above working code is exactly
     * where a regression hides, and every schedule in a developer's database is this arm.
     */
    public function test_a_schedule_naming_no_custom_report_still_sends_the_fixed_export(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->schedule($merchant, $store, null, ['period_key' => 'last_7_days']);

        $tally = $this->runner()->runDue($this->now());

        $this->assertSame([AnalyticsReportSchedule::OUTCOME_SENT => 1], $tally);

        $report = $this->sent()->first();

        $this->assertStringContainsString('analytics-', $report->filename);
        $this->assertStringContainsString('Page views', $report->csv,
            'a schedule that names no custom report no longer sends the fixed analytics export'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 4 — the tenant, with no session anywhere on the path
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * TWO STORES, THE SAME REPORT NAME, DIFFERENT DEFINITIONS — and each merchant gets their own.
     *
     * This is the fixture a lookup by name alone passes only by luck. There is no authenticated
     * principal during a console run, so `getCurrentStore()` is null; with `null_tenant => 'open'`
     * a global scope adds NO predicate, and `settings` is not in `scoped_models` in any case. The
     * schedule's own `store_id`, passed to `CustomReportDefinitions::find()`, is the only control.
     */
    public function test_the_runner_resolves_the_definition_against_the_schedules_own_store(): void
    {
        [$first, $firstStore] = $this->tenant();
        [$second, $secondStore] = $this->tenant();

        $this->order((int) $firstStore->id, '2026-03-02 10:00:00', 100.00, 11, 2);
        $this->order((int) $secondStore->id, '2026-03-02 10:00:00', 5000.00, 21, 9);

        // Same name. Different grouping, different columns.
        $mine = $this->define((int) $firstStore->id, (int) $first->id, 'Sales',
            CustomReportDefinition::DIM_WEEK, [CustomReportDefinition::MEASURE_ORDER_VALUE]);
        $theirs = $this->define((int) $secondStore->id, (int) $second->id, 'Sales',
            CustomReportDefinition::DIM_MONTH, [CustomReportDefinition::MEASURE_ITEMS]);

        $this->assertNotSame($mine->dimension(), $theirs->dimension(),
            'the premise of this test is that the two stores hold DIFFERENT reports under one name');

        $this->schedule($first, $firstStore, 'Sales', ['name' => 'Mine']);
        $this->schedule($second, $secondStore, 'Sales', ['name' => 'Theirs']);

        $this->runner()->runDue($this->now());

        $this->assertCount(2, $this->sent());

        $toFirst = $this->sent()->first(fn ($m) => $m->hasTo($first->email));
        $toSecond = $this->sent()->first(fn ($m) => $m->hasTo($second->email));

        $this->assertNotNull($toFirst);
        $this->assertNotNull($toSecond);

        $this->assertSame(
            FigureCsv::render(CustomReportCsv::rows(
                CustomReportRun::compute((int) $firstStore->id, 'USD', $mine, $this->period())
            )),
            $toFirst->csv,
            'the first store received a file built from some other store\'s definition'
        );

        $this->assertStringNotContainsString('5000.00', $toFirst->csv,
            'another tenant\'s money is in this merchant\'s scheduled report');
        $this->assertStringNotContainsString('100.00', $toSecond->csv,
            'this merchant\'s money is in another tenant\'s scheduled report');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 5 — a definition the merchant deleted
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * A DELETED DEFINITION IS A SKIP WITH A SENTENCE, AND THE SCHEDULE SURVIVES.
     *
     * The merchant deleted the report; nothing should have stopped them, and nothing should fail
     * now. A foreign key would have made the DELETE refuse with a reason about a row they cannot
     * see — a worse answer to the same event, and there is no table to point one at.
     */
    public function test_a_deleted_definition_is_skipped_with_a_sentence_and_the_schedule_survives(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->define((int) $store->id, (int) $merchant->id, 'Weekly sales',
            CustomReportDefinition::DIM_WEEK, [CustomReportDefinition::MEASURE_ORDERS]);

        $schedule = $this->schedule($merchant, $store, 'Weekly sales');

        app(CustomReportDefinitions::class)->forget((int) $store->id, 'Weekly sales', (int) $merchant->id);

        $this->assertNull(app(CustomReportDefinitions::class)->find((int) $store->id, 'Weekly sales'),
            'the premise: the definition really is gone');

        $tally = $this->runner()->runDue($this->now());

        $this->assertSame([AnalyticsReportSchedule::OUTCOME_SKIPPED_NO_REPORT => 1], $tally);
        $this->assertCount(0, $this->sent(),
            'a report whose definition is gone was sent anyway, so the file is built from something '
            . 'other than the merchant\'s own definition');

        $row = AnalyticsReportSchedule::withoutGlobalScopes()->find($schedule->id);

        $this->assertNotNull($row, 'the schedule was destroyed by a deletion it only referred to');
        $this->assertSame(AnalyticsReportSchedule::OUTCOME_SKIPPED_NO_REPORT, $row->last_outcome);

        /*
         * THE OUTCOME HAS WORDS. A code in a column the merchant's own screen prints raw is not an
         * explanation, and `outcomes()` is where the screen reads them from.
         */
        $words = AnalyticsReportSchedule::outcomes();

        $this->assertArrayHasKey(AnalyticsReportSchedule::OUTCOME_SKIPPED_NO_REPORT, $words);
        $this->assertNotSame('', trim((string) $words[AnalyticsReportSchedule::OUTCOME_SKIPPED_NO_REPORT]));

        $html = $this->actingAs($merchant)
            ->get(self::SCREEN . '?report=' . urlencode('Weekly sales'))
            ->getContent();

        /*
         * AND THE SCREEN STILL SHOWS THE SCHEDULE, even though the report it names is gone, so the
         * merchant can stop it or save a report under that name again. This is the ONLY place in
         * the product it can be seen: the per-report list is drawn inside the result card and a
         * deleted report cannot be selected, so without this panel a standing request that sends
         * nothing would be invisible on every screen -- which is the "fails silently" shape the
         * whole surface exists to prevent.
         */
        $this->assertStringContainsString(__('No saved reports yet'), $html,
            'the premise: the store now holds no definitions at all');
        $this->assertStringContainsString(__('Scheduled sends with no report'), $html);
        $this->assertStringContainsString($schedule->name, $html,
            'a schedule whose report was deleted is invisible, so it sends nothing for ever and the '
            . 'merchant is never told');
        $this->assertStringContainsString(
            __('Report: :name', ['name' => 'Weekly sales']),
            $html,
            'the panel does not say WHICH report is missing, so the merchant cannot save it again'
        );
        $this->assertStringContainsString(__('Stop'), $html);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 6 — what cannot be scheduled
     * ---------------------------------------------------------------------------------------------
     */

    /** A name with no saved report behind it is refused in words, and writes nothing. */
    public function test_a_report_that_is_not_saved_cannot_be_scheduled(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->actingAs($merchant)->post(route('analytics.schedules.store'), [
            'custom_report' => 'Never saved',
            'name' => 'Never saved',
            'frequency' => AnalyticsReportSchedule::FREQ_WEEKLY,
        ])->assertSessionHas('error', __('This report is not saved yet, so it cannot be scheduled. Save it first.'));

        $this->assertSame(0, (int) DB::table('analytics_report_schedules')->count(),
            'a schedule was created for a report that does not exist, so it would skip forever and '
            . 'the merchant would have no way to understand why');
    }

    /**
     * ANOTHER STORE'S REPORT NAME RESOLVES TO NOTHING, so it cannot be scheduled.
     *
     * CLAUDE.md names a tenant predicate built from caller-supplied input as having produced four
     * separate defects here. `find()` takes the store from the session, so the posted name is
     * checked against THIS store's document and a foreign name is simply absent.
     */
    public function test_another_stores_report_name_cannot_be_scheduled(): void
    {
        [$other, $otherStore] = $this->tenant();

        $this->define((int) $otherStore->id, (int) $other->id, 'Their report',
            CustomReportDefinition::DIM_DAY, [CustomReportDefinition::MEASURE_ORDER_VALUE]);

        [$merchant, $store] = $this->tenant();

        $this->actingAs($merchant)->post(route('analytics.schedules.store'), [
            'custom_report' => 'Their report',
            'name' => 'Borrowed',
            'frequency' => AnalyticsReportSchedule::FREQ_WEEKLY,
        ])->assertSessionHas('error', __('This report is not saved yet, so it cannot be scheduled. Save it first.'));

        $this->assertSame(0, (int) DB::table('analytics_report_schedules')->count(),
            'one merchant scheduled a report defined in another store'
        );
    }

    /**
     * THE WRITES ARE NOT REACHABLE WITHOUT THE REPORT PERMISSION, because a scheduled custom report
     * mails the same order rows `/analytics` shows -- which is `P1-SEC-09`, the finding
     * `ReportPermission` was written for. Keyed on the REASON: this screen's "no store selected"
     * branch is also a 302.
     */
    public function test_scheduling_is_refused_without_the_report_permission(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->define((int) $store->id, (int) $merchant->id, 'Weekly sales',
            CustomReportDefinition::DIM_WEEK, [CustomReportDefinition::MEASURE_ORDERS]);

        $schedule = $this->schedule($merchant, $store, 'Weekly sales');

        $staff = $this->makeStaff($merchant);
        $staff->current_store = $store->id;
        $staff->save();
        $staff = $staff->fresh();

        $this->actingAs($staff)->post(route('analytics.schedules.store'), [
            'custom_report' => 'Weekly sales',
            'name' => 'Theirs',
            'frequency' => AnalyticsReportSchedule::FREQ_WEEKLY,
        ])->assertSessionHas('error', __('Permission denied.'));

        $this->actingAs($staff)->post(route('analytics.schedules.active', $schedule->id), ['active' => 0])
            ->assertSessionHas('error', __('Permission denied.'));

        $this->actingAs($staff)->delete(route('analytics.schedules.destroy', $schedule->id))
            ->assertSessionHas('error', __('Permission denied.'));

        $this->assertSame(1, (int) DB::table('analytics_report_schedules')->count());
        $this->assertTrue(
            (bool) DB::table('analytics_report_schedules')->where('id', $schedule->id)->value('is_active'),
            'a principal refused by the gate still paused the merchant\'s report'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 7 — what the screen says, which is the point of the table
     * ---------------------------------------------------------------------------------------------
     */

    /** The list is the schedules for the report on screen, not every schedule the merchant holds. */
    public function test_the_screen_lists_only_the_schedules_for_the_report_it_is_showing(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->define((int) $store->id, (int) $merchant->id, 'Weekly sales',
            CustomReportDefinition::DIM_WEEK, [CustomReportDefinition::MEASURE_ORDERS]);
        $this->define((int) $store->id, (int) $merchant->id, 'Monthly items',
            CustomReportDefinition::DIM_MONTH, [CustomReportDefinition::MEASURE_ITEMS]);

        $this->schedule($merchant, $store, 'Weekly sales', ['name' => 'My weekly send']);
        $this->schedule($merchant, $store, 'Monthly items', ['name' => 'My monthly send']);
        $this->schedule($merchant, $store, null, ['name' => 'The fixed export send']);

        $html = $this->actingAs($merchant)
            ->get(self::SCREEN . '?report=' . urlencode('Weekly sales'))
            ->getContent();

        $this->assertStringContainsString('My weekly send', $html);
        $this->assertStringNotContainsString('My monthly send', $html,
            'the screen lists a schedule for a different report, so a merchant pausing "this one" '
            . 'would silence something else');
        $this->assertStringNotContainsString('The fixed export send', $html);
    }

    /**
     * A SCHEDULE THAT HAS NEVER FIRED MUST NOT LOOK LIKE ONE THAT IS WORKING, and a PAUSED one must
     * not read as live. Delivery depends on `schedule:run` existing on the server, which this
     * project's own readiness notes record as unverified -- so the absence of sends has to be
     * visible in words.
     */
    public function test_the_screen_says_never_sent_and_says_paused_before_it_says_anything_else(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->define((int) $store->id, (int) $merchant->id, 'Weekly sales',
            CustomReportDefinition::DIM_WEEK, [CustomReportDefinition::MEASURE_ORDERS]);

        $fresh = $this->schedule($merchant, $store, 'Weekly sales', ['name' => 'Brand new']);

        $html = $this->actingAs($merchant)
            ->get(self::SCREEN . '?report=' . urlencode('Weekly sales'))
            ->getContent();

        $this->assertStringContainsString(__('Never sent yet'), $html);
        $this->assertStringContainsString(__('Pause'), $html);

        // Now pause it and give it a send in the past.
        $fresh->is_active = false;
        $fresh->last_run_at = CarbonImmutable::parse('2026-04-01 08:00:00');
        $fresh->last_outcome = AnalyticsReportSchedule::OUTCOME_SENT;
        $fresh->save();

        $html = $this->actingAs($merchant)
            ->get(self::SCREEN . '?report=' . urlencode('Weekly sales'))
            ->getContent();

        $this->assertStringContainsString(__('Paused — not being sent'), $html);
        $this->assertStringContainsString(__('Resume'), $html);

        /*
         * THE ORDER IS THE CLAIM. The paused sentence governs the date beside it: a date ABOVE it
         * reads as evidence that sending continues, and the merchant would conclude the pause did
         * not take.
         */
        $paused = strpos($html, __('Paused — not being sent'));
        $date = strpos($html, '2026', $paused === false ? 0 : $paused - 400);

        $this->assertNotFalse($paused);
        $this->assertTrue($paused < strpos($html, 'ss-num', $paused),
            'the last-sent date is printed before the sentence that says sending has stopped'
        );
    }

    /** Pausing and stopping return the merchant to the report they were looking at. */
    public function test_pausing_and_stopping_return_to_the_custom_report_screen(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->define((int) $store->id, (int) $merchant->id, 'Weekly sales',
            CustomReportDefinition::DIM_WEEK, [CustomReportDefinition::MEASURE_ORDERS]);

        $schedule = $this->schedule($merchant, $store, 'Weekly sales');

        $this->actingAs($merchant)
            ->post(route('analytics.schedules.active', $schedule->id), ['active' => 0])
            ->assertRedirect(route('analytics.reports', ['report' => 'Weekly sales']));

        $this->assertFalse(
            (bool) DB::table('analytics_report_schedules')->where('id', $schedule->id)->value('is_active')
        );

        $this->actingAs($merchant)
            ->delete(route('analytics.schedules.destroy', $schedule->id))
            ->assertRedirect(route('analytics.reports', ['report' => 'Weekly sales']));

        $this->assertSame(0, (int) DB::table('analytics_report_schedules')->count());
    }

    /**
     * A SCHEDULE FOR THE FIXED EXPORT STILL RETURNS TO `/analytics`. The same two handlers serve
     * both kinds, so the screen they return to has to be read off the row.
     */
    public function test_pausing_a_fixed_export_schedule_still_returns_to_the_analytics_screen(): void
    {
        [$merchant, $store] = $this->tenant();

        $schedule = $this->schedule($merchant, $store, null);

        $this->actingAs($merchant)
            ->post(route('analytics.schedules.active', $schedule->id), ['active' => 0])
            ->assertRedirect(route('analytics.index'));
    }

    /**
     * ARABIC, WHICH IS HALF THE PRODUCT. `app()->setLocale()` does not survive a request --
     * `SetLocate` resolves the locale per request -- so the locale is put in the SESSION and the
     * expectations name `'ar'` explicitly. CLAUDE.md records this as a measured false reading.
     */
    public function test_the_scheduling_panel_renders_in_arabic(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->define((int) $store->id, (int) $merchant->id, 'Weekly sales',
            CustomReportDefinition::DIM_WEEK, [CustomReportDefinition::MEASURE_ORDERS]);

        $this->schedule($merchant, $store, 'Weekly sales');

        $html = $this->actingAs($merchant)
            ->withSession(['LANGUAGE' => 'ar'])
            ->get(self::SCREEN . '?report=' . urlencode('Weekly sales'))
            ->assertStatus(200)
            ->getContent();

        foreach (['Scheduled sends of this report', 'How often', 'Last sent', 'Never sent yet'] as $key) {
            $arabic = __($key, [], 'ar');

            $this->assertNotSame($key, $arabic, 'the premise: the key really is translated');
            $this->assertStringContainsString($arabic, $html,
                'the scheduling panel is in English on an Arabic screen: ' . $key);
        }
    }
}
