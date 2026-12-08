<?php

namespace Tests\Feature\Reports;

use App\Models\Setting;
use App\Services\Reports\CustomReportDefinitions;
use App\Support\Reports\CustomReportDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-003`(b) — THE MERCHANT JOURNEY: define a report, see it, run it, download it, delete it.
 * =================================================================================================
 *
 * `CustomReportArithmeticTest` drives the figures. This drives the DOOR, and it is organised around
 * the things that would turn the feature into a liability rather than around the happy path:
 *
 *  1. **A REPORT NAME IS NOT AN IDENTIFIER TO BE TRUSTED.** `settings` is not in
 *     `config/tenancy.php`'s `scoped_models` and `null_tenant => 'open'`, so no global scope adds a
 *     predicate for anybody. The lookup goes through `CustomReportDefinitions::find()`, which reads
 *     THIS store's own document — so a name belonging to another store's report must resolve to
 *     nothing rather than to their report. Driven with a real foreign definition.
 *  2. **THE WRITES MUST NOT BE REACHABLE WITHOUT THE REPORT PERMISSION**, because a custom report
 *     shows the same order rows `/analytics` shows. That is `P1-SEC-09` — the finding
 *     `ReportPermission` was written for, where a staff member with no report role received a
 *     byte-identical report body by URL.
 *  3. **THE STORE COMES FROM THE SESSION AND NEVER FROM THE REQUEST**, so a posted `store_id`
 *     changes nothing. CLAUDE.md records caller-supplied tenant predicates producing four separate
 *     defects here.
 *  4. **A NEW `settings` ROW MUST CARRY AN OWNER.** `settings.created_by` is `$table->string()`
 *     with no `nullable()` and no default, so a writer that does not stamp itself is a NOT NULL
 *     violation at INSERT — the measured 500 `ProductBundleDefinitions::forget()` had. Both the
 *     create path and the delete-when-nothing-exists path are driven.
 *
 * REFUSALS ARE KEYED ON THEIR REASON AND NOT ON A STATUS, per CLAUDE.md: this screen's own
 * "no store selected" branch is also a redirect, so a 302 proves nothing on its own.
 *
 * `APP_DEBUG` IS OFF, per CLAUDE.md.
 */
final class CustomReportSurfaceTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const SCREEN = '/analytics/reports';

    private const EXPORT = '/analytics/reports/export';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /** @return array<string, string> the body a well-formed definition posts */
    private function body(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Weekly sales',
            'dimension' => CustomReportDefinition::DIM_WEEK,
            'measures' => [CustomReportDefinition::MEASURE_ORDERS, CustomReportDefinition::MEASURE_ORDER_VALUE],
        ], $overrides);
    }

    private function stored(int $storeId): array
    {
        $raw = Setting::withoutGlobalScopes()
            ->where('store_id', $storeId)
            ->where('name', CustomReportDefinitions::SETTING_NAME)
            ->value('value');

        return is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    }

    /** THE JOURNEY: save, land on the result, and find it in the list afterwards. */
    public function test_a_merchant_defines_a_report_and_lands_on_its_result(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $response = $this->actingAs($merchant->fresh())->post(self::SCREEN, $this->body());

        $response->assertRedirect(route('analytics.reports', ['report' => 'Weekly sales']));
        $response->assertSessionHas('success', __('Report saved.'));

        $document = $this->stored((int) $store->id);

        $this->assertArrayHasKey('Weekly sales', $document);
        $this->assertSame(CustomReportDefinition::DIM_WEEK, $document['Weekly sales']['dimension']);
        $this->assertSame(
            [CustomReportDefinition::MEASURE_ORDERS, CustomReportDefinition::MEASURE_ORDER_VALUE],
            $document['Weekly sales']['measures']
        );

        $html = $this->actingAs($merchant->fresh())
            ->get(self::SCREEN . '?report=' . urlencode('Weekly sales'))
            ->assertStatus(200)
            ->getContent();

        $this->assertStringContainsString('Weekly sales', $html);
        $this->assertStringContainsString(__('Download this report'), $html);
    }

    /**
     * THE RESULT CARRIES ITS OWN DEFINITION, which is what makes it a Phase 05 figure at all.
     *
     * `P05-04`: *"A number that hides its own limits is worse than no number."* A merchant-defined
     * report needs the population rule, the row filter, the grouping rule and the meaning of each
     * total on the page, because nobody else has reviewed the combination of columns they chose.
     */
    public function test_the_result_prints_the_population_the_filter_and_the_meaning_of_each_total(): void
    {
        [$merchant] = $this->makeTenant();

        $this->actingAs($merchant->fresh())->post(self::SCREEN, $this->body([
            'measures' => [CustomReportDefinition::MEASURE_ORDERS, CustomReportDefinition::MEASURE_CUSTOMERS],
        ]));

        $html = $this->actingAs($merchant->fresh())
            ->get(self::SCREEN . '?report=' . urlencode('Weekly sales'))
            ->getContent();

        $this->assertStringContainsString(CustomReportDefinition::populationNote(), $html);
        $this->assertStringContainsString(__('Every order, whatever state it is in.'), $html);
        $this->assertStringContainsString(
            CustomReportDefinition::dimensionDefinition(CustomReportDefinition::DIM_WEEK),
            $html
        );
        $this->assertStringContainsString(
            __('Different customers across the whole period. Lower than the rows added up, because a customer who ordered in more than one row is one customer.'),
            $html,
            'the screen does not say that the customer total is not the column added up'
        );
    }

    /** RE-SAVING A NAME REPLACES IT rather than growing a second report with the same label. */
    public function test_re_saving_a_name_replaces_the_definition(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $this->actingAs($merchant->fresh())->post(self::SCREEN, $this->body());
        $this->actingAs($merchant->fresh())->post(self::SCREEN, $this->body([
            'dimension' => CustomReportDefinition::DIM_MONTH,
            'measures' => [CustomReportDefinition::MEASURE_ITEMS],
        ]));

        $document = $this->stored((int) $store->id);

        $this->assertCount(1, $document);
        $this->assertSame(CustomReportDefinition::DIM_MONTH, $document['Weekly sales']['dimension']);
    }

    /** EACH REFUSAL NAMES THE THING THE MERCHANT HAS TO FIX, and no row is written. */
    public function test_each_malformed_definition_is_refused_in_words_a_merchant_can_act_on(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $cases = [
            [['name' => '   '], __('Give the report a name so you can find it again.')],
            [['dimension' => 'customer'], __('Choose what each row of the report should be.')],
            [['measures' => []], __('Choose at least one column for the report.')],
        ];

        foreach ($cases as [$override, $message]) {
            $this->actingAs($merchant->fresh())
                ->post(self::SCREEN, $this->body($override))
                ->assertSessionHas('error', $message);
        }

        $this->assertSame([], $this->stored((int) $store->id), 'a refused definition was written anyway');
    }

    /**
     * THE STORE COMES FROM THE SESSION. A POSTED `store_id` IS NOT A TENANT PREDICATE.
     *
     * The write must land in the acting merchant's own store whatever the body says, and the other
     * store must be untouched — both directions, because "it wrote mine" and "it did not write
     * theirs" are different facts and only the second one is a tenancy claim.
     */
    public function test_a_posted_store_id_cannot_place_a_report_in_another_store(): void
    {
        [$merchant, $store] = $this->makeTenant();
        [$otherMerchant, $otherStore] = $this->makeTenant();

        $this->actingAs($merchant->fresh())->post(self::SCREEN, $this->body([
            'store_id' => $otherStore->id,
            'created_by' => $otherMerchant->id,
        ]));

        $this->assertArrayHasKey('Weekly sales', $this->stored((int) $store->id));
        $this->assertSame([], $this->stored((int) $otherStore->id));
    }

    /**
     * ONE STORE'S REPORT IS NOT REACHABLE BY NAME FROM ANOTHER STORE.
     *
     * The foreign definition is real and its name is known, which is the whole hazard: a lookup by
     * the posted name against the table — rather than against this store's own document — would
     * run another merchant's report over this merchant's orders, or theirs over theirs.
     */
    public function test_another_stores_report_name_resolves_to_nothing_here(): void
    {
        [$merchant, $store] = $this->makeTenant();
        [$otherMerchant, $otherStore] = $this->makeTenant();

        $this->actingAs($otherMerchant->fresh())->post(self::SCREEN, $this->body(['name' => 'Their report']));

        $this->assertArrayHasKey('Their report', $this->stored((int) $otherStore->id));

        $html = $this->actingAs($merchant->fresh())
            ->get(self::SCREEN . '?report=' . urlencode('Their report'))
            ->assertStatus(200)
            ->getContent();

        $this->assertStringNotContainsString('Their report', $html);
        $this->assertStringContainsString(__('No saved reports yet'), $html);

        $this->actingAs($merchant->fresh())
            ->get(self::EXPORT . '?report=' . urlencode('Their report'))
            ->assertSessionHas('error', __('That report no longer exists.'));

        // AND DELETING IT FROM HERE MUST NOT DELETE IT THERE.
        $this->actingAs($merchant->fresh())
            ->delete(self::SCREEN, ['name' => 'Their report'])
            ->assertSessionHas('error', __('That report no longer exists.'));

        $this->assertArrayHasKey('Their report', $this->stored((int) $otherStore->id));
    }

    /** DELETING ONE'S OWN REPORT WORKS, and the row keeps its owner. */
    public function test_a_merchant_deletes_their_own_report(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $this->actingAs($merchant->fresh())->post(self::SCREEN, $this->body());
        $this->actingAs($merchant->fresh())->post(self::SCREEN, $this->body(['name' => 'Keep me']));

        $this->actingAs($merchant->fresh())
            ->delete(self::SCREEN, ['name' => 'Weekly sales'])
            ->assertSessionHas('success', __('Report deleted.'));

        $document = $this->stored((int) $store->id);

        $this->assertArrayNotHasKey('Weekly sales', $document);
        $this->assertArrayHasKey('Keep me', $document);

        $this->assertNotEmpty(
            Setting::withoutGlobalScopes()
                ->where('store_id', $store->id)
                ->where('name', CustomReportDefinitions::SETTING_NAME)
                ->value('created_by'),
            'settings.created_by is NOT NULL with no default; an unowned row cannot be inserted'
        );
    }

    /**
     * DELETING A REPORT THAT DOES NOT EXIST, FOR A STORE WITH NO `settings` ROW AT ALL.
     *
     * This is the exact shape of `ProductBundleDefinitions::forget()`'s measured 500: an
     * unconditional write for a store with no row instantiates a new `Setting` with no owner, and
     * `settings.created_by` is `$table->string()` with no `nullable()` and no default. Driven here
     * rather than reasoned about, because every other case in this file creates the row first and
     * would therefore never reach it.
     */
    public function test_deleting_a_report_that_never_existed_writes_nothing_and_does_not_fail(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $this->actingAs($merchant->fresh())
            ->delete(self::SCREEN, ['name' => 'Never existed'])
            ->assertSessionHas('error', __('That report no longer exists.'));

        $this->assertNull(
            Setting::withoutGlobalScopes()
                ->where('store_id', $store->id)
                ->where('name', CustomReportDefinitions::SETTING_NAME)
                ->first(),
            'a delete of nothing created an empty document row'
        );
    }

    /**
     * THE SERVICE'S OWN EARLY RETURN, DRIVEN DIRECTLY — because the door never reaches it.
     *
     * `destroyCustomReport()` refuses an unknown name BEFORE calling `forget()`, so the case above
     * measures the CONTROLLER guard. That is defence in depth and it also means the service-level
     * hazard is untested through any route: a mutation removing both the early return and the owner
     * fallback from `CustomReportDefinitions` left every HTTP case green. The hazard is real —
     * `settings.created_by` is `$table->string()` with no `nullable()` and no default, and
     * `ProductBundleDefinitions::forget()` had exactly this as a measured 500 — so the service is
     * driven on its own, with no `settings` row in existence and no acting user to fall back to.
     */
    public function test_the_service_refuses_to_write_an_unowned_row_for_a_delete_that_changes_nothing(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $service = app(CustomReportDefinitions::class);

        // NOBODY SIGNED IN, so `auth()->id()` cannot supply the owner either.
        $this->assertSame('', $service->forget($store->id, 'Never existed'));

        $this->assertNull(
            Setting::withoutGlobalScopes()
                ->where('store_id', $store->id)
                ->where('name', CustomReportDefinitions::SETTING_NAME)
                ->first(),
            'the service wrote a document for a delete that removed nothing'
        );

        // AND WITH A ROW THAT DOES EXIST, the delete writes and the row keeps an owner.
        $definition = CustomReportDefinition::fromArray($this->body());
        $this->assertSame('', $service->remember($store->id, $definition, $merchant->id));
        $this->assertSame('', $service->forget($store->id, 'Weekly sales', $merchant->id));

        $this->assertSame([], $this->stored((int) $store->id));
        $this->assertSame(
            (string) $merchant->id,
            (string) Setting::withoutGlobalScopes()
                ->where('store_id', $store->id)
                ->where('name', CustomReportDefinitions::SETTING_NAME)
                ->value('created_by')
        );
    }

    /** THE CAP IS ENFORCED, and the refusal says what to do about it. */
    public function test_a_store_cannot_keep_more_reports_than_the_cap(): void
    {
        [$merchant, $store] = $this->makeTenant();

        for ($i = 1; $i <= CustomReportDefinitions::MAX_REPORTS; $i++) {
            $this->actingAs($merchant->fresh())->post(self::SCREEN, $this->body(['name' => 'Report ' . $i]));
        }

        $this->assertCount(CustomReportDefinitions::MAX_REPORTS, $this->stored((int) $store->id));

        $this->actingAs($merchant->fresh())
            ->post(self::SCREEN, $this->body(['name' => 'One too many']))
            ->assertSessionHas('error', __(
                'This store already has :count saved reports, which is the most it can keep. Delete one you no longer use.',
                ['count' => CustomReportDefinitions::MAX_REPORTS]
            ));

        // AND A STORE AT THE CAP CAN STILL CORRECT A REPORT IT ALREADY HAS.
        $this->actingAs($merchant->fresh())
            ->post(self::SCREEN, $this->body(['name' => 'Report 1', 'dimension' => CustomReportDefinition::DIM_DAY]))
            ->assertSessionHas('success', __('Report saved.'));
    }

    /**
     * `P1-SEC-09` — ALL FOUR ROUTES REFUSE A STAFF MEMBER WITH NO REPORT PERMISSION.
     *
     * Keyed on the refusal MESSAGE, not on a non-200: this screen's own "no store selected" branch
     * is a redirect too, so a 302 from the gate and a 302 from a missing store are the same status
     * and opposite facts.
     */
    public function test_every_route_refuses_a_staff_member_without_the_report_permission(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $this->actingAs($merchant->fresh())->post(self::SCREEN, $this->body());

        $staff = $this->makeStaff($merchant);
        $staff->current_store = $store->id;
        $staff->save();

        $staff = $staff->fresh();

        $this->actingAs($staff)->get(self::SCREEN)
            ->assertSessionHas('error', __('Permission denied.'));
        $this->actingAs($staff)->get(self::EXPORT . '?report=' . urlencode('Weekly sales'))
            ->assertSessionHas('error', __('Permission denied.'));
        $this->actingAs($staff)->post(self::SCREEN, $this->body(['name' => 'Theirs']))
            ->assertSessionHas('error', __('Permission denied.'));
        $this->actingAs($staff)->delete(self::SCREEN, ['name' => 'Weekly sales'])
            ->assertSessionHas('error', __('Permission denied.'));

        $this->assertArrayHasKey(
            'Weekly sales',
            $this->stored((int) $store->id),
            'a principal refused by the gate still changed the store\'s reports'
        );
        $this->assertArrayNotHasKey('Theirs', $this->stored((int) $store->id));
    }

    /**
     * THE EXPORT IS THE SCREEN AS A FILE, AND IT CARRIES EVERY DISCLOSURE.
     *
     * `P05-15`: *"Exports carry the same caveats as the screens; an export that drops a caveat is a
     * defect."* So the file has to hold the report's name, its period, the population rule, every
     * column's own definition and the meaning of each total — not a bare grid of numbers whose
     * provenance is lost the moment it leaves the browser.
     */
    public function test_the_download_carries_the_definition_the_period_and_the_total_meanings(): void
    {
        [$merchant, $store] = $this->makeTenant();

        Setting::create([
            'name' => 'defult_currancy',
            'value' => 'USD',
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        $this->actingAs($merchant->fresh())->post(self::SCREEN, $this->body([
            'name' => 'Monthly sales',
            'dimension' => CustomReportDefinition::DIM_MONTH,
            'measures' => [CustomReportDefinition::MEASURE_ORDERS, CustomReportDefinition::MEASURE_ORDER_VALUE],
        ]));

        $response = $this->actingAs($merchant->fresh())
            ->get(self::EXPORT . '?report=' . urlencode('Monthly sales'))
            ->assertStatus(200);

        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));

        // NOT a streamed response: `exportCustomReport()` returns the whole body at once, which
        // is right for a file bounded by `AnalyticsPeriod::MAX_SPAN_DAYS`.
        $csv = $response->getContent();

        $this->assertStringContainsString('Monthly sales', $csv);
        $this->assertStringContainsString(CustomReportDefinition::populationNote(), $csv);
        $this->assertStringContainsString(
            CustomReportDefinition::measureDefinition(CustomReportDefinition::MEASURE_ORDER_VALUE),
            $csv,
            'the file does not say what its money column counts'
        );
        $this->assertStringContainsString(__('The rows above, added up.'), $csv);
        $this->assertStringContainsString(__('Covers the whole row'), $csv);
        $this->assertStringContainsString('USD', $csv, 'the money column does not name its denomination');
    }

    /**
     * THE EXPORT HONOURS THE PERIOD THAT WAS ON SCREEN.
     *
     * `P05-15`'s own recorded defect: the handler resolved a period and the PAGE never asked, so a
     * merchant who filtered to a week and pressed Download got thirty days, and both export tests
     * passed because each typed the query string by hand. So this one follows the LINK the page
     * emits instead of composing one.
     */
    public function test_the_download_link_on_the_page_carries_the_chosen_period(): void
    {
        [$merchant] = $this->makeTenant();

        $this->actingAs($merchant->fresh())->post(self::SCREEN, $this->body());

        $html = $this->actingAs($merchant->fresh())
            ->get(self::SCREEN . '?report=' . urlencode('Weekly sales') . '&ss_period=last_7_days')
            ->getContent();

        $this->assertMatchesRegularExpression(
            '~href="[^"]*analytics/reports/export\?[^"]*ss_period=last_7_days~',
            $html,
            'the Download link drops the period the merchant chose, so the file would not be the screen'
        );
    }

    /**
     * THE SCREEN RENDERS IN ARABIC WITH ARABIC IN IT, which is a different claim from "the keys are
     * declared".
     *
     * `AnalyticsMessagesAreDeclaredTest` holds every key in both language files; that is a census
     * over source and it cannot tell whether the page RESOLVES them — a key printed through a
     * variable, a view cached from another locale, or a Blade that fails to compile under RTL would
     * all pass it. So this drives the real response with the locale switched and reads Arabic out of
     * the body.
     *
     * The body is matched on the Arabic itself and not on a `dir` attribute: direction comes from
     * the vendored layout, so asserting it here would be asserting somebody else's file. What this
     * screen owns is that no string on it is hard-coded English.
     */
    public function test_the_screen_renders_in_arabic(): void
    {
        [$merchant] = $this->makeTenant();

        $this->actingAs($merchant->fresh())->post(self::SCREEN, $this->body());

        /*
         * `withSession(['LANGUAGE' => 'ar'])`, NOT `app()->setLocale('ar')`, and the difference cost
         * a red run. `SetLocate` resolves the locale PER REQUEST from the session, the cookie or the
         * user's own `language` — so a locale set in the test body is overwritten before the view
         * renders, and then reset again, which also makes a bare `__()` in the assertions answer in
         * English. The expectations therefore name the locale explicitly as well.
         */
        $html = $this->withSession(['LANGUAGE' => 'ar'])
            ->actingAs($merchant->fresh())
            ->get(self::SCREEN . '?report=' . urlencode('Weekly sales'))
            ->assertStatus(200)
            ->getContent();

        foreach ([
            'Custom Reports',
            'Saved reports',
            'Define a report',
            'Columns',
            'Covers the whole row',
        ] as $key) {
            $arabic = __($key, [], 'ar');

            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $arabic, 'premise: [' . $key . '] really is translated');
            $this->assertStringContainsString($arabic, $html, 'the Arabic page prints English for [' . $key . ']');
        }
    }

    /** THE SCREEN RESOLVES THE CONTEXTUAL-HELP SURFACE its sibling analytics screen resolves. */
    public function test_the_screen_resolves_the_reports_help_surface(): void
    {
        $this->assertSame(
            'reports',
            \App\Support\Help\ContextualHelp::surfaceForRoute('analytics.reports'),
            'the custom report screen has no contextual help surface'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * `ANA-002`(e) ON THIS SCREEN — save a filtered view, then reuse it
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE SAVED-PERIOD JOURNEY, END TO END AND THROUGH THE REAL DOORS.
     *
     * A custom report deliberately does NOT remember a period — it runs over whichever window the
     * filter is set to, so the same report answers "this week" and "last year" without being
     * defined twice. That makes the WINDOW the thing worth saving, and `SavedView` already is
     * that: this screen offers the same rows `/analytics` does, under the same screen key, because
     * a saved period is a window rather than a window belonging to one screen.
     *
     * WHAT THIS DRIVES, and why each half is here. The save goes through
     * `SavedViewController::store()` — not a fixture row — so the `filters[...]` shape the form
     * posts is asserted against the vocabulary that really sanitises it; a flat `ss_period` would
     * sanitise to `[]` and the controller would refuse. The reuse goes through `?ss_view=`, so
     * `chosenPeriod()`'s resolution is exercised rather than assumed. And the link is asserted to
     * CARRY THE REPORT: applying a saved period that dropped the report would read as the screen
     * throwing the merchant's work away.
     */
    public function test_a_merchant_saves_the_period_and_reuses_it_without_losing_the_report(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $this->actingAs($merchant->fresh())->post(self::SCREEN, $this->body())
            ->assertSessionHas('success', __('Report saved.'));

        // Saved through the real door, with the period that is on screen.
        $this->actingAs($merchant->fresh())->post(route('saved-views.store'), [
            'screen' => \App\Http\Controllers\MerchantAnalyticsController::SCREEN,
            'name' => 'Launch window',
            'filters' => [
                'ss_period' => \App\Support\Analytics\AnalyticsPeriod::CUSTOM,
                'ss_from' => '2026-03-01',
                'ss_to' => '2026-03-31',
            ],
        ]);

        $saved = \App\Models\SavedView::withoutGlobalScopes()->where('name', 'Launch window')->first();

        $this->assertNotNull($saved,
            'the form\'s own `filters[...]` shape was refused by the controller that receives it');
        $this->assertSame(
            ['ss_period' => 'custom', 'ss_from' => '2026-03-01', 'ss_to' => '2026-03-31'],
            $saved->appliedFilters(),
            'the saved window did not survive the screen\'s vocabulary, so reusing it would widen '
            . 'or empty the period silently'
        );

        $html = $this->actingAs($merchant->fresh())
            ->get(self::SCREEN . '?report=' . urlencode('Weekly sales'))
            ->assertStatus(200)
            ->getContent();

        $this->assertStringContainsString(__('Saved periods'), $html);

        /*
         * THE FORM'S OWN FIELD NAMES, READ OFF THE RENDERED PAGE. Posting the right shape from a
         * test proves the controller accepts it; it does not prove the SCREEN sends it. A mutation
         * that changed `filters[ss_period]` to a flat `ss_period` survived until this assertion
         * existed -- and that defect is invisible, because `SavedViewController::store()` would
         * sanitise the flat key to `[]` and refuse with "select at least one filter" on a screen
         * where a period is always selected.
         */
        foreach (['filters[ss_period]', 'filters[ss_from]', 'filters[ss_to]'] as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $html,
                'the save form does not post the period under the key the vocabulary reads: ' . $field);
        }
        // `e()` because Blade escapes the `&` between the two query parameters; asserting the raw
        // URL would fail against correct markup.
        $this->assertStringContainsString(
            e(route('analytics.reports', ['ss_view' => $saved->id, 'report' => 'Weekly sales'])),
            $html,
            'the saved-period link drops the report, so applying a window would lose the report '
            . 'the merchant is reading'
        );

        // And reusing it really applies the window, on this screen.
        $applied = $this->actingAs($merchant->fresh())
            ->get(self::SCREEN . '?ss_view=' . $saved->id . '&report=' . urlencode('Weekly sales'))
            ->assertStatus(200)
            ->getContent();

        $this->assertStringContainsString('2026-03-01', $applied);
        $this->assertStringContainsString('2026-03-31', $applied);
        $this->assertStringContainsString('Weekly sales', $applied);
    }

    /**
     * ANOTHER EMPLOYEE'S SAVED PERIOD IS NOT REUSABLE HERE, which is not a tidiness point:
     * `SavedView` is in no `config/tenancy.php` `scoped_models` allowlist, so NO global scope adds
     * a predicate for anybody and a bare `find($id)` on `ss_view` would read another employee's —
     * or another store's — saved filters. The screen resolves through `forCurrentPrincipal()`, so
     * a foreign id falls back to the default period instead of applying.
     */
    public function test_another_employees_saved_period_cannot_be_applied_on_this_screen(): void
    {
        [$other, $otherStore] = $this->makeTenant();

        $this->actingAs($other->fresh())->post(route('saved-views.store'), [
            'screen' => \App\Http\Controllers\MerchantAnalyticsController::SCREEN,
            'name' => 'Theirs',
            'filters' => [
                'ss_period' => \App\Support\Analytics\AnalyticsPeriod::CUSTOM,
                'ss_from' => '2019-01-01',
                'ss_to' => '2019-01-31',
            ],
        ]);

        $foreign = \App\Models\SavedView::withoutGlobalScopes()->where('name', 'Theirs')->first();

        $this->assertNotNull($foreign, 'the premise: the other employee really saved a period');

        [$merchant, $store] = $this->makeTenant();

        $this->actingAs($merchant->fresh())->post(self::SCREEN, $this->body());

        $html = $this->actingAs($merchant->fresh())
            ->get(self::SCREEN . '?ss_view=' . $foreign->id . '&report=' . urlencode('Weekly sales'))
            ->assertStatus(200)
            ->getContent();

        $this->assertStringNotContainsString('2019-01-01', $html,
            'one employee applied another\'s saved period, so `ss_view` is resolved by id rather '
            . 'than through the ownership predicate'
        );
        $this->assertStringNotContainsString('Theirs', $html);
    }
}
