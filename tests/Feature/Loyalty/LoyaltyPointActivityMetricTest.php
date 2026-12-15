<?php

namespace Tests\Feature\Loyalty;

use App\Models\Customer;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Metrics\LoyaltyPointActivity;
use App\Support\Metrics\MetricCaveat;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-11` / `MKT-005` — THE LOYALTY METRIC, §17 OF `PHASE-05-METRIC-DEFINITIONS.md`.
 * =================================================================================================
 *
 * The requirement's open half was *"no loyalty metric and no merchant-facing loyalty surface
 * exists"*. This file is the metric half, and what it mostly asserts is the HONESTY of the figure
 * rather than its arithmetic — because the arithmetic is sums over one table and the honesty is
 * where every loyalty figure this schema can produce goes wrong.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ONE THING THAT IS NOT DERIVABLE, PINNED IN BOTH DIRECTIONS
 * -------------------------------------------------------------------------------------------------
 *
 * The vendored redemption branch **replaces** the balance with just that order's award
 * (`AddRewardClubPointLis`: `$totalClubPoint = $orderClubPoint`), so one observed save carries a
 * redemption AND an award and `CustomerLoyaltyPointObserver` can only log their NET. §17 therefore
 * states that *points redeemed* is not derivable, and `pointsAwarded()` counts only movements with
 * no redemption claim beside them — with the excluded ones reported by count, never dropped.
 *
 * {@see self::test_an_award_logged_beside_a_redemption_claim_is_excluded_and_counted} is the case
 * that fails if that exclusion is removed, and
 * {@see self::test_a_pure_award_is_counted_in_full} is the control that proves the exclusion is not
 * simply swallowing everything.
 *
 * -------------------------------------------------------------------------------------------------
 * ROWS ARE WRITTEN THROUGH THE REAL WRITER
 * -------------------------------------------------------------------------------------------------
 *
 * `LoyaltyLedger::record()` is the only writer of this table and the fixtures use it, so a movement
 * this metric reads is a movement the product could actually have logged. `Carbon::setTestNow()`
 * dates each row, because the table is append-only — `LoyaltyPointTransaction::updating` throws —
 * so a row cannot be back-dated after the fact.
 */
final class LoyaltyPointActivityMetricTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** A fixed instant, so a window is the same window in every run. */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-20 12:00:00');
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

    /**
     * One movement, dated.
     *
     * Through `LoyaltyLedger::record()` and not an insert: the vocabulary, the sign and the
     * zero-movement refusal all live there, so a fixture that bypassed it could set up a state the
     * product cannot reach and the metric would be measured against fiction.
     */
    private function movement(
        int $storeId,
        int $customerId,
        string $kind,
        float $delta,
        CarbonImmutable $when,
        bool $claimed = false,
        ?float $before = 0.0,
        ?float $after = null,
    ): void {
        Carbon::setTestNow($when);

        try {
            LoyaltyLedger::record(
                storeId: $storeId,
                customerId: $customerId,
                kind: $kind,
                delta: $delta,
                balanceBefore: $before,
                balanceAfter: $after ?? (($before ?? 0.0) + $delta),
                source: 'fixture',
                redemptionClaimed: $claimed,
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    private function figuresFor(int $storeId, ?MetricWindow $window = null)
    {
        return (new LoyaltyPointActivity())->for(
            MetricScope::store($storeId),
            $window ?? MetricWindow::between($this->now()->subDays(29), $this->now()),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 0 — the premise
    |--------------------------------------------------------------------------
    */

    /**
     * THE PREMISE EVERY OTHER CASE RESTS ON: the table is first-party and present.
     *
     * Without this, a metric that read nothing would answer zero for every case below and each one
     * would pass for the wrong reason — the failure CLAUDE.md records three measured instances of.
     */
    public function test_the_premise_that_the_log_exists_and_the_fixture_writes_to_it(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);

        $this->assertTrue(LoyaltyLedger::available(), 'the loyalty log table is absent from this schema');

        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 10.0, $this->now()->subDay());

        $this->assertSame(1, DB::table('loyalty_point_transactions')
            ->where('store_id', $store->id)->count(),
            'the fixture wrote no row, so every assertion in this file would be vacuous');
    }

    /*
    |--------------------------------------------------------------------------
    | 1 — points awarded, and the movement it must refuse to claim
    |--------------------------------------------------------------------------
    */

    public function test_a_pure_award_is_counted_in_full(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);

        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 12.50, $this->now()->subDay());

        $figures = $this->figuresFor((int) $store->id);

        $this->assertSame(12.50, $figures->pointsAwarded());
        $this->assertSame(1, $figures->movements());
        $this->assertSame(1, $figures->customers());
        $this->assertSame(0, $figures->movementsWithARedemptionClaim());
        $this->assertFalse($figures->hasCaveat(MetricCaveat::LOYALTY_REDEMPTION_NOT_SEPARABLE));
    }

    /**
     * THE CASE §17 EXISTS FOR. An award logged beside a redemption claim is the NET of two
     * movements, so its `points_delta` is not "points awarded" and must not be added to the figure.
     * It is reported by count instead, and the caveat says why.
     */
    public function test_an_award_logged_beside_a_redemption_claim_is_excluded_and_counted(): void
    {
        [, $store] = $this->makeTenant();
        $pure = $this->customerIn((int) $store->id);
        $folded = $this->customerIn((int) $store->id);

        $this->movement((int) $store->id, (int) $pure->id, LoyaltyLedger::EARN, 12.50, $this->now()->subDay());
        $this->movement((int) $store->id, (int) $folded->id, LoyaltyLedger::EARN, 5.0, $this->now()->subDay(), claimed: true);

        $figures = $this->figuresFor((int) $store->id);

        $this->assertSame(12.50, $figures->pointsAwarded(),
            'the folded movement was added to points awarded; its delta is the net of an award and a '
            . 'redemption and names neither');
        $this->assertSame(1, $figures->movementsWithARedemptionClaim());
        $this->assertTrue($figures->hasCaveat(MetricCaveat::LOYALTY_REDEMPTION_NOT_SEPARABLE));

        // And the movement is still SEEN: excluded from one figure, never from the log's own counts.
        $this->assertSame(2, $figures->movements());
        $this->assertSame(17.50, $figures->netMovement());
    }

    /** A spend is an observed movement and contributes nothing to points awarded. */
    public function test_a_spend_is_counted_as_a_spend_and_never_as_an_award(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);

        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 40.0, $this->now()->subDays(3));
        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::REDEEM, -15.0, $this->now()->subDay(),
            before: 40.0);

        $figures = $this->figuresFor((int) $store->id);

        $this->assertSame(40.0, $figures->pointsAwarded());
        $this->assertSame(1, $figures->spendMovements());
        $this->assertSame(25.0, $figures->netMovement());
        $this->assertSame(1, $figures->customers(), 'one person moved twice, not two people');
    }

    /** An `adjust` has no known cause, so it is neither an award nor a spend — and it is reported. */
    public function test_a_change_with_no_recorded_cause_is_reported_and_not_counted_as_an_award(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);

        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::ADJUST, 30.0, $this->now()->subDay());

        $figures = $this->figuresFor((int) $store->id);

        $this->assertSame(0.0, $figures->pointsAwarded(),
            'an unattributed balance change was claimed as an award; nothing says it was one');
        $this->assertSame(1, $figures->unexplainedMovements());
        $this->assertSame(30.0, $figures->netMovement());
    }

    /*
    |--------------------------------------------------------------------------
    | 2 — tenancy and the window
    |--------------------------------------------------------------------------
    */

    /**
     * `loyalty_point_transactions` IS NOT IN `config/tenancy.php`'s `scoped_models`, so no global
     * scope adds `store_id` for any principal and `customers.id` values repeat across tenants. The
     * same customer id is used in both stores here, so a reader that filtered on the customer alone
     * — or on nothing — would double every figure.
     */
    public function test_another_stores_movements_are_not_counted(): void
    {
        [, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        $customer = $this->customerIn((int) $mine->id);

        $this->movement((int) $mine->id, (int) $customer->id, LoyaltyLedger::EARN, 10.0, $this->now()->subDay());
        $this->movement((int) $theirs->id, (int) $customer->id, LoyaltyLedger::EARN, 99.0, $this->now()->subDay());

        $figures = $this->figuresFor((int) $mine->id);

        $this->assertSame(10.0, $figures->pointsAwarded(), 'another tenant\'s loyalty movement was counted');
        $this->assertSame(1, $figures->movements());
    }

    /**
     * BOTH BOUNDS ARE INCLUSIVE WHOLE DAYS, which is what `MetricWindow::applyTo()` queries. A row
     * at 23:30 on the last day is inside; one the day after is not.
     */
    public function test_the_window_edges_are_whole_days_and_rows_outside_are_not_counted(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);

        $from = $this->now()->subDays(6);
        $to = $this->now()->subDays(2);

        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 1.0, $from->startOfDay());
        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 2.0, $to->setTime(23, 30));
        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 400.0, $from->subDay()->setTime(23, 30));
        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 800.0, $to->addDay()->startOfDay());

        $figures = $this->figuresFor((int) $store->id, MetricWindow::between($from, $to));

        $this->assertSame(3.0, $figures->pointsAwarded(),
            'a movement outside the stated period was counted in it');
        $this->assertSame(2, $figures->movements());
    }

    /*
    |--------------------------------------------------------------------------
    | 3 — what the log can vouch for
    |--------------------------------------------------------------------------
    */

    /**
     * A WINDOW REACHING BACK BEFORE THE LOG'S FIRST ROW IS DISCLOSED, not silently understated.
     *
     * `loyalty_point_transactions` has one migration and no backfill, and the observer only writes
     * while the vendored balance column exists — so movements before the log's first row for this
     * store are not in it and the figures are short by an unknown amount.
     */
    public function test_a_window_reaching_back_before_the_log_began_says_so(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);

        $firstSeen = $this->now()->subDays(10);
        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 10.0, $firstSeen);

        $reachingBack = $this->figuresFor((int) $store->id, MetricWindow::between($this->now()->subDays(40), $this->now()));

        $this->assertTrue($reachingBack->hasCaveat(MetricCaveat::LOYALTY_LOG_COVERAGE));
        $this->assertSame($firstSeen->toDateString(), $reachingBack->observedFrom()?->toDateString());

        // THE CONTROL: a window lying wholly inside the observed period carries no coverage caveat.
        $inside = $this->figuresFor((int) $store->id, MetricWindow::between($this->now()->subDays(9), $this->now()));

        $this->assertFalse($inside->hasCaveat(MetricCaveat::LOYALTY_LOG_COVERAGE),
            'a window inside the observed period was qualified as if the log could not see it');
    }

    /** All time reaches back forever, so it always reaches back past the log's first row. */
    public function test_all_time_is_disclosed_as_reaching_back_past_the_log(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);

        $this->movement((int) $store->id, (int) $customer->id, LoyaltyLedger::EARN, 10.0, $this->now()->subDay());

        $this->assertTrue($this->figuresFor((int) $store->id, MetricWindow::allTime())
            ->hasCaveat(MetricCaveat::LOYALTY_LOG_COVERAGE));
    }

    /**
     * NO MOVEMENT EVER LOGGED IS NOT A ZERO, and the distinction is the whole reason the surface can
     * refuse to print a figure. `observedFrom()` is null and `hasObserved()` is false; a store with
     * movements outside the window is a real zero and says `hasObserved()` is true.
     */
    public function test_a_store_the_log_has_never_seen_is_not_the_same_as_a_quiet_period(): void
    {
        [, $never] = $this->makeTenant();
        [, $quiet] = $this->makeTenant();

        $customer = $this->customerIn((int) $quiet->id);
        $this->movement((int) $quiet->id, (int) $customer->id, LoyaltyLedger::EARN, 10.0, $this->now()->subDays(300));

        $neverSeen = $this->figuresFor((int) $never->id);
        $quietPeriod = $this->figuresFor((int) $quiet->id);

        $this->assertFalse($neverSeen->hasObserved());
        $this->assertNull($neverSeen->observedFrom());

        $this->assertTrue($quietPeriod->hasObserved(),
            'a store with movements before the window reads as never observed, so a real zero and an '
            . 'absent log are the same answer');
        $this->assertSame(0, $quietPeriod->movements());
        $this->assertSame(0.0, $quietPeriod->pointsAwarded());
    }

    /*
    |--------------------------------------------------------------------------
    | 4 — what the figure says about itself
    |--------------------------------------------------------------------------
    */

    public function test_the_figure_names_its_record_its_date_column_and_its_section(): void
    {
        [, $store] = $this->makeTenant();

        $metric = new LoyaltyPointActivity();

        $this->assertSame('PHASE-05-METRIC-DEFINITIONS.md §17', $metric->definition());

        $figures = $this->figuresFor((int) $store->id);

        $this->assertSame($metric->key(), $figures->metric());
        $this->assertSame('loyalty_point_transactions.created_at', $figures->datedBy());
        $this->assertSame(LoyaltyPointActivity::SOURCE_LOYALTY_LOG, $figures->notes()['source']);

        /*
         * THE NOT-DERIVABLE FIGURE IS NAMED IN THE NOTES AND HAS NO ACCESSOR AT ALL. A metric that
         * carried `pointsRedeemed()` returning the net reduction would be the narrowing this
         * project's `J48` decision exists because of; the honest answer is that the quantity is not
         * available from this schema and the note says so.
         */
        $this->assertFalse(method_exists($figures, 'pointsRedeemed'),
            'points redeemed is not derivable from this log — see §17; an accessor for it would be a '
            . 'net figure printed under a gross name');
        $this->assertArrayHasKey('points_redeemed_not_derivable', $figures->notes());
        $this->assertTrue($figures->notes()['points_redeemed_not_derivable']);
    }

    /** An empty scope would compile to `0 = 1` and report a confident zero; it throws instead. */
    public function test_a_scope_naming_no_store_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        MetricScope::stores([]);
    }
}
