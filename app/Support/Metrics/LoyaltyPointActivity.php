<?php

namespace App\Support\Metrics;

use App\Models\LoyaltyPointTransaction;
use App\Support\Loyalty\LoyaltyBalance;
use App\Support\Loyalty\LoyaltyLedger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * `P05-11` / `MKT-005` — WHAT THE LOYALTY PROGRAMME DID, READ FROM THE MOVEMENT LOG. §17.
 * =================================================================================================
 *
 * `P05-11` recorded the requirement's remaining gap in one line: *"no loyalty **metric** and no
 * **merchant-facing loyalty surface** exists."* The capability does exist and was measured -- the
 * vendored `packages/workdo/RewardClubPoint` earns and redeems points, `AddRewardClubPointLis` is
 * its only writer, and the first-party movement log (`loyalty_point_transactions` +
 * {@see LoyaltyLedger}) shipped in an earlier slice. This is the metric over that log, and
 * `MerchantAnalyticsFigures::loyalty()` is the surface.
 *
 * IT IS A READ. Nothing here writes a balance, a movement or an order, and nothing here prices
 * anything: points are money-adjacent and this class has no authority over them. `MKT-006`
 * (reversing rewards on cancellation and refund) is an open owner decision with four remedy options
 * in `PHASE-05-MKT-006-REWARD-REVERSAL.md` §3d and is **not** touched; VIP tiers (`GAP-191`) and
 * referrals (`J37`) are likewise not reported on, because this log carries neither and inventing a
 * tier threshold to report against would be inventing the policy.
 *
 * -------------------------------------------------------------------------------------------------
 * IT IS NOT A `Metric` SUBCLASS, FOR §16's REASON AND NOT A DIFFERENT ONE
 * -------------------------------------------------------------------------------------------------
 *
 * `Metric` is the base of the three-record money layer: §11 rule 1 makes every figure state whether
 * it measures settlement (`orders`), entitlement (`store_order_financials`) or movement
 * (`store_wallet_transactions`), and the base class's four accessors reach exactly those three plus
 * `store_wallets`. **A loyalty point movement is none of them.** It is a fourth record -- a log of
 * balance changes in a programme whose own balance column is vendored -- carrying no order total, no
 * payment state and no currency column at all. `MetricResult::make()` throws on any source but those
 * three, so naming one would put a false statement into the result and send a reader to reconcile
 * this against a money ledger it never came from.
 *
 * What is kept is the DISCIPLINE, not the inheritance, exactly as `StoreInventoryValuation` keeps it
 * for the catalogue: a {@see MetricScope} this class cannot be called without, a
 * {@see MetricWindow} it says what it did with, {@see MetricCaveat} keys, its own `notes()`, and a
 * `definition()` citing the document. `MetricDefinitionsAreDocumentedTest` pairs a section with
 * whichever class *declares* `definition()` rather than with whatever extends `Metric`, so §17 needs
 * no entry in that test's `PRESENTER_FIGURE_SECTIONS`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIGURE THIS METRIC REFUSES TO PRODUCE
 * -------------------------------------------------------------------------------------------------
 *
 * **Gross points redeemed is not derivable from this log, and it is reported as not derivable rather
 * than inferred.** The reason is in the vendored writer: on the redemption branch
 * `AddRewardClubPointLis` sets `$totalClubPoint = $orderClubPoint` -- it **replaces** the balance
 * with that order's fresh award rather than debiting the spend -- so one `Customer::save()` carries
 * both a redemption and an award, and {@see \App\Observers\CustomerLoyaltyPointObserver} can only
 * observe their NET. Its own docblock states the consequence: a customer at 500 who redeems and
 * earns 10 is logged as `redeem -490`, and one at 5 who redeems and earns 10 is logged as
 * `earn +5`.
 *
 * Splitting such a row into two would mean re-deriving the module's own arithmetic from the store's
 * settings -- *"a second copy of a decision the host already makes elsewhere"*, which the project
 * skill forbids and which would drift the first time upstream changed a rounding. `P05-13` is the
 * precedent for the alternative: campaign revenue was recorded as blocked rather than built, so that
 * nobody joined on a guess.
 *
 * So `pointsAwarded()` counts only movements that award **and nothing else**, every excluded
 * movement is reported by count, and `MetricCaveat::LOYALTY_REDEMPTION_NOT_SEPARABLE` carries the
 * reason onto the screen and into the export.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT ELSE IS EXCLUDED, EACH BY COUNT RATHER THAN BY ASSUMPTION
 * -------------------------------------------------------------------------------------------------
 *
 *   `movementsWithARedemptionClaim()`  an award folded with a spend; neither quantity is separable.
 *   `unexplainedMovements()`           an `adjust`: the balance moved and nothing records why, so it
 *                                      is not claimed as an award. This is the row that makes a
 *                                      write from outside the known paths VISIBLE.
 *   `observedFrom()`                   the log has one migration and no backfill, so there is a day
 *                                      before which it holds nothing for a store. A window reaching
 *                                      back past it gets `MetricCaveat::LOYALTY_LOG_COVERAGE`.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY, AND WHY IT CANNOT BE LEFT TO A SCOPE
 * -------------------------------------------------------------------------------------------------
 *
 * `LoyaltyPointTransaction` is absent from `config/tenancy.php`'s `scoped_models`, so
 * `StoreScope::isActiveFor()` short-circuits and **no global scope adds `store_id` for any
 * principal** -- not a merchant, not the operator -- and `null_tenant => 'open'` means an unresolved
 * tenant adds no predicate either. `customers.id` values are reused across tenants in a shared
 * database, so a `customer_id`-only read is a cross-tenant read. Every query below therefore names
 * the store in the same expression that names the table, and `MetricScope` cannot be built empty:
 * `whereIn('store_id', [])` compiles to `0 = 1` and would report a confident zero.
 *
 * -------------------------------------------------------------------------------------------------
 * ELOQUENT, AND EIGHT FLAT AGGREGATES RATHER THAN ONE CLEVER ONE
 * -------------------------------------------------------------------------------------------------
 *
 * Counting goes through Eloquent rather than `DB::table()`, which is the reasoning
 * `MerchantAnalyticsFigures` and `StoreInventoryValuation` already state for the same decision: a
 * raw query would have to be declared in the three raw-query tenancy inventories, and an Eloquent
 * read carrying its own `where` needs no exception. There is **no `selectRaw` here at all**, so
 * there is no SQL text to review for interpolation.
 *
 * The cost is eight aggregate statements instead of one conditional-sum row. It is paid knowingly:
 * every one is a flat `COUNT`/`SUM`/`MIN` against `lpt_store_created` (`store_id`, `created_at`),
 * the table holds one row per observed balance movement rather than one per order, and the
 * alternative is a `CASE WHEN` expression nobody can check by reading. `LedgerCoverage` folded four
 * statements into one on review precisely because its cost scales with a store's ORDERS; this does
 * not.
 *
 * `LoyaltyPointTransaction` is deliberately NOT `Cachable` (its own docblock says why), so unlike
 * `StoreInventoryValuation` this class needs no `disableCache()`: a movement written a moment ago is
 * read back.
 *
 * @see \App\Support\Loyalty\LoyaltyLedger          the only writer
 * @see \App\Support\Loyalty\LoyaltyReconciliation  the log against the balance, per customer
 */
final class LoyaltyPointActivity
{
    /**
     * The record this metric measures, named for the same reason §16 names the catalogue: a figure
     * must say what it was taken from, and it was not taken from any of §11 rule 1's three.
     */
    public const SOURCE_LOYALTY_LOG = 'loyalty_point_log';

    /** A stable machine key. Never translated; reports and exports branch on it. */
    public function key(): string
    {
        return 'loyalty_point_activity';
    }

    /** The section of `PHASE-05-METRIC-DEFINITIONS.md` this metric implements. */
    public function definition(): string
    {
        return 'PHASE-05-METRIC-DEFINITIONS.md §17';
    }

    public function for(MetricScope $scope, MetricWindow $window): LoyaltyPointFigures
    {
        /*
         * THE LOG'S OWN TABLE, ASKED ABOUT DIRECTLY. `LoyaltyLedger::available()` is
         * `Schema::hasTable()` and never `module_is_active()`, for the reason that class records:
         * `module_is_active()` resolves its principal from `Auth::check()` first, so from a console
         * command, a queue worker or a test body with nobody signed in it answers FALSE while the
         * `add_on_managers` row reads TRUE -- and a metric gated on it would report zero in exactly
         * the contexts a figure is read from a schedule.
         *
         * The table is first-party, so this is false only before its migration has run. The figures
         * are then zero with `observedFrom()` null, which is the same "nothing observed" state as a
         * store whose programme has never moved a balance, and the surface says so rather than
         * printing a number.
         */
        if (! LoyaltyLedger::available()) {
            return $this->nothingObserved($scope, $window);
        }

        $movements = $this->logged($scope, $window)->count();
        $customers = $this->logged($scope, $window)->distinct()->count('customer_id');

        /*
         * POINTS AWARDED: `earn` AND NO REDEMPTION CLAIM BESIDE IT, which is the one shape whose
         * `points_delta` really is the points awarded. See the class docblock on why a claimed
         * movement's delta names neither quantity.
         */
        $awarded = (float) $this->logged($scope, $window)
            ->where('kind', LoyaltyLedger::EARN)
            ->where('redemption_claimed', false)
            ->sum('points_delta');

        $net = (float) $this->logged($scope, $window)->sum('points_delta');

        /*
         * AN OBSERVED SPEND, NOT A CLAIMED ONE. `kind` comes from the delta the observer actually
         * saw, so `redeem` means an attributed order took the balance down. `redemption_claimed` is
         * what the REQUEST said -- the migration's own docblock insists the two are different
         * statements, and `GAP-214` records the gateway-return handlers as not covered -- so the
         * count of spends is keyed on the observation and the count of claims is reported separately
         * as the exclusion it causes.
         */
        $spends = $this->logged($scope, $window)->where('kind', LoyaltyLedger::REDEEM)->count();
        $unexplained = $this->logged($scope, $window)->where('kind', LoyaltyLedger::ADJUST)->count();

        /*
         * `MKT-006` — POINTS TAKEN BACK BECAUSE AN ORDER WAS UNDONE. §17.4.
         *
         * A SEVENTH FIGURE RATHER THAN A SILENT ADDITION TO THE SIX, and the reason is `ANA-007`.
         * Before `RewardPointReversal` existed every movement this log held fell into one of the
         * three classified counts above. A reversal is a fourth class: it is not a spend and its
         * cause IS recorded, so it belongs in neither — and leaving it in `movements` and
         * `netMovement` alone would put a movement on a merchant panel that none of the
         * classifications accounts for, which is the question a reader asks first.
         *
         * THE SUM IS NEGATED INTO A POSITIVE QUANTITY. `points_delta` is signed and a reversal is
         * always a debit, so the raw sum is negative; a panel row labelled "points taken back"
         * showing a minus sign beside "points awarded" showing a plus invites the two to be added.
         * The sign is in the label, which is where a reader can see it.
         */
        $reversals = $this->logged($scope, $window)->where('kind', LoyaltyLedger::REVERSE)->count();
        $pointsTakenBack = -(float) $this->logged($scope, $window)
            ->where('kind', LoyaltyLedger::REVERSE)
            ->sum('points_delta');
        $claimed = $this->logged($scope, $window)->where('redemption_claimed', true)->count();

        $observedFrom = $this->observedFrom($scope);

        $caveats = [];

        if ($observedFrom !== null && $this->windowReachesBackPast($window, $observedFrom)) {
            $caveats[] = MetricCaveat::LOYALTY_LOG_COVERAGE;
        }

        if ($claimed > 0) {
            $caveats[] = MetricCaveat::LOYALTY_REDEMPTION_NOT_SEPARABLE;
        }

        return new LoyaltyPointFigures(
            $this->key(),
            'loyalty_point_transactions.created_at',
            $movements,
            $customers,
            round($awarded, 2),
            round($net, 2),
            $spends,
            $unexplained,
            $claimed,
            $reversals,
            round($pointsTakenBack, 2),
            $observedFrom,
            $scope,
            $window,
            $caveats,
            $this->notes($observedFrom),
        );
    }

    /**
     * The shape returned when the log holds nothing readable, so that every caller gets the same
     * object whichever branch it came from.
     */
    private function nothingObserved(MetricScope $scope, MetricWindow $window): LoyaltyPointFigures
    {
        return new LoyaltyPointFigures(
            $this->key(),
            'loyalty_point_transactions.created_at',
            0, 0, 0.0, 0.0, 0, 0, 0, 0, 0.0,
            null,
            $scope,
            $window,
            [],
            $this->notes(null),
        );
    }

    /**
     * What a consumer could not otherwise infer, including the quantity this metric refuses.
     *
     * `points_redeemed_not_derivable` is a constant `true` on purpose. A note that appeared only
     * when there happened to be a folded movement would read as "this time we could not tell",
     * whereas the statement is structural: this log never records a gross redemption, whatever rows
     * are in it.
     *
     * `balance_observable` is the vendored substrate's presence, read through `LoyaltyBalance` so
     * that the capability question has one answer in the application. It is what lets a surface tell
     * "this store has no loyalty programme installed" from "this store's programme has never moved a
     * balance" -- two different sentences for the same zero.
     *
     * @return array<string, mixed>
     */
    private function notes(?CarbonImmutable $observedFrom): array
    {
        return [
            'source' => self::SOURCE_LOYALTY_LOG,
            'points_redeemed_not_derivable' => true,
            'balance_observable' => LoyaltyBalance::available(),
            'observed_from' => $observedFrom?->toDateString(),
        ];
    }

    /**
     * A fresh query over the log, store-scoped and windowed. One per aggregate, never cloned.
     *
     * `clone` IS AVOIDED DELIBERATELY: an Eloquent builder's underlying query builder is shared
     * unless `__clone` copies it, and a reader checking that has to know which framework version is
     * installed. A fresh builder cannot be wrong.
     *
     * THE WINDOW IS APPLIED TO THE UNDERLYING QUERY BUILDER, because `MetricWindow::applyTo()` takes
     * `Illuminate\Database\Query\Builder` -- the same object this Eloquent builder wraps and reads
     * its wheres from, so the bound sticks. Re-implementing the window's whole-day widening here
     * instead would be a second copy of the rule that `orders.cancel_date` is a DATE while the rest
     * are DATETIME, and the two copies would drift.
     */
    private function logged(MetricScope $scope, MetricWindow $window): Builder
    {
        $query = LoyaltyPointTransaction::query()
            ->whereIn('loyalty_point_transactions.store_id', $scope->storeIds());

        $window->applyTo($query->getQuery(), 'loyalty_point_transactions.created_at');

        return $query;
    }

    /**
     * The day of the earliest movement this log holds for the scope, over the WHOLE log.
     *
     * Deliberately not windowed: the question is from when these figures can be read at all, which
     * is the loyalty analogue of what `LedgerCoverage` answers for the financial ledger -- and
     * `LedgerCoverage` itself is **not** the right instrument here, for the reason §17 states: it
     * measures `orders` against `store_order_financials` and says nothing whatever about whether a
     * loyalty movement was logged.
     *
     * It is measured from the log rather than from a cut-over constant, for `LedgerCoverage`'s own
     * reason: a hard-coded date goes stale and says nothing about one store that installed the
     * programme years after another.
     */
    private function observedFrom(MetricScope $scope): ?CarbonImmutable
    {
        $earliest = $this->logged($scope, MetricWindow::allTime())->min('created_at');

        return $earliest === null ? null : CarbonImmutable::parse((string) $earliest)->startOfDay();
    }

    /**
     * Does this window ask about days before the log's first row?
     *
     * COMPARED AS DAYS, not as instants, because that is what `applyTo()` queries: a window is an
     * inclusive span of whole days. A window starting ON the day of the first observed movement is
     * inside the observed period and carries no coveage caveat -- every movement of that day is in
     * the log if it happened, because the observer writes each one while the balance column exists.
     * A window with no start reaches back forever and therefore always reaches back past it.
     */
    private function windowReachesBackPast(MetricWindow $window, CarbonImmutable $observedFrom): bool
    {
        $from = $window->from();

        if ($from === null) {
            return true;
        }

        return $from->copy()->startOfDay()->lessThan($observedFrom);
    }
}
