<?php

namespace App\Support\Metrics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * `MKT-001` (d) — HOW MANY TIMES EACH COUPON WAS ACTUALLY REDEEMED, PER STORE.
 * =================================================================================================
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `MKT-001` row: *"(d) PARTIALLY IMPLEMENTED —
 * marketing PERFORMANCE figures. **No per-coupon redemption count** or revenue, no newsletter list
 * growth, no flash-sale performance. The per-coupon redemption COUNT is buildable now
 * (`CouponRedemption` already exists); the RATE figures need a definition first and are recorded in
 * the decision register, not built."*
 *
 * THIS CLASS IS THE COUNT, AND DELIBERATELY NOTHING ELSE.
 *
 *   * **NO RATE.** A redemption rate needs a denominator nobody has chosen — coupons issued?
 *     baskets that qualified? shoppers who saw it? — and `PHASE-05-METRIC-DEFINITIONS.md` exists so
 *     that a number is not shown before somebody has said what it means. `coupons.coupon_limit` is
 *     sitting in the same list and dividing by it would be inventing exactly that denominator.
 *   * **NO REVENUE.** The row allows it *"if the data supports it honestly"* and it does not, for a
 *     reason that is a finding rather than an omission: the money a coupon is associated with can
 *     be read two ways that disagree. `order_coupon_details.coupon_discount_amount` is per DETAIL
 *     ROW, so it double-counts whenever one order carries two rows for one coupon — the same
 *     fan-out the count below uses `DISTINCT` to survive — while `orders.coupon_price` is per order
 *     and would silently become a SECOND figure for the subject `CouponRedemption` already reports
 *     from the first. Neither is "revenue" in any case: both are the DISCOUNT GIVEN, and revenue
 *     attributable to a coupon needs a decision about which order total, refunds and currency
 *     mixing. That decision is the owner's, not engineering's.
 *
 * -------------------------------------------------------------------------------------------------
 * A REDEMPTION IS AN ORDER, NOT A ROW
 * -------------------------------------------------------------------------------------------------
 *
 * `order_coupon_details` carries `product_order_id` beside `order_id`, so its shape permits more
 * than one row per order, and the pre-fix writers were not idempotent (`CouponRedemptionRecorder`
 * added that guarantee going forward, for rows IT writes). `COUNT(DISTINCT orders.id)`, for the
 * reason `CouponRedemptionCoverage` states for the same join: a fan-out must not count one order
 * twice.
 *
 * -------------------------------------------------------------------------------------------------
 * THE COVERAGE DOCTRINE IS `CouponRedemption`'S, CALLED RATHER THAN RE-DECIDED
 * -------------------------------------------------------------------------------------------------
 *
 * P4-F134 recorded no redemption at all and P4-F135 recorded refused ones. Both fixes are
 * forward-only — backfilling financial records is forbidden by the rule that governs the ledger
 * (owner decision D1) — so what an all-time count means depends on the store, and
 * {@see CouponRedemptionCoverage} is where that is already worked out. Three states, and the third
 * is the one that matters:
 *
 *   * **complete** -> count every recorded order, all time, no caveat.
 *   * **complete from a day** -> count orders dated on or after it, carry
 *     {@see MetricCaveat::COUPON_REDEMPTION_COVERAGE}, and state the day. Counting all-time here
 *     would quietly mix a sound period with an unbounded one.
 *   * **nothing complete** -> `countFor()` is **null**, not 0, and the caveat is the BLOCKING
 *     {@see MetricCaveat::COUPON_REDEMPTION_UNRELIABLE}. A 0 in a Redemptions column is a claim —
 *     *this coupon has never been used* — and here there is no period in which it could be
 *     checked. `CustomerDataTable` records the same rule for the ledger money columns: null
 *     renders as "Not available", never as a zero.
 *
 *     THIS STATE IS NARROWER THAN IT FIRST LOOKS, and a test case written on the wider reading was
 *     red against correct behaviour. It is NOT "the store used the pre-fix `order-save` route":
 *     dated unrecorded orders still give `CouponRedemptionCoverage` a day to start after, which is
 *     the SECOND state, and a 0 inside that period is then a true statement. Only when the latest
 *     unrecorded redemption carries no usable `order_date` is there no period to state at all.
 *
 * AN ORDER WITH NO `order_date` CANNOT BE PLACED IN A PERIOD. `orders.order_date` is nullable, so
 * the `>=` comparison of the second state excludes such an order. For a store in the FIRST state
 * there is no comparison and it is counted. That asymmetry is stated rather than hidden: it is the
 * same one `CouponRedemptionCoverage` already carries in `undatedOrdersWithoutRow()`, and the
 * alternative — placing an undated order inside a window — would be inventing a date.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY
 * -------------------------------------------------------------------------------------------------
 *
 * `order_coupon_details` HAS NO `store_id` COLUMN — measured, and `CouponRedemption`'s docblock
 * records it. The tenant predicate can therefore come only from the order the row belongs to, so
 * the query joins `orders` and names `orders.store_id`. The store id is an argument and every
 * caller derives it from the AUTHENTICATED principal (`getCurrentStore()`), never from request
 * input: CLAUDE.md records that a predicate built from caller-supplied input is not a tenant check.
 *
 * A NON-POSITIVE STORE ID YIELDS NOTHING RATHER THAN EVERYTHING. `getCurrentStore()` answers 0 for
 * a principal with no store in scope, and without this arm the query would run with no usable
 * predicate and report every tenant's redemptions. Fail closed.
 *
 * NO GLOBAL SCOPE IS IN PLAY — the query builder is used on purpose, as every metric in this
 * namespace does, and the store is an explicit predicate. (`Order` carries no `StoreScope` at all;
 * CLAUDE.md's table is explicit that relying on the scope here would protect nothing.)
 */
final class CouponRedemptionsByCoupon
{
    /** The store's redemption record is complete: the counts cover every order it has. */
    public const ALL_TIME = 'all_time';

    /** Complete only from {@see self::countedFrom()}: the counts cover that period and say so. */
    public const FROM = 'from';

    /** Nothing can be counted for this store. {@see self::countFor()} is null for every coupon. */
    public const NONE = 'none';

    /**
     * @param  array<int,int>  $counts  coupon id => redemptions, holding only coupons with at least one
     */
    private function __construct(
        private readonly int $storeId,
        private readonly string $coverage,
        private readonly ?CarbonImmutable $countedFrom,
        private readonly array $counts,
    ) {
    }

    public static function forStore(int $storeId): self
    {
        if ($storeId <= 0) {
            return new self(0, self::NONE, null, []);
        }

        $coverage = CouponRedemptionCoverage::forStore($storeId);

        if ($coverage->hasNothingComplete()) {
            return new self($storeId, self::NONE, null, []);
        }

        $from = $coverage->completeFrom();

        $query = DB::table('order_coupon_details')
            ->join('orders', 'orders.id', '=', 'order_coupon_details.order_id')
            ->where('orders.store_id', $storeId)
            /* `coupon_id` DEFAULTS TO 0 on this table, so a row that names no coupon is not a
               redemption of a coupon whose id happens to be 0 -- it is a row with nothing to
               attribute. Excluded rather than tallied under a key no coupon has. */
            ->where('order_coupon_details.coupon_id', '>', 0);

        if ($from !== null) {
            $query->where('orders.order_date', '>=', $from);
        }

        $rows = $query
            ->groupBy('order_coupon_details.coupon_id')
            /* STATIC SQL: one constant string, no interpolation and no caller value anywhere in it.
               `$storeId` and `$from` are bound parameters on the builder above. */
            ->selectRaw(
                'order_coupon_details.coupon_id as coupon_id, '
                .'COUNT(DISTINCT orders.id) as redemptions'
            )
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row->coupon_id] = (int) $row->redemptions;
        }

        return new self($storeId, $from === null ? self::ALL_TIME : self::FROM, $from, $counts);
    }

    /** Can any count be shown for this store at all? */
    public function isAvailable(): bool
    {
        return $this->coverage !== self::NONE;
    }

    /** One of {@see self::ALL_TIME}, {@see self::FROM}, {@see self::NONE}. */
    public function coverage(): string
    {
        return $this->coverage;
    }

    /** The first day the counts cover, or null when they cover all time (or nothing). */
    public function countedFrom(): ?CarbonImmutable
    {
        return $this->countedFrom;
    }

    public function storeId(): int
    {
        return $this->storeId;
    }

    /**
     * REDEMPTIONS FOR ONE COUPON, or null when no count may be shown for this store.
     *
     * The difference between `0` and `null` is the whole of the coverage doctrine above: `0` says
     * the coupon was not used in a period the store really has records for; `null` says the store
     * has no records to count.
     */
    public function countFor(int $couponId): ?int
    {
        if (! $this->isAvailable()) {
            return null;
        }

        return $this->counts[$couponId] ?? 0;
    }

    /**
     * THE CAVEATS THAT TRAVEL WITH THESE COUNTS, in the vocabulary the analytics screen already
     * uses, so a merchant reads the same sentence here as there and a translator has one string.
     *
     * @return list<string> {@see MetricCaveat} constants
     */
    public function caveats(): array
    {
        return match ($this->coverage) {
            self::ALL_TIME => [],
            self::FROM => [MetricCaveat::COUPON_REDEMPTION_COVERAGE],
            default => [MetricCaveat::COUPON_REDEMPTION_UNRELIABLE],
        };
    }
}
