#!/usr/bin/env python3
"""
MUTATION PROOF FOR SECTION 04-D BULLET 10 — «تقارير أداء لشركات التوصيل من بيانات فعلية».

Run from the repository root:
  python3 tests/Support/bin/mutate-ship04d-carrier-performance.py

Eleven decisions, each reverted on its own, because they protect different things and a run that
applied several at once could not say which control was doing the work.

  M1   the orders query loses `store_id`         -> the cross-tenant count case must red
  M2   the name lookup loses `store_id`          -> the foreign-method-name case must red
  M3   the screen's name lookup, same revert     -> the RENDERED screen case must red
  M4   the no-store early return goes            -> SURVIVES BY DESIGN, see below
  M5   the backwards-date guard goes             -> the out-of-sequence case must red
  M6   the day count drops `startOfDay()`        -> the duration case must red
  M7   an empty mean answers 0.0 instead of null -> the no-sample case must red
  M8   an empty delivered share answers 0.0      -> the same case, other column
  M9   the rows stop being sorted                -> the ordering case must red
  M10  the window is dropped                     -> the period case must red
  M11  the store comes from `getCurrentStore()`  -> the operator case must red
  M12  the handler is renamed                    -> the FAMILY CENSUS's presence half must red
  M13  `delivery_boy` enters the controller      -> the family census's absence half must red

M4 IS DECLARED A SURVIVOR AND THE ARGUMENT IS WORTH READING, because the harness checks the
declaration in BOTH directions and a survivor filed as "caught" is how a real one hides. The
`$storeId <= 0` early return in `forStore()` is defence in depth and nothing more: `stores.id` is
a positive auto-increment, so `where('orders.store_id', 0)` already matches no row, and
`OperatorStoreSelection::NO_STORE` is 0 for exactly that reason. Removing the guard therefore
changes no answer this suite can observe. It is kept because the alternative reading —
`where($column, null)`, which Laravel's query builder rewrites to `whereNull($column)` — SELECTS
every orphaned row rather than none, and this database really holds orders with a null `store_id`.
The guard is what makes a future `?int $storeId` signature safe rather than catastrophic. If this
mutation ever reports CAUGHT, the equivalence argument has stopped holding and this paragraph
should be re-read rather than the declaration flipped.

M2 AND M3 ARE THE SAME REVERT AGAINST TWO INSTRUMENTS, deliberately. M2 proves the READER refuses
to resolve another store's method name; M3 proves the merchant's SCREEN does not print it. A
reader can be right while a view re-resolves the id itself — the view has `$carrierRow['carrier_id']`
in hand and `ShippingMethod::find()` is one line away — so the screen is measured separately.

M12 AND M13 ARE THE TWO HALVES OF A CONVERTED CENSUS, and they exist because the conversion
replaced a live assertion. `ShipCod04DFamilyCensusTest`'s bullet-10 case asserted a FLAT ABSENCE of
`carrier` from `ReportController` and failed against this very branch -- against progress, which is
what that message invited. Converting it to "the carrier half is present, the driver half is still
absent" is only an improvement if BOTH halves can still fail, so both are driven: M12 removes the
presence and M13 introduces the absence.

M11 IS THE ONE THAT WOULD NEVER LOOK LIKE A DEFECT IN REVIEW. `getCurrentStore()` is what every
merchant screen uses, and it answers a literal `1` for a platform operator with no `current_store`.
Store 1 is a real merchant's store, so the mutated handler shows one merchant's carriers to the
operator and nothing about the screen says it is not a platform view.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

READER = 'app/Support/Shipping/CarrierPerformance.php'
CONTROLLER = 'app/Http/Controllers/ReportController.php'
DATA_TEST = 'tests/Feature/Commerce/CarrierPerformanceTest.php'
FAMILY_TEST = 'tests/Unit/Commerce/ShipCod04DFamilyCensusTest.php'
SCREEN_TEST = 'tests/Feature/Merchant/DeliveryPerformanceReportScreenTest.php'

MUTATIONS = [
    Mutation(
        name='SHIP04D/M1 the orders query loses store_id',
        path=READER,
        old="            ->where('orders.store_id', $storeId)",
        new='',
        test_file=DATA_TEST,
        filter='test_another_stores_orders_are_never_counted',
    ),
    Mutation(
        name='SHIP04D/M2 the name lookup loses store_id',
        path=READER,
        old="                ->where('shipping_methods.store_id', $storeId)",
        new='',
        test_file=DATA_TEST,
        filter='test_a_delivery_id_naming_another_stores_shipping_method_is_never_named',
    ),
    Mutation(
        name='SHIP04D/M3 the name lookup loses store_id, measured on the rendered screen',
        path=READER,
        old="                ->where('shipping_methods.store_id', $storeId)",
        new='',
        test_file=SCREEN_TEST,
        filter='test_a_foreign_delivery_id_is_shown_as_unknown_and_not_by_name',
    ),
    Mutation(
        name='SHIP04D/M4 the no-store early return goes',
        path=READER,
        old='        if ($storeId <= 0) {\n            return [];\n        }',
        new='',
        test_file=DATA_TEST,
        filter='test_the_no_store_sentinel_selects_nothing',
        expected='survives',
    ),
    Mutation(
        name='SHIP04D/M5 the backwards-date guard goes',
        path=READER,
        old='                if ($days < 0) {\n                    $unusable = true;\n\n                    continue;\n                }',
        new='',
        test_file=DATA_TEST,
        filter='test_a_missing_or_backwards_date_is_excluded_and_counted',
    ),
    Mutation(
        name='SHIP04D/M6 the day count drops startOfDay()',
        path=READER,
        old='            $start = CarbonImmutable::parse($from)->startOfDay();',
        new='            $start = CarbonImmutable::parse($from);',
        test_file=DATA_TEST,
        filter='test_the_durations_are_whole_days_from_the_order_date',
    ),
    Mutation(
        name='SHIP04D/M7 an empty mean answers 0.0 instead of null',
        path=READER,
        old='        if ($days === []) {\n            return null;\n        }',
        new='        if ($days === []) {\n            return 0.0;\n        }',
        test_file=DATA_TEST,
        filter='test_an_average_over_no_sample_is_null_and_not_zero',
    ),
    Mutation(
        name='SHIP04D/M8 an empty delivered share answers 0.0',
        path=READER,
        old="                'delivered_share' => $bucket['delivered'] === 0\n                    ? null",
        new="                'delivered_share' => $bucket['delivered'] === 0\n                    ? 0.0",
        test_file=DATA_TEST,
        filter='test_an_average_over_no_sample_is_null_and_not_zero',
    ),
    Mutation(
        name='SHIP04D/M9 the rows stop being sorted',
        path=READER,
        old="            return $b['orders'] <=> $a['orders'] ?: $a['carrier_id'] <=> $b['carrier_id'];",
        new='            return 0;',
        test_file=DATA_TEST,
        filter='test_the_rows_are_ordered_by_volume_then_by_id',
    ),
    Mutation(
        name='SHIP04D/M10 the window is dropped',
        path=READER,
        old="                fn ($query) => $query->whereBetween('orders.order_date', [$period->from(), $period->to()])",
        new='                fn ($query) => $query',
        test_file=DATA_TEST,
        filter='test_the_period_narrows_the_orders_and_keeps_the_store_predicate',
    ),
    Mutation(
        name='SHIP04D/M11 the store comes from getCurrentStore()',
        path=CONTROLLER,
        old='        $storeId = OperatorStoreSelection::reportStoreId();\n\n        if ($storeId === OperatorStoreSelection::NO_STORE) {\n            OperatorStoreSelection::logRefusal(\'deliveryPerformanceReport\');\n        }',
        new='        $storeId = (int) getCurrentStore();',
        test_file=SCREEN_TEST,
        filter='test_an_operator_with_no_store_selected_is_shown_nothing',
    ),
    Mutation(
        name='SHIP04D/M12 the handler is renamed, so the family census loses its presence',
        path=CONTROLLER,
        old='    public function deliveryPerformanceReport(Request $request)',
        new='    public function carrierPerformanceReport(Request $request)',
        test_file=FAMILY_TEST,
        filter='test_bullet_10_the_carrier_half_is_built_and_the_driver_half_is_not',
    ),
    Mutation(
        name='SHIP04D/M13 delivery_boy enters the controller, so the driver half is no longer absent',
        path=CONTROLLER,
        old="        $storeId = OperatorStoreSelection::reportStoreId();\n\n        if ($storeId === OperatorStoreSelection::NO_STORE) {",
        new="        $storeId = OperatorStoreSelection::reportStoreId();\n        $dimension = 'delivery_boy';\n\n        if ($storeId === OperatorStoreSelection::NO_STORE) {",
        test_file=FAMILY_TEST,
        filter='test_bullet_10_the_carrier_half_is_built_and_the_driver_half_is_not',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
