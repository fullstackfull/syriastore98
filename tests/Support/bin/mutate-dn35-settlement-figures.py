#!/usr/bin/env python3
"""
`D-N35` — DOES THE SETTLEMENT-FIGURE SUITE NOTICE WHEN A FIGURE STOPS REACHING ITS READER?

`OrderSettlementFiguresReachTheirSurfacesTest` exists because the five §1–§10 metrics it covers
each had a PASSING verification test for as long as they reached nobody. A reachability suite that
cannot tell is the same defect one level up, so every surface it claims to cover is mutated here:
the merchant's tile, the merchant's panel, the operator's table, the operator's data and the
language file.

THE LANGUAGE MUTATION IS THE ONE WORTH READING. Deleting an `ar.json` entry leaves the page
rendering perfectly in English with HTTP 200 and no error anywhere -- the single localisation
failure no status assertion, no census over rendered HTML and no screenshot can see. It is caught
here only because the Arabic cases assert the literal Arabic string rather than `__()`, which
returns its own key when nothing is declared and would match the English heading it was supposed to
replace.
"""

import sys

sys.path.insert(0, __file__.rsplit('/', 1)[0])

import mutate  # noqa: E402

MUTATIONS = [
    # ---------------------------------------------------------------- the merchant's surfaces
    mutate.Mutation(
        name='the merchant screen loses the Net money received tile',
        path='resources/views/analytics/index.blade.php',
        old="""            <x-ss.figure :label="__('Net money received')" :figure="$figures['netReceipts']" />""",
        new='',
        test_file='tests/Feature/Analytics/OrderSettlementFiguresReachTheirSurfacesTest.php',
        filter='test_the_merchant_screen_prints_all_five_in_english',
    ),
    mutate.Mutation(
        name='the merchant screen loses the §3 panel',
        path='resources/views/analytics/index.blade.php',
        old="""                <x-ss.breakdown :heading="__('Orders still awaiting payment')"
                                :column="__('Why it is outstanding')"
                                :measure="__('Amount')"
                                :block="$figures['unpaidOrders']" />""",
        new='',
        test_file='tests/Feature/Analytics/OrderSettlementFiguresReachTheirSurfacesTest.php',
        filter='test_the_merchant_screen_prints_all_five_in_english',
    ),

    # ---------------------------------------------------------------- the operator's surfaces
    mutate.Mutation(
        name='the operator screen loses the §10 panel',
        path='resources/views/platform/analytics.blade.php',
        old="""        <x-ss.breakdown :heading="__('Shipping and tax collected')"
                        :column="__('Charge')"
                        :detail="__('Currency')"
                        :measure="__('Collected')"
                        :block="$figures['shippingAndTax']" />""",
        new='',
        test_file='tests/Feature/Analytics/OrderSettlementFiguresReachTheirSurfacesTest.php',
        filter='test_the_operator_screen_prints_all_five_in_both_languages',
    ),
    mutate.Mutation(
        name='the operator facade stops answering for §4',
        path='app/Support/Metrics/PlatformAnalyticsFigures.php',
        old="            'cancellations' => self::cancellationsAcrossStores($coverage),\n",
        new='',
        test_file='tests/Feature/Analytics/OrderSettlementFiguresReachTheirSurfacesTest.php',
        filter='test_premise_both_facades_answer_for_all_five_figures',
    ),

    # ---------------------------------------------------------------- the download
    mutate.Mutation(
        name='the merchant download stops naming the §3 panel',
        path='app/Support/Analytics/AnalyticsExportRows.php',
        old="'unpaidOrders' => __('Orders still awaiting payment'),",
        new='',
        test_file='tests/Feature/Analytics/OrderSettlementFiguresReachTheirSurfacesTest.php',
        filter='test_both_downloads_carry_the_five_labels',
    ),

    # ---------------------------------------------------------------- the Arabic page
    mutate.Mutation(
        name='ar.json loses the §6 heading, so the Arabic page prints English and no error',
        path='resources/lang/ar.json',
        old='    "Net money received": "صافي المال المُحصَّل",\n',
        new='',
        test_file='tests/Feature/Analytics/OrderSettlementFiguresReachTheirSurfacesTest.php',
        filter='test_the_merchant_screen_prints_all_five_in_arabic',
    ),

    # ---------------------------------------------------------------- the money itself
    mutate.Mutation(
        name='§3 collapses its three parts into one row',
        path='app/Support/Metrics/OrderSettlementFigures.php',
        old="            UnpaidOrders::AWAITING_COD_COLLECTION => __('Cash on delivery still to collect'),",
        new="            UnpaidOrders::AWAITING_COD_COLLECTION => __('Unpaid'),",
        test_file='tests/Feature/Analytics/OrderSettlementFiguresReachTheirSurfacesTest.php',
        filter='test_money_outstanding_is_split_by_why_and_the_panel_prints_no_total',
    ),
    mutate.Mutation(
        name='the merchant panel takes its scope from nobody',
        path='app/Support/Metrics/OrderSettlementFigures.php',
        old='MetricScope::store(max(0, $storeId))',
        new='MetricScope::stores([])',
        test_file='tests/Feature/Analytics/OrderSettlementFiguresReachTheirSurfacesTest.php',
        filter='test_money_outstanding_is_split_by_why_and_the_panel_prints_no_total',
    ),
]

if __name__ == '__main__':
    sys.exit(mutate.main(MUTATIONS))
