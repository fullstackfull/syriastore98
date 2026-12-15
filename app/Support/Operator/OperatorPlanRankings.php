<?php

namespace App\Support\Operator;

use App\Models\Plan;
use App\Models\PlanCoupon;
use App\Models\PlanOrder;
use App\Models\PlanUserCoupon;

/**
 * J48 — THE OPERATOR DASHBOARD'S `Popular Plan` AND `Popular Coupon` RANKINGS.
 * =================================================================================================
 *
 * **OWNER DECISION, 2026-11-29 — `J48`, "Approve Mirror F257":**
 *
 *   > Exclude cancelled orders while retaining valid orders regardless of payment status. Apply the
 *   > equivalent documented eligibility rule to Popular Plan purchases without inventing
 *   > subscription states. Disclose excluded orphan records clearly rather than silently dropping
 *   > them.
 *
 * `F257` (owner, 2026-11-01, `bbc712a6d`) is the merchant dashboard's *Order value*: it excludes
 * `delivered_status = 2` (cancelled) and counts every other order **regardless of
 * `payment_status`**. The same commit pinned what it deliberately did NOT do — *"RETURNS ARE STILL
 * INCLUDED, AND THAT IS PINNED AS A NON-DECISION"* — because *"F257 names CANCELLED orders and
 * nothing else, so excluding returns would be inventing the next decision."*
 *
 * `GAP-231` (`8cb288150`) had narrowed both rankings to **settled** purchases, which is strictly
 * broader than that: it also dropped `pending`, `failed` and `rejected`. `J48` overrules it. The
 * measured effect of the narrowing being undone, on one fixture of 5 coupons and 30 redemptions
 * (MariaDB at the production collation and SQLite, 16 checks 0 failed): the card named a DIFFERENT
 * coupon, the leader's count was 5 instead of 12, and all five coupons sat in different positions.
 *
 * =================================================================================================
 *  WHAT "CANCELLED" MEANS FOR A PLAN PURCHASE: NOTHING, MEASURED. SO NOTHING IS EXCLUDED FOR IT.
 * =================================================================================================
 *
 * The owner's words are *"without inventing subscription states"*, so the rule is applied only to
 * states that exist. `plan_orders` carries **no lifecycle column at all** — no `delivered_status`,
 * no `status`, no `cancelled_at`. Three migrations touch the table and that is the whole schema
 * (`create_plan_orders_table`, `add_is_refund_to_plan_orders_table`, and
 * `create_order_gateway_references_table`, which only references it). The two candidate
 * counterparts are both the wrong shape:
 *
 *   - **`payment_status`** is the payer's settlement — the exact dimension `F257` ruled irrelevant.
 *     `PlanOrderSettledStatusCensusTest` classifies all eight spellings the application writes
 *     (`success`, `succeeded`, `approved`, `pending`, `rejected`, `failed`, `fail`, `pandding`) and
 *     **not one means cancelled**. `rejected` is the operator refusing an uploaded bank-transfer
 *     receipt: a payment outcome, not a cancelled purchase.
 *   - **`is_refund`** is `PlanController::refund` sending the money back — the counterpart of a
 *     RETURN, which `F257` kept on purpose. Excluding it would be inventing the next decision in
 *     the same words that commit used to refuse doing so.
 *
 * So no purchase is excluded for its status, and
 * `OperatorRankingsMirrorF257Test::test_premise_a_plan_purchase_carries_no_cancellation_state` is
 * the tripwire: the day a real cancellation state arrives, that case reddens and the exclusion is
 * applied here rather than discovered from a wrong figure.
 *
 * =================================================================================================
 *  THE ONE EXCLUSION THAT REMAINS, AND IT IS DISCLOSED RATHER THAN SILENT.
 * =================================================================================================
 *
 * `plan_user_coupons.order` is a STRING matched against `plan_orders.order_id` with no foreign key,
 * so a redemption can name an order that does not exist. Such a row is not an unpaid purchase — it
 * is not a purchase, and it cannot be ranked against the ones that are. It is therefore excluded
 * from `Popular Coupon`, and `orphanedRedemptionCount()` puts the number on the screen in both
 * languages, which is the owner's third sentence. On the `J48` fixture one coupon held **seven**
 * such rows, was ranked SECOND on the platform under the old rule, and then vanished with nothing
 * on the screen distinguishing that exclusion from "unpaid".
 *
 * =================================================================================================
 *  TWO MECHANICAL CONSTRAINTS THIS CLASS EXISTS TO HOLD IN ONE PLACE.
 * =================================================================================================
 *
 * **1. `whereExists`/`whereNotExists`, NEVER A JOIN.** The match column carries no foreign key and
 * no guaranteed unique index on the live table, so a join would multiply a redemption by however
 * many plan orders share the id. `EXISTS` is a per-row boolean and cannot multiply or drop rows
 * whatever the index situation is. (`create_plan_orders_table` does declare `->unique()` on
 * `order_id` and `verify-plan-order-id-uniqueness-on-mysql.php` confirms it materialises on
 * MariaDB 10.11 — but CLAUDE.md records that the migrations are not the schema, and using `EXISTS`
 * is what makes the live answer not matter.)
 *
 * **2. THE RANKING MUST BE ROOTED ON `PlanUserCoupon`, THE TABLE THE WRITES GO TO.** Most models
 * here are `Cachable` and laravel-model-caching keys a result under the model being QUERIED. A
 * `PlanCoupon::withCount('planUserCoupons')` aggregate caches under `plan_coupons`, which a
 * redemption write does not invalidate, so the card kept naming the previous winner — measured, and
 * pinned by `PlanCouponRankingFreshnessTest`. Rooting on `PlanUserCoupon` makes the figure follow
 * the data for the same reason the original per-coupon `used_coupon()` loop did, without that
 * loop's one query per coupon: that loop was `PlanCoupon::get()` and then `$coupon->used_coupon()`
 * inside a `foreach`, measured at exactly **12 queries against `plan_user_coupons` for 12 coupons**
 * on every load of the operator's landing page, unbounded by the number of coupons the platform has.
 *
 * **`toBase()` IS NOT WHAT MAKES IT FRESH** — measured, because a mutation that removed it SURVIVED
 * `PlanCouponRankingFreshnessTest`: the cache tag would be `plan_user_coupons` either way. It is
 * kept for three other reasons: it avoids hydrating an Eloquent `PlanUserCoupon` out of a row
 * holding only `coupon_id` and a count; it is the shape
 * `PlatformAnalyticsFigures::topStoresByPageViews()` already uses for a ranking on this screen; and
 * `CacheKey::make()` composes table, model, columns, wheres, havings, with-models, orderBy, offset,
 * limit and bindings and has **no GROUP BY component**, so two aggregates over the same table with
 * the same select list and ordering but different `groupBy` would collide on one cache key. There
 * is no second such query today, so that last one is latent — but it is a reason to keep `toBase()`
 * rather than treat it as removable. Dropping global scopes with it is safe and was checked rather
 * than assumed: `PlanUserCoupon` has no global scopes and is not in `config/tenancy.php`'s
 * `scoped_models`, these SaaS tables being platform-level, and the only caller is the operator's
 * own dashboard.
 *
 * **HOW BAD THE STALENESS WAS IN PRODUCTION**, stated so the measurement above is not read as a
 * production data-integrity incident. `Caching::cache()` applies tags only for a `TaggableStore`.
 * `ArrayStore` is one and the suite uses it (`phpunit.xml`); `DatabaseStore` is NOT, and production
 * runs `CACHE_STORE=database`, where `config/laravel-model-caching.php` records that every model
 * save flushes the whole store. So the stale window was unbounded in the suite and closed in
 * production on the next save of any `Cachable` model.
 *
 * `used_coupon()` IS UNTOUCHED, and the product therefore still holds two meanings of "used" for
 * one plan coupon — the exhaustion limit every payment path enforces counts every row, orphans
 * included, from about 120 call sites, and `PlanCouponRefusalPersistsNothingTest` and
 * `verify-plan-coupon-refusal-ordering-on-mysql.php` both pin its platform-wide meaning. Under
 * `J48` the two now agree except for orphan rows, which is a far smaller divergence than the
 * settled rule produced (a coupon could be exhausted at 12 of 12 and ranked third on 3) and is the
 * reason the orphan count is on the screen.
 *
 * BOTH SEMANTICS OF THE ORIGINAL `foreach` SURVIVE, and `OperatorDashboardCardLabelsTest` pins
 * them: a coupon nobody has redeemed never wins (the loop started `$maxValue = 0` and used `>`, so
 * a zero count never set a name; a coupon with no rows is not in the `GROUP BY` at all, which is
 * the same outcome by construction), and a tie goes to the lowest id (`>` never displaced an equal
 * count and `get()` returns primary-key order, hence `orderBy('coupon_id')`).
 */
final class OperatorPlanRankings
{
    /**
     * The name of the plan with the most purchases, or `''` when nothing has been bought.
     *
     * EVERY `plan_orders` ROW COUNTS, whatever its `payment_status` — `J48`. The aggregation stays
     * in the database: this method has twice been repaired for pulling every row into PHP, and the
     * predicate change must not undo that. `MIN(id)` is the tie-break, because a ranking with no
     * stable tie-break flaps between two values on identical data.
     */
    public static function popularPlan(): string
    {
        $ranked = PlanOrder::query()
            ->selectRaw('plan_id, COUNT(*) as purchases, MIN(id) as first_order_id')
            ->groupBy('plan_id')
            ->orderByDesc('purchases')
            ->orderBy('first_order_id')
            ->limit(1)
            ->toBase()
            ->first();

        if ($ranked === null) {
            return '';
        }

        return (string) (Plan::find((int) $ranked->plan_id)?->name ?? '');
    }

    /**
     * How many subscription purchases the platform has recorded — the `Total Plan Orders` card.
     *
     * `ADM-001` / `GAP-231`. EVERY `plan_orders` ROW COUNTS, whatever its `payment_status`, by the
     * same `J48` reading as the two rankings above and for the same measured reason: a plan
     * purchase has no cancellation state, so the one approved exclusion has nothing to exclude.
     * The figure is therefore identical to the bare `PlanOrder::count()` it replaces — **the
     * change is that the basis is now stated and shared with the cards beside it**, so a later
     * narrowing has to disagree with `J48` in one visible place instead of in three separate
     * methods.
     *
     * THE TWO COUNTERPARTS THAT WERE REJECTED are the class docblock's, unchanged: `payment_status`
     * is the dimension `F257` ruled irrelevant, and `is_refund` is the counterpart of a RETURN,
     * which `F257` kept on purpose. `OperatorRankingsMirrorF257Test`'s premise case is the
     * tripwire for both.
     *
     * NO `whereExists` HERE, deliberately. The coupon ranking needs one because
     * `plan_user_coupons.order` is an unconstrained string into `plan_orders`; this counts
     * `plan_orders` itself, so there is no join and nothing to orphan. Rooted on the model rather
     * than `DB::table()` so the count follows a write: `PlanOrder` is `Cachable`, and
     * `PlanCouponRankingFreshnessTest` records what rooting an aggregate on the wrong table cost
     * this screen once already.
     */
    public static function totalPlanOrders(): int
    {
        return (int) PlanOrder::query()->toBase()->count();
    }

    /**
     * The name of the coupon with the most redemptions against an existing plan order, or `''`.
     */
    public static function popularCoupon(): string
    {
        $ranked = self::rankedCouponRedemptions(1);

        if ($ranked === []) {
            return '';
        }

        $couponId = (int) array_key_first($ranked);

        return (string) (PlanCoupon::find($couponId)?->name ?? '');
    }

    /**
     * Coupon id => redemptions against an existing plan order, highest first.
     *
     * KEYED AND ORDERED, and the order is the assertable part: a card that names the right leader
     * for the wrong reason is the failure this question produced twice, so
     * `OperatorRankingsMirrorF257Test` compares the whole ranking rather than its head. A tie goes
     * to the lower `coupon_id`, which is what the original `foreach` + `>` comparison did.
     *
     * A coupon nobody has redeemed is absent rather than present with a zero: it is not in the
     * `GROUP BY` at all, which reproduces the original loop's `$maxValue = 0` starting point.
     *
     * @return array<int, int>
     */
    public static function rankedCouponRedemptions(?int $limit = null): array
    {
        $query = PlanUserCoupon::query()
            ->whereExists(fn ($sub) => self::redeemedAgainstAnExistingOrder($sub))
            ->selectRaw('coupon_id, COUNT(*) as redemptions')
            ->groupBy('coupon_id')
            ->orderByDesc('redemptions')
            ->orderBy('coupon_id');

        if ($limit !== null) {
            $query->limit($limit);
        }

        $ranking = [];

        foreach ($query->toBase()->get() as $row) {
            $ranking[(int) $row->coupon_id] = (int) $row->redemptions;
        }

        return $ranking;
    }

    /**
     * How many redemptions name no existing plan order, and are therefore excluded.
     *
     * THE NUMBER THE OWNER RULED MUST BE ON THE SCREEN. It is the exact complement of the
     * `whereExists` above — the same predicate negated — so the disclosed count and the exclusion
     * it describes cannot drift apart.
     *
     * Rooted on `PlanUserCoupon` for the same cache reason as the ranking: a new orphan row has to
     * move this number on the next request.
     */
    public static function orphanedRedemptionCount(): int
    {
        return (int) PlanUserCoupon::query()
            ->whereNotExists(fn ($sub) => self::redeemedAgainstAnExistingOrder($sub))
            ->toBase()
            ->count();
    }

    /**
     * The correlated existence test: this `plan_user_coupons` row names a real `plan_orders` row.
     *
     * NO `payment_status` PREDICATE, BY DECISION. `J48` keeps every purchase whatever its payment
     * status, so the only question asked here is whether the named order exists at all.
     *
     * @param  \Illuminate\Database\Query\Builder  $sub
     * @return \Illuminate\Database\Query\Builder
     */
    private static function redeemedAgainstAnExistingOrder($sub)
    {
        return $sub
            ->from('plan_orders')
            ->whereColumn('plan_orders.order_id', 'plan_user_coupons.order');
    }
}
