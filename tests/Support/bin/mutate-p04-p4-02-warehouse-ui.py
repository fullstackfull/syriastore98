#!/usr/bin/env python3
"""
`P04-P4-02` — MUTATIONS FOR THE MERCHANT'S DOOR ONTO THE WAREHOUSE DIMENSION.

The engine's own mutations are `mutate-p04-p4-02-warehouse.py`. These attack the DOOR: the
controller's authorization, its tenancy, the fields it forwards to the service, the reason it prints
for each refusal, and the two figures the breakdown screen renders.

This project's TDD rule is stricter than the vendored skill's: after the fix, revert it and confirm
the test fails again. The skill's rule catches a test that never ran; ours catches a test that
passes for the wrong reason. Each mutation below is that second check for one test, applied alone.

EVERY MUTATION BELOW IS EXPECTED TO BE CAUGHT EXCEPT 04 AND 05, which are a masked pair and are
kept with their argument — deleting a mutation because it survives is how a mutation report becomes
a formality. That expectation is now DECLARED TO THE HARNESS (`expected='survives'`) rather than
only to the reader, so `mutate.py` checks the set in both directions and the script's exit code
means something: an unexpected survivor fails, and so does a declared survivor that has become
CAUGHT, because the equivalence argument written beside it would no longer hold.

NO TOTAL IS RESTATED HERE, and that is the second thing this round fixed. This docblock said
"TWENTY-SIX mutations, TWENTY-FOUR CAUGHT" while mutation 17's anchor pointed at a signature the
slice that added `variant_id` had already changed — so the run was really reporting one more
survivor than the prose admitted, and the prose was the thing a reader would have believed. A
figure duplicated beside the mechanism that produces it is only safe if something checks it
(CLAUDE.md), and nothing checks a Python docstring. The run prints the counts; read them there.

WHAT MUTATION 17 TAUGHT, because it is a class and not an accident: A CHANGE TO A CALL SIGNATURE
SILENTLY INVALIDATES EVERY MUTATION ANCHORED ON IT, INCLUDING ONES IN A DIFFERENT FILE FROM THE
DIFF. `WarehouseInventory::allocate()` gained a `$variantId` argument at the call site in
`P04-P4-02` gap (c); this file's 17 anchored on `WarehouseInventory::NO_VARIANT, $quantity);`, which
that change deleted. `mutate.py` does report it — `anchor appears 0 times -- NOT APPLIED, proves
nothing` — and files it among the survivors, which is exactly where a reader scanning for the
declared pair would not look twice. It is the same failure as a stale line citation: the CLAIM
("the posted quantity must reach the service") stayed true, the KEY rotted. 17 is now anchored on
`$productId, $variantId, $quantity);`, and 17b attacks the read that caused the rotation.

MUTATIONS 20-24 EXIST BECAUSE A ROUND OF 21 LEFT FIVE TESTS WITH NOTHING BUT THE INITIAL RED RUN
BEHIND THEM — the edit happy path, the default-delete rule, the two allocation refusals whose
effective control is the service's, and the not-installed notice. "It failed before the code
existed" is the vendored skill's rule and it catches a test that never ran; it does not catch a test
that passes for the wrong reason, which is the one that bites here, so every assertion-bearing case
in these three files now has a named one-change mutation of its own.

Grouped by the claim it attacks:

  AUTHORIZATION (1-3).      The three principals, in the order this codebase gets wrong by default.
                            (1) removes the permission limb, so a staff member who may not manage
                            products reads the screen. (2) removes the OWNER limb, which is the one
                            whose absence is a lockout rather than a leak. (3) removes GAP-223(b)'s
                            no-store refusal, so an operator who has selected nothing is handed
                            whatever `getCurrentStore()`'s hard-coded literal 1 names.

  TENANCY (4-9c).           THIS GROUP IS WHERE THE FIRST RUN TAUGHT ME SOMETHING, so it is
                            described as measured rather than as designed. See the block below.

  FORWARDED FIELDS (10-14). What the form sends and the service receives. (12) is the subtle one:
                            an unchecked checkbox posts NOTHING, so a handler that treated absence
                            as "leave it alone" could activate a warehouse and never deactivate one.

  REFUSAL REASONS (15-16).  Each refusal carries its OWN reason. A refusal asserted without its
                            reason is satisfied by any refusal, including a crash — so each of
                            these collapses one distinct reason into the generic sentence and the
                            test must still fail.

  THE FORWARDED FIGURE AND  (17) stops the posted quantity reaching the service. (17b) attacks the
  ITS DIMENSION (17, 17b).  OTHER half of gap (c)'s read — the arm that maps an ABSENT `variant_id`
                            to `NO_VARIANT`, i.e. "this figure is about the product itself". Delete
                            it and `filter_var(null, FILTER_VALIDATE_INT)` is `false`, so EVERY
                            simple product's allocation is refused: the new read breaks the path
                            that existed before it. `mutate-p04-p4-02-variant-allocation.py` drives
                            the variant arm (its 1a-1d and 4); nothing drove this one, because its
                            cases all POST a variant and so never exercise absence. The regression
                            a new optional field introduces is in the callers that omit it.

  THE SCREEN'S FIGURES      (18) prints the authoritative total in place of each warehouse's own
  (18-19).                  figure, which is the shape a second source of truth would arrive in.
                            (19) lists every store's warehouses on the index, which is what proves
                            `test_another_stores_warehouses_are_not_listed` is not vacuous — that
                            case posts no hostile id, so nothing else in this file attacks it.

  THE REST (20-24).         (20) the edit happy path. (21) removes the default-delete rule, which
                            the SERVICE then refuses anyway — so what it really measures is that
                            the test keys on the REASON rather than on the row surviving, and it is
                            caught for exactly that. (22-23) collapse the two cross-tenant
                            allocation reasons into the generic sentence; the refusals themselves
                            are the service's and are mutated where they live, so these pin the
                            half that is mine — that each one reaches the merchant as its own
                            words. (24) stops the not-installed notice rendering, which is the only
                            way to attack the production branch from inside the suite.

-------------------------------------------------------------------------------------------------
WHAT THE FIRST RUN FOUND: FIVE SURVIVORS, THREE MASKING LAYERS, AND TWO CORRECTIONS TO THE TESTS
-------------------------------------------------------------------------------------------------

The first version of this file had one mutation per cross-tenant door — delete
`ownsWarehouse($storeId, $warehouseId)` — and ALL FIVE SURVIVED. Not because the tests were weak in
the way that reads worst, but because a foreign warehouse id is refused THREE independent times:

  1. `WarehouseController::ownWarehouse()`'s named `ownsWarehouse()` call;
  2. the SAME method's row lookup, `warehousesFor($storeId)` filtered by id, which carries the same
     store predicate and therefore answers the same question;
  3. for `update` and `destroy`, the service's own `updateWarehouse()` / `deleteWarehouse()`, each
     of which asks `ownsWarehouse()` for itself.

(1) and (2) mask each other exactly: either alone still refuses, so NEITHER IS INDIVIDUALLY
OBSERVABLE BY ANY TEST. That is the same structure `mutate-p04-p4-02-warehouse.py` records for
`sourceFrom()`'s two predicates (its mutations 12, 13 and 30), and it is answered the same way —
(4) and (5) delete one each and are KEPT AS SURVIVORS, while (6) and (7) delete BOTH in one change
by overwriting `$storeId` with whichever store really owns the row. Both are CAUGHT, which is what
proves the pair is load-bearing and the cross-tenant cases are not vacuous.

(3) is why (8) and (9) attack `resolveStore()`'s SOURCE instead of any one check: every layer reads
the store from that one line, so taking it from the route's own warehouse row defeats the
controller's pair AND the service's guard in a single change. (9b) is the same door attacked through
request input, which is CLAUDE.md's most productive defect class in its exact shape — the hostile
case posts the other tenant's `store_id` for it to find.

TWO TEST CORRECTIONS CAME OUT OF THE SAME RUN, and both were defects in the tests rather than in the
code:

  THE DIRECT CALL DROVE THE WRONG HANDLER. It called `update()`, where layer (3) refuses even with
  this whole controller's checks deleted — so it measured the SERVICE's guard while appearing to
  measure the handler's, which is precisely the confusion a direct call exists to avoid. It now
  drives `edit()`, which writes nothing and has no service-side gate, so the controller's own
  resolution is the whole control there; `update()` is kept as the defence-in-depth leg.

  THE FOREIGN WAREHOUSE WAS THE OTHER TENANT'S DEFAULT. `createWarehouse()` makes a store's first
  warehouse its default unasked, so the allocation case was aiming at a default — and `allocate()`
  refuses any default with `REFUSED_DEFAULT_WAREHOUSE`. The case would have stayed green with the
  cross-tenant rule deleted, because a different rule fired. The other tenant now gets a default AND
  a named warehouse, the named one is the target, and the REASON is asserted.

NOT MUTATED, AND WHY:

  THE SERVICE'S OWN FIVE REFUSALS. `allocate()`'s foreign-warehouse, foreign-product, negative,
  beyond-total and default-warehouse rules are the effective control on the allocation door — this
  controller passes the principal's store straight through and prints whichever outcome comes back.
  They are mutated where they live, by `mutate-p04-p4-02-warehouse.py` (its mutations 5-10). What
  this file mutates is the part that is mine: that each outcome reaches the merchant as its own
  sentence (15-17).

  THE GUEST DOOR. `test_a_signed_out_visitor_cannot_open_it` is enforced by the `auth` middleware on
  the route group, not by anything in this slice, and moving a route out of that group is not a
  one-line mutation — it is a different route table. The case is kept because it is the premise the
  three principal cases rest on (there IS a door), and the group membership is visible in
  `routes/web.php` beside the declarations.

  `available()` AND THE NOT-INSTALLED NOTICE. `RefreshDatabase` always creates both tables, so the
  false branch is only reachable by dropping them inside a test — which is how
  `WarehouseDimensionTest` drives the service's own degraded path.
  `WarehouseScreensRenderBilinguallyTest::test_a_screen_says_so_when_the_dimension_is_not_installed`
  drops them and renders, which is the same instrument rather than a mutation.

EXPECTED SURVIVORS, with the argument:

  04 + 05. `ownWarehouse()`'s two store predicates, which mask each other — see above. The pair is
      kept rather than reduced to one, and the argument is narrower than "defence in depth", which
      the tenancy skill rightly calls a trap when a second check can never disagree with the first:
      the service offers no reader for ONE warehouse, so the alternative to the named call is an
      ownership rule that exists only as a `foreach` condition, and an implicit ownership rule is how
      a bare `find($id)` came to delete any store's review (GAP-242) and price a quote from any
      customer's address (GAP-243). The named question is what a reviewer looks for; the loop is what
      produces the row. Mutations 06 and 07 are what make that a measured claim rather than a
      preference.

Run: `python3 tests/Support/bin/mutate-p04-p4-02-warehouse-ui.py` from the repository root.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/WarehouseController.php'

STOCK_VIEW = 'resources/views/warehouses/stock.blade.php'

SCREEN = 'tests/Feature/Commerce/WarehouseScreenTest.php'

# The vacuous ownership check, reused by mutations 4-6 and 9. Written once so the three doors and
# the direct call are provably attacked by the SAME change.
OWNS_OLD = "if ($warehouseId === false || ! WarehouseInventory::ownsWarehouse($storeId, $warehouseId)) {"
OWNS_NEW = "if ($warehouseId === false) {"

# The OTHER half of the pair: the row lookup's own store predicate.
ROW_OLD = 'foreach (WarehouseInventory::warehousesFor($storeId) as $warehouse) {\n            if ($warehouse[\'id\'] === $warehouseId) {'
ROW_NEW = (
    "foreach (WarehouseInventory::warehousesFor(\n"
    "            (int) \\Illuminate\\Support\\Facades\\DB::table('warehouses')\n"
    "                ->where('id', $warehouseId)->value('store_id')\n"
    "        ) as $warehouse) {\n"
    "            if ($warehouse['id'] === $warehouseId) {"
)

# BOTH at once. `$storeId` is overwritten with whichever store really owns the row, so neither the
# named check nor the list's predicate can refuse -- the shape of mutation 30 in the engine's own
# script.
PAIR_OLD = OWNS_OLD
PAIR_NEW = (
    "if ($warehouseId === false) {\n"
    "            return null;\n"
    "        }\n\n"
    "        $storeId = (int) \\Illuminate\\Support\\Facades\\DB::table('warehouses')\n"
    "            ->where('id', $warehouseId)->value('store_id');\n\n"
    "        if (false) {"
)

STORE_OLD = '$storeId = OperatorStoreSelection::reportStoreId();'

# EVERY layer -- this controller's named check, its row lookup, and the service's own
# `updateWarehouse()`/`deleteWarehouse()` guards -- reads the store from this one place, so taking
# it from the route's own row defeats all of them in one change.
STORE_FROM_ROW = (
    "$storeId = (int) (\\Illuminate\\Support\\Facades\\DB::table('warehouses')\n"
    "            ->where('id', (int) request()->route('id'))->value('store_id')\n"
    "            ?: OperatorStoreSelection::reportStoreId());"
)

MUTATIONS = [
    Mutation(
        '01 the permission limb always admits',
        CONTROLLER,
        'return MerchantPermissions::allows($user, self::PERMISSION, $storeId);',
        'return true;',
        SCREEN, 'test_a_staff_member_without_the_permission_is_refused',
    ),
    Mutation(
        '02 the tenant OWNER limb is removed (a lockout, not a leak)',
        CONTROLLER,
        'if ((int) $user->creatorId() === (int) $user->id) {',
        'if (false) {',
        SCREEN, 'test_the_tenant_owner_is_admitted_without_a_role',
    ),
    Mutation(
        '03 GAP-223(b): the no-store refusal is removed',
        CONTROLLER,
        'if ($storeId <= 0) {',
        'if (false) {',
        SCREEN, 'test_an_operator_who_has_selected_no_store_is_refused',
    ),

    Mutation(
        '04 ownsWarehouse() alone is vacuous -- the EDIT door (EXPECTED SURVIVOR, masked)',
        CONTROLLER, OWNS_OLD, OWNS_NEW,
        SCREEN, 'test_another_stores_warehouse_cannot_be_opened_for_editing',
        expected='survives',
    ),
    Mutation(
        '05 the row lookup alone loses its predicate -- the EDIT door (EXPECTED SURVIVOR, masked)',
        CONTROLLER, ROW_OLD, ROW_NEW,
        SCREEN, 'test_another_stores_warehouse_cannot_be_opened_for_editing',
        expected='survives',
    ),
    Mutation(
        '06 BOTH of ownWarehouse()\'s predicates at once -- the EDIT door over HTTP',
        CONTROLLER, PAIR_OLD, PAIR_NEW,
        SCREEN, 'test_another_stores_warehouse_cannot_be_opened_for_editing',
    ),
    Mutation(
        '07 BOTH of ownWarehouse()\'s predicates at once -- the handler called DIRECTLY',
        CONTROLLER, PAIR_OLD, PAIR_NEW,
        SCREEN, 'test_the_handler_refuses_a_foreign_warehouse_when_called_directly',
    ),
    Mutation(
        '08 the store is resolved from the ROUTE\'s warehouse row -- the UPDATE door',
        CONTROLLER, STORE_OLD, STORE_FROM_ROW,
        SCREEN, 'test_another_stores_warehouse_cannot_be_edited',
    ),
    Mutation(
        '09 the store is resolved from the ROUTE\'s warehouse row -- the DELETE door',
        CONTROLLER, STORE_OLD, STORE_FROM_ROW,
        SCREEN, 'test_another_stores_warehouse_cannot_be_deleted',
    ),
    Mutation(
        '09b the store is taken from REQUEST INPUT -- the UPDATE door',
        CONTROLLER, STORE_OLD,
        "$storeId = (int) request()->input('store_id', OperatorStoreSelection::reportStoreId());",
        SCREEN, 'test_another_stores_warehouse_cannot_be_edited',
    ),
    Mutation(
        '09c the product list loses its own store predicate',
        CONTROLLER,
        "$products = Product::where('store_id', $resolved)",
        '$products = Product::query()',
        SCREEN, 'test_another_stores_product_is_not_on_the_breakdown_screen',
    ),
    Mutation(
        '10 the posted name never reaches the service',
        CONTROLLER,
        "'name' => $this->text($request, 'name'),\n            'code' => $this->optionalText($request, 'code'),\n            'address' => $this->optionalText($request, 'address'),\n            'priority' => (int) $request->input('priority', 0),\n            'is_active' => $request->boolean('is_active'),\n            'is_default' => $request->boolean('is_default'),",
        "'name' => 'A warehouse',\n            'code' => null,\n            'address' => null,\n            'priority' => 0,\n            'is_active' => true,\n            'is_default' => false,",
        SCREEN, 'test_a_merchant_creates_their_first_warehouse_and_it_is_the_default',
    ),
    Mutation(
        '11 a blank name is accepted',
        CONTROLLER,
        "'name' => 'required|string|max:255',",
        "'name' => 'nullable|string|max:255',",
        SCREEN, 'test_a_warehouse_without_a_name_is_refused_and_nothing_is_written',
    ),
    Mutation(
        '12 an absent `is_active` leaves the warehouse in service (the checkbox trap)',
        CONTROLLER,
        "'priority' => (int) $request->input('priority', 0),\n            'is_active' => $request->boolean('is_active'),\n        ];",
        "'priority' => (int) $request->input('priority', 0),\n        ];",
        SCREEN, 'test_a_warehouse_can_be_taken_out_of_service_and_put_back',
    ),
    Mutation(
        '13 `is_default` is never forwarded, so the default cannot be moved',
        CONTROLLER,
        "if ($request->boolean('is_default')) {\n            $attributes['is_default'] = true;\n        }",
        'if (false) {\n            $attributes[\'is_default\'] = true;\n        }',
        SCREEN, 'test_making_another_warehouse_the_default_moves_the_flag',
    ),
    Mutation(
        '14 the delete reports success without calling the service',
        CONTROLLER,
        'if (! WarehouseInventory::deleteWarehouse($resolved, (int) $id)) {',
        'if (false) {',
        SCREEN, 'test_a_merchant_deletes_their_own_warehouse',
    ),

    Mutation(
        '15 the beyond-total refusal loses its own reason',
        CONTROLLER,
        "return __('That would put more units at your warehouses than this product holds.');",
        "return __('This figure could not be saved.');",
        SCREEN, 'test_allocating_beyond_the_total_is_refused_with_its_reason',
    ),
    Mutation(
        '16 the default-warehouse refusal loses its own reason',
        CONTROLLER,
        "return __('The default warehouse holds whatever is left over, so its figure cannot be set by hand.');",
        "return __('This figure could not be saved.');",
        SCREEN, 'test_allocating_to_the_default_warehouse_is_refused_with_its_reason',
    ),
    # RE-POINTED 2026-12-02. The previous anchor was `WarehouseInventory::NO_VARIANT, $quantity);`,
    # which `P04-P4-02` gap (c) deleted when it gave the call a real `$variantId`. It then matched
    # NOTHING and `mutate.py` filed it among the survivors, where the declared masked pair lives --
    # so the run read as "the posted quantity is unprotected" and the docblock read as 24 caught.
    Mutation(
        '17 the posted quantity never reaches the service',
        CONTROLLER,
        '$productId, $variantId, $quantity);',
        '$productId, $variantId, 0);',
        SCREEN, 'test_a_merchant_allocates_units_to_a_named_warehouse',
    ),
    # 17b: THE OTHER HALF OF GAP (c)'s READ -- absence means the PRODUCT itself. Deleting the arm
    # leaves `filter_var(null, FILTER_VALIDATE_INT)`, which is `false`, so the handler's own
    # `$variantId === false` refusal fires for every simple product and the path that existed
    # before this change is dead. Driven by this file's product-level happy path, because the
    # variant group's cases all post a `variant_id` and so cannot see absence at all.
    Mutation(
        "17b an ABSENT variant_id no longer means the product, so every simple product is refused",
        CONTROLLER,
        "        $variantId = ($postedVariant === null || $postedVariant === '')\n"
        "            ? WarehouseInventory::NO_VARIANT\n"
        "            : filter_var($postedVariant, FILTER_VALIDATE_INT);",
        '        $variantId = filter_var($postedVariant, FILTER_VALIDATE_INT);',
        SCREEN, 'test_a_merchant_allocates_units_to_a_named_warehouse',
    ),

    Mutation(
        '18 the screen prints the authoritative total in place of each warehouse\'s own figure',
        STOCK_VIEW,
        'data-ss-warehouse-quantity="{{ $line[\'warehouse_id\'] }}">{{ $line[\'quantity\'] }}</span>',
        'data-ss-warehouse-quantity="{{ $line[\'warehouse_id\'] }}">{{ (int) $product->product_stock }}</span>',
        SCREEN, 'test_the_breakdown_screen_sums_to_the_authoritative_total',
    ),
    Mutation(
        '19 the index lists EVERY store\'s warehouses',
        CONTROLLER,
        "'warehouses' => WarehouseInventory::warehousesFor($resolved),\n        ]);\n    }\n\n    public function store(",
        "'warehouses' => \\Illuminate\\Support\\Facades\\DB::table('warehouses')\n                ->get()->map(fn ($r) => (array) $r)->all(),\n        ]);\n    }\n\n    public function store(",
        SCREEN, 'test_another_stores_warehouses_are_not_listed',
    ),

    Mutation(
        '20 the posted fields never reach the service on an EDIT',
        CONTROLLER,
        "$attributes = [\n            'name' => $this->text($request, 'name'),",
        "$attributes = [\n            'name' => 'Overwritten',",
        SCREEN, 'test_a_merchant_edits_their_own_warehouse',
    ),
    Mutation(
        '21 the default-delete rule is removed, so the SERVICE refuses with the wrong reason',
        CONTROLLER,
        "if ($warehouse['is_default'] && count(WarehouseInventory::warehousesFor($resolved)) > 1) {",
        'if (false) {',
        SCREEN, 'test_the_default_warehouse_cannot_be_deleted_while_another_exists',
    ),
    Mutation(
        '22 the foreign-WAREHOUSE refusal loses its own reason',
        CONTROLLER,
        "case WarehouseInventory::REFUSED_FOREIGN_WAREHOUSE:\n                return __('Warehouse not found.');",
        "case WarehouseInventory::REFUSED_FOREIGN_WAREHOUSE:\n                return __('This figure could not be saved.');",
        SCREEN, 'test_another_stores_warehouse_cannot_receive_an_allocation',
    ),
    Mutation(
        '23 the foreign-PRODUCT refusal loses its own reason',
        CONTROLLER,
        "case WarehouseInventory::REFUSED_FOREIGN_PRODUCT:\n                return __('Product not found.');",
        "case WarehouseInventory::REFUSED_FOREIGN_PRODUCT:\n                return __('This figure could not be saved.');",
        SCREEN, 'test_another_stores_product_cannot_be_allocated',
    ),
    Mutation(
        '24 the not-installed notice is never rendered',
        'resources/views/warehouses/index.blade.php',
        '@if (! $installed)',
        '@if (false)',
        'tests/Feature/Commerce/WarehouseScreensRenderBilinguallyTest.php',
        'test_a_screen_says_so_when_the_dimension_is_not_installed',
    ),
]

if __name__ == '__main__':
    print(__doc__)
    sys.exit(run(MUTATIONS))
