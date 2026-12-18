<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\Commerce\BackorderPromises;
use App\Services\StockHolds;
use App\Services\WarehouseInventory;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Commerce\InventoryFigures;
use App\Support\Commerce\InventoryQuantities;
use App\Support\Commerce\StockHistory;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `INV-002` / `INV-009` — THE STOCK-LEVELS CATALOGUE ON A PHONE, READ-ONLY.
 * =================================================================================================
 *
 * The merchant web panel has had the STOCK-LEVELS SCREEN since `INV-002`
 * ({@see \App\Http\Controllers\InventoryController::index()}): a paginated walk of the store's WHOLE
 * catalogue, each product and each variant showing the three quantities a reorder decision needs --
 * recorded, available (`INV-009`'s clamp, never below zero), held, over-committed, reserved and on
 * hand -- with each product's backorder promise date beside it. The admin API had NO such door.
 * `GET api/admin/stock-holds` ({@see StockHoldApiController}) is a different question: it lists the
 * HELD ledger, or ONE `?product=`-named product's lines. A merchant away from a desk could not get
 * the catalogue-wide answer to *"how many of everything do I really have"*. This is that door.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE ENGINE, READ A THIRD TIME — NO SECOND AVAILABILITY BASIS HERE
 * -------------------------------------------------------------------------------------------------
 *
 * Every figure comes back from {@see InventoryFigures::forLine()} → {@see InventoryQuantities::forProduct()},
 * the single source `INV-002` asks for and the only place the one subtraction in this codebase lives,
 * and every line is serialised by {@see StockHoldPayload::line()} — the SAME shape the web screen's
 * figures carry and the SAME shape the stock-holds door emits, so the catalogue screen, the holds
 * screen and the browser cannot report different figures for one line. Nothing in this controller
 * subtracts, clamps or re-derives a stock figure; it pages a query and hands each line to the engine.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, AND NOT ONE WRITE TO ANY COLUMN
 * -------------------------------------------------------------------------------------------------
 *
 * `ProductStockService`'s conditional `UPDATE ... WHERE product_stock >= ?` is the only oversell
 * control on this platform and it names `product_stock`. A door that wrote that column would be
 * changing a stock business rule, which CLAUDE.md §2 reserves to the owner. This one reads it. The
 * write surfaces of this axis (a stocktake that moves the column, a hold placed or released) stay
 * with their own `Edit Products`-gated handlers — `stocktake`, `stock-holds/*` — which already exist.
 *
 * -------------------------------------------------------------------------------------------------
 * AUTHORIZATION: THREE PRINCIPALS, IN THE ORDER THIS CODEBASE GETS WRONG BY DEFAULT
 * -------------------------------------------------------------------------------------------------
 *
 *   1. THE PLATFORM OPERATOR FIRST. `permissions_as_gates => false`, so `isAbleTo()` ALONE REFUSES
 *      the operator; {@see UserPolicy::isOperator()} decides them by the `users.type` string.
 *   2. THE TENANT OWNER (`creatorId() === id`), the web twin's limb reproduced verbatim so the two
 *      surfaces admit the same callers: a merchant created before a permission name existed holds no
 *      Laratrust role, and a permission-only check would lock them out of their own stock figures.
 *      A self-demoted merchant FAILS this limb (`creatorId()` drops to `created_by`), so it widens
 *      nothing; the store is still resolved only from the principal.
 *   3. `Manage Products`, SEEDED by `Utility::addNewData()` — the same ability the web stock-levels
 *      screen and the stock-holds READ door require, so no new permission name is introduced.
 *
 * **`custom.auth` IS NOT THE GATE.** A `Customer`'s and a `DeliveryBoy`'s token both PASS it while
 * `auth('web')` stays null, so a non-`User` principal is refused before any store or row resolves.
 *
 * **NEVER A 401 ON ANY PATH** (the shipped app force-clears its session on one). Every refusal is
 * HTTP 200 + `status: 0` keyed on `data.outcome`, translated through {@see StockHoldPayload::phraseFor()}.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STORE COMES FROM THE PRINCIPAL AND FROM NO REQUEST KEY
 * -------------------------------------------------------------------------------------------------
 *
 * {@see AdminApiStore::forPrincipal()}, never `$request->store_id`. `Product` is in no `scoped_models`
 * list and its `StoreScope` short-circuits, so the `where('store_id', …)` on the resolved id is the
 * whole tenancy control. A `store_id` in the query can only SELECT among the principal's own stores.
 *
 * @see \App\Http\Controllers\InventoryController::index()  the web twin this mirrors
 * @see \App\Support\Commerce\InventoryFigures::forLine()   the one engine, read a third time
 * @see \App\Support\Api\StockHoldPayload::line()           the one line shape, shared by every door
 */
class InventoryApiController extends Controller
{
    use ApiResponser;

    /** The permission the web stock-levels screen requires. Plural 'Products'; seeded; no new row. */
    public const PERMISSION = 'Manage Products';

    /** The web screen's own page is 20. */
    private const DEFAULT_PER_PAGE = 20;

    /**
     * The ceiling on `per_page`. Bounded because EACH LINE costs an order-book pass
     * ({@see InventoryQuantities::forProduct()} re-reads the store's open orders for its reserved
     * figure), so an unbounded page would re-walk the book once per product and per variant. The web
     * screen bounds its page at 20 for the same reason; this allows a little more and no more.
     */
    private const MAX_PER_PAGE = 50;

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const OUTCOME_NO_STORE = 'no_store';
    private const OUTCOME_NOT_FOUND = 'not_found';
    private const OUTCOME_FOREIGN = 'foreign_product';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view stock levels.';
    private const REFUSED_NO_STORE = 'Choose a store first.';
    private const REFUSED_NOT_FOUND = 'That product was not found.';
    private const REFUSED_FOREIGN = 'That product belongs to another store.';

    /** `history`: the web screen reads 100; this bounds a client page at the same ceiling. */
    private const HISTORY_LIMIT = 100;
    private const HISTORY_MAX_LIMIT = 200;

    /**
     * `GET api/admin/inventory` — the store's catalogue with every product's three quantities.
     *
     *     page       optional; 1-based, defaults to 1.
     *     per_page   optional; clamped to 1..50, defaults to 20.
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang       optional; the language the refusal sentences and over-commit phrase come back in.
     *
     * READ ONLY.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        $isOperator = UserPolicy::isOperator($principal);
        $isTenantOwner = (int) $principal->creatorId() === (int) $principal->id;

        if (! $isOperator && ! $isTenantOwner && ! $principal->isAbleTo(self::PERMISSION)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, self::REFUSED_NO_STORE);
        }

        $locale = AdminApiStore::locale($request, $principal);

        $perPage = AdminApiStore::integer($request->query('per_page')) ?? self::DEFAULT_PER_PAGE;
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $page = max(1, AdminApiStore::integer($request->query('page')) ?? 1);

        /* `Product` carries a `StoreScope` that short-circuits for a model absent from `scoped_models`,
           so this `where` is the whole tenancy control. Eloquent read: no stale-write hazard. */
        $base = Product::where('store_id', $storeId)->orderBy('name');
        $total = (clone $base)->count();
        $lastPage = (int) max(1, (int) ceil($total / $perPage));

        $products = $base->forPage($page, $perPage)->get(['id', 'name', 'variant_product']);

        /* The store-wide maps, built ONCE and handed to every line — the web screen's own batching.
           `held` is a grouped SUM; `reserved` is one order-book pass. `InventoryFigures::forLine()`
           still re-reads the ledger and the book per line for its two agreement checks, which is why
           the page is bounded above. */
        $reserved = InventoryQuantities::reservedAcross($storeId);
        $held = StockHolds::heldAcross($storeId);
        $promises = BackorderPromises::promises($storeId);

        $rows = [];

        foreach ($products as $product) {
            $productId = (int) $product->id;
            $name = (string) $product->name;

            $rows[] = [
                'product' => StockHoldPayload::line(
                    $productId,
                    InventoryQuantities::NO_VARIANT,
                    $name,
                    InventoryFigures::forLine($storeId, $productId, InventoryQuantities::NO_VARIANT, $reserved, $held),
                    $locale
                ),
                'variants' => $product->variant_product
                    ? $this->variantLines($storeId, $productId, $name, $reserved, $held, $locale)
                    : [],
                /* `INV-006`: the date this store has promised for this product, `Y-m-d`, or null.
                   A READ — the date decides no figure and no permission, and `promises()` has already
                   dropped any date that has passed, so a stale promise is never printed. */
                'promised_until' => $promises[$productId] ?? null,
            ];
        }

        return $this->success([
            'products' => $rows,
            /* Said out loud rather than assumed, the web screen's own two booleans: whether the
               warehouse dimension is installed (so the app can offer the per-warehouse link) and
               whether the hold ledger exists (so a zero `held` reads as "nothing held" and not as
               "this installation cannot hold anything"). Neither decides a figure. */
            'warehouses_installed' => WarehouseInventory::available(),
            'ledger_installed' => StockHolds::available(),
            'store_id' => $storeId,
            'locale' => $locale,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
        ], 'inventory');
    }

    /**
     * `GET api/admin/inventory-history` — ONE product's stock-movement history, read-only.
     *
     *     product    required; the product id. Non-positive or absent → `not_found`.
     *     limit      optional; clamped to 1..200, defaults to 100 (the web screen's own ceiling).
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang       optional; the language the refusal sentences come back in.
     *
     * The admin-app twin of {@see \App\Http\Controllers\InventoryController::history()}: the
     * time-ordered answer to *"why is this 7 and not 9"* -- what orders TOOK and GAVE BACK
     * ({@see \App\Services\StockMovement}) interleaved with what a person or an import SET
     * ({@see \App\Services\StockCorrections}), through the one reader {@see StockHistory::forProduct()}.
     *
     * FOUR PROPERTIES CARRIED FROM THE TWIN, each one a thing this project has got wrong before:
     *   - NO BALANCE AND NO TOTAL travel. `StockHistory` computes none (D-15 forbids inferring stock
     *     from anything but `products.product_stock`); this door adds no sum of its own.
     *   - ABSENCE IS REPORTED AS ABSENCE: `records_available` carries the two tables' three-state
     *     reader so the client says *"no history is available"* and not *"nothing happened"* on an
     *     installation where the dev-only tables do not exist.
     *   - THE TWO KINDS STAY DISTINGUISHABLE: a movement has `direction`/`quantity`, a correction has
     *     `before`/`after`; they are not flattened into one signed number somebody would add up.
     *   - THE VARIANT IDS ARE PASSED, not derived: a variant's movement row carries `variant_id` with
     *     `product_id` NULL, so a history keyed on `product_id` alone returns nothing for a variant
     *     product -- the ones whose history matters most ({@see StockHistory::forProduct()}).
     *
     * NO MONEY on this door: a movement is a direction and a quantity, a correction a pair of counts;
     * no price, cost or currency is read or emitted. READ ONLY -- it writes no column.
     *
     * Authorisation, store resolution and the never-401 rule are {@see index()}'s exactly; the one
     * addition is the product refusal, which reads the row WITHOUT a store filter and compares
     * `store_id` itself so that *"no such product"* and *"another store's product"* are different
     * sentences -- the same shape {@see StockHoldApiController} uses for its `?product=`.
     */
    public function history(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        $isOperator = UserPolicy::isOperator($principal);
        $isTenantOwner = (int) $principal->creatorId() === (int) $principal->id;

        if (! $isOperator && ! $isTenantOwner && ! $principal->isAbleTo(self::PERMISSION)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, self::REFUSED_NO_STORE);
        }

        $locale = AdminApiStore::locale($request, $principal);

        $productId = AdminApiStore::integer($request->query('product'));

        if ($productId === null || $productId <= 0) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_FOUND, self::REFUSED_NOT_FOUND);
        }

        /* READ WITHOUT A STORE FILTER, THEN COMPARE — the family convention. `Product` is in no
           `scoped_models` list, so the comparison on the next lines is the whole tenancy control;
           a bare `whereKey()->first()` reaches every tenant's catalogue and the explicit `store_id`
           check is what confines it. Mirrors the web twin's own read. */
        $row = Product::query()
            ->whereKey($productId)
            ->first(['id', 'name', 'product_stock', 'variant_product', 'store_id']);

        if ($row === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_FOUND, self::REFUSED_NOT_FOUND);
        }

        if ((int) $row->store_id !== $storeId) {
            /* A DIFFERENT SENTENCE FROM "not found", exactly as the web twin and the stock-holds door
               do: the two facts are opposite and the never-401 rule means the status cannot carry the
               difference. */
            return $this->refuse($request, $principal, self::OUTCOME_FOREIGN, self::REFUSED_FOREIGN);
        }

        $limit = AdminApiStore::integer($request->query('limit')) ?? self::HISTORY_LIMIT;
        $limit = max(1, min(self::HISTORY_MAX_LIMIT, $limit));

        /* THE VARIANT IDS ARE READ AND PASSED — see the method docblock. `DB::table()` read so a large
           variant set is not pulled through the model cache; both ids are named. */
        $variants = DB::table('product_variants')
            ->where('store_id', $storeId)
            ->where('product_id', (int) $row->id)
            ->orderBy('id')
            ->get(['id', 'variant', 'sku', 'stock']);

        $variantLines = [];
        $variantIds = [];

        foreach ($variants as $variant) {
            $label = trim((string) ($variant->variant ?? '')) !== ''
                ? (string) $variant->variant
                : (string) ($variant->sku ?? '');

            $variantIds[] = (int) $variant->id;
            $variantLines[] = [
                'id' => (int) $variant->id,
                'label' => $label,
                'stock' => (int) $variant->stock,
            ];
        }

        $available = StockHistory::available();

        $history = StockHistory::forProduct($storeId, (int) $row->id, $variantIds, $limit);

        /* Normalise `at` to a string so the envelope shape is stable whatever the driver hands back,
           and never expose a stored English reason the client cannot translate — `reason`, `outcome`,
           `source`, `event` and `note` are machine keys or free text the merchant already owns. */
        $rows = array_map(static function (array $r): array {
            $r['at'] = $r['at'] !== null ? (string) $r['at'] : null;

            return $r;
        }, $history);

        return $this->success([
            'product' => [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'variant_product' => (bool) $row->variant_product,
                'product_stock' => (int) $row->product_stock,
            ],
            'variants' => $variantLines,
            /* WHICH HALVES CAN SPEAK AT ALL — the web screen's own `recordsAvailable`, so a zero-row
               history reads as "no record is available" rather than "nothing happened". */
            'records_available' => [
                'movements' => (bool) $available['movements'],
                'corrections' => (bool) $available['corrections'],
            ],
            'history' => $rows,
            'store_id' => $storeId,
            'locale' => $locale,
            'limit' => $limit,
        ], 'inventory_history');
    }

    /**
     * Each variant's own line, through its parent product.
     *
     * A variant sells from `product_variants.stock` and its order lines carry its own `variant_id`,
     * so this is a DIFFERENT dimension with its own figures — the web twin's `variantFigures()` says
     * the same in the same words. Both ids are named: `store_id` is the tenancy control and
     * `product_id` stops a caller reading another product's variant under this product's heading.
     * `DB::table()` read so a large variant set is not pulled through the model cache.
     *
     * @param  array<string, array{reserved: int, undetermined_orders: int}>  $reserved
     * @param  array<string, int>  $held
     * @return list<array<string, mixed>>
     */
    private function variantLines(
        int $storeId,
        int $productId,
        string $name,
        array $reserved,
        array $held,
        string $locale
    ): array {
        $variants = DB::table('product_variants')
            ->where('store_id', $storeId)
            ->where('product_id', $productId)
            ->orderBy('id')
            ->get(['id', 'variant', 'sku']);

        $lines = [];

        foreach ($variants as $variant) {
            $label = trim((string) ($variant->variant ?? '')) !== ''
                ? (string) $variant->variant
                : (string) ($variant->sku ?? '');

            $lines[] = StockHoldPayload::line(
                $productId,
                (int) $variant->id,
                $label !== '' ? $name . ' — ' . $label : $name,
                InventoryFigures::forLine($storeId, $productId, (int) $variant->id, $reserved, $held),
                $locale
            );
        }

        return $lines;
    }

    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
