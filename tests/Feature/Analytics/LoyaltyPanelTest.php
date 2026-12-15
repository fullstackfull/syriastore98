<?php

namespace Tests\Feature\Analytics;

use App\Models\Customer;
use App\Support\Analytics\AnalyticsExportRows;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Metrics\MerchantAnalyticsFigures;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-11` / `MKT-005` — THE MERCHANT-FACING LOYALTY SURFACE, §17's panel on `/analytics`.
 * =================================================================================================
 *
 * `P05-11`'s open half was *"no loyalty metric and no merchant-facing loyalty surface exists"*. The
 * metric's arithmetic is `LoyaltyPointActivityMetricTest`'s; this file asks the questions a surface
 * has that an aggregator does not: does the panel reach the page, does it reach the FILE, does it
 * read in Arabic, and does a figure nobody can produce print as a refusal rather than as a zero.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE EXPORT CASE DRIVES `build()` AND NOT `breakdownRows()`
 * -------------------------------------------------------------------------------------------------
 *
 * `AnalyticsExportRows`' own notes record a breakdown shipping to the SCREEN and not to the FILE
 * three separate times, and name the reason the tests missed it: `VisitBreakdownTest`'s export case
 * builds its own figures map and calls `FigureCsv::breakdownRows()` directly, so it proves the
 * renderer works and is structurally blind to a breakdown missing from the label list.
 * {@see self::test_the_file_carries_the_panel} drives `build()` with the real figures array, and
 * {@see self::test_the_download_a_merchant_clicks_carries_the_panel} follows the route.
 *
 * -------------------------------------------------------------------------------------------------
 * THE VENDORED COLUMN IS GIVEN TO THE SCHEMA WHERE A CASE NEEDS IT
 * -------------------------------------------------------------------------------------------------
 *
 * `customers.total_club_point` is declared by a vendored migration that only runs when
 * `RewardClubPoint` is installed, so `Schema::hasColumn()` is FALSE in this suite (`GAP-191`). Two
 * of the cases below turn on exactly that: the panel's two "nothing observed" sentences are
 * different facts — *the programme is not installed* and *the programme has never moved a balance* —
 * and telling them apart needs the column present for one and absent for the other.
 * `CustomerLoyaltyHistoryScreenTest` adds it the same way, for the same reason.
 */
final class LoyaltyPanelTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/analytics';

    private const EXPORT_URI = '/analytics/export';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /** The vendored balance column, as `CustomerLoyaltyHistoryScreenTest` adds it. */
    private function giveThisSchemaTheVendoredColumn(): void
    {
        if (! Schema::hasColumn('customers', 'total_club_point')) {
            Schema::table('customers', function ($table) {
                $table->float('total_club_point', 15, 2)->default(0);
            });
        }
    }

    private function customerIn(int $storeId): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Nour',
            'last_name' => 'Saleh',
            'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('x'),
            'store_id' => $storeId,
        ]);
    }

    /** One movement, dated, written through the ledger's only writer. */
    private function movement(
        int $storeId,
        int $customerId,
        string $kind,
        float $delta,
        ?CarbonImmutable $when = null,
        bool $claimed = false,
        ?float $before = 0.0,
    ): void {
        Carbon::setTestNow($when ?? CarbonImmutable::now()->subDay());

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

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} a tenant whose log has one award. */
    private function tenantWithAnAward(float $points = 12.50): array
    {
        [$merchant, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);

        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, $points);

        return [$merchant, $store];
    }

    private function panelFor(int $storeId): array
    {
        return MerchantAnalyticsFigures::forStore($storeId, 'USD')['loyalty'];
    }

    /*
    |--------------------------------------------------------------------------
    | 1 — the panel itself
    |--------------------------------------------------------------------------
    */

    public function test_the_panel_reports_the_quantities_the_log_holds(): void
    {
        [, $store] = $this->makeTenant();
        $spender = $this->customerIn((int) $store->id);
        $other = $this->customerIn((int) $store->id);

        $this->movement((int) $store->id, (int) $spender->id, LoyaltyLedger::EARN, 40.0);
        $this->movement((int) $store->id, (int) $spender->id, LoyaltyLedger::REDEEM, -15.0, before: 40.0);
        $this->movement((int) $store->id, (int) $other->id, LoyaltyLedger::ADJUST, 7.0);

        $panel = $this->panelFor((int) $store->id);

        $byLabel = [];
        foreach ($panel['rows'] as $row) {
            $byLabel[$row['label']] = $row['count'];
        }

        $this->assertStringContainsString('40.00', $byLabel[__('Points awarded')]);
        $this->assertStringContainsString('32.00', $byLabel[__('Net change in points')]);
        $this->assertStringContainsString('1', $byLabel[__('Times points were spent')]);
        $this->assertStringContainsString('2', $byLabel[__('Customers whose balance changed')]);
        $this->assertStringContainsString('1', $byLabel[__('Changes with no recorded cause')]);

        $this->assertNotSame('', trim((string) $panel['period']), 'a figure with no period is how a dashboard misleads');
    }

    /**
     * THE SENTENCE THAT MATTERS MOST: no money figure is offered, and the panel says why.
     *
     * Half a loyalty panel's value to a merchant is "what did this cost me", and this schema cannot
     * answer it — the discount rate is read from the store's settings at the moment of the order and
     * is recorded against no movement. Saying so is the §17 requirement; a figure computed from
     * today's rate would be an invented historical conversion.
     */
    public function test_the_panel_states_that_no_money_figure_is_available(): void
    {
        [, $store] = $this->tenantWithAnAward();

        $panel = $this->panelFor((int) $store->id);

        $this->assertStringContainsStringIgnoringCase('not money', $panel['hint']);
        $this->assertStringContainsStringIgnoringCase('no money figure is shown', $panel['hint']);
    }

    /**
     * A SPEND FOLDED WITH AN AWARD IS DISCLOSED ON THE PANEL, in the caveat's own terms.
     *
     * The carrier derives this from the metric's caveat list, so the test asserts the SENTENCE on
     * the panel rather than the key on the figure — the figure's key is the metric test's business
     * and the point here is that it reached a reader.
     */
    public function test_a_movement_that_folds_an_award_and_a_spend_is_disclosed_on_the_panel(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);

        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 5.0, claimed: true);

        $panel = $this->panelFor((int) $store->id);

        $this->assertStringContainsStringIgnoringCase('only the net change was recorded', $panel['hint'],
            'the panel printed an award figure with nothing saying a spend was folded into it');

        // And the excluded movement is on the panel as a count, not merely as prose.
        $byLabel = [];
        foreach ($panel['rows'] as $row) {
            $byLabel[$row['label']] = $row['count'];
        }

        $this->assertStringContainsString('1', $byLabel[__('Movements where an award and a redemption were combined')]);
        $this->assertStringContainsString('0.00', $byLabel[__('Points awarded')],
            'the folded movement was counted as an award');
    }

    /** The log holds one tenant's movements; `customers.id` repeats across tenants in this database. */
    public function test_another_stores_movements_are_absent_from_the_panel(): void
    {
        [, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        $customer = $this->customerIn((int) $mine->id);

        $this->movement((int) $mine->id, (int) $customer->id, LoyaltyLedger::EARN, 10.0);
        $this->movement((int) $theirs->id, (int) $customer->id, LoyaltyLedger::EARN, 999.0);

        $panel = $this->panelFor((int) $mine->id);

        $this->assertStringNotContainsString('999', json_encode($panel, JSON_UNESCAPED_UNICODE),
            'another tenant\'s loyalty movement appeared on this store\'s panel');
    }

    /*
    |--------------------------------------------------------------------------
    | 2 — the two zeroes that are not the same zero
    |--------------------------------------------------------------------------
    */

    /**
     * NOTHING OBSERVED IS NOT A ZERO, and the two reasons for it are different facts.
     *
     * A POSITIVE CONTROL IS IN THE SAME CASE on purpose: "Not available appears" is otherwise
     * satisfied by a panel that prints it for everybody, which is the false reading CLAUDE.md
     * records on the platform-uploader doors.
     */
    public function test_a_store_whose_programme_is_not_installed_says_so_rather_than_printing_zeroes(): void
    {
        $this->assertFalse(Schema::hasColumn('customers', 'total_club_point'),
            'Premise: the vendored balance column is absent from this schema (GAP-191).');

        [$merchant, $store] = $this->makeTenant();

        $panel = $this->panelFor((int) $store->id);

        $this->assertSame([], $panel['rows'],
            'a store with no loyalty programme was shown a page of confident zeroes');
        $this->assertStringContainsStringIgnoringCase('not installed', $panel['hint']);

        // On the page, an empty breakdown prints the words rather than nothing at all.
        $html = $this->actingAs($merchant->fresh())->get(self::URI)->assertStatus(200)->getContent();

        $this->assertStringContainsString(__('Loyalty points'), $html);
        $this->assertStringContainsString(__('Not available'), $html);
    }

    /** The programme is installed and has simply never moved a balance: a different sentence. */
    public function test_an_installed_programme_with_an_empty_log_says_something_different(): void
    {
        $this->giveThisSchemaTheVendoredColumn();

        [, $store] = $this->makeTenant();

        $panel = $this->panelFor((int) $store->id);

        $this->assertSame([], $panel['rows']);
        $this->assertStringContainsStringIgnoringCase('No loyalty point movement has been recorded', $panel['hint']);
        $this->assertStringNotContainsStringIgnoringCase('not installed', $panel['hint'],
            'an installed programme was reported as missing, which sends the merchant to the wrong fix');
    }

    /**
     * A STORE WITH MOVEMENTS OUTSIDE THE PERIOD IS A REAL QUIET PERIOD, and its zeros are facts.
     *
     * This is the control that stops "nothing observed" swallowing every empty window: the rows are
     * present and read zero, which is a true statement about the period, and the coverage sentence
     * says where the record begins.
     */
    public function test_a_quiet_period_shows_zeroes_and_not_a_refusal(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);

        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 10.0,
            CarbonImmutable::now()->subDays(300));

        $panel = $this->panelFor((int) $store->id);

        $this->assertNotSame([], $panel['rows'],
            'a store whose loyalty activity is merely outside the period was refused a figure');

        $byLabel = [];
        foreach ($panel['rows'] as $row) {
            $byLabel[$row['label']] = $row['count'];
        }

        $this->assertStringContainsString('0.00', $byLabel[__('Points awarded')]);
    }

    /**
     * THE COVERAGE SENTENCE CARRIES THE ACTUAL DATE, which is strictly more than the caveat
     * vocabulary's "from the date shown".
     */
    public function test_a_period_reaching_back_before_the_log_began_says_so_with_the_date(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);

        $firstSeen = CarbonImmutable::now()->subDays(5);
        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 10.0, $firstSeen);

        $panel = $this->panelFor((int) $store->id);

        $this->assertStringContainsStringIgnoringCase('not reconstructed', $panel['hint']);
        $this->assertStringContainsString($firstSeen->toDateString(), $panel['hint'],
            'the coverage disclosure names no date, so a merchant cannot tell where the record starts');
    }

    /*
    |--------------------------------------------------------------------------
    | 3 — the page, in both directions
    |--------------------------------------------------------------------------
    */

    public function test_the_panel_is_a_real_table_on_the_english_page(): void
    {
        [$merchant, $store] = $this->tenantWithAnAward();

        $html = $this->actingAs($merchant->fresh())->get(self::URI)->assertStatus(200)->getContent();

        $this->assertStringContainsString(__('Loyalty points'), $html);

        /*
         * `<th scope="row">` on the label is the accessibility contract the sibling breakdowns
         * carry: with two plain `<td>`s a screen reader announces "12.50" with nothing tying it to
         * Points awarded. Asserted against the raw body with whitespace intact — `strip_tags()`
         * silently eats the merchant layout's inline scripts and would invert an absence assertion.
         */
        $this->assertStringContainsString('<th scope="row">' . __('Points awarded') . '</th>', $html,
            'the loyalty rows do not carry their label as a row header');
    }

    /**
     * Bilingual, and the locale is set the way the application sets it — on the principal's
     * `language` column, which `SetLocate` reads. `app()->setLocale('ar')` in the test does not
     * survive the request, and a `__()` call after the response would read the English catalogue, so
     * the expected strings are the Arabic literals rather than `__()` output.
     */
    public function test_the_panel_renders_in_arabic(): void
    {
        [$merchant, $store] = $this->tenantWithAnAward();

        $merchant->language = 'ar';
        $merchant->save();

        $html = $this->actingAs($merchant->fresh())->get(self::URI)->assertStatus(200)->getContent();

        $this->assertStringContainsString('dir="rtl"', $html, 'the Arabic page is not laid out right-to-left');
        $this->assertStringContainsString('نقاط الولاء', $html);            // Loyalty points
        $this->assertStringContainsString('النقاط الممنوحة', $html);        // Points awarded
        $this->assertStringContainsString('المقياس', $html);                // Measure

        $this->assertStringNotContainsString('Points awarded', $html,
            'the Arabic page printed the English label, so the key is not reaching the catalogue');
    }

    /*
    |--------------------------------------------------------------------------
    | 4 — the file
    |--------------------------------------------------------------------------
    */

    /** Driven through `build()`, which is the only thing that can see a missing label. */
    public function test_the_file_carries_the_panel(): void
    {
        [, $store] = $this->tenantWithAnAward();

        $figures = MerchantAnalyticsFigures::forStore((int) $store->id, 'USD');
        $rows = AnalyticsExportRows::build($figures);

        $labels = array_map(static fn (array $row): string => $row[0], $rows);

        $this->assertContains(__('Loyalty points') . ' — ' . __('Points awarded'), $labels,
            'the loyalty panel is on the screen and not in the file, which is the omission this '
            . 'export\'s own notes record happening three times');

        // Every row repeats its own disclosure, which is what makes the file survive a sort.
        foreach ($rows as $row) {
            if ($row[0] === __('Loyalty points') . ' — ' . __('Points awarded')) {
                $this->assertStringContainsStringIgnoringCase('not money', $row[3],
                    'the file carries the figure and not its limits');
            }
        }
    }

    /** And the route a merchant actually clicks, with the same gate as the screen. */
    public function test_the_download_a_merchant_clicks_carries_the_panel(): void
    {
        [$merchant, $store] = $this->tenantWithAnAward();

        $body = $this->actingAs($merchant->fresh())->get(self::EXPORT_URI)
            ->assertStatus(200)->getContent();

        $this->assertStringContainsString(__('Points awarded'), $body);
        $this->assertStringContainsString('12.50', $body);

        /*
         * NO BIDI ISOLATE REACHES THE FILE. `FigureCsv` strips them from every cell because a
         * spreadsheet treats them as text: `=SUM()` over the column fails and an exact-match filter
         * against the same number typed by hand misses. The panel's counts go through `ltr()`, so
         * this is the assertion that the stripping covers them.
         */
        $this->assertStringNotContainsString("\u{2066}", $body);
        $this->assertStringNotContainsString("\u{2069}", $body);
    }
}
