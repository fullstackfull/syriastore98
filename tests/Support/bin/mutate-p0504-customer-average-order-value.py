#!/usr/bin/env python3
"""
`P05-04` -- DOES `CustomerAverageOrderValueTest` NOTICE WHEN EACH OF THE THREE DECISIONS IS UNDONE?

This project's rule is stricter than "write the test first": after the fix, revert it and confirm
the test fails again. Eleven of the sixteen cases that file held WHEN THIS ROSTER WAS FIRST
WRITTEN were red before `CustomerOrderValue` existed, so several mutations below are the literal
pre-fix code. (It holds 21 now, and this sentence is dated rather than re-counted because "eleven
were red" is a measurement of a tree that no longer exists -- restating it against 21 would be a
figure nobody took. The five that arrived later closed three real mutation survivors and the two
page-level cases.) Each mutation removes exactly one decision the slice took, and every one of them
is a decision the case list claims to hold:

  * `aov()` returns 0 for an absent average      -- `D-L-AOV-2` undone at the source.
  * the grid prints `0` again                    -- the same fact, at the surface a merchant reads.
  * the fragment prints `0` again                -- the SECOND copy, which is why a one-copy fix
                                                    was never enough for this screen before.
  * the filter axis refuses a real `0.00`        -- the truthiness guard, back on the axis that
                                                    SELECTS people.
  * `accepts()` always true                      -- `D-L-AOV-3` undone: currencies added together.
  * the average divides by every order           -- the plausible-looking half of a careless fix:
                                                    denominated money over an undenominated count.
  * the COUNT narrowed to the store currency     -- the opposite careless fix. "A count is not
                                                    denominated", and no money assertion sees it.
  * `note()` silent                              -- money left out with nothing on screen saying so.
  * `averageNote()` drops the reason              -- "Not available" with no explanation.
  * both API sites back on `customer_id` alone   -- `D-L-AOV-1` undone, one site each, because a
                                                    fix applied to one endpoint is the shape the
                                                    GAP-156 note already recorded.
  * `aov_available` always true                  -- the app told an absent average is a real 0.00.
  * `withoutReissues()` neutered                 -- `DATA-007`, which MOVED in this slice and is
                                                    therefore exactly where it could be lost. The
                                                    mutation is on the SHARED PREDICATE rather than
                                                    on either call site, because the predicate is
                                                    deliberately applied TWICE -- once in the model
                                                    and once in the resolver -- so removing either
                                                    one alone is equivalent. A declared survivor
                                                    beside it records that, and which half is
                                                    load-bearing; the first draft of this roster
                                                    had only the resolver-side removal and reported
                                                    a real-looking survivor for it.
  * the storeless customer reads EVERY store     -- the real failure. Paired with a DECLARED
                                                    SURVIVOR that merely deletes the early return:
                                                    `where('store_id', 0)` matches nothing, so the
                                                    deletion is equivalent and the predicate, not
                                                    the guard, is the control. An empty tenant
                                                    predicate is a silent success in SQL and a
                                                    silent survivor in a roster; the pair says
                                                    which half is load-bearing instead of leaving a
                                                    reader to assume the guard is.

Run: python3 tests/Support/bin/mutate-p0504-customer-average-order-value.py
     python3 tests/Support/bin/mutate-p0504-customer-average-order-value.py --check
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

VALUE = 'app/Support/Customers/CustomerOrderValue.php'
MODEL = 'app/Models/Customer.php'
GRID = 'app/DataTables/CustomerDataTable.php'
FRAGMENT = 'resources/views/customer/filter.blade.php'
FILTER = 'app/Support/Customers/CustomerListFilter.php'
API = 'app/Http/Controllers/Api/DashboardController.php'
TEST = 'tests/Feature/Merchant/CustomerAverageOrderValueTest.php'
MONEY_CENSUS = 'tests/Unit/Metrics/CustomerMoneyFigureCensusTest.php'
SPELLING_CENSUS = 'tests/Unit/Metrics/ProductLineKeySpellingCensusTest.php'

MUTATIONS = [
    Mutation(
        name='an absent average is 0 again (D-L-AOV-2 at the source)',
        path=VALUE,
        old="""        return $this->valuedOrders > 0
            ? round($this->spend / $this->valuedOrders, 2)
            : null;""",
        new="""        return $this->valuedOrders > 0
            ? round($this->spend / $this->valuedOrders, 2)
            : 0.0;""",
        test_file=TEST,
        filter='test_a_customer_with_no_orders_has_no_average_rather_than_an_average_of_zero',
    ),
    Mutation(
        name='the grid prints the pre-fix 0 for a customer with no orders',
        path=GRID,
        old="""                $aov = $customer->aov();

                return $aov === null ? __('Not available') : number_format($aov, 2);""",
        new="""                $aov = $customer->aov();

                return $aov === null ? 0 : number_format($aov, 2);""",
        test_file=TEST,
        filter='test_the_grid_prints_not_available_rather_than_zero_for_a_customer_with_no_orders',
    ),
    Mutation(
        name='the grid fragment keeps the pre-fix truthiness quotient (the second copy)',
        path=FRAGMENT,
        old="""            $aovFigure = $customer->aov();
            $AOV = $aovFigure === null ? __('Not available') : number_format($aovFigure, 2);""",
        new="""            $AOV = 0;
            if ($customer->total_spend() != 0 && $customer->Ordercount() != 0) {
                $AOV = number_format($customer->total_spend() / $customer->Ordercount(), 2);
            }""",
        test_file=TEST,
        filter='test_the_grid_fragment_prints_the_same_average_as_the_table',
    ),
    Mutation(
        name='the filter axis refuses a real 0.00 average again (the truthiness guard)',
        path=FILTER,
        old="        return $customer->aov();",
        new="""        $aov = $customer->aov();

        return ($aov === null || $aov == 0) ? null : $aov;""",
        test_file=TEST,
        filter='test_a_real_zero_average_is_selectable_on_the_filter_axis',
    ),
    Mutation(
        name='accepts() admits every currency (D-L-AOV-3, the pre-fix arithmetic)',
        path=VALUE,
        old="""            if ($money->accepts(['currency_code' => $row->currency_code, 'final_price' => $amount])) {
                $valuedOrders += $count;
                $spend += $amount;
            }""",
        new="""            if (true) {
                $valuedOrders += $count;
                $spend += $amount;
            }""",
        test_file=TEST,
        filter='test_the_average_counts_only_the_store_currency',
    ),
    Mutation(
        name='the average divides denominated money by EVERY order',
        path=VALUE,
        old="""        return $this->valuedOrders > 0
            ? round($this->spend / $this->valuedOrders, 2)
            : null;""",
        new="""        return $this->orders > 0
            ? round($this->spend / $this->orders, 2)
            : null;""",
        test_file=TEST,
        filter='test_the_average_counts_only_the_store_currency',
    ),
    Mutation(
        name='the order COUNT is narrowed to the store currency too',
        path=VALUE,
        old="""            $orders += $count;

            /* ONE `accepts()` CALL PER GROUP""",
        new="""            /* ONE `accepts()` CALL PER GROUP""",
        test_file=TEST,
        filter='test_the_order_count_keeps_every_order_whatever_its_currency',
    ),
    Mutation(
        name='note() says nothing, so excluded money is invisible',
        path=VALUE,
        old="        return $this->money->note();\n    }",
        new="        return '';\n    }",
        test_file=TEST,
        filter='test_the_figure_names_what_it_leaves_out_in_both_languages',
    ),
    Mutation(
        name='averageNote() states the absence with no reason beside it',
        path=VALUE,
        old="""        return trim(
            __('No average yet: this customer has no order whose value is counted in the currency this figure uses.')
            . ' ' . $note
        );""",
        new="        return $note;",
        test_file=TEST,
        filter='test_the_absence_sentence_is_translated_and_says_why',
    ),
    Mutation(
        name='the admin customer LIST goes back to customer_id alone (D-L-AOV-1)',
        path=API,
        old="""            $ordersCount = $customer->Ordercount();
            $totalSpend = $customer->total_spend();
            $averageOrderValue = $customer->aov();
            $aov = $averageOrderValue ?? 0;""",
        new=r"""            $ordersCount = \App\Models\Order::withoutReissues(
                \App\Models\Order::where('customer_id', $customer->id)->where('store_id', $storeId)
            )->count();
            $totalSpend = \App\Models\Order::withoutReissues(
                \App\Models\Order::where('customer_id', $customer->id)->where('store_id', $storeId)
            )->sum('final_price');
            $averageOrderValue = $ordersCount > 0 ? $totalSpend / $ordersCount : null;
            $aov = $averageOrderValue ?? 0;""",
        test_file=TEST,
        filter='test_the_admin_api_finds_a_guest_only_customers_orders_the_way_the_web_does',
    ),
    Mutation(
        name='the single-customer endpoint goes back to customer_id alone (the other site)',
        path=API,
        old="""        $ordersCount = $customer->Ordercount();
        $totalSpend = $customer->total_spend();
        $averageOrderValue = $customer->aov();
        $aov = $averageOrderValue ?? 0;""",
        new=r"""        $ordersCount = \App\Models\Order::withoutReissues(
            \App\Models\Order::where('customer_id', $customer->id)->where('store_id', $storeId)
        )->count();
        $totalSpend = \App\Models\Order::withoutReissues(
            \App\Models\Order::where('customer_id', $customer->id)->where('store_id', $storeId)
        )->sum('final_price');
        $averageOrderValue = $ordersCount > 0 ? $totalSpend / $ordersCount : null;
        $aov = $averageOrderValue ?? 0;""",
        test_file=TEST,
        filter='test_the_admin_api_finds_a_guest_only_customers_orders_the_way_the_web_does',
    ),
    Mutation(
        name='aov_available is always true, so the app prints 0.00 as a real average',
        path=API,
        old="""                'aov_available' => $averageOrderValue !== null,
                'aov_note' => $customer->orderValue()->averageNote(),""",
        new="""                'aov_available' => true,
                'aov_note' => $customer->orderValue()->averageNote(),""",
        test_file=TEST,
        filter='test_the_api_says_when_there_is_no_average_instead_of_sending_zero_unlabelled',
    ),
    Mutation(
        name='DATA-007 stops excluding anything at all (the shared predicate itself)',
        path='app/Models/Order.php',
        old="""        return $query->whereNull('orders.replaced_order_id');""",
        new="""        return $query;""",
        test_file=TEST,
        filter='test_a_replacement_order_is_still_not_a_second_order',
    ),
    Mutation(
        name='DATA-007 removed from the RESOLVER only -- declared survivor, and the pair is the record',
        path=VALUE,
        old="        $rows = Order::withoutReissues($attributedOrders)\n            ->toBase()",
        new="        $rows = $attributedOrders\n            ->toBase()",
        test_file=TEST,
        filter='test_a_replacement_order_is_still_not_a_second_order',
        expected='survives',
    ),
    Mutation(
        name='the storeless customer reads EVERY store (the real failure, not the deleted guard)',
        path=MODEL,
        old="""        if ($storeId <= 0) {
            return Order::whereRaw('1 = 0');
        }""",
        new="""        if ($storeId <= 0) {
            return Order::query();
        }""",
        test_file=TEST,
        filter='test_a_customer_with_no_store_reads_no_stores_orders',
    ),
    Mutation(
        name='the early return is merely DELETED -- declared survivor, and the point of the pair',
        path=MODEL,
        old="""        if ($storeId <= 0) {
            return Order::whereRaw('1 = 0');
        }

        $direct = Order::where('store_id', $storeId)->where('customer_id', $this->id);""",
        new="""        $direct = Order::where('store_id', $storeId)->where('customer_id', $this->id);""",
        test_file=TEST,
        filter='test_a_customer_with_no_store_reads_no_stores_orders',
        expected='survives',
    ),

    # ---------------------------------------------------------------------------------------------
    # THE THREE CENSUSES THE SLICE MOVED. Added 2026-12-06 after `tests/Unit/Metrics` came back
    # red on a frozen-tree run: the slice had moved the only per-customer `SUM(final_price)` in
    # the codebase into a new file and moved the admin API from the raw census to the method one,
    # and NONE of that is visible to the behavioural test above. A census edit that is not
    # mutated is a declaration nobody checked -- which is the whole failure mode those censuses
    # exist to catch, arriving in the change that edits them.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='the raw census stops recognising an attributed order set (the widening is load-bearing)',
        path=MONEY_CENSUS,
        old="preg_match('/customer_id|ownStoreOrders|attributedOrders/i', $window)",
        new="preg_match('/customer_id|ownStoreOrders/i', $window)",
        test_file=MONEY_CENSUS,
        filter='test_every_per_customer_raw_money_aggregate_is_declared',
    ),
    Mutation(
        name='the resolver is undeclared, so the per-customer sum is watched by nothing',
        path=MONEY_CENSUS,
        old="        'app/Support/Customers/CustomerOrderValue.php' =>",
        new="        'app/Support/Customers/CustomerOrderValueNOTDECLARED.php' =>",
        test_file=MONEY_CENSUS,
        filter='test_every_per_customer_raw_money_aggregate_is_declared',
    ),
    Mutation(
        name='the admin API is undeclared as a method call site (it joined that census this slice)',
        path=MONEY_CENSUS,
        old="        'app/Http/Controllers/Api/DashboardController.php' =>\n            'customerlist and /customer/orders: both call the shared methods, ledger block beside each',",
        new="",
        test_file=MONEY_CENSUS,
        filter='test_every_call_site_of_a_per_customer_money_method_is_declared',
    ),
    Mutation(
        name='the final_price key census is restated at its pre-slice figure (60, not 61)',
        path='app/Support/TopSellersByRevenue.php',
        old='`product_id` = 184, `price` = 77, `final_price` = 61, `variant_id` = 79,',
        new='`product_id` = 184, `price` = 77, `final_price` = 60, `variant_id` = 79,',
        test_file=SPELLING_CENSUS,
        filter='test_each_quoting_docblock_states_the_census_it_was_measured_from',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
