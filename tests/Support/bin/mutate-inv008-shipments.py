#!/usr/bin/env python3
"""
BITE ROSTER FOR `INV-008` — RECORDED SHIPMENTS (2026-12-05).

The owner's ruling of 2026-12-05 approves recorded shipments with an independent data model, and
names four properties the implementation has to hold rather than merely claim:

  * *"Prevent shipment quantities exceeding legitimate remaining quantities."*
  * *"Preserve inventory integrity, cancellation, return and exchange consistency."*
  * *"Derive or reconcile order-level fulfilment status from authoritative shipment transitions so
    the two cannot silently disagree."*
  * *"Preserve existing ORD-008 functionality. Use the existing fulfilment architecture. Do not
    create a parallel order engine."*

WHY THIS FILE EXISTS, AND WHY A COUNT OF GREEN TESTS IS NOT THE ANSWER. Every suite in this slice
was green on its first full run, which in this repository is the shape a test that passes for the
wrong reason takes. The project rule is stricter than the vendored TDD skill's: after the fix,
REVERT it and confirm the test goes red again. Doing that once by hand proves nothing a month from
now, so each revert is a row here.

    php tests/Support/bin/mutate-inv008-shipments.py --check     # static: anchors and filters
    php tests/Support/bin/mutate-inv008-shipments.py             # the real runs

WHAT THIS ROSTER CANNOT MEASURE, STATED RATHER THAN LEFT TO BE DISCOVERED. The over-ship bound is a
CONCURRENCY property and SQLite cannot show it: `lockForUpdate()` compiles to nothing there, and each
`:memory:` connection is a separate database, so two "connections" in one PHPUnit process cannot race
one row. Removing the lock survives every mutation below. That half is measured on a real engine by
`tests/Support/Security/bin/verify-inv008-shipment-migrations-on-mysql.php` section 9, which forks a
second PHP process against MariaDB and holds the parent's transaction open across it: with the lock
removed it records **6 units against a 3-unit order**. The row below records the equivalence so
nobody reads the survivor as "the lock is unnecessary".
"""
import sys, pathlib
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from mutate import Mutation, main  # noqa: E402

# ── WHAT THE FIRST RUN FOUND, KEPT BECAUSE IT IS THE ARGUMENT FOR RUNNING ONE ────────────────────
#
# The first full run on 2026-12-05 reported FOUR unexpected survivors, and not one of them was a
# weak mutation: each named a real hole in the suite, in the same shape every time -- the assertion
# was correct and its FIXTURE could not distinguish the mutation from the truth.
#
#   * `max($returned, $swapped)` -> `+`: every existing case had a return OR an exchange, never
#     both, and where one is zero the sum and the max are the same number.
#   * `DRAFT` into `DEPARTED`: the unit suite passes the departed count to `reconcile()` as an
#     argument, so the constant was never read by anything under test.
#   * a `store_id` read from request input: the attribution case sent no `store_id`, so the
#     hostile read defaulted to the right answer.
#   * `array_values()` dropped from `shipment_lines`: the fixture order's only key was '0', where
#     a map and a list serialise identically.
#
# Four tests were added to close them (`test_a_return_and_an_exchange_of_the_same_units_withdraw_
# them_once`, `test_a_draft_parcel_commits_its_units_without_moving_the_order`,
# `test_a_store_id_in_the_request_body_does_not_move_the_parcel`,
# `test_the_shipment_lines_stay_a_list_when_the_order_s_keys_have_a_gap`) and the rows below now
# point at them. **The suite was green before all four.**

SERVICE = 'app/Services/OrderShipments.php'
STATE = 'app/Support/Orders/ShipmentState.php'
SENTENCES = 'app/Support/Orders/ShipmentSentences.php'
PAYLOAD = 'app/Support/Api/ShipmentPayload.php'
WEB = 'app/Http/Controllers/OrderShipmentController.php'
API = 'app/Http/Controllers/Api/DashboardController.php'
VIEW = 'resources/views/order/partials/shipments.blade.php'

T_RECORD = 'tests/Feature/Commerce/Inv008OrderShipmentRecordTest.php'
T_STATE = 'tests/Unit/Commerce/Inv008ShipmentStateTest.php'
T_API = 'tests/Feature/Commerce/Inv008ShipmentApiDoorTest.php'
T_WEB = 'tests/Feature/Commerce/Inv008ShipmentDoorTest.php'
T_VIEW = 'tests/Unit/Ui/Inv008ShipmentScreenTest.php'
T_CONTRACT = 'tests/Contract/Inv008ShipmentsAreAdditiveForOldClientsContractTest.php'

MUTATIONS = [
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # "Prevent shipment quantities exceeding legitimate remaining quantities"
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name='the over-ship bound is off by one, which is the mistake somebody really makes',
        path=SERVICE,
        old="                if ($units > (int) $answer['lines'][$slot]['remaining']) {",
        new="                if ($units > (int) $answer['lines'][$slot]['remaining'] + 1) {",
        test_file=T_RECORD,
        filter='test_over_shipping_beyond_the_ordered_quantity_is_refused',
    ),
    Mutation(
        name='the bound is computed against the ORDERED quantity instead of the remainder, so a '
             'returned unit may be shipped',
        path=SERVICE,
        old="            $lines[$slot]['remaining'] = max(0, $line['shippable'] - $onLine);",
        new="            $lines[$slot]['remaining'] = max(0, $line['ordered'] - $onLine);",
        test_file=T_RECORD,
        filter='test_over_shipping_beyond_what_a_return_left_is_refused',
    ),
    Mutation(
        name='the withdrawal becomes the SUM of returns and exchanges instead of their max, which '
             'refuses a shipment a merchant is entitled to make',
        path=SERVICE,
        old='        $withdrawn = $closed ? $ordered : max($returned, $swapped);',
        new='        $withdrawn = $closed ? $ordered : $returned + $swapped;',
        test_file=T_RECORD,
        filter='test_a_return_and_an_exchange_of_the_same_units_withdraw_them_once',
    ),
    Mutation(
        name='an exchange withdraws nothing, so exchanged units can be shipped twice',
        path=SERVICE,
        old="        $withdrawn = $closed ? $ordered : max($returned, $swapped);",
        new="        $withdrawn = $closed ? $ordered : $returned;",
        test_file=T_RECORD,
        filter='test_over_shipping_beyond_what_an_exchange_left_is_refused',
    ),
    Mutation(
        name='a CLOSED order no longer withdraws every unit',
        path=SERVICE,
        old='        $withdrawn = $closed ? $ordered : max($returned, $swapped);',
        new='        $withdrawn = max($returned, $swapped);',
        test_file=T_RECORD,
        filter='test_over_shipping_on_a_cancelled_order_is_refused',
    ),
    Mutation(
        name='a cancelled or returned order is admitted to the shipment path',
        path=SERVICE,
        old="            if (in_array($this->knownStatus($order->delivered_status), FulfilmentStateMachine::TERMINAL, true)) {",
        new="            if (false) {",
        test_file=T_RECORD,
        filter='test_over_shipping_on_a_cancelled_order_is_refused',
    ),
    Mutation(
        name='an unreadable remaining figure is treated as zero rather than refusing the write',
        path=SERVICE,
        old="""            if (! $answer['readable']) {
                DB::rollBack();""",
        new="""            if (false) {
                DB::rollBack();""",
        test_file=T_RECORD,
        filter='test_the_refusals_that_are_about_the_request_rather_than_the_quantity',
    ),
    Mutation(
        # A DECLARED SURVIVOR, and the reason is a property of the test ENGINE rather than of the
        # code. `lockForUpdate()` compiles to nothing on SQLite and each `:memory:` connection is a
        # separate database, so no test in this suite can observe the lock at all. The measurement
        # that CAN is `verify-inv008-shipment-migrations-on-mysql.php` section 9: two real processes,
        # MariaDB, parent transaction held open across a forked child. With this same line removed it
        # records 6 units shipped against a 3-unit order and fails 2 checks.
        #
        # The row is kept so that the equivalence is on the record: if it ever flips to CAUGHT, a
        # test has started observing the lock and this argument should be re-read.
        name='the row lock on the order is removed (SURVIVOR on SQLite by construction — the MySQL '
             'harness is what catches it, with 6 units on a 3-unit order)',
        path=SERVICE,
        old='                $query->lockForUpdate();',
        new='                $query;',
        test_file=T_RECORD,
        filter='test_over_shipping_beyond_the_ordered_quantity_is_refused',
        expected='survives',
    ),

    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # "so the two cannot silently disagree"
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name='the order-level fulfilment is STORED rather than derived, which is the second source '
             'of truth the ruling forbids',
        path=SERVICE,
        old="        $fulfilment = ShipmentState::fulfilmentOf($shippable, $shipped);",
        new="        $fulfilment = $shipped > 0 ? ShipmentState::ORDER_FULLY_SHIPPED : ShipmentState::ORDER_UNSHIPPED;",
        test_file=T_RECORD,
        filter='test_the_order_level_status_cannot_be_made_to_disagree_with_the_shipment_rows',
    ),
    Mutation(
        name='the reconciliation repairs the divergence instead of reporting it',
        path=SERVICE,
        old="""        $reconciliation = ShipmentState::reconcile(
            $fulfilment,
            $order->delivered_status ?? null,
            $committed['live_shipments'],
            $committed['departed_shipments']
        );""",
        new="        $reconciliation = ShipmentState::RECONCILED_AGREES;",
        test_file=T_RECORD,
        filter='test_the_reconciliation_reports_a_divergence_with_delivered_status_rather_than_repairing_it',
    ),
    Mutation(
        name='a DRAFT parcel counts as departed, so the happy path raises a divergence notice',
        path=STATE,
        old='    public const DEPARTED = [self::DISPATCHED, self::DELIVERED];',
        new='    public const DEPARTED = [self::DRAFT, self::DISPATCHED, self::DELIVERED];',
        # THE FEATURE TEST AND NOT THE UNIT ONE. `reconcile()` takes the departed count as an
        # ARGUMENT, so `DEPARTED` only matters inside `OrderShipments::committedUnits()` -- a unit
        # case that calls `reconcile()` directly is blind to this mutation, which is how it first
        # SURVIVED here.
        test_file=T_RECORD,
        filter='test_a_draft_parcel_commits_its_units_without_moving_the_order',
    ),
    Mutation(
        name='a delivered parcel becomes cancellable, which would undo a delivery outside the '
             'return path and its inspection gate',
        path=STATE,
        old='        self::DELIVERED => [],',
        new='        self::DELIVERED => [self::CANCELLED],',
        test_file=T_STATE,
        filter='test_the_machine_moves_forward_and_refuses_everything_else',
    ),

    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # "Preserve existing ORD-008 functionality. Do not create a parallel order engine."
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name='recording a shipment writes orders.delivered_status, which is the parallel order '
             'engine the ruling forbids in terms',
        path=SERVICE,
        old="            DB::table(self::LINES)->insert($rows);\n\n            DB::commit();",
        new="            DB::table(self::LINES)->insert($rows);\n            DB::table('orders')->where('id', $key['order_id'])->update(['delivered_status' => 6]);\n\n            DB::commit();",
        test_file=T_RECORD,
        filter='test_recording_a_shipment_writes_no_column_of_orders',
    ),

    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # Tenancy — `store_id` written explicitly at every statement
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name='a shipment is read by id alone, with no store predicate',
        path=SERVICE,
        old='    public function shipmentFor($storeId, $shipmentId): ?object\n    {\n        $store = filter_var($storeId, FILTER_VALIDATE_INT);',
        new='    public function shipmentFor($storeId, $shipmentId): ?object\n    {\n        $store = filter_var($storeId, FILTER_VALIDATE_INT);\n        $store = 1;',
        test_file=T_RECORD,
        filter='test_another_store_can_neither_read_nor_move_nor_add_to_this_stores_shipment',
    ),

    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # The doors
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name='the API door trusts the order id from request input instead of the authorised order',
        path=API,
        old="""        $order = $gate;
        $shipments = app(\\App\\Services\\OrderShipments::class);

        $outcome = $shipments->record(""",
        new="""        $order = $gate;
        $shipments = app(\\App\\Services\\OrderShipments::class);
        $order->store_id = (int) $request->input('store_id', $order->store_id);

        $outcome = $shipments->record(""",
        # THE CASE THAT SENDS THE HOSTILE KEY. The attribution case next to it sends no
        # `store_id` at all, so a handler that read `input('store_id', $order->store_id)` passes
        # it on the default -- which is how this first SURVIVED.
        test_file=T_API,
        filter='test_a_store_id_in_the_request_body_does_not_move_the_parcel',
    ),
    Mutation(
        name='the refusal sentence table is bypassed, so a merchant reads a machine outcome key',
        path=SENTENCES,
        old='        return __($sentences[$outcomeKey]);',
        new='        return $outcomeKey;',
        test_file=T_API,
        filter='test_an_over_ship_is_refused_with_its_own_sentence_and_writes_nothing',
    ),

    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # The merchant screen
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name='a reader with no shipping permission is offered the forms anyway',
        path=VIEW,
        old='            @if (empty($ssCanShip))',
        new='            @if (false)',
        test_file=T_VIEW,
        filter='test_a_reader_who_may_not_ship_sees_the_figures_and_no_control',
    ),
    Mutation(
        name='a line is given a quantity ceiling of its ORDERED units rather than its remainder',
        path=VIEW,
        old='max="{{ (int) $ssLine[\'remaining\'] }}"',
        new='max="{{ (int) $ssLine[\'ordered\'] }}"',
        test_file=T_VIEW,
        filter='test_the_per_line_figures_and_the_input_ceiling_are_drawn_from_the_services_answer',
    ),

    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # The wire shape installed clients already parse
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name='shipment_lines goes out keyed by line key, so a partially returned order changes the '
             'JSON type from array to object',
        path=PAYLOAD,
        old="            'shipment_lines' => array_values(array_map(",
        new="            'shipment_lines' => (array_map(",
        # THE GAPPED-KEY CASE. The declared-keys case uses a one-line order whose only key is
        # '0', where dropping `array_values()` changes nothing -- which is how this first
        # SURVIVED against an assertion that was already the right one.
        test_file=T_CONTRACT,
        filter='test_the_shipment_lines_stay_a_list_when_the_order_s_keys_have_a_gap',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
