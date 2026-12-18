<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\Commerce\BackorderPromises;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Commerce\BackorderPolicy;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `INV-006` — THE STORE'S BACKORDER POLICY ON A PHONE: ONE DEFAULT, AND A PROMISED DATE PER PRODUCT.
 * =================================================================================================
 *
 * The merchant web panel has had the backorder-policy screen since `INV-006`
 * ({@see \App\Http\Controllers\BackorderPolicyController::index()}) — the store's default backorder
 * choice above the per-product column, and the date a permitted backorder is promised for. The admin
 * API had NO door and the admin app NO screen, so a merchant away from a desk could not see which of
 * their products accept a backorder, nor the dates they have promised shoppers. This is that door,
 * and it reuses the existing readers entirely — {@see BackorderPromises::defaultChoiceFor()} and
 * {@see BackorderPromises::promises()} — inventing no business rule and writing nothing.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, AND IT CANNOT CHANGE WHETHER A SALE IS PERMITTED
 * -------------------------------------------------------------------------------------------------
 *
 * This is the READ half of `INV-006`. It does not write the store default, does not promise or clear
 * a date, and — like the web twin — **cannot change a single product's permission.** The two readers
 * that decide whether a sale happens ({@see \App\Services\ProductStockService::mustNotOversell()} and
 * {@see \App\Http\Controllers\PaymentController::assertStockAvailable()}, both through
 * {@see BackorderPolicy::permitsOversell()}) do not read this door. The write half (store default,
 * promised date) stays with the web screen's own `Edit Products`-gated handlers; this door only
 * reads, so it reproduces the web screen's **`Manage Products`** read gate and nothing wider.
 *
 * The list it returns is the web screen's list: ONLY the products whose own
 * `products.stock_order_status` already permits a backorder ({@see BackorderPolicy::NOTIFY_CUSTOMER}
 * or {@see BackorderPolicy::ALLOW}). A date on a product that refuses a backorder would be a promise
 * about a sale that will not happen, so neither surface shows one — the predicate names the two
 * permissive words rather than negating the strict one, because a legacy NULL is not a permission
 * either (the `J74` default the web controller documents at length).
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION, LIMB FOR LIMB FROM THE ADMIN READ DOORS
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **OPERATOR FIRST.** `permissions_as_gates => false`, so `@can()` and `$user->can()` are
 *      ALWAYS false here and `isAbleTo()` ALONE REFUSES THE PLATFORM OPERATOR.
 *      {@see UserPolicy::isOperator()} decides the operator by the `users.type` string. The web twin
 *      has NO operator limb because its `getCurrentStore()` answers a literal `1` for an operator who
 *      has chosen no store — a door into a real merchant's store, not a bypass. This door does not
 *      share that hazard: the store is resolved by {@see AdminApiStore::forPrincipal()}, which refuses
 *      an operator who has NAMED no store (returns null, → `no_store`) and never returns store 1 by a
 *      literal, so an operator reaches only a store they have selected — the same safe posture every
 *      other admin read door takes.
 *   2. **THEN `Manage Products`**, the SAME permission the web twin's read gate requires. It is a
 *      seeded name, so no new row is introduced.
 *   3. **THEN THE STORE, FROM THE PRINCIPAL AND NEVER FROM THE REQUEST.**
 *      {@see AdminApiStore::forPrincipal()} resolves the merchant's own store (and, for an operator,
 *      only a store the operator has named). The products query then carries an explicit
 *      `products.store_id` predicate — `Product` is in no `scoped_models` list and registers no
 *      effective global scope, so that predicate IS the whole tenancy control. `BackorderPromises`
 *      reads its `settings` row by the SAME resolved store id, never from the request.
 *
 * **`custom.auth` IS NOT THE GATE.** It logs a token's owner into the guard matching the TOKENABLE
 * CLASS, so a `Customer`'s and a `DeliveryBoy`'s token both PASS it while `auth('web')` stays null —
 * and a `Customer` token takes the SAFE branch of the shape that produced thirty-one measured
 * defects here, so all three kinds are driven by
 * {@see \Tests\Feature\Commerce\BackorderPolicyApiDoorTest}.
 *
 * **NEVER A 401 ON ANY PATH**, because the shipped app force-clears its session on one. Every refusal
 * is HTTP 200 + `status: 0` keyed on `data.outcome`, translated into the MERCHANT's language through
 * {@see StockHoldPayload::phraseFor()} with {@see AdminApiStore::locale()} — `__()` here would answer
 * `config('app.locale')` because `SetLocate` runs on the `web` group only.
 *
 * @see \App\Http\Controllers\BackorderPolicyController::index()  the web twin this mirrors
 * @see \App\Services\Commerce\BackorderPromises                  the readers both doors call
 */
class BackorderPolicyApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin's read screen requires. No new name is introduced. */
    public const PERMISSION = 'Manage Products';

    /** The web screen's page size, reused so the two surfaces page identically. */
    private const DEFAULT_PER_PAGE = 25;

    /** A caller who is not an authorised merchant/operator for this store. */
    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';

    /** An operator who has named no store, or a principal that resolves to none. */
    private const OUTCOME_NO_STORE = 'no_store';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view the backorder policy.';
    private const REFUSED_NO_STORE = 'Choose a store first.';

    /**
     * `GET api/admin/backorder-policy` — the store's backorder default and promised dates.
     *
     *     page       optional; 1-based, defaults to 1.
     *     per_page   optional; clamped to 1..100, defaults to 25.
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang       optional; the language the refusal sentences come back in.
     *
     * READ ONLY.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        /* A non-`User` principal (a shopper's or driver's token through `custom.auth`) learns
           nothing: refused before any store or product is resolved. */
        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        if (! UserPolicy::isOperator($principal) && ! $principal->isAbleTo(self::PERMISSION)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, self::REFUSED_NO_STORE);
        }

        $perPage = AdminApiStore::integer($request->query('per_page')) ?? self::DEFAULT_PER_PAGE;
        $perPage = max(1, min(100, $perPage));
        $page = max(1, AdminApiStore::integer($request->query('page')) ?? 1);

        /*
         * ONLY THE PRODUCTS THAT ALREADY PERMIT A BACKORDER — the web twin's own predicate. The
         * explicit `products.store_id` is the whole tenancy control (`Product` is unscoped); the two
         * permissive words are named rather than negating the strict one, so a legacy NULL row is not
         * listed as though it were an explicit permission.
         */
        $paginator = Product::query()
            ->where('products.store_id', $storeId)
            ->whereIn('products.stock_order_status', [BackorderPolicy::NOTIFY_CUSTOMER, BackorderPolicy::ALLOW])
            ->orderBy('products.name')
            ->paginate($perPage, ['id', 'name', 'stock_order_status'], 'page', $page);

        /* Future-dated promises only; `promises()` drops a passed date on read, so a product whose
           promise has lapsed shows `promised_date: null` exactly as the web screen does. */
        $promises = BackorderPromises::promises($storeId);

        $products = [];

        foreach ($paginator->items() as $product) {
            $id = (int) $product->id;

            $products[] = [
                'id' => $id,
                'name' => (string) $product->name,
                'stock_order_status' => (string) $product->stock_order_status,
                'promised_date' => $promises[$id] ?? null,
            ];
        }

        return $this->success([
            'store_default' => BackorderPromises::defaultChoiceFor($storeId),
            'choices' => BackorderPolicy::CHOICES,
            'products' => $products,
            'page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ], 'backorder_policy');
    }

    /**
     * A refusal naming its reason in a field as well as in a sentence.
     *
     * The `outcome` constant travels because a client must not branch on translated prose — a
     * `status: 0` for "you may not" and one for "no store selected" are the same envelope and
     * different facts. The phrase is translated into the reader's locale. A non-`User` principal is
     * passed as null so no locale is read from it.
     */
    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
