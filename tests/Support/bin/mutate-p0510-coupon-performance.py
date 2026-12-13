#!/usr/bin/env python3
"""
`P05-10` — DOES THE COUPON-PERFORMANCE SUITE NOTICE WHEN THE REPORT STOPS BEING THE SAME FIGURE?

Two suites are mutated here and the split is deliberate.
`CouponPerformanceIsTheSameFigureGroupedTest` is the arithmetic -- the rows adding up to the total
is the ONE property that makes a per-coupon report safe to ship beside a total, and the owner ruling
that chose the amount expression is the thing a careless edit reverts.
`CouponPerformanceReachesItsSurfacesTest` is reachability, for `P05-03`(d)'s reason: a figure whose
definition "has been verified against a class and never against the product" is what five metrics
next door spent three requirement rows being.

THE MUTATION WORTH READING IS THE AMOUNT EXPRESSION. Reverting it to the legacy column leaves every
test that merely checks "the rows add up" GREEN, because the total is read through the same
constant and moves with it. Only a case that checks a KNOWN money value against a KNOWN rate can
tell -- which is why both suites carry one, and why the identity alone was never going to be enough.
"""

import sys

sys.path.insert(0, __file__.rsplit('/', 1)[0])

import mutate  # noqa: E402

ARITHMETIC = 'tests/Feature/Metrics/CouponPerformanceIsTheSameFigureGroupedTest.php'
SURFACES = 'tests/Feature/Analytics/CouponPerformanceReachesItsSurfacesTest.php'

MUTATIONS = [
    # ------------------------------------------------------- the owner ruling, reverted
    mutate.Mutation(
        name='the shared amount expression reverts to the legacy rate column',
        path='app/Support/Metrics/CouponRedemption.php',
        old="""    private const AMOUNT_EXPRESSION = 'COALESCE(order_coupon_details.applied_discount_amount, '
        . 'order_coupon_details.coupon_discount_amount)';""",
        new="""    private const AMOUNT_EXPRESSION = 'order_coupon_details.coupon_discount_amount';""",
        test_file=ARITHMETIC,
        filter='test_each_coupons_row_reports_the_money_it_took_off_and_not_its_rate',
    ),
    mutate.Mutation(
        name='the COALESCE becomes a column swap, emptying every pre-GAP-1401 row',
        path='app/Support/Metrics/CouponRedemption.php',
        old="""    private const AMOUNT_EXPRESSION = 'COALESCE(order_coupon_details.applied_discount_amount, '
        . 'order_coupon_details.coupon_discount_amount)';""",
        new="""    private const AMOUNT_EXPRESSION = 'order_coupon_details.applied_discount_amount';""",
        test_file=ARITHMETIC,
        filter='test_a_row_from_before_the_authoritative_column_keeps_its_legacy_figure',
    ),

    # ------------------------------------------------------- the grouping itself
    mutate.Mutation(
        name='the per-coupon query drops its coupon predicate, so every row is the total',
        path='app/Support/Metrics/CouponRedemption.php',
        old="""            $query = $this->redemptionJoin($scope, $window)
                ->where('order_coupon_details.coupon_code', $coupon['code']);""",
        new="""            $query = $this->redemptionJoin($scope, $window);""",
        test_file=ARITHMETIC,
        filter='test_the_rows_add_up_to_the_total_above_them',
    ),
    mutate.Mutation(
        name='the order count counts detail rows, so a fan-out reads as two redemptions',
        path='app/Support/Metrics/CouponRedemption.php',
        old="""                ->distinct()
                ->count('orders.id');""",
        new="""                ->count('orders.id');""",
        test_file=ARITHMETIC,
        filter='test_a_fan_out_is_two_discounts_and_one_order',
    ),
    mutate.Mutation(
        name='the rows lose their deterministic order',
        path='app/Support/Metrics/CouponRedemption.php',
        old="            return $byMoney !== 0 ? $byMoney : strcmp($a['code'], $b['code']);",
        new="            return $byMoney;",
        test_file=ARITHMETIC,
        filter='test_the_rows_are_ordered_by_money_and_tie_broken_by_code',
    ),

    # ------------------------------------------------------- the caveats
    mutate.Mutation(
        name='a row is built without the coverage caveats the total carries',
        path='app/Support/Metrics/CouponRedemption.php',
        old="                'result' => $this->resultFor($scope, $window, $aggregate),",
        new="""                'result' => MetricResult::make(
                    $this->key(), MetricResult::RECORD_SETTLEMENT, 'orders.order_date',
                    $aggregate['byCurrency'], $aggregate['rowCount'], $scope, $window, [], []
                ),""",
        test_file=ARITHMETIC,
        filter='test_every_row_carries_the_same_coverage_caveats_as_the_total',
    ),

    # ------------------------------------------------------- the surfaces
    mutate.Mutation(
        name='the merchant screen loses the coupon panel',
        path='resources/views/analytics/index.blade.php',
        old="""        <x-ss.breakdown :heading="__('Coupon performance')"
                        :column="__('Coupon')"
                        :detail="__('Orders')"
                        :measure="__('Discounted')"
                        :block="$figures['couponPerformance']" />""",
        new='',
        test_file=SURFACES,
        filter='test_the_merchant_screen_prints_the_panel_and_its_rows',
    ),
    mutate.Mutation(
        name='ar.json loses the panel heading, so the Arabic page prints English and no error',
        path='resources/lang/ar.json',
        old='    "Coupon performance": "أداء الكوبونات",\n',
        new='',
        test_file=SURFACES,
        filter='test_the_merchant_screen_prints_the_panel_in_arabic',
    ),
    mutate.Mutation(
        name='the withheld branch prints rows anyway, so a subset reads as the whole',
        path='app/Support/Metrics/MerchantAnalyticsFigures.php',
        old="        if (! $total->isAuthoritative()) {\n            return [\n                'rows' => [],",
        new="        if (false) {\n            return [\n                'rows' => [],",
        test_file=SURFACES,
        filter='test_a_store_with_unreliable_records_gets_the_reason_rather_than_zeros',
    ),
    mutate.Mutation(
        name='the cross-tenant row stops saying how many stores it covers',
        path='app/Support/Metrics/CouponPerformanceRows.php',
        old="            if ($withStoreCount && (int) $coupon['stores'] > 1) {",
        new="            if (false) {",
        test_file=SURFACES,
        filter='test_a_code_used_by_two_stores_says_so_across_tenants_and_not_on_one_store',
    ),
    mutate.Mutation(
        name='the merchant panel gains the cross-tenant store note it must not have',
        path='app/Support/Metrics/MerchantAnalyticsFigures.php',
        old="        $built = CouponPerformanceRows::build($metric->byCoupon(MetricScope::store($storeId), $window));",
        new="        $built = CouponPerformanceRows::build($metric->byCoupon(MetricScope::store($storeId), $window), true);",
        test_file=SURFACES,
        filter='test_a_code_used_by_two_stores_says_so_across_tenants_and_not_on_one_store',
        # A STORE IS ALWAYS ONE STORE, so `stores > 1` is never true for a merchant scope and the
        # flag changes nothing. Kept to RECORD that: the merchant half of that case is guarded by
        # the SCOPE, not by the flag, and a reader who assumed otherwise would "fix" a defect that
        # cannot occur. The real guard against the note appearing is the one above.
        expected='survives',
    ),

    # ------------------------------------------------------- the download
    mutate.Mutation(
        name='the merchant download stops naming the coupon panel',
        path='app/Support/Analytics/AnalyticsExportRows.php',
        old="'couponPerformance' => __('Coupon performance'),",
        new='',
        test_file=SURFACES,
        filter='test_both_downloads_carry_the_panel_and_its_rows',
    ),
]

if __name__ == '__main__':
    sys.exit(mutate.main(MUTATIONS))
