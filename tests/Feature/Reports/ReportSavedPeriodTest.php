<?php

namespace Tests\Feature\Reports;

use App\Models\SavedView;
use App\Models\Store;
use App\Models\User;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\ReportSavedPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-002` clause (e) — SAVED PERIODS ON THE REPORT SCREENS.
 * =================================================================================================
 *
 * The recovered requirement is *"Comparisons, filters and saved periods"*, and the traceability
 * matrix records its five clauses separately. (b) was delivered on `/analytics`: presets, a custom
 * two-ended range, and `SavedView`-backed saved periods. (d) was delivered on five report screens
 * by `GAP-221` — each now carries `<x-ss.analytics-period-filter>` and resolves a period through
 * `AnalyticsPeriod`. **(e) was NOT: "saved periods on any report screen", with the row's own note
 * that no migration is needed because `saved_views` already exists and the security shape is
 * already solved.** Measured before writing this file: `TableFilterMemory::VOCABULARY` held
 * `analytics` and no report screen, so `SavedView::sanitiseFilters()` answered `[]` for every one
 * of the five — which the vocabulary's own docblock says a caller must read as *"nothing may be
 * saved here"*.
 *
 * SO THE MECHANISM IS REUSED AND NOTHING ABOUT IT IS RE-IMPLEMENTED. A second copy of an ownership
 * rule is how two screens start disagreeing about whose row it is; `SavedViewPolicy` and
 * `SavedView::forCurrentPrincipal()` stay the only answer to "whose view is this".
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR THINGS THAT CAN GO WRONG HERE, each of which is a case below
 * -------------------------------------------------------------------------------------------------
 *
 *   1. THE SAVED PERIOD IS STORED AND THEN IGNORED. These screens resolve a period from
 *      `$request->filled(KEY_PERIOD)` alone, so a link carrying only `?ss_view=<id>` would render
 *      ALL TIME while the merchant believes they selected a window. The figure would be true and
 *      the screen would be answering a different question from the one that was asked — the exact
 *      defect `GAP-221` fixed on these screens once already, arriving through a different door.
 *
 *   2. THE VIEW IS RESOLVED BY ID. `ss_view` names a row, and `SavedView::find($id)` reaches every
 *      employee's and every tenant's rows (the model is not in `config/tenancy.php`'s
 *      `scoped_models`, so no global scope narrows it). `forCurrentPrincipal($screen)` is the
 *      predicate — store, employee AND screen together.
 *
 *   3. PRECEDENCE. A period typed into the form is meant for THIS request; a saved one is a
 *      starting point. `/analytics` settled this as explicit-beats-saved and said why: the reverse
 *      order makes the filter look broken the first time somebody saves one.
 *
 *   4. THE SAVE BUTTON IS MORE PERMISSIVE THAN THE SCREEN. `SavedViewPolicy::OWNER_ADMITTED_SCREENS`
 *      exists for screens whose own door admits the tenant owner WITHOUT a permission row. Four of
 *      the five are gated by `ReportPermission` alone, which is `ReportAccess::permits()` — operator,
 *      then owner, then the permission — so the owner IS admitted and must be able to save.
 *      `report-finance` is NOT: `finance-reports` carries `finance.permission` on top, whose gate
 *      (`AuthServiceProvider`'s `finance` ability) is operator-or-permission with NO owner limb, so
 *      the effective door refuses an owner who holds no `View Finance Dashboard`. Admitting it would
 *      make saving a period possible on a screen the same principal cannot open. Measured in
 *      `test_the_owner_may_save_on_the_four_screens_their_door_admits_and_not_on_the_finance_one`,
 *      in both directions, rather than asserted from the middleware list.
 */
class ReportSavedPeriodTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private User $colleague;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();
        $this->grantPermission(User::find($this->merchant->id), 'Manage Order Reports');
        $this->merchant = User::find($this->merchant->id);

        $this->colleague = $this->makeStaff($this->merchant, ['name' => 'Colleague']);
        $this->colleague->current_store = $this->store->id;
        $this->colleague->save();
        $this->grantPermission(User::find($this->colleague->id), 'Manage Order Reports');
        $this->colleague = User::find($this->colleague->id);

        Cache::forget('admin_details');
    }

    /** One cancelled order, dated explicitly, in this store. */
    private function cancellation(string $when): void
    {
        DB::table('orders')->insert([
            'product_order_id' => 'SP-'.$this->uniqueFixtureRef(),
            'store_id' => $this->store->id,
            'customer_id' => 0,
            'is_guest' => 1,
            'delivered_status' => \App\Http\Controllers\HomeController::ORDER_STATUS_CANCEL,
            'final_price' => 10.00,
            'order_date' => now()->parse($when),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function openStatusReport(User $as, array $query = [])
    {
        return $this->actingAs($as->fresh())
            ->get('/Status-reports'.($query === [] ? '' : '?'.http_build_query($query)));
    }

    /** A saved view written through the product's own writer, never inserted by hand. */
    private function savePeriod(User $as, string $screen, string $name, array $filters)
    {
        return $this->actingAs($as->fresh())->post('saved-views', [
            'screen' => $screen,
            'name' => $name,
            'filters' => $filters,
        ]);
    }

    private const FEBRUARY = [
        AnalyticsPeriod::KEY_PERIOD => AnalyticsPeriod::CUSTOM,
        AnalyticsPeriod::KEY_FROM => '2026-02-01',
        AnalyticsPeriod::KEY_TO => '2026-02-28',
    ];

    // ===========================================================================================
    //  The vocabulary, the permission, the route and the column — the four lists that must agree
    // ===========================================================================================

    /**
     * EVERY DECLARED REPORT SCREEN IS COMPLETE IN ALL FOUR LISTS, and a missing entry in any one of
     * them fails differently: no vocabulary is a Save button that always answers "select at least
     * one filter"; no permission is a Save button that always answers "permission denied"; no route
     * in `SavedViewController::apply()` is "this saved view cannot be applied"; and a name longer
     * than the column is a silent truncation on MySQL that SQLite's affinity would hide entirely.
     */
    public function test_every_report_screen_is_declared_in_the_vocabulary_the_policy_and_the_route_map(): void
    {
        $this->assertNotEmpty(ReportSavedPeriod::SCREENS, 'premise: the screen map is not empty');

        foreach (ReportSavedPeriod::SCREENS as $screen => $route) {
            $this->assertNotSame([], \App\Services\TableFilterMemory::vocabularyFor($screen),
                "screen `{$screen}` has no filter vocabulary, so `SavedView::sanitiseFilters()` "
                .'answers [] and the merchant gets "select at least one filter" on a screen that '
                .'always has one selected');

            $this->assertContains($screen, \App\Services\TableFilterMemory::screens(),
                "screen `{$screen}` is not a known screen, so `SavedViewController` refuses it");

            $this->assertNotNull(\App\Policies\SavedViewPolicy::permissionFor($screen),
                "screen `{$screen}` has filters but no permission, so its Save button is unreachable");

            $this->assertTrue(\Illuminate\Support\Facades\Route::has($route),
                "screen `{$screen}` names route `{$route}`, which is not registered");

            $this->assertLessThanOrEqual(32, strlen($screen),
                "`saved_views.screen` is VARCHAR(32); `{$screen}` would be truncated on MySQL, and "
                .'SQLite would not say so');
        }
    }

    /** The period keys a report screen saves are the ones `AnalyticsPeriod` reads, and nothing else. */
    public function test_a_report_screens_vocabulary_is_exactly_the_period_keys(): void
    {
        foreach (array_keys(ReportSavedPeriod::SCREENS) as $screen) {
            $this->assertSame(
                [AnalyticsPeriod::KEY_PERIOD, AnalyticsPeriod::KEY_FROM, AnalyticsPeriod::KEY_TO],
                \App\Services\TableFilterMemory::vocabularyFor($screen),
                "screen `{$screen}` saves something other than a period; a key the screen does not "
                .'read would be stored and replayed into its URL on every apply'
            );
        }
    }

    // ===========================================================================================
    //  Behaviour
    // ===========================================================================================

    /**
     * THE PREMISE FOR EVERYTHING BELOW: with neither a period nor a view, the screen is unchanged.
     * The period is opt-in, and a saved-period feature that narrowed the default render would be a
     * figure quietly answering a different question for every merchant who never asked.
     */
    public function test_with_no_period_and_no_view_the_report_still_counts_all_time(): void
    {
        $this->cancellation('2026-02-10 10:00:00');
        $this->cancellation('2025-06-01 10:00:00');

        $response = $this->openStatusReport($this->merchant);

        $response->assertOk();
        $this->assertSame(2, $response->viewData('orderStatusCounts')[__('Cancel')]);
        $this->assertSame(__('All time'), $response->viewData('periodLabel'));
    }

    public function test_a_report_screen_offers_to_save_the_period_it_is_showing(): void
    {
        $response = $this->openStatusReport($this->merchant, self::FEBRUARY);

        $response->assertOk();

        $body = preg_replace('/\s+/', ' ', $response->getContent());

        $this->assertStringContainsString('name="screen" value="report-order-status"', $body,
            'the screen does not offer to save its period, so ANA-002(e) has no surface here');
        $this->assertStringContainsString('name="filters['.AnalyticsPeriod::KEY_PERIOD.']"', $body);
        $this->assertStringContainsString('name="filters['.AnalyticsPeriod::KEY_FROM.']" value="2026-02-01"', $body,
            'the form posts the select rather than the window on screen, so a clamped period would '
            .'be saved as the merchant never saw it');
    }

    /**
     * EACH SCREEN POSTS ITS OWN NAME. The form is one shared component and the name arrives as a
     * view key, so a seam that answered with a fixed screen — or with the first of the five —
     * would file every merchant's saved period under one report and look entirely correct on the
     * screen it happened to name. A second screen is the only fixture that can tell the two apart.
     */
    public function test_each_report_screen_offers_its_own_name_and_not_a_siblings(): void
    {
        $response = $this->actingAs($this->merchant->fresh())->get('/order-country-reports');

        $response->assertOk();

        $body = preg_replace('/\s+/', ' ', $response->getContent());

        $this->assertStringContainsString('name="screen" value="report-order-country"', $body);
        $this->assertStringNotContainsString('value="report-order-status"', $body,
            'the country report offers to save its period under the order-status screen, so two '
            .'reports share one set of saved periods');
    }

    public function test_a_saved_period_narrows_the_report_when_it_is_selected(): void
    {
        $this->cancellation('2026-02-10 10:00:00');
        $this->cancellation('2026-02-20 10:00:00');
        $this->cancellation('2025-06-01 10:00:00');

        $this->savePeriod($this->merchant, 'report-order-status', 'February', self::FEBRUARY)
            ->assertSessionHas('success');

        $view = SavedView::withoutGlobalScopes()
            ->where('created_by', $this->merchant->id)->where('screen', 'report-order-status')->first();

        $this->assertNotNull($view, 'premise: the period was stored');

        $response = $this->openStatusReport($this->merchant, ['ss_view' => $view->id]);

        $response->assertOk();

        $this->assertSame(2, $response->viewData('orderStatusCounts')[__('Cancel')],
            'the saved period was stored and then ignored: the screen counted every cancellation '
            .'the store has ever taken while the merchant had selected a window');
        $this->assertNotSame(__('All time'), $response->viewData('periodLabel'),
            'the caption still says All time, so a windowed figure is printed under a false label');
    }

    public function test_an_explicit_period_beats_a_saved_one(): void
    {
        $this->cancellation('2026-02-10 10:00:00');
        $this->cancellation('2025-06-10 10:00:00');

        $this->savePeriod($this->merchant, 'report-order-status', 'February', self::FEBRUARY);

        $view = SavedView::withoutGlobalScopes()->where('screen', 'report-order-status')->first();

        $response = $this->openStatusReport($this->merchant, [
            'ss_view' => $view->id,
            AnalyticsPeriod::KEY_PERIOD => AnalyticsPeriod::CUSTOM,
            AnalyticsPeriod::KEY_FROM => '2025-06-01',
            AnalyticsPeriod::KEY_TO => '2025-06-30',
        ]);

        $response->assertOk();
        $this->assertSame(1, $response->viewData('orderStatusCounts')[__('Cancel')]);
        $this->assertSame('2025-06-01', $response->viewData('periodFrom'),
            'the saved period overrode the one the merchant typed, which makes the form look broken '
            .'the first time somebody saves a view');
    }

    public function test_a_colleagues_saved_period_does_not_apply_and_is_not_listed(): void
    {
        $this->cancellation('2026-02-10 10:00:00');
        $this->cancellation('2025-06-01 10:00:00');

        $this->savePeriod($this->colleague, 'report-order-status', 'Colleague February', self::FEBRUARY)
            ->assertSessionHas('success');

        $theirs = SavedView::withoutGlobalScopes()->where('created_by', $this->colleague->id)->first();

        $this->assertNotNull($theirs, 'premise: the colleague really saved one');

        $response = $this->openStatusReport($this->merchant, ['ss_view' => $theirs->id]);

        $response->assertOk();
        $this->assertSame(2, $response->viewData('orderStatusCounts')[__('Cancel')],
            'another employee\'s saved period was resolved by id, so a view id is a window into a '
            .'colleague\'s private arrangement of the screen');
        $this->assertStringNotContainsString('Colleague February',
            preg_replace('/\s+/', ' ', $response->getContent()),
            'the colleague\'s saved period is listed on this employee\'s screen');
    }

    public function test_a_saved_period_from_another_screen_does_not_apply(): void
    {
        $this->cancellation('2026-02-10 10:00:00');
        $this->cancellation('2025-06-01 10:00:00');

        $this->grantPermission(User::find($this->merchant->id), 'Manage Reports');
        Cache::forget('admin_details');

        $this->savePeriod($this->merchant, 'analytics', 'February', self::FEBRUARY)
            ->assertSessionHas('success');

        $elsewhere = SavedView::withoutGlobalScopes()->where('screen', 'analytics')->first();

        $this->assertNotNull($elsewhere, 'premise: a view exists on another screen');

        $response = $this->openStatusReport($this->merchant, ['ss_view' => $elsewhere->id]);

        $response->assertOk();
        $this->assertSame(2, $response->viewData('orderStatusCounts')[__('Cancel')],
            'a view saved for a different screen was applied here, so `screen` is not part of the '
            .'predicate and a view can be restored onto a list it does not describe');
    }

    public function test_the_generic_apply_endpoint_returns_a_report_view_to_its_own_screen(): void
    {
        $this->savePeriod($this->merchant, 'report-order-status', 'February', self::FEBRUARY);

        $view = SavedView::withoutGlobalScopes()->where('screen', 'report-order-status')->first();

        $response = $this->actingAs($this->merchant->fresh())->post('saved-views/'.$view->id.'/apply');

        $response->assertRedirect();

        $target = $response->headers->get('Location');

        $this->assertStringContainsString('Status-reports', (string) $target,
            'the apply endpoint refused or redirected a report view somewhere else; its own docblock '
            .'records an analytics view landing on the PRODUCT list and forgetting that screen\'s '
            .'remembered filters');
        $this->assertStringContainsString(AnalyticsPeriod::KEY_PERIOD.'=', (string) $target);
    }

    public function test_saving_an_all_time_screen_is_refused_in_words(): void
    {
        $response = $this->savePeriod($this->merchant, 'report-order-status', 'Everything', [
            AnalyticsPeriod::KEY_PERIOD => '',
            AnalyticsPeriod::KEY_FROM => '',
            AnalyticsPeriod::KEY_TO => '',
        ]);

        $response->assertSessionHas('error', __('Select at least one filter before saving a view.'));

        $this->assertSame(0, SavedView::withoutGlobalScopes()->where('screen', 'report-order-status')->count(),
            'an empty period was stored as a saved view, which looks to a merchant like it worked');
    }

    /**
     * THE DOOR DECIDES, AND THE TWO HALVES OF THIS CASE DISAGREE ON PURPOSE.
     *
     * A tenant owner holding no report permission row is admitted to the four `ReportPermission`
     * screens by `ReportAccess::permits()`'s owner limb, so their Save button must work. The same
     * owner is refused `finance-reports`, because `finance.permission` has no owner limb — so
     * `report-finance` must NOT be owner-admitted, or saving a period would be possible on a screen
     * the same principal cannot open.
     */
    public function test_the_owner_may_save_on_the_four_screens_their_door_admits_and_not_on_the_finance_one(): void
    {
        $owner = $this->makeMerchant();
        $store = $this->makeStore($owner, ['default_language' => 'en']);
        $owner->current_store = $store->id;
        $owner->save();
        $owner = User::find($owner->id);
        Cache::forget('admin_details');

        $policy = new \App\Policies\SavedViewPolicy();

        /*
         * SIGNED IN BEFORE THE POLICY IS ASKED, because `create()` additionally requires a RESOLVED
         * store and `getCurrentStore()` reads the DEFAULT GUARD rather than the `$actor` it is
         * handed. Without this the policy answers false for every screen — for the right reason,
         * which is exactly the reading `CLAUDE.md` warns a status-only assertion cannot tell apart
         * from a refusal by the permission limb.
         */
        $this->actingAs($owner->fresh());

        $this->assertNotEmpty(getCurrentStore(), 'premise: a store resolves for this principal');

        foreach (array_keys(ReportSavedPeriod::SCREENS) as $screen) {
            $doorAdmitsTheOwner = $screen !== 'report-finance';

            $this->assertSame($doorAdmitsTheOwner, $policy->create($owner, $screen),
                "screen `{$screen}`: the Save button and the screen's own door disagree for a tenant "
                .'owner holding no permission row');
        }

        // And the premise: the owner really does reach one of the four and really is refused finance.
        $this->actingAs($owner->fresh())->get('/Status-reports')->assertOk();
        $this->actingAs($owner->fresh())->get('/finance-reports')->assertForbidden();
    }
}
