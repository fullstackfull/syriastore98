<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\WarehouseController;
use App\Models\Product;
use App\Models\User;
use App\Services\WarehouseInventory;
use App\Support\Api\AdminApiStore;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `INV-001` / `INV-002` / `INV-003` — WHERE THE UNITS ARE, ON A PHONE, AND MOVING THEM.
 * =================================================================================================
 *
 * WHAT WAS MISSING, MEASURED FROM BOTH SIDES. The web panel has shipped a full warehouse surface
 * since `INV-001` — the list (`warehouses`), the per-product breakdown (`warehouses/stock`), the
 * allocation SET and the `INV-003` MOVE. `routes/api.php` declared **no warehouse route at all**,
 * and the admin app knew the word "warehouse" only as a field on an order. So a merchant standing in
 * their own warehouse holding a phone could see what was RESERVED (`stock-holds`) and what was being
 * PICKED (`orders/pick-list`) but not **where anything is** — the one question the building they are
 * standing in asks. `routes/api.php` had said so twice, in prose, beside two other doors.
 *
 * **THE DATA, NOT THE DOCUMENT.** Both handlers hand back the same arrays
 * {@see WarehouseInventory} gives the Blade, so the app lays the figures out natively and the two
 * surfaces cannot come to disagree about a count — one builder, two readers. Nothing is computed
 * here: no sum, no availability, no reconciliation. A figure computed in this file would be a second
 * opinion about stock, and stock has exactly one.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION, WHICH IS THE WEB TWIN'S OWN METHOD AND NOT A COPY OF IT
 * -------------------------------------------------------------------------------------------------
 *
 * {@see WarehouseController::permits()} is called directly — made `public static` for this door in
 * the same change. Its three limbs, in the order that works:
 *
 *   1. **OPERATOR FIRST.** `permissions_as_gates => false`, so `@can()` and `$user->can()` are
 *      ALWAYS false here and `isAbleTo()` ALONE REFUSES THE PLATFORM OPERATOR.
 *   2. **THEN THE TENANT ROOT**, which is `creatorId() === id` and is not a second operator check.
 *   3. **THEN `Manage Products` EVALUATED IN THIS STORE**, through `MerchantPermissions::allows()`
 *      and never `isAbleTo()` alone: `allPermissions()` unions the permissions of EVERY role a user
 *      holds with no store predicate anywhere in it, so for a merchant with two stores and one
 *      employee in each it reports the union — the employee of store A would be told they hold store
 *      B's grants. THIS IS WHY THIS DOOR RESOLVES THE STORE BEFORE THE PERMISSION, which is the
 *      opposite of the order `OrderPickListApiController` uses and is deliberate: that door asks
 *      `isAbleTo('Show Order')`, a question with no store in it, while this one cannot be asked
 *      honestly without a store to ask it in.
 *
 * **THE STORE COMES FROM THE PRINCIPAL, NEVER FROM THE REQUEST.** {@see AdminApiStore} selects among
 * the principal's OWN stores only, so `?store_id=` narrows a set the server has already bounded — a
 * predicate built from caller input is not a tenant check, it only compares the caller's own two
 * values. **An operator who has named no merchant is refused** rather than served store 1, which is
 * narrower than the web twin's own guard: `OperatorStoreSelection::reportStoreId()` can resolve a
 * real merchant's tenant for an operator who chose nobody.
 *
 * **`custom.auth` IS NOT THE GATE.** It logs a token's owner into the guard matching the TOKENABLE
 * CLASS, so a `Customer`'s and a `DeliveryBoy`'s token both PASS it while `auth('web')` stays null.
 * All three kinds are driven by `WarehouseApiDoorTest`, because a `Customer` token takes the SAFE
 * branch of the shape that produced thirty-one measured defects in this codebase.
 *
 * -------------------------------------------------------------------------------------------------
 * THE WRITES ARE HERE TOO, AND THE ARGUMENT THAT ONCE WITHHELD THEM WAS MINE AND WAS WRONG
 * -------------------------------------------------------------------------------------------------
 *
 * **THIS SECTION SAID "READ ONLY, AND THE WRITES STAY ON THE WEB PANEL" UNTIL 2026-12-15**, on this
 * reasoning, kept verbatim because the correction is only legible beside it: *"`INV-003`'s MOVE
 * carries its own refusal set and two MySQL concurrency harnesses … whose guarantees are about a
 * REAL ENGINE, and `lockForUpdate()` compiles to nothing on SQLite, so no Feature test in this
 * repository can fail for a concurrency defect in a new write door."*
 *
 * Every clause of that is true and the conclusion does not follow, in two steps:
 *
 *   1. **THIS DOOR IMPLEMENTS NO CONCURRENCY.** It calls {@see WarehouseInventory::allocate()} and
 *      {@see WarehouseInventory::transfer()} — the same mutators the web panel has called since
 *      `INV-001`. A second caller of an already-verified mutator adds no unverified concurrency
 *      claim; what it adds is a gate, a store resolution, four coercions and nine sentences, every
 *      one of which the SQLite suite measures exactly as it measures the web twin's.
 *   2. **THE HARNESSES THE PARAGRAPH NAMED AS THE MISSING EVIDENCE ALREADY EXISTED**, and were
 *      re-run on MariaDB 10.11.14 the day this door was built: `verify-warehouse-allocation-on-mysql`
 *      **18 checks / 0 failures** and `verify-warehouse-transfer-on-mysql` **16 checks / 0 failed**,
 *      both exit 0 — the row lock observed blocking, the conditional decrement affecting zero rows
 *      behind a committed writer, the derived default never rising, and the unsigned column never
 *      storing a negative. So the guarantee a stock-move door rests on is MEASURED, on the engine
 *      production runs, and it was measured before this door was proposed.
 *
 * The register entry that carried the same mistake is corrected in its own words
 * (`REMAINING-ACTION-REGISTER.md` §3.4). CLAUDE.md §4 names this class of error precisely — *a
 * confident, specific, measured-sounding absence, which converts built work into a dispatch to build
 * it again* — and the absence here was asserted by the very file that cites the two harnesses.
 *
 * **WHAT IS STILL NOT HERE, and this one IS a scope decision:** no stocktake and no adjustment. Both
 * change `products.product_stock` — HOW MANY there are rather than WHERE they are — which is a stock
 * business rule and therefore an owner decision, exactly as `WarehouseController::transfer()`'s own
 * docblock records. Allocation and transfer preserve Σ by construction.
 *
 * **NEVER A 401 ON ANY PATH**, because the shipped app force-clears its session on one. Every
 * refusal is `ApiResponser::error()`'s HTTP 200 with `status: 0`, each distinguishable by REASON —
 * the rule that matters, since a `status: 0` from a gate and a `status: 0` from an uninstalled
 * dimension are the same envelope and opposite facts.
 *
 * **AND THE DIMENSION MAY NOT BE INSTALLED.** Its migration is development-and-test only until an
 * owner runs it, so {@see WarehouseInventory::available()} is false in production and every service
 * entry point answers its empty value. This door REFUSES with the installation's own sentence rather
 * than returning an empty list, and carries `installed: false` on the refusal so the app explains the
 * server instead of telling a merchant they have no warehouses — the confident lie the web screen's
 * own Blade comment exists to avoid.
 *
 * @see \App\Http\Controllers\WarehouseController  the web twin, whose gate and refusals this imports
 * @see \App\Services\WarehouseInventory           the one builder both doors read
 */
class WarehouseApiController extends Controller
{
    use ApiResponser;

    /** How many products one page of the breakdown holds. The web twin's own figure. */
    public const PER_PAGE = 20;

    /**
     * `GET api/admin/warehouses`
     *
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *
     * READ ONLY.
     */
    public function index(Request $request): JsonResponse
    {
        $resolved = $this->resolve($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        return $this->success([
            'store_id' => $resolved,
            /*
             * SAID OUT LOUD ON THE SUCCESS TOO, not only on the refusal. A client that reaches this
             * line knows the dimension is installed, and a flag that appears on one envelope and not
             * the other is a flag a client learns to read from the envelope's shape instead of from
             * the field.
             */
            'installed' => true,
            'warehouses' => WarehouseInventory::warehousesFor($resolved),
            /*
             * THE DEFAULT, NAMED. Its figure is the derived remainder of everything the named
             * warehouses hold, so the service REFUSES an allocation against it — a client that could
             * not tell which one it is would offer the merchant a refusal.
             */
            'default_warehouse_id' => WarehouseInventory::defaultWarehouseId($resolved),
        ], 'warehouses');
    }

    /**
     * `GET api/admin/warehouses/stock`
     *
     *     store_id     optional; as above.
     *     page         optional; 1 when absent, which is the server's default and the client's.
     *     product_id   optional; ONE product's breakdown, for the screen opened from a product.
     *
     * READ ONLY.
     */
    public function stock(Request $request): JsonResponse
    {
        $resolved = $this->resolve($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        /*
         * `Product` CARRIES A `StoreScope` AND IS NOT IN `scoped_models`, so `isActiveFor()`
         * short-circuits and the scope adds NO predicate for ANY principal — not a merchant, not the
         * operator. This `where` is the whole tenancy control for this list, exactly as it is on the
         * web twin, and `test_another_stores_product_is_absent_from_the_breakdown` drives it.
         */
        $query = Product::where('store_id', $resolved)->orderBy('name');

        /*
         * A `product_id` FILTER IS CALLER INPUT AND IS NOT A TENANT PREDICATE. It narrows a set the
         * `store_id` above has already bounded, so naming another tenant's product yields an EMPTY
         * page rather than that product — asserted in both directions, because an id filter applied
         * before a store predicate is the shape that has produced four separate defects here.
         */
        /*
         * ONE COERCION, NOT TWO. This was a private copy until 2026-12-15, when a review pointed at
         * `AdminApiStore::integer()`'s own docblock -- it is public *"because the same coercion is
         * needed for every OTHER integer a caller may send to these doors ... the second copy is the
         * one that forgets `is_scalar`"*. The copy was safe as written and was still the second
         * copy. It already answers null for `<= 0`, which is why the `> 0` checks below are belt and
         * braces rather than the control.
         */
        $productId = AdminApiStore::integer($request->query('product_id'));

        if ($productId !== null && $productId > 0) {
            $query->where('id', $productId);
        }

        $page = AdminApiStore::integer($request->query('page'));
        $products = $query->paginate(self::PER_PAGE, ['*'], 'page', $page !== null && $page > 0 ? $page : 1);

        $rows = [];

        foreach ($products as $product) {
            $rows[] = [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'sku' => $this->trimmedOrNull($product->sku),
                /*
                 * THE FLAG AND NOT AN INFERENCE. A variant product whose rows all carry a NULL or
                 * drifted `store_id` is deliberately listed with NO variants (the service answers
                 * null for such a row, so the engine can neither allocate to it nor source from it),
                 * and a client inferring the flag from an empty list would label it simple.
                 */
                'variant_product' => (bool) $product->variant_product,
                /*
                 * THE AUTHORITATIVE TOTAL the breakdown must sum to, or NULL where the service has
                 * none to give. Null is a real answer: `totalFor()` returns it for a product that is
                 * not this store's, and `0` would be a count where there is none.
                 */
                'total' => WarehouseInventory::totalFor($resolved, (int) $product->id),
                'breakdown' => WarehouseInventory::breakdownFor($resolved, (int) $product->id),
                'variants' => $product->variant_product
                    ? $this->variantBreakdowns($resolved, (int) $product->id)
                    : [],
            ];
        }

        return $this->success([
            'store_id' => $resolved,
            'installed' => true,
            /*
             * THE WHOLE LIST, DEFAULT INCLUDED, for the same reason the web twin passes it: the
             * client needs to know which one is the default in order to read the breakdown, and one
             * list with one `is_default` flag is one thing to keep in step instead of two.
             */
            'warehouses' => WarehouseInventory::warehousesFor($resolved),
            /*
             * `array_values` SO THIS IS A JSON ARRAY AND NEVER AN OBJECT. `ShipmentPayload::forOrder()`
             * measured that hazard: a PHP array keyed `'0','2'` emits an OBJECT and one keyed
             * `'0','1'` emits an array, so one endpoint handed a client two different JSON types.
             */
            'products' => array_values($rows),
            'page' => (int) $products->currentPage(),
            'per_page' => (int) $products->perPage(),
            'total' => (int) $products->total(),
            'last_page' => (int) $products->lastPage(),
        ], 'warehouse stock');
    }

    /**
     * `POST api/admin/warehouses/stock/{product}` — SET how many of this product sit in one warehouse.
     *
     *     store_id     optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     warehouse_id required; one of THIS store's, and never the default — see below.
     *     quantity     required; `0` CLEARS the allocation, which is a real operation and not a
     *                  missing value.
     *     variant_id   optional; absent or `''` means the product itself, which is every simple one.
     *
     * THE WEB TWIN'S URI, ONE FOR ONE (`POST warehouses/stock/{product}`), because a merchant and a
     * support engineer reading a log should not have to learn that the two surfaces spell one
     * operation differently.
     *
     * **THE DEFAULT WAREHOUSE IS REFUSED HERE AND IS A LEGITIMATE SOURCE IN {@see transfer()}**, and
     * that asymmetry is the service's, not this door's: the default's figure is the derived
     * remainder, so a stored row FOR it would sit inside the sum that derives it — measured at
     * `total 100, 30 allocated, breakdown summing to 70` when this was first written
     * ({@see WarehouseInventory::REFUSED_DEFAULT_WAREHOUSE}). A MOVE needs no row of its own.
     */
    public function allocate(Request $request, $product): JsonResponse
    {
        $resolved = $this->resolve($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $productId = $this->strictInt($product);
        $warehouseId = $this->strictInt($request->input('warehouse_id'));
        $quantity = $this->strictInt($request->input('quantity'));

        if ($productId === null || $warehouseId === null || $quantity === null) {
            return $this->error([], $this->phrase($request, WarehouseController::REFUSED_UNPARSEABLE_FIGURE));
        }

        $variantId = $this->postedVariant($request);

        if ($variantId === null) {
            return $this->error([], $this->phrase($request, WarehouseController::REFUSED_UNPARSEABLE_VARIANT));
        }

        /*
         * THE SERVICE IS THE ONLY MUTATOR AND THE ONLY JUDGE, which is the web twin's own sentence
         * and its reason: it owns the warehouse's ownership, the default case, the negative, the
         * product's tenancy and the figure's bound, each with its own constant. Re-asking any of
         * them here would be a check that cannot disagree with the one after it — a trap rather
         * than depth, because it cannot fail a test.
         */
        $outcome = WarehouseInventory::allocate($resolved, $warehouseId, $productId, $variantId, $quantity);

        if ($outcome !== WarehouseInventory::ALLOCATED) {
            return $this->refused(
                $outcome,
                $this->phrase($request, WarehouseController::allocationRefusal($outcome, $variantId))
            );
        }

        return $this->success(
            $this->stateAfterWriting($resolved, $productId, $variantId),
            'warehouse allocation'
        );
    }

    /**
     * `POST api/admin/warehouses/transfer/{product}` — MOVE units between two of this store's
     * warehouses.
     *
     *     store_id            optional; as above.
     *     from_warehouse_id   required; the default is allowed.
     *     to_warehouse_id     required; the default is allowed.
     *     quantity            required; above zero — a move of none is refused by its own constant.
     *     variant_id          optional; as above.
     *
     * **A MOVE AND NOT TWO SETS, which is the whole reason this door exists beside the one above.**
     * Expressing a transfer as two {@see allocate()} calls is two statements with no transaction
     * between them, so a failure in the middle leaves the units in neither place or in both, and
     * neither call can be conditional on the other's success. {@see WarehouseInventory::transfer()}
     * is one transaction and preserves Σ by construction, so a move is bookkeeping about WHERE the
     * units are and never a change to HOW MANY there are — which is why it needs no owner decision
     * while a stocktake would.
     *
     * **`REFUSED_BEYOND_HELD` IS NOT `REFUSED_BEYOND_TOTAL`** and the two sentences are different on
     * purpose: one says the depot you picked does not hold that many, the other says the figure
     * would exceed the product's own stock. Collapsing them would tell a merchant their total is
     * wrong when their lorry is, and those two facts send them to different screens.
     */
    public function transfer(Request $request, $product): JsonResponse
    {
        $resolved = $this->resolve($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $productId = $this->strictInt($product);
        $fromId = $this->strictInt($request->input('from_warehouse_id'));
        $toId = $this->strictInt($request->input('to_warehouse_id'));
        $quantity = $this->strictInt($request->input('quantity'));

        if ($productId === null || $fromId === null || $toId === null || $quantity === null) {
            return $this->error([], $this->phrase($request, WarehouseController::REFUSED_UNPARSEABLE_MOVE_FIGURE));
        }

        $variantId = $this->postedVariant($request);

        if ($variantId === null) {
            return $this->error([], $this->phrase($request, WarehouseController::REFUSED_UNPARSEABLE_MOVE_VARIANT));
        }

        $outcome = WarehouseInventory::transfer($resolved, $fromId, $toId, $productId, $variantId, $quantity);

        if ($outcome !== WarehouseInventory::ALLOCATED) {
            return $this->refused(
                $outcome,
                $this->phrase($request, WarehouseController::transferRefusal($outcome, $variantId))
            );
        }

        return $this->success(
            $this->stateAfterWriting($resolved, $productId, $variantId),
            'warehouse transfer'
        );
    }

    /**
     * `POST api/admin/warehouses` — CREATE a warehouse (a PLACE), the phone's twin of the web
     * {@see WarehouseController::store()}.
     *
     *     store_id     optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     name         required.
     *     code         optional.
     *     address      optional.
     *     priority     optional; 0 when absent.
     *     is_active    optional; absent reads as false, exactly as the web form's unchecked box.
     *     is_default   optional; see below — the SERVICE decides the real default.
     *
     * **THE PLACE WRITES, NOT THE STOCK WRITES.** `allocate()`/`transfer()` above move units BETWEEN
     * places and preserve Σ; these create, rename and remove the places themselves and touch no
     * `products.product_stock` — deleting a place moves its allocations into the default's derived
     * remainder, so the sellable total is untouched either way (the web twin's own invariant).
     *
     * **`is_default` IS PASSED THROUGH AND NOT DECIDED HERE**, exactly as on the web:
     * {@see WarehouseInventory::createWarehouse()} makes a store's FIRST warehouse its default whether
     * the form asked or not (a store with allocations and no default would have nowhere for the
     * remainder to live), and the "is this the first?" read is inside its own locked transaction.
     * Reproducing that rule here would be a second copy of it, and two copies drift.
     */
    public function storePlace(Request $request): JsonResponse
    {
        $resolved = $this->resolve($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $refusal = $this->placeFieldRefusal($request);

        if ($refusal !== null) {
            return $this->error([], $this->phrase($request, $refusal));
        }

        $id = WarehouseInventory::createWarehouse($resolved, [
            'name' => $this->text($request, 'name'),
            'code' => $this->optionalText($request, 'code'),
            'address' => $this->optionalText($request, 'address'),
            'priority' => (int) $request->input('priority', 0),
            'is_active' => $request->boolean('is_active'),
            'is_default' => $request->boolean('is_default'),
            'created_by' => (int) auth('web')->id(),
        ]);

        if ($id <= 0) {
            return $this->error([], $this->phrase($request, WarehouseController::REFUSED_WAREHOUSE_SAVE_FAILED));
        }

        return $this->success($this->placeStateAfterWriting($resolved), 'warehouse created');
    }

    /**
     * `POST api/admin/warehouses/{warehouse}` — RENAME / re-flag a warehouse, twin of the web
     * {@see WarehouseController::update()}.
     *
     *     warehouse    the route id; one of THIS store's, found through the service's own write-side
     *                  ownership check — a foreign id answers "not found" before anything is written.
     *     name/code/address/priority/is_active/is_default   as {@see storePlace()}.
     *
     * **A POST AND NOT A PUT**, which is the admin group's own convention (`allocate`/`transfer`/
     * `stocktake` are all POSTs); the route id is the authority on WHICH warehouse and a posted
     * `warehouse`/`id` body key is read by nothing. **`store_id`/`is_default`-clearing is the
     * service's**: it never reassigns a row's store and the last default cannot be surrendered without
     * naming a successor (the remainder would be homeless), so a merchant who wants a different default
     * promotes the OTHER warehouse.
     */
    public function updatePlace(Request $request, $warehouse): JsonResponse
    {
        $resolved = $this->resolve($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $warehouseId = $this->strictInt($warehouse);

        if ($warehouseId === null || ! WarehouseInventory::ownsWarehouse($resolved, $warehouseId)) {
            return $this->error([], $this->phrase($request, WarehouseController::REFUSED_WAREHOUSE_NOT_FOUND));
        }

        $refusal = $this->placeFieldRefusal($request);

        if ($refusal !== null) {
            return $this->error([], $this->phrase($request, $refusal));
        }

        $attributes = [
            'name' => $this->text($request, 'name'),
            'code' => $this->optionalText($request, 'code'),
            'address' => $this->optionalText($request, 'address'),
            'priority' => (int) $request->input('priority', 0),
            /* ABSENCE READS AS FALSE, so an unchecked "active" box takes the place out of service —
               the web twin's own semantics, and the Flutter form always sends the flag explicitly. */
            'is_active' => $request->boolean('is_active'),
        ];

        /* is_default IS ONLY EVER SENT AS TRUE: the service demotes the previous holder inside its own
           transaction and there is deliberately no way to clear the flag without a successor. */
        if ($request->boolean('is_default')) {
            $attributes['is_default'] = true;
        }

        if (! WarehouseInventory::updateWarehouse($resolved, $warehouseId, $attributes)) {
            return $this->error([], $this->phrase($request, WarehouseController::REFUSED_WAREHOUSE_SAVE_FAILED));
        }

        return $this->success($this->placeStateAfterWriting($resolved), 'warehouse updated');
    }

    /**
     * `DELETE api/admin/warehouses/{warehouse}` — REMOVE a warehouse, twin of the web
     * {@see WarehouseController::destroy()}.
     *
     * **THE DEFAULT'S REFUSAL IS NAMED BEFORE THE SERVICE CALL**, because
     * {@see WarehouseInventory::deleteWarehouse()} answers `false` for BOTH "not yours" (settled by
     * the ownership check above) and "it is the default and another exists" — opposite facts, one an
     * attempt to reach another tenant and one a question about one's own store. Asking the remaining
     * question here is what lets the merchant be told which rule fired rather than "it did not work".
     *
     * Its allocations go with it, which moves those units into the default's derived remainder — the
     * honest reading of "that place no longer exists". The sellable total is untouched, so this can
     * neither lose nor mint stock.
     */
    public function destroyPlace(Request $request, $warehouse): JsonResponse
    {
        $resolved = $this->resolve($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $warehouseId = $this->strictInt($warehouse);

        if ($warehouseId === null || ! WarehouseInventory::ownsWarehouse($resolved, $warehouseId)) {
            return $this->error([], $this->phrase($request, WarehouseController::REFUSED_WAREHOUSE_NOT_FOUND));
        }

        $isDefault = $warehouseId === WarehouseInventory::defaultWarehouseId($resolved);

        if ($isDefault && count(WarehouseInventory::warehousesFor($resolved)) > 1) {
            return $this->error([], $this->phrase($request, WarehouseController::REFUSED_WAREHOUSE_DEFAULT_LOCKED));
        }

        if (! WarehouseInventory::deleteWarehouse($resolved, $warehouseId)) {
            return $this->error([], $this->phrase($request, WarehouseController::REFUSED_WAREHOUSE_REMOVE_FAILED));
        }

        return $this->success($this->placeStateAfterWriting($resolved), 'warehouse removed');
    }

    /**
     * What the store's warehouse LIST is now, read back through the service the screens read. A phone
     * has nowhere to be redirected, so the success envelope carries the post-write state and the app
     * repaints from it. Nothing is computed here: a sum or a remainder worked out in this file would be
     * a second opinion about stock.
     *
     * @return array<string,mixed>
     */
    private function placeStateAfterWriting(int $storeId): array
    {
        return [
            'store_id' => $storeId,
            'installed' => true,
            'warehouses' => WarehouseInventory::warehousesFor($storeId),
            'default_warehouse_id' => WarehouseInventory::defaultWarehouseId($storeId),
        ];
    }

    /**
     * The field rules the two place writes share, as a constant the caller can translate, or null when
     * the fields are acceptable. The web twin leans on Laravel's own `Validator` messages; this API
     * cannot translate those by request locale, so the rule is stated as a `REFUSED_` constant and
     * {@see phrase()} renders it in the merchant's language.
     */
    private function placeFieldRefusal(Request $request): ?string
    {
        $name = $this->text($request, 'name');

        if ($name === '') {
            return WarehouseController::REFUSED_WAREHOUSE_NAME_REQUIRED;
        }

        if (mb_strlen($name) > 255
            || mb_strlen($this->text($request, 'code')) > 64
            || mb_strlen($this->text($request, 'address')) > 255) {
            return WarehouseController::REFUSED_WAREHOUSE_FIELD_TOO_LONG;
        }

        $priority = $request->input('priority', 0);
        $parsed = $this->strictInt($priority === '' || $priority === null ? 0 : $priority);

        if ($parsed === null || $parsed < 0 || $parsed > 9999) {
            return WarehouseController::REFUSED_WAREHOUSE_BAD_PRIORITY;
        }

        return null;
    }

    /**
     * `is_string` FIRST, not a cast — the web twin's own parse. `name[]=a&name[]=b` makes `input()`
     * an ARRAY, and `(string)` on one is a warning plus the literal `"Array"`, a name that would pass
     * `required` through the back door. Anything that is not a string reads as empty.
     */
    private function text(Request $request, string $key): string
    {
        $value = $request->input($key, '');

        return is_string($value) ? trim($value) : '';
    }

    private function optionalText(Request $request, string $key): ?string
    {
        $value = $this->text($request, $key);

        return $value === '' ? null : $value;
    }

    /**
     * A refusal that names its reason in a field as well as in a sentence.
     *
     * **THE CONSTANT IS CARRIED BECAUSE THE SENTENCE IS NOT A PROTOCOL.** A client branching on
     * translated prose breaks the first time a sentence is reworded or read in Arabic, and the
     * alternative this app has already paid for is worse: the segment tier door's first Flutter half
     * wrote the server's sentence into a field no view read, so five different refusals — the
     * permission, a foreign row, a bad type, an invariant and a dropped connection — all printed one
     * generic *"could not save"*.
     *
     * **IT DISCLOSES NOTHING THE SENTENCE DOES NOT.** `REFUSED_FOREIGN_WAREHOUSE` is the answer both
     * for a warehouse that does not exist and for one belonging to another store, and
     * `REFUSED_FOREIGN_PRODUCT` likewise for the whole `(store, product, variant)` triple — the
     * service refuses to say WHICH limb disagreed precisely so that neither is an existence oracle,
     * and these constants inherit that. The web twin already prints a different sentence per
     * outcome, so the distinction is on both surfaces either way.
     */
    private function refused(string $outcome, string $message): JsonResponse
    {
        return $this->error(['outcome' => $outcome], $message);
    }

    /**
     * A SENTENCE IN THE MERCHANT'S OWN LANGUAGE, WHICH `__()` ON THIS API DOES NOT GIVE.
     *
     * THE DEFECT THIS FIXES, MEASURED: api routes run the `api` middleware group, and `SetLocate`
     * is appended to `web` ONLY (`bootstrap/app.php`), so `__()` on this controller resolves
     * against `config('app.locale')` -- `env('APP_LOCALE', 'en')`, and `.env.example` ships `en`.
     * Every refusal on these doors therefore reached an Arabic merchant's phone in ENGLISH, while
     * the door beside them (`INV-002`'s stock holds) answers in Arabic for the same caller. A new
     * door that is less capable than the one next to it is the parity defect this phase exists to
     * close, and the Flutter write sheet shows the server's sentence verbatim, so the English went
     * all the way to the screen.
     *
     * THE ENGLISH SENTENCE IS THE TRANSLATION KEY, which is what makes this a wrapper rather than a
     * rewrite of the web twin. `resources/lang/ar.json` is keyed by the English text, and
     * `WarehouseController::allocationRefusal()`/`transferRefusal()` return `__($key)`, which with
     * an `en` application locale returns the key itself. So this re-translates the key those
     * methods hand back, and the web panel -- where `SetLocate` already does the job -- is not
     * touched at all. `Inv001WarehouseApiContractTest` asserts the `en` premise rather than
     * assuming it, because the wrapper is a no-op for any deployment whose app locale is already
     * the merchant's.
     */
    private function phrase(Request $request, string $sentence): string
    {
        $principal = auth('web')->user();

        $translated = trans($sentence, [], AdminApiStore::locale(
            $request,
            $principal instanceof User ? $principal : null
        ));

        return is_string($translated) ? $translated : $sentence;
    }

    /**
     * What the figures are NOW, read back through the same builder the screens read.
     *
     * **THE WEB TWIN REDIRECTS TO A SCREEN THAT RE-RENDERS; A PHONE HAS NOWHERE TO BE SENT.** So the
     * success envelope carries the post-write state and the app repaints from it rather than firing
     * a second request whose answer could already have moved — and critically, these are
     * {@see WarehouseInventory}'s OWN arrays. Nothing is computed in this file: a sum or a remainder
     * worked out here would be a second opinion about stock, and stock has exactly one.
     *
     * The VARIANT's breakdown when a variant was named and the PRODUCT's otherwise, because those
     * are different dimensions — a variant line sells from `product_variants.stock` and is sourced
     * from a `variant_id`-keyed row, which is `P04-P4-02` gap (c)'s whole subject.
     *
     * @return array<string,mixed>
     */
    private function stateAfterWriting(int $storeId, int $productId, int $variantId): array
    {
        return [
            'store_id' => $storeId,
            'installed' => true,
            'product_id' => $productId,
            'variant_id' => $variantId,
            /* NULL IS A REAL ANSWER and not a zero: `totalFor()` gives it for a row that is not this
               store's, and `0` would be a count where there is none. */
            'total' => WarehouseInventory::totalFor($storeId, $productId, $variantId),
            'breakdown' => WarehouseInventory::breakdownFor($storeId, $productId, $variantId),
            'warehouses' => WarehouseInventory::warehousesFor($storeId),
            'default_warehouse_id' => WarehouseInventory::defaultWarehouseId($storeId),
        ];
    }

    /**
     * An integer exactly as the web twin parses one — and deliberately NOT {@see AdminApiStore::integer()}.
     *
     * **THIS IS THE OPPOSITE DECISION FROM THE ONE THE READ DOORS TOOK, AND THE REASON IS `0`.** An
     * independent review of {@see stock()} correctly replaced a private copy of that coercion with
     * the shared one, whose contract is *"null for a non-scalar and for `<= 0`"*. On a READ that is
     * right: a page of zero and a page of `-1` are both no page. On THESE doors it would be a
     * defect in two places at once:
     *
     *   - **`quantity = 0` CLEARS an allocation.** {@see WarehouseInventory::allocate()} deletes the
     *     row for it and answers `ALLOCATED`. Coerced to null, a merchant emptying a shelf would be
     *     told *"that is not a figure"*.
     *   - **A NEGATIVE HAS ITS OWN SENTENCE.** `-1` is refused by the service with
     *     `REFUSED_NEGATIVE`, which prints *"A warehouse cannot hold fewer than zero units."* —
     *     true, and about the figure the merchant typed. Coercing it to null would print *"that is
     *     not a figure"* about a figure.
     *
     * So the three ids and the quantity all come through `FILTER_VALIDATE_INT`, the web twin's own
     * parse, and the SERVICE judges the values. `filter_var` is also what keeps `'5abc'` out —
     * `is_numeric` accepts `'5.9'`, and MySQL coerces `'5abc'` to row 5 in a `WHERE id = ?`
     * comparison (the tenancy skill, §4) — and it answers false for an array, so a JSON body posting
     * `warehouse_id: [1]` is refused here rather than reaching a query.
     *
     * @return int|null the integer, or null when the value is not one
     */
    private function strictInt($value): ?int
    {
        if (is_array($value) || is_object($value) || is_bool($value) || $value === null) {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return $parsed === false ? null : $parsed;
    }

    /**
     * The posted `variant_id`, with absence meaning the product itself.
     *
     * **A NEGATIVE IS REFUSED HERE RATHER THAN PASSED ON, and that is the one judgement these doors
     * make about a value.** The service does `max(0, $variantId)`, so `variant_id=-1` would SILENTLY
     * become a write to the PRODUCT's dimension and be reported as a success — a figure landing
     * somewhere the merchant did not ask for. The web twin refuses it for the same measured reason.
     *
     * Everything else about the value is the service's: `totalFor()` looks a variant up under
     * `store_id`, `product_id` and `id` together and answers `REFUSED_FOREIGN_PRODUCT` when any
     * disagrees, so a posted variant can name neither another tenant's row nor another of this
     * merchant's own products' rows. Re-asking that here would be a second copy of the rule.
     *
     * @return int|null the variant id (0 for "the product itself"), or null when it is unusable
     */
    private function postedVariant(Request $request): ?int
    {
        $posted = $request->input('variant_id');

        if ($posted === null || $posted === '') {
            return WarehouseInventory::NO_VARIANT;
        }

        $variantId = $this->strictInt($posted);

        return ($variantId === null || $variantId < 0) ? null : $variantId;
    }

    /**
     * The principal, the store and the permission — or the refusal, as a response.
     *
     * ONE METHOD BOTH HANDLERS CALL, which is the web twin's own arrangement
     * ({@see WarehouseController::resolveStore()}) and for its reason: two doors evaluating the same
     * gate in two places is two places for the order of the limbs to drift, and the ORDER is the
     * control.
     *
     * @return int|JsonResponse the store id, or the refusal
     */
    private function resolve(Request $request)
    {
        /*
         * `auth('web')` NAMED, NOT `auth()`. The default guard is whatever was last signed in, and
         * `custom.auth` logs a `Customer`'s token into `customers` — so a shopper's token reaches
         * this line with `auth()` answering a `Customer`. `instanceof User` on top of the named
         * guard is belt and braces about a PROVIDER: a `Customer` and a `DeliveryBoy` are not
         * Laratrust subjects and `isAbleTo()` on one is a FATAL.
         */
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->error([], $this->phrase($request, WarehouseController::REFUSED_NOT_AUTHORISED));
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->error([], $this->phrase($request, WarehouseController::REFUSED_NO_STORE));
        }

        if (! WarehouseController::permits($principal, $storeId)) {
            return $this->error([], $this->phrase($request, WarehouseController::REFUSED_NOT_AUTHORISED));
        }

        /*
         * THE INSTALLATION CHECK IS LAST, AFTER THE GATE, which is the order that discloses nothing:
         * answered first, an unauthorised caller would learn whether this server runs the warehouse
         * dimension. It is a REFUSAL and not an empty success, and it carries `installed: false` so
         * the client can tell this state from "you have configured none" — two facts that are one
         * empty list to anybody reading the rows alone.
         */
        if (! WarehouseInventory::available()) {
            return $this->error(
                ['installed' => false],
                $this->phrase($request, WarehouseController::REFUSED_NOT_INSTALLED)
            );
        }

        return $storeId;
    }

    /**
     * Each variant's own breakdown, which is a DIFFERENT DIMENSION from the product's.
     *
     * A variant line sells from `product_variants.stock`, and `ProductStockService` sources it from
     * a `product_warehouse_stock` row keyed on `variant_id` — not from the product's row. The web
     * screen printed the PRODUCT's breakdown beside a sentence saying the variants hold their own
     * until `P04-P4-02` gap (c) fixed it, so a variant sale moved a figure the merchant had never
     * been offered. This door carries the per-variant breakdown from its first version.
     *
     * THE STORE PREDICATE IS ON THE QUERY, not on a filter afterwards: `ProductVariant` is in no
     * `scoped_models` list, so there is no scope to rely on.
     *
     * @return list<array{id:int,label:string,stock:int,breakdown:list<array<string,mixed>>}>
     */
    private function variantBreakdowns(int $storeId, int $productId): array
    {
        $rows = DB::table('product_variants')
            ->where('store_id', $storeId)
            ->where('product_id', $productId)
            ->orderBy('id')
            ->get(['id', 'variant', 'sku', 'stock']);

        $variants = [];

        foreach ($rows as $row) {
            $variantId = (int) $row->id;

            $variants[] = [
                'id' => $variantId,
                /* The merchant's own words where they gave any; the SKU as the fallback, because a
                   row with neither is still a thing that sells and must be identifiable. */
                'label' => (string) ($row->variant ?: ($row->sku ?: ('#' . $variantId))),
                'stock' => (int) $row->stock,
                'breakdown' => WarehouseInventory::breakdownFor($storeId, $productId, $variantId),
            ];
        }

        return $variants;
    }

    /** A blank SKU is NO sku, not an empty one: the app decides what to print from null. */
    private function trimmedOrNull($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
