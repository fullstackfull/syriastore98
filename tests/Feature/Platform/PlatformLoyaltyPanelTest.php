<?php

namespace Tests\Feature\Platform;

use App\Http\Controllers\PlatformAnalyticsController;
use App\Models\Customer;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Metrics\PlatformAnalyticsFigures;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-14` / `P05-11` — THE OPERATOR'S CROSS-TENANT LOYALTY COUNTERPART. §17.
 * =================================================================================================
 *
 * `P05-14`'s requirement is *"the SAME metrics across tenants"*, and its own Gap records this exact
 * omission happening THREE times on this pair of screens: a figure group shipped to the merchant
 * screen and not to the operator's, or to the operator's screen and not to the operator's FILE.
 * `MerchantAnalyticsFigures::loyalty()` shipped on 2026-11-29 under `P05-11`; `forPlatform()` had
 * no loyalty key, so the operator had no view of it — the fourth instance of the same shape.
 *
 * WHY THIS ONE IS BUILDABLE WHILE THE OTHERS ON THAT ROW ARE NOT. `P05-14`'s Gap splits the groups
 * without a counterpart into *owner decision first* (`conversion` → `D-N32`, `channels` → `D-N41`,
 * `campaigns` → `D-N42`) and *blocked by a data gate* (`redemptions`). Loyalty is in neither class
 * and could not have been, because it did not exist when that split was measured. It needs no new
 * policy: `LoyaltyPointActivity` already takes a `MetricScope` as a required first parameter, the
 * six quantities are COUNTS and POINT TOTALS with no currency and no attribution, and §17 already
 * states what the log cannot answer. So the cross-tenant version is the same metric over
 * `MetricScope::stores()` — **no figure is redefined and no new definition is written here**, which
 * is the one thing engineering may not do on its own authority.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR QUESTIONS, AND WHY EACH IS A CASE OF ITS OWN
 * -------------------------------------------------------------------------------------------------
 *
 *   1. DOES IT CROSS TENANTS AT ALL — two tenants, and the panel must hold BOTH, which is the
 *      property a single-tenant fixture cannot see. `MerchantAnalyticsFiguresTest`'s own loyalty
 *      case asserts the opposite property on the same metric, so the pair pins both directions.
 *   2. DOES IT REACH THE PAGE — the figures array is not the screen; three omissions on these two
 *      screens were a figure computed and never rendered.
 *   3. DOES IT REACH THE FILE — `FigureCsv::rows()` SKIPS any figure with no `value` key, and a
 *      breakdown has none, so a breakdown added to `forPlatform()` and not to
 *      `PlatformAnalyticsController::breakdownLabels()` is dropped in SILENCE with no error
 *      anywhere. That handler's own docblock records this happening twice before.
 *   4. IS THE ZERO-STORE BRANCH THERE — `MetricScope`'s constructor THROWS on an empty store list
 *      (`whereIn('store_id', [])` compiles to `0 = 1` and would report a confident zero), so a
 *      platform with no store is an HTTP 500 without a branch. `P05-14`'s Gap names this as *"the
 *      one omission that would ship red"*.
 *
 * The export case drives the ROUTE rather than `FigureCsv::breakdownRows()`, for `LoyaltyPanelTest`'s
 * stated reason: a test that builds its own figures map proves the renderer works and is
 * structurally blind to a breakdown missing from the label list.
 */
final class PlatformLoyaltyPanelTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/platform/analytics';

    private const EXPORT_URI = '/platform/analytics/export';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    private function customerIn(int $storeId): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Nour',
            'last_name' => 'Saleh',
            'email' => 'shopper-'.$this->uniqueFixtureRef().'@example.test',
            'password' => bcrypt('x'),
            'store_id' => $storeId,
        ]);
    }

    /**
     * One movement, dated, written through the ledger's only writer.
     *
     * DATED EXPLICITLY AND INSIDE THE SCREEN'S OWN 30-DAY WINDOW. `PlatformAnalyticsFigures`'
     * recent window is `now() - 30 days .. now()`, and CLAUDE.md records a report harness that
     * seeded at `startOfMonth() + 3` and reported four failures against correct behaviour on the
     * first of the month. `subDays(2)` is inside the window on every date in the calendar.
     */
    private function movement(
        int $storeId,
        int $customerId,
        string $kind,
        float $delta,
        bool $claimed = false,
        ?float $before = 0.0,
    ): void {
        Carbon::setTestNow(CarbonImmutable::now()->subDays(2));

        try {
            LoyaltyLedger::record(
                storeId: $storeId,
                customerId: $customerId,
                kind: $kind,
                delta: $delta,
                balanceBefore: $before,
                balanceAfter: ($before ?? 0.0) + $delta,
                source: 'fixture',
                redemptionClaimed: $claimed,
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    /** @return array<string, string> the panel's rows keyed by their label */
    private function byLabel(array $panel): array
    {
        $rows = [];

        foreach ($panel['rows'] as $row) {
            $rows[$row['label']] = $row['count'];
        }

        return $rows;
    }

    /** Figures are wrapped in bidi isolates for mixed-script rendering; compare without them. */
    private function plain(?string $text): string
    {
        return str_replace(["\u{2066}", "\u{2069}"], '', (string) $text);
    }

    /*
    |--------------------------------------------------------------------------
    | 1 — the figure crosses tenants
    |--------------------------------------------------------------------------
    */

    /**
     * TWO TENANTS, ONE PANEL. The merchant screen must show one store's movements and this one
     * must show every store's, so the differentiating assertion is that the SECOND tenant's
     * movement is in the figure — a single-tenant fixture passes whether or not the scope is wide.
     */
    public function test_the_operator_panel_counts_loyalty_movements_from_every_tenant(): void
    {
        [, $first] = $this->makeTenant();
        [, $second] = $this->makeTenant();

        $mine = $this->customerIn((int) $first->id);
        $theirs = $this->customerIn((int) $second->id);

        $this->movement((int) $first->id, (int) $mine->id, LoyaltyLedger::EARN, 40.0);
        $this->movement((int) $second->id, (int) $theirs->id, LoyaltyLedger::EARN, 2.50);
        $this->movement((int) $second->id, (int) $theirs->id, LoyaltyLedger::REDEEM, -10.0, before: 42.50);

        $panel = PlatformAnalyticsFigures::forPlatform()['loyalty'];

        $rows = $this->byLabel($panel);

        $this->assertSame('42.50', $this->plain($rows[__('Points awarded')]),
            'the operator panel did not add the second tenant\'s award, so its scope is not every store');
        $this->assertSame('32.50', $this->plain($rows[__('Net change in points')]));
        $this->assertSame('1', $this->plain($rows[__('Times points were spent')]));
        $this->assertSame('2', $this->plain($rows[__('Customers whose balance changed')]));

        $this->assertNotSame('', trim((string) $panel['period']),
            'a figure with no period is how a dashboard misleads');
    }

    /**
     * THE PANEL SAYS WHAT IT IS NOT — §17's refusal travels to the operator unchanged.
     *
     * A point's money value is read from the store's settings at the moment of an order and is
     * recorded against no movement, so across tenants it is not merely unrecorded but would need a
     * per-store rate as well. The sentence is the merchant panel's own claim, which is the point:
     * one definition, two surfaces.
     */
    public function test_the_operator_panel_states_that_no_money_figure_is_available(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);

        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 5.0);

        $panel = PlatformAnalyticsFigures::forPlatform()['loyalty'];

        $this->assertStringContainsStringIgnoringCase('not money', $panel['hint']);
        $this->assertStringContainsStringIgnoringCase('no money figure', $panel['hint']);
    }

    /**
     * THE ZERO-STORE BRANCH. `MetricScope::stores([])` throws, so without a branch this is a 500
     * on a screen whose whole audience is one person who cannot then see anything else either.
     */
    public function test_a_platform_with_no_store_gets_a_reason_rather_than_an_error(): void
    {
        $this->assertSame(0, \App\Models\Store::query()->count(),
            'Premise: no store exists in this fixture.');

        $panel = PlatformAnalyticsFigures::forPlatform()['loyalty'];

        $this->assertSame([], $panel['rows']);
        $this->assertNotSame('', trim((string) $panel['hint']),
            'an empty panel with no sentence is a hole in the page, not a disclosure');
    }

    /**
     * NOTHING OBSERVED IS NOT A ZERO, AND THE TWO REASONS FOR IT ARE DIFFERENT FACTS -- the pair
     * the merchant panel has carried all along and this one did not. Found by an independent
     * authorization review of the operator slice, not by a test: the panel printed ONE sentence for
     * both causes, and for the cause below that sentence asserted something about a movement log
     * that is beside the point.
     *
     * ACROSS TENANTS THE SUBJECT IS THE PLATFORM AND NOT A STORE, because
     * `LoyaltyBalance::available()` is `Schema::hasColumn()` -- an installation-wide fact. "Not
     * installed on this store" would be the merchant sentence worn by a figure that is not about a
     * store.
     *
     * THE NEGATIVE HALF IS THE POINT OF THE CASE. Asserting that "not installed" appears is also
     * satisfied by a panel that prints it for everybody, so each leg also asserts that the OTHER
     * sentence is absent, and the installed leg below is the positive control.
     */
    public function test_a_platform_whose_programme_is_not_installed_says_so_rather_than_naming_the_log(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('customers', 'total_club_point'),
            'Premise: the vendored balance column is absent from this schema (GAP-191).');

        $this->makeTenant();
        $this->makeTenant();

        $this->assertSame(2, \App\Models\Store::query()->count(),
            'Premise: stores DO exist, so this is not the no-store branch answering.');

        $panel = PlatformAnalyticsFigures::forPlatform()['loyalty'];

        $this->assertSame([], $panel['rows'],
            'a platform with no loyalty programme was shown a panel of confident zeroes');
        $this->assertStringContainsStringIgnoringCase('not installed', $panel['hint']);
        $this->assertStringNotContainsStringIgnoringCase('movement has been recorded', $panel['hint'],
            'the panel asserted what the log has seen for a platform where no balance can move');
    }

    /** The programme is installed and has simply never moved a balance: a different sentence. */
    public function test_an_installed_platform_programme_with_an_empty_log_says_something_different(): void
    {
        \Illuminate\Support\Facades\Schema::table('customers', function ($table) {
            $table->float('total_club_point', 15, 2)->default(0);
        });

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('customers', 'total_club_point'),
            'Premise: the vendored balance column is present for this leg.');

        $this->makeTenant();

        $panel = PlatformAnalyticsFigures::forPlatform()['loyalty'];

        $this->assertSame([], $panel['rows']);
        $this->assertStringContainsStringIgnoringCase('movement has been recorded', $panel['hint']);
        $this->assertStringNotContainsStringIgnoringCase('not installed', $panel['hint'],
            'an installed programme that has simply never moved a balance was told it is not installed');
    }

    /*
    |--------------------------------------------------------------------------
    | 2 — it reaches the page and the file
    |--------------------------------------------------------------------------
    */

    public function test_the_operator_screen_renders_the_loyalty_panel(): void
    {
        $operator = $this->makePlatformAdmin();

        [, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);
        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 40.0);

        $html = $this->actingAs($operator->fresh())->get(self::URI)->assertStatus(200)->getContent();

        $this->assertStringContainsString(__('Loyalty points'), $html,
            'the panel was computed and never rendered, which is this row\'s own recorded failure');
        $this->assertStringContainsString(__('Points awarded'), $html);
        $this->assertStringContainsString('40.00', $this->plain($html));
    }

    /**
     * THE FILE. Asserted through the route the screen links to, and the label map is read from the
     * handler rather than re-declared here, so a label renamed in one place cannot pass by being
     * renamed in two.
     */
    public function test_the_download_the_operator_clicks_carries_the_loyalty_panel(): void
    {
        $operator = $this->makePlatformAdmin();

        [, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);
        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 40.0);

        $this->assertArrayHasKey('loyalty', PlatformAnalyticsController::breakdownLabels(),
            'a breakdown absent from this map is dropped from the file in silence by FigureCsv::rows()');

        $csv = $this->actingAs($operator->fresh())
            ->get(self::EXPORT_URI)
            ->assertStatus(200)
            ->getContent();

        $this->assertStringContainsString(__('Loyalty points'), $csv);
        $this->assertStringContainsString(__('Points awarded'), $csv);
        $this->assertStringContainsString('40.00', $this->plain($csv));
    }
}
