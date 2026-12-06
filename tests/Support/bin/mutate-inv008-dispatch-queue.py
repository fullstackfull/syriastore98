#!/usr/bin/env python3
"""
BITE ROSTER FOR `INV-008`'s DISPATCH QUEUE (2026-12-06).

`INV-008` shipped the half a merchant does WITH AN ORDER OPEN — record a parcel, move its state —
on the merchant web, the admin API and the shopper's storefront. The question *which of my parcels
are waiting to go out* belongs to no single order and had no surface anywhere: the shipment table's
own migration declares `index(['store_id', 'state'])` as *"THE DISPATCH BOARD'S QUERY [...] which
the merchant list screen pages"* and nothing paged it. This roster is the revert half of that slice.

    python3 tests/Support/bin/mutate-inv008-dispatch-queue.py --check   # anchors and filters only
    python3 tests/Support/bin/mutate-inv008-dispatch-queue.py           # the real runs

WHY IT EXISTS. Both suites were green on their first full run, which in this repository is the shape
a test that passes for the wrong reason takes. The project rule is stricter than the vendored TDD
skill's: after the fix, REVERT it and confirm the test goes red. Doing that once by hand proves
nothing a month from now, so each revert is a row here.

WHAT IT CANNOT MEASURE, stated rather than left to be discovered. Two things:

  * **THE INDEX.** Dropping `index(['store_id', 'state'])` changes no answer, only the cost of
    getting it, and SQLite will happily scan. `Inv008DispatchQueueTest` asserts the declaration as a
    PREMISE for that reason — a static assertion is the only instrument there is.
  * **CONTRAST AND WHETHER THE ARABIC READS LIKE ARABIC.** A human and a contrast harness
    respectively; this project records that a quick colour probe is NOT the instrument.
"""
import sys, pathlib
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from mutate import Mutation, main  # noqa: E402

SERVICE = 'app/Services/OrderShipments.php'
WEB = 'app/Http/Controllers/OrderShipmentController.php'
MENU = 'app/Listeners/CompanyMenuListener.php'
PERMISSIONS = 'app/Services/MerchantPermissions.php'
VIEW = 'resources/views/order/shipment-queue.blade.php'
AR = 'resources/lang/ar.json'

T_QUEUE = 'tests/Feature/Commerce/Inv008DispatchQueueTest.php'
T_SCREEN = 'tests/Feature/Commerce/Inv008DispatchQueueScreenTest.php'

MUTATIONS = [
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # TENANCY. Neither shipment table has a model, so neither is in `scoped_models` and no global
    # scope could filter them; every predicate below IS the control.
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name='the queue read loses its store predicate, so every tenant\'s parcels are listed',
        path=SERVICE,
        old="            $query = DB::table(self::TABLE)->where('store_id', $store);",
        new="            $query = DB::table(self::TABLE);",
        test_file=T_QUEUE,
        filter='test_one_stores_parcel_is_present_for_its_owner_and_absent_for_the_other',
    ),
    Mutation(
        name='the state COUNTS lose their store predicate — a figure a merchant reads as "my work", '
             'so a leak here discloses another store even with no row on the page',
        path=SERVICE,
        old="                $counts[$state] = (int) DB::table(self::TABLE)\n"
            "                    ->where('store_id', $store)\n"
            "                    ->where('state', $state)\n"
            "                    ->count();",
        new="                $counts[$state] = (int) DB::table(self::TABLE)\n"
            "                    ->where('state', $state)\n"
            "                    ->count();",
        test_file=T_QUEUE,
        filter='test_the_counts_name_every_state_including_the_empty_ones',
    ),
    Mutation(
        name='the orders lookup loses its store predicate, so a drifted `order_id` presents another '
             'tenant\'s invoice reference',
        path=SERVICE,
        old="            $orders = DB::table('orders')\n                ->where('store_id', $store)\n",
        new="            $orders = DB::table('orders')\n",
        test_file=T_QUEUE,
        filter='test_a_parcel_whose_order_belongs_to_another_store_gets_no_substituted_reference',
    ),
    Mutation(
        name='an unreadable order has its raw id SUBSTITUTED as the merchant\'s invoice reference — '
             'the shopper leg\'s fourth mutation pointing the other way, which survived that test '
             'file\'s first version',
        path=SERVICE,
        old="            $row->order_reference = $order === null ? null : (string) $order->product_order_id;",
        new="            $row->order_reference = $order === null ? (string) $row->order_id : (string) $order->product_order_id;",
        test_file=T_QUEUE,
        filter='test_a_parcel_whose_order_belongs_to_another_store_gets_no_substituted_reference',
    ),
    Mutation(
        name='the units read loses its store predicate',
        path=SERVICE,
        old="                DB::table(self::LINES)\n                    ->where('store_id', $store)\n                    ->whereIn('shipment_id', $shipmentIds)",
        new="                DB::table(self::LINES)\n                    ->whereIn('shipment_id', $shipmentIds)",
        test_file=T_QUEUE,
        filter='test_one_stores_parcel_is_present_for_its_owner_and_absent_for_the_other',
        # DELIBERATELY EQUIVALENT AND DECLARED. The shipment ids handed to this read come from rows
        # already filtered by store, so dropping the predicate here cannot reach another tenant's
        # lines -- the id set is the control. The predicate STAYS because defence in depth on a
        # table with no model is the house rule, and because a future caller could pass ids from
        # somewhere else; the row is kept so nobody reads the survivor as "the predicate is
        # pointless". It is the only `survives` row in this roster.
        expected='survives',
    ),

    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # AUTHORIZATION. The order of the checks and the WIDTH of the gate, which is where the real
    # defect of this slice was found.
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name='the tenant-root limb comes back, so the screen is WIDER than the door whose controls '
             'it draws and a roleless merchant is offered moves that always refuse (`P4-F033`)',
        path=WEB,
        old="        return MerchantPermissions::allows($user, 'Manage Order', $storeId);",
        new="        if ((int) $user->creatorId() === (int) $user->id) {\n"
            "            return true;\n"
            "        }\n\n"
            "        return MerchantPermissions::allows($user, 'Manage Order', $storeId);",
        test_file=T_QUEUE,
        filter='test_a_tenant_root_holding_no_role_is_refused_because_the_door_would_refuse_them',
    ),
    Mutation(
        name='the PERMISSION SERVICE stops admitting the platform operator, which locks out the one '
             'principal who may read every store — Laratrust has no super-admin bypass here',
        path=PERMISSIONS,
        old="        if (UserPolicy::isOperator($user)) {\n            return [self::WILDCARD];\n        }",
        new="        if (false) {\n            return [self::WILDCARD];\n        }",
        test_file=T_QUEUE,
        filter='test_the_operators_admission_comes_from_the_permission_service_and_is_asserted_here',
        # THE ROSTER MUTATES THE SERVICE AND NOT THIS SCREEN, which is the record of a correction.
        # `permits()` carried its own `UserPolicy::isOperator()` limb and the mutation disabling THAT
        # survived, because this service asks the same question itself. Per CLAUDE.md the local limb
        # was deleted rather than kept beside an untestable twin, so the operator's admission now has
        # exactly one home and this is the mutation that proves the screen notices if it moves.
    ),
    Mutation(
        name='the guard is read from the DEFAULT guard rather than `web`',
        path=WEB,
        old="        $user = auth('web')->user();",
        new="        $user = auth()->user();",
        test_file=T_QUEUE,
        filter='test_a_customer_session_does_not_reach_the_queue',
        # DELIBERATELY EQUIVALENT, AND THE INVESTIGATION IS THE REASON THE ROW STAYS. It survived,
        # and the first repair attempted was a fixture in which a merchant signed in on `web` ALSO
        # holds a `customers` session made default by `actingAs($shopper, 'customers')` -- which
        # refuses, and would have been reported as a defect found. It is not one: `shouldUse()` is a
        # TEST artefact. Nothing in a real request calls it, so in production the default guard IS
        # `web` and `auth()` and `auth('web')` name the same guard; the fixture was measuring
        # PHPUnit. CLAUDE.md warns about exactly that: *`actingAs($c, 'customers')` makes
        # `customers` the default guard and hides it.*
        #
        # So the named guard is defence against a future `shouldUse()` and the house style every
        # sibling controller follows, and the half that really refuses a Customer is
        # `instanceof User` -- the row below, which IS caught. Kept so nobody reads the survivor as
        # "name the guard or not, it makes no difference", and so nobody rebuilds that fixture.
        expected='survives',
    ),
    Mutation(
        name='the class check goes, so a Customer reaches the permission service — not a Laratrust '
             'subject, and `isAbleTo()` on one is a FATAL that once turned 112 storefront tests '
             'into 500s',
        path=WEB,
        old="        if (! $user instanceof User) {",
        new="        if ($user === null) {",
        test_file=T_QUEUE,
        filter='test_a_customer_session_does_not_reach_the_queue',
    ),
    Mutation(
        name='the store comes from `getCurrentStore()`, which hands an operator who has chosen '
             'nothing the hard-coded literal 1 — an ordinary merchant\'s tenant (GAP-223(b))',
        path=WEB,
        old="        $storeId = OperatorStoreSelection::reportStoreId();",
        new="        $storeId = (int) getCurrentStore();",
        test_file=T_QUEUE,
        filter='test_the_operator_who_has_chosen_nothing_is_refused_and_never_shown_store_ones_parcels',
    ),
    Mutation(
        name='the permission is asked BEFORE the store resolves, so a caller with no store is told '
             '"permission denied" for a reason that has nothing to do with their grant',
        path=WEB,
        old="        if ($storeId <= 0) {\n            OperatorStoreSelection::logRefusal('OrderShipmentController::index');",
        new="        if ($storeId <= 0 && ! $this->permits($user, 0)) {\n            OperatorStoreSelection::logRefusal('OrderShipmentController::index');",
        test_file=T_QUEUE,
        filter='test_the_operator_who_has_chosen_nothing_is_refused_and_never_shown_store_ones_parcels',
    ),

    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # WHAT THE QUEUE ANSWERS
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name='an unrecognised state is passed through to the query instead of being dropped, so an '
             'edited url or a stale bookmark shows an empty queue rather than the unfiltered one',
        path=SERVICE,
        old="            if (ShipmentState::isState($candidate) && ! in_array($candidate, $wanted, true)) {",
        new="            if (! in_array($candidate, $wanted, true)) {",
        test_file=T_QUEUE,
        filter='test_the_state_filter_narrows_and_an_unknown_state_is_ignored',
    ),
    Mutation(
        name='the state filter is ignored entirely, so "what is waiting to go out" answers with '
             'everything',
        path=SERVICE,
        old="            if ($wanted !== []) {\n                $query->whereIn('state', $wanted);\n            }",
        new="            if (false) {\n                $query->whereIn('state', $wanted);\n            }",
        test_file=T_QUEUE,
        filter='test_the_state_filter_narrows_and_an_unknown_state_is_ignored',
    ),
    Mutation(
        name='the counts start from the asked state alone, so the empty states vanish from the '
             'filter and the screen answers "we do not record that" by omission',
        path=SERVICE,
        old="            'counts' => array_fill_keys(ShipmentState::RECORDED, 0),",
        new="            'counts' => [],",
        test_file=T_QUEUE,
        # RE-POINTED after it survived against the counts case: the readable path repopulates every
        # key in a loop, so the initialiser is observable ONLY where the empty answer is returned.
        filter='test_the_screen_states_the_absence_when_the_tables_are_not_installed',
    ),
    Mutation(
        name='paging is dropped, so page 2 repeats page 1 and the 26th parcel is unreachable',
        path=SERVICE,
        old="            $rows = $query->orderByDesc('id')->forPage($page, $perPage)->get()->all();",
        new="            $rows = $query->orderByDesc('id')->get()->all();",
        test_file=T_QUEUE,
        filter='test_the_second_page_carries_the_rest_and_the_filter_travels_with_it',
    ),
    Mutation(
        name='an absent table reads as an empty queue, so the screen tells a merchant with the '
             'feature switched off that they have nothing to ship',
        path=SERVICE,
        old="        if ($store === false || $store <= 0 || ! $empty['available']) {\n            return $empty;\n        }",
        new="        if ($store === false || $store <= 0) {\n            return $empty;\n        }",
        test_file=T_QUEUE,
        filter='test_the_screen_states_the_absence_when_the_tables_are_not_installed',
    ),
    Mutation(
        name='the per-row targets are hard-coded instead of asked of the door\'s own rule, so a '
             'terminal parcel is offered a move that can only refuse (`P4-F033` exactly)',
        path=SERVICE,
        old="            $row->targets = ShipmentState::targetsFrom($row->state ?? null);",
        new="            $row->targets = [ShipmentState::DISPATCHED, ShipmentState::CANCELLED];",
        test_file=T_QUEUE,
        filter='test_the_rows_offer_only_the_moves_the_door_allows',
    ),

    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # REACHABILITY AND THE SCREEN
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name='the sidebar entry goes, so the screen is built, gated, tested and reachable by nobody '
             '— what `DeliveredScreenReachabilityTest` exists for',
        path=MENU,
        old="            'route' => 'order.shipment.queue',",
        new="            'route' => '',",
        test_file=T_QUEUE,
        filter='test_the_queue_route_and_its_sidebar_entry_arrive_together',
    ),
    Mutation(
        name='the menu entry drops the permission the handler re-checks, so the sidebar offers a '
             'screen the controller refuses',
        path=MENU,
        old="            'name' => 'order-shipment-queue',\n            'parent' => 'orders',",
        new="            'name' => 'order-shipment-queue',\n            'parent' => 'order-no-such-section',",
        test_file=T_QUEUE,
        filter='test_the_queue_route_and_its_sidebar_entry_arrive_together',
    ),
    Mutation(
        name='the two empty states collapse into one sentence, so a filtered queue with no rows '
             'reads as "you have never recorded a parcel"',
        path=VIEW,
        old="                @if ($ssAskedState !== '')\n"
            "                    <p class=\"ss-muted\">\n"
            "                        {{ __('No parcel of yours is in that state. Clear the filter to see them all.') }}",
        new="                @if (false)\n"
            "                    <p class=\"ss-muted\">\n"
            "                        {{ __('No parcel of yours is in that state. Clear the filter to see them all.') }}",
        test_file=T_SCREEN,
        filter='test_the_empty_queue_says_which_emptiness_it_is',
    ),
    Mutation(
        name='a physical direction enters the markup, so the table header is correct in English and '
             'wrong in Arabic',
        path=VIEW,
        old='<table class="table ss-table">',
        new='<table class="table ss-table text-left">',
        test_file=T_SCREEN,
        filter='test_the_view_names_no_physical_direction',
    ),
    Mutation(
        name='the per-row control posts to a writer of its own instead of the door that already '
             'exists, which would have to re-earn the tenancy and state checks',
        path=VIEW,
        old="action=\"{{ route('order.shipment.state', ['id' => $ssRow->order_id, 'shipment' => $ssRow->id]) }}\"",
        new="action=\"{{ route('order.shipment.queue') }}\"",
        test_file=T_SCREEN,
        filter='test_the_queue_renders_with_its_parcels_in_both_directions',
    ),
    Mutation(
        name='the Arabic entry for the filter label goes, so the Arabic page renders perfectly, in '
             'the right direction, in English — the quietest failure this screen can have',
        path=AR,
        old='"Parcel state": "حالة الشحنة",',
        new='',
        test_file=T_SCREEN,
        filter='test_the_arabic_page_is_in_arabic_and_not_the_english_fallback',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
