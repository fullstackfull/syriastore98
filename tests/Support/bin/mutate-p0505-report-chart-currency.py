#!/usr/bin/env python3
"""
`P05-05` -- DOES `OrderReportChartsCurrencyTest` NOTICE WHEN THE CURRENCY NARROWING IS UNDONE?

This project's rule is stricter than "write the test first": after the fix, revert it and confirm
the test fails again. The eight cases in that file were written against the DEFECT and were red
before `ReportCurrencyNarrowing` existed, so the first mutation below is the literal pre-fix
behaviour. The other five each remove one decision the slice made, and every one of them is a
decision the case list claims to hold:

  * `accepts()` always true           -- the pre-fix arithmetic, two currencies added together.
  * the count guarded as well         -- the direction a careless fix takes. It is not detectable
                                         by any money assertion, which is why the counts have
                                         cases of their own.
  * `note()` silent                   -- money excluded with nothing on screen saying so.
  * the unrecorded bucket dropped     -- real money lost from the figure instead of folded in.
  * the other-currency sentence always shown -- `F4`'s half: a single-currency store told about
                                         trade that never happened.
  * the seven-day arm's average over every order -- a USD total divided by a count including EUR
                                         orders, in the one arm that counts separately.

Run: python3 tests/Support/bin/mutate-p0505-report-chart-currency.py
     python3 tests/Support/bin/mutate-p0505-report-chart-currency.py --check
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

CONTROLLER = 'app/Http/Controllers/ReportController.php'
NARROWING = 'app/Support/Reports/ReportCurrencyNarrowing.php'
TEST = 'tests/Feature/Reports/OrderReportChartsCurrencyTest.php'
CANCELLATION_TEST = 'tests/Feature/Reports/ReportMoneyDisclosesCancellationsTest.php'
NOTE = 'app/Support/Reports/ReportFigureNote.php'

MUTATIONS = [
    Mutation(
        name='accepts() admits every currency (the pre-fix arithmetic)',
        path=NARROWING,
        old="""        if ($code === $this->primary) {
            return true;
        }

        $this->others[$code] = ($this->others[$code] ?? 0.0) + $amount;

        return false;""",
        new="""        $this->others[$code] = ($this->others[$code] ?? 0.0) + $amount;

        return true;""",
        test_file=TEST,
        filter='test_a_foreign_currency_order_is_not_added_into_any_money_figure',
    ),
    Mutation(
        name='the tiles add the two currencies together',
        path=NARROWING,
        old="""        if ($code === $this->primary) {
            return true;
        }""",
        new="""        if ($code === $this->primary || true) {
            return true;
        }""",
        test_file=TEST,
        filter='test_the_four_money_tiles_are_the_store_currency_alone',
    ),
    Mutation(
        name="the ORDER COUNT is narrowed too, in a collection arm -- invisible to any money assertion",
        path=CONTROLLER,
        old="""                $OrderTotalArray[$day][] = 1;
                $products = json_decode($order['product_json'], true);
                foreach ($products as $product) {
                    if (!isset($product['qty']) && isset($product['quantity'])) {
                        $product['qty'] = $product['quantity'];
                    }
                    $totalProductQuantity = intval($product['qty'] ?? 1);
                    $PurchasedItemArray[$day][] = $totalProductQuantity;
                    $PurchasedProductItemTotal += $totalProductQuantity;
                }
                if ($inStoreCurrency) {
                    $TotalgrossSale += (float) $order->final_price;
                    $TotalNetSale += (float) ($order->final_price - $order->delivery_price - $order->tax_price);
                    $TotalCouponAmount += (float) $order['coupon_price'];
                    $TotalShippingCharge += (float) $order->delivery_price;
                }
            }

            if (!empty($data) && is_array($data)) {
                foreach ($monthList_data as $month) {
                    $GrossSaleTotal[] = array_key_exists($month, $grossSaleTotalArray) ? array_sum($grossSaleTotalArray[$month]) : 0;""",
        new="""                if ($inStoreCurrency) {
                $OrderTotalArray[$day][] = 1;
                $products = json_decode($order['product_json'], true);
                foreach ($products as $product) {
                    if (!isset($product['qty']) && isset($product['quantity'])) {
                        $product['qty'] = $product['quantity'];
                    }
                    $totalProductQuantity = intval($product['qty'] ?? 1);
                    $PurchasedItemArray[$day][] = $totalProductQuantity;
                    $PurchasedProductItemTotal += $totalProductQuantity;
                }
                }
                if ($inStoreCurrency) {
                    $TotalgrossSale += (float) $order->final_price;
                    $TotalNetSale += (float) ($order->final_price - $order->delivery_price - $order->tax_price);
                    $TotalCouponAmount += (float) $order['coupon_price'];
                    $TotalShippingCharge += (float) $order->delivery_price;
                }
            }

            if (!empty($data) && is_array($data)) {
                foreach ($monthList_data as $month) {
                    $GrossSaleTotal[] = array_key_exists($month, $grossSaleTotalArray) ? array_sum($grossSaleTotalArray[$month]) : 0;""",
        test_file=TEST,
        filter='test_every_order_is_still_counted_whatever_its_currency',
    ),
    Mutation(
        name="the seven-day ORDER COUNT series reports only the denominated orders",
        path=CONTROLLER,
        old="                $TotalOrderCount[] = $totalOrdersForDate;\n",
        new="                $TotalOrderCount[] = $denominatedOrdersForDate;\n",
        test_file=TEST,
        filter='test_every_period_arm_narrows_its_money_to_the_store_currency',
    ),
    Mutation(
        name='the excluded money is not disclosed',
        path=NARROWING,
        old='    public function note(): string\n    {\n        $notes = [];',
        new='    public function note(): string\n    {\n        return \'\';\n\n        $notes = [];',
        test_file=TEST,
        filter='test_the_excluded_currency_is_disclosed_on_both_screens',
    ),
    Mutation(
        name='an order that recorded no currency is DROPPED instead of folded in',
        path=NARROWING,
        old="""        if ($code === '') {
            $this->unrecorded += $amount;

            return true;
        }""",
        new="""        if ($code === '') {
            $this->unrecorded += $amount;

            return false;
        }""",
        test_file=TEST,
        filter='test_an_order_with_no_currency_recorded_is_counted_and_disclosed',
    ),
    Mutation(
        name='the other-currency sentence is shown to a single-currency store (F4)',
        path=NARROWING,
        old="        $others = $this->others();\n\n        if ($others !== []) {",
        new="        $others = $this->others();\n\n        if (true) {",
        test_file=TEST,
        filter='test_a_single_currency_store_is_told_nothing_about_other_currencies',
    ),
    Mutation(
        name="the seven-day average divides by EVERY order of the date, not the denominated ones",
        path=CONTROLLER,
        old="""                $averageGrossSales[] = $denominatedOrdersForDate > 0 ? ($grossForDate / $denominatedOrdersForDate) : 0;
                $averageNetSales[] = $denominatedOrdersForDate > 0 ? ($netForDate / $denominatedOrdersForDate) : 0;

                $TotalgrossSale += $grossForDate;
                $TotalNetSale += $netForDate;
                $TotalCouponAmount += $couponForDate;
                $TotalShippingCharge += $shippingForDate;
                /* The second `$TotalOrderCount[] = $totalOrdersForDate;` STOOD HERE and is removed.""",
        new="""                $averageGrossSales[] = $totalOrdersForDate > 0 ? ($grossForDate / $totalOrdersForDate) : 0;
                $averageNetSales[] = $totalOrdersForDate > 0 ? ($netForDate / $totalOrdersForDate) : 0;

                $TotalgrossSale += $grossForDate;
                $TotalNetSale += $netForDate;
                $TotalCouponAmount += $couponForDate;
                $TotalShippingCharge += $shippingForDate;
                /* The second `$TotalOrderCount[] = $totalOrdersForDate;` STOOD HERE and is removed.""",
        test_file=TEST,
        filter='test_the_seven_day_average_is_the_store_currency_total_over_the_orders_it_came_from',
    ),
    # ------------------------------------------------------------------ the cancellation basis
    Mutation(
        name='the cancellation basis is not stated beside the money',
        path=NOTE,
        old="        $meaning[] = self::cancellationsIncluded();",
        new="        $meaning[] = '';",
        test_file=CANCELLATION_TEST,
        filter='test_both_chart_screens_say_cancelled_orders_are_included',
    ),
    Mutation(
        name='the file the screen downloads drops the cancellation basis',
        path=NOTE,
        old="""            __('Coupon value applied') . ': ' . self::couponValueApplied(),
            /* `P05-05`. The basis every money column in these two files shares, stated once for the
               row rather than prefixed onto each of the six -- see `figure()` for why the sum is
               not narrowed. Unlabelled on purpose: it is true of all six, so a label would invite
               the reader to think it is true of one. */
            self::cancellationsIncluded(),""",
        new="""            __('Coupon value applied') . ': ' . self::couponValueApplied(),""",
        test_file='tests/Feature/Reports/SalesExportCarriesEverySentenceOnItsScreenTest.php',
        filter='test_the_shared_cancellation_statement_is_still_there',
    ),
    Mutation(
        name='the money IS narrowed to non-cancelled orders -- a change of basis, not a disclosure',
        path=CONTROLLER,
        old="""        $reportMoney = ReportCurrencyNarrowing::forStore(OperatorStoreSelection::reportStoreId());
        if ($request->chart_data == 'last-month') {
            $data = 'last-month';
            // GAP-223(a): one derivation.""",
        new=r"""        $reportMoney = ReportCurrencyNarrowing::forStore(OperatorStoreSelection::reportStoreId());
        \App\Models\Order::addGlobalScope('mutation', function ($q) {
            $q->where('delivered_status', '!=', \App\Http\Controllers\HomeController::ORDER_STATUS_CANCEL);
        });
        if ($request->chart_data == 'last-month') {
            $data = 'last-month';
            // GAP-223(a): one derivation.""",
        test_file=CANCELLATION_TEST,
        filter='test_the_cancelled_order_is_still_in_the_figure',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
