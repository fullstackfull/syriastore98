<?php

namespace App\Support\Metrics;

/**
 * SECTION 9 -- Coupons actually consumed. **AUTHORITATIVE PER WINDOW, NOT IN GENERAL.** P5-5.
 *
 * Owner: "Review P4-F134 and P4-F135 before using coupon-redemption records as authoritative
 * data." BOTH ARE NOW REVIEWED AND FIXED (2026-11-20), so that instruction is discharged -- and
 * the honest answer it yields is neither "still blocked" nor "authoritative". It is per window.
 *
 * WHAT THEY WERE, because the pre-fix period still carries both errors and this class still has to
 * say so:
 *
 *   - P4-F134: `ordersave` recorded NO coupon redemption at all, for every order -- redemption is
 *     UNDER-counted for that period by an unknown amount. (Measured: a coupon limited to one use
 *     per shopper discounted two orders for the same shopper.)
 *   - P4-F135: a REFUSED coupon still wrote `order_coupon_details` and `user_coupons`, burning the
 *     shopper's allowance -- redemption is OVER-counted by an unknown amount.
 *
 * WHY THE FIX DOES NOT MAKE THE WHOLE SERIES SOUND. It is forward-only: historical rows are
 * deliberately NOT backfilled, because writing financial records for past orders is forbidden by
 * the rule that governs the ledger (owner decision D1). So a window reaching back into the pre-fix
 * period carries errors in both directions, unbounded, exactly as before -- and keeps the BLOCKING
 * `MetricCaveat::COUPON_REDEMPTION_UNRELIABLE`. A window lying entirely inside a store's complete
 * period is sound and gets the QUALIFYING `COUPON_REDEMPTION_COVERAGE` instead, which says where
 * the records start rather than refusing the figure.
 *
 * `App\Support\Metrics\CouponRedemptionCoverage` finds that start, per store, from the data: the
 * day after the latest DISCOUNTED order with no coupon-detail row. It is `LedgerCoverage`'s rule
 * applied to a different pair of tables, and it is derived rather than a hard-coded cut-over date
 * because the fix ships when it is deployed, a store that never used the API has nothing missing,
 * and an order lost to some later failure would be invisible to a constant.
 *
 * The class existed before any of this rather than being omitted, because campaign MANAGEMENT was
 * never blocked -- only outcome measurement was -- and a surface that needs the figure should get
 * it with the right warning attached rather than reimplement the query without one.
 *
 * `order_coupon_details` HAS NO `store_id` COLUMN -- measured. Its tenant predicate can only come
 * from the order it belongs to, so this metric joins from `orders` rather than querying the detail
 * table directly. A `whereIn('store_id', ...)` on that table would not compile, and a join without
 * the predicate would read every tenant's coupons.
 */
final class CouponRedemption extends Metric implements SingleFigureMetric
{
    public function key(): string
    {
        return 'coupon_redemption';
    }

    public function definition(): string
    {
        return 'PHASE-05-METRIC-DEFINITIONS.md §9';
    }

    /**
     * IS THIS WINDOW INSIDE EVERY SCOPED STORE'S COMPLETE PERIOD? P5-5.
     *
     * The owner instruction was to review P4-F134 and P4-F135 before treating these records as
     * authoritative. Both are now reviewed and fixed, and the honest consequence is neither "still
     * blocked" nor "authoritative" but PER WINDOW: the fix is forward-only and history is not
     * backfilled, so a window after a store's last unrecorded redemption is sound and one reaching
     * behind it is not.
     *
     * THREE WAYS THIS ANSWERS NO, each of them a real case rather than defensiveness:
     *
     *   * an ALL-TIME window necessarily includes the pre-fix period, so it can never be sound;
     *   * a window with no `from()` is open-ended backwards and is the same thing;
     *   * in a CROSS-TENANT scope every store must be sound, because one store still carrying
     *     unrecorded redemptions makes the summed figure carry them too. Decided per store and
     *     ANDed -- taking the best store's coverage would be the kind of aggregate that is right
     *     about nothing.
     *
     * It fails CLOSED: anything it cannot establish keeps the blocking caveat.
     */
    private function windowIsFullyRecorded(MetricScope $scope, MetricWindow $window): bool
    {
        if ($window->isAllTime()) {
            return false;
        }

        $from = $window->from();

        if ($from === null) {
            return false;
        }

        $storeIds = $scope->storeIds();

        if ($storeIds === []) {
            return false;
        }

        foreach ($storeIds as $storeId) {
            $coverage = CouponRedemptionCoverage::forStore((int) $storeId);

            if ($coverage->isComplete()) {
                continue;
            }

            $completeFrom = $coverage->completeFrom();

            // `hasNothingComplete()` lands here with a null start: nothing can be said for it.
            if ($completeFrom === null || $from->lt($completeFrom)) {
                return false;
            }
        }

        return true;
    }

    /**
     * THE ONE AMOUNT EXPRESSION, AS A CONSTANT, SO `for()` AND `byCoupon()` CANNOT DRIFT APART.
     *
     * `P4-F120`, OWNER RULING 2026-12-13: *"the authoritative financial meaning of an applied
     * discount is the actual monetary amount deducted, not the configured percentage rate"*, and
     * *"use the existing server-derived `applied_discount_amount` as the authoritative monetary
     * value"*.
     *
     * `CouponDiscountAmountProducerCensusTest` measures where each figure comes from: on the
     * unflagged non-fixed-product branch and on the flagged non-fixed-product branch where the
     * store HAS a shipping method configured, `coupon_discount_amount` is
     * `$coupon->discount_amount` — the CONFIGURED RATE. So a 10% coupon that took 22.00 off a
     * 220.00 basket contributed **10.00** to a merchant's coupon-redemption total, a flat coupon
     * contributed its real money, and the two were added together.
     *
     * `applied_discount_amount` (`GAP-1401`) is server-derived at all seventeen gateway writers and
     * at `CouponRedemptionRecorder`, from a source no request can reach, and is NULL exactly when
     * no writer established one. Preferring it and falling back to the legacy column keeps every
     * historical row answering what it answers today — the ruling's *"preserve historical
     * records"*, with no migration and no backfill — while every row written since `GAP-1401`
     * contributes the money that was actually deducted.
     *
     * IT IS A CONSTANT BECAUSE `P05-10` ADDED A SECOND READER. The expression is on
     * `Metric::AMOUNT_EXPRESSIONS`' closed allowlist, so a divergent copy would be REFUSED rather
     * than silently wrong — but refused at run time, on a reporting screen, which is a worse way to
     * find out than not being able to write the copy at all.
     */
    private const AMOUNT_EXPRESSION = 'COALESCE(order_coupon_details.applied_discount_amount, '
        . 'order_coupon_details.coupon_discount_amount)';

    public function for(MetricScope $scope, MetricWindow $window): MetricResult
    {
        $aggregate = $this->sumByCurrency(
            $this->redemptionJoin($scope, $window),
            'orders.currency_code',
            self::AMOUNT_EXPRESSION
        );

        return $this->resultFor($scope, $window, $aggregate);
    }

    /**
     * THE RESULT, WITH ITS CAVEATS AND NOTES, BUILT ONCE FOR BOTH GROUPINGS.
     *
     * THE CAVEATS ARE ABOUT COVERAGE — which orders recorded a redemption at all — not about which
     * column the figure is read from, so they are identical for the total and for any one coupon
     * inside it. Composing them twice would be two chances to answer the same question differently;
     * `byCoupon()`'s whole argument is that there is one answer.
     *
     * @param  array{byCurrency: array<string, float>, rowCount: int}  $aggregate
     */
    private function resultFor(MetricScope $scope, MetricWindow $window, array $aggregate): MetricResult
    {
        $fullyRecorded = $this->windowIsFullyRecorded($scope, $window);

        return MetricResult::make(
            $this->key(),
            MetricResult::RECORD_SETTLEMENT,
            'orders.order_date',
            $aggregate['byCurrency'],
            $aggregate['rowCount'],
            $scope,
            $window,
            [
                /*
                 * ONE OF TWO, chosen from the data rather than fixed. The blocking caveat is still
                 * the right answer for a window reaching back before the P4-F134/F135 recording
                 * fix -- that period really is under-counted AND over-counted, and history is not
                 * backfilled. For a window inside the complete period it would be a false warning,
                 * and a merchant taught to ignore caveats is worse off than one who gets none.
                 */
                $fullyRecorded
                    ? MetricCaveat::COUPON_REDEMPTION_COVERAGE
                    : MetricCaveat::COUPON_REDEMPTION_UNRELIABLE,
                /* Both columns of the COALESCE are `float()` on `order_coupon_details`, i.e.
                   a MySQL `double`, so the basis is the same for the expression as it was
                   for the column alone. */
                MetricCaveat::FLOAT_PRECISION,
            ],
            $fullyRecorded
                ? [
                    'recording_fixed_by' => ['P4-F134', 'P4-F135'],
                    'coverage' => 'the window lies inside every scoped store\'s complete period',
                    'history_backfilled' => false,
                    'authoritative' => true,
                ]
                : [
                    'blocked_by' => ['P4-F134', 'P4-F135'],
                    'error_direction' => 'both, neither quantified',
                    'reason' => 'the window reaches back before the recording fix, which is not backfilled',
                    'authoritative' => false,
                ],
        );
    }

    /**
     * `P05-10` / `P5-5` — THE SAME FIGURE, GROUPED BY THE COUPON THAT PRODUCED IT.
     *
     * -------------------------------------------------------------------------------------------
     *  WHY THIS IS A METHOD ON THIS CLASS AND NOT A CLASS OF ITS OWN
     * -------------------------------------------------------------------------------------------
     * A per-coupon money report is one aggregation with a second GROUPING, not a second
     * aggregation, and the distinction is the whole of this method's design. A new
     * `CouponMoneyByCoupon` class would hold a second answer to *"how much did a coupon discount"*,
     * and two answers to one money question is the defect `P4-F120` is: `orders.coupon_price` and
     * `order_coupon_details.coupon_discount_amount` were both read as "the discount" and they
     * disagree. So `for()` and this method share one amount expression, one tenant predicate, one
     * coverage doctrine and one caveat pair, and the ONLY difference between them is `GROUP BY`.
     * If the owner ruling that chose the expression is ever revisited, there is one line to change.
     *
     * CONSEQUENTLY THE TOTAL AND THE ROWS CANNOT DISAGREE, and that is asserted rather than
     * asserted-about: summing this method's rows per currency reproduces `for()`'s own
     * `byCurrency()` exactly, which `CouponPerformanceIsTheSameFigureGroupedTest` measures. A
     * report whose rows do not add up to the total above them is worse than no report, because a
     * merchant checks exactly that and concludes the wrong one is broken.
     *
     * -------------------------------------------------------------------------------------------
     *  WHAT A ROW IS, AND THE TWO THINGS IT DELIBERATELY IS NOT
     * -------------------------------------------------------------------------------------------
     * One row per coupon CODE as the order recorded it, carrying a `MetricResult` of the money and
     * a DISTINCT count of the orders behind it.
     *
     *   * THE CODE COMES FROM `order_coupon_details.coupon_code`, NOT FROM `coupons`. The detail
     *     row preserves the code as it was used; the coupon row can be renamed or deleted
     *     afterwards. Reporting a renamed coupon's current name against a past order's money would
     *     state something that was never true, and a deleted coupon would drop its money out of the
     *     report entirely while leaving it in the total above -- the disagreement this method
     *     exists not to create. `coupon_id` travels beside it for a surface that wants to link.
     *   * THE COUNT IS `COUNT(DISTINCT orders.id)`, for `CouponRedemptionsByCoupon`'s reason, in
     *     its words: *"a fan-out must not count one order twice."* `order_coupon_details` carries
     *     `product_order_id` beside `order_id`, so its shape permits more than one row per order
     *     and the pre-fix writers were not idempotent. The MONEY is summed over detail rows on
     *     purpose -- two rows are two discounts -- while the ORDER COUNT is of orders.
     *   * IT IS NOT A RATE AND NOT REVENUE. `CouponRedemptionsByCoupon` argues both exclusions at
     *     length and nothing here reopens them: a redemption rate needs a denominator nobody has
     *     chosen, and revenue attributable to a coupon needs a decision about which order total,
     *     refunds and currency mixing. Both remain the owner's.
     *
     * -------------------------------------------------------------------------------------------
     *  THE BLOCKING CAVEAT IS CARRIED, NOT RESOLVED, AND THE ROWS ARE STILL BUILT
     * -------------------------------------------------------------------------------------------
     * Each row's `MetricResult` carries whichever of the two coverage caveats `for()` would carry
     * for the same scope and window, because it IS the same question about the same records. When
     * that is the BLOCKING `COUPON_REDEMPTION_UNRELIABLE`, `CaveatedFigure` refuses to print a
     * value and the surface shows the reason instead -- which is the right behaviour and is the
     * surface's to apply. This method does not pre-empt it by returning nothing: a caller that
     * needs the rows to explain WHY there is no figure still gets them.
     *
     * -------------------------------------------------------------------------------------------
     *  PER-COUPON QUERIES RATHER THAN ONE GROUPED STATEMENT, AND THE REASON IS THE ALLOWLIST
     * -------------------------------------------------------------------------------------------
     * `sumByCurrency()` is the audited helper: it refuses any amount expression outside
     * `Metric::AMOUNT_EXPRESSIONS` and any currency column outside its own closed set, BEFORE the
     * first SQL construction. Grouping by coupon in one statement would mean a second raw grouping
     * column concatenated into SQL and a third closed set to maintain. Instead the coupon ids are
     * read with a plain builder `pluck` -- no raw SQL at all -- and the audited helper is called
     * once per coupon with a parameterised `where`. The statement count is the number of coupons
     * REDEEMED in the window, not the number a store owns, and this is a reporting screen rather
     * than a request path. A cheaper query is not worth a new way for request text to reach raw SQL.
     *
     * @return list<array{coupon_id: int, code: string, orders: int, stores: int, result: MetricResult}>
     *         ordered by the largest single-currency amount first, then by code, so the order is
     *         deterministic even where `GROUP BY` guarantees none.
     */
    public function byCoupon(MetricScope $scope, MetricWindow $window): array
    {
        $codes = $this->redeemedCoupons($scope, $window);

        $rows = [];

        foreach ($codes as $coupon) {
            $query = $this->redemptionJoin($scope, $window)
                ->where('order_coupon_details.coupon_code', $coupon['code']);

            $aggregate = $this->sumByCurrency(
                $query,
                'orders.currency_code',
                self::AMOUNT_EXPRESSION
            );

            /* THE ORDER COUNT, ON ITS OWN QUERY. `sumByCurrency()` returns a count of DETAIL ROWS,
               which is the right denominator for nothing a reader wants: two rows for one order
               would read as two redemptions. The builder's own `distinct()` is used rather than a
               raw `COUNT(DISTINCT ...)`, so no text is concatenated. */
            $orders = $this->redemptionJoin($scope, $window)
                ->where('order_coupon_details.coupon_code', $coupon['code'])
                ->distinct()
                ->count('orders.id');

            /* HOW MANY STORES USED THIS CODE, for the cross-tenant caller. Two stores can own a
               coupon with the same code -- `coupons` is per store -- so a grouped row across
               tenants MERGES them, and an operator reading "SPRING: 900.00" over a platform where
               nine stores each ran their own SPRING would take it for one campaign. `D-N42` settled
               the same question for campaign traffic and the answer there is to say how many stores
               are behind the row. It is always 1 for a merchant and the merchant surface ignores
               it; computing it here rather than in the operator facade keeps one code path for the
               grouping, which is this method's whole argument. */
            $stores = $this->redemptionJoin($scope, $window)
                ->where('order_coupon_details.coupon_code', $coupon['code'])
                ->distinct()
                ->count('orders.store_id');

            $rows[] = [
                'coupon_id' => $coupon['coupon_id'],
                'code' => $coupon['code'],
                'orders' => (int) $orders,
                'stores' => (int) $stores,
                'result' => $this->resultFor($scope, $window, $aggregate),
            ];
        }

        /* DETERMINISTIC ORDER. Largest first is what a performance report is read for; the code is
           the tie-break so two coupons with equal money do not swap places between requests, which
           would make a download diff look like a data change. */
        usort($rows, static function (array $a, array $b): int {
            $byMoney = max([0.0, ...array_values($b['result']->byCurrency())])
                <=> max([0.0, ...array_values($a['result']->byCurrency())]);

            return $byMoney !== 0 ? $byMoney : strcmp($a['code'], $b['code']);
        });

        return $rows;
    }

    /**
     * The coupon codes really redeemed in this window, read without one character of raw SQL.
     *
     * A code recorded with no `coupon_id` (0 or null) is kept: the money was really discounted and
     * dropping the row would make the rows disagree with the total. An EMPTY code cannot be told
     * apart from another and is folded into one row, which the surface labels.
     *
     * @return list<array{coupon_id: int, code: string}>
     */
    private function redeemedCoupons(MetricScope $scope, MetricWindow $window): array
    {
        $rows = $this->redemptionJoin($scope, $window)
            ->select(['order_coupon_details.coupon_code', 'order_coupon_details.coupon_id'])
            ->distinct()
            ->get();

        $byCode = [];

        foreach ($rows as $row) {
            $code = (string) ($row->coupon_code ?? '');

            // First id wins: a code re-created under a new id still reports as one coupon.
            $byCode[$code] ??= ['coupon_id' => (int) ($row->coupon_id ?? 0), 'code' => $code];
        }

        return array_values($byCode);
    }

    /** The one join and the one window application, so `for()` and `byCoupon()` cannot diverge. */
    private function redemptionJoin(MetricScope $scope, MetricWindow $window): \Illuminate\Database\Query\Builder
    {
        $query = $this->orders($scope)
            ->join(
                'order_coupon_details',
                'order_coupon_details.order_id',
                '=',
                'orders.id'
            );

        $window->applyTo($query, 'orders.order_date');

        return $query;
    }
}
