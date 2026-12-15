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
 * `INV-001` / `INV-002` — WHERE THE UNITS ARE, ON A PHONE. THE WAREHOUSE READ DOORS.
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
 * READ ONLY, AND THE WRITES STAY ON THE WEB PANEL
 * -------------------------------------------------------------------------------------------------
 *
 * No allocation, no transfer, no stock movement of any kind. That is a scope decision and not an
 * omission: `INV-003`'s MOVE carries its own refusal set and two MySQL concurrency harnesses
 * (`verify-warehouse-allocation-on-mysql.php`, `verify-warehouse-transfer-on-mysql.php`) whose
 * guarantees are about a REAL ENGINE, and `lockForUpdate()` compiles to nothing on SQLite, so no
 * Feature test in this repository can fail for a concurrency defect in a new write door. A read door
 * cannot oversell anything.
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
            return $this->error([], __(WarehouseController::REFUSED_NOT_AUTHORISED));
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->error([], __(WarehouseController::REFUSED_NO_STORE));
        }

        if (! WarehouseController::permits($principal, $storeId)) {
            return $this->error([], __(WarehouseController::REFUSED_NOT_AUTHORISED));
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
                __(WarehouseController::REFUSED_NOT_INSTALLED)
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
