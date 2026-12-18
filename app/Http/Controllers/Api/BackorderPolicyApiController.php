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
 * API had NO door and the admin app NO screen, so a merchant away from a desk could neither see which
 * of their products accept a backorder nor change the store default and the promised dates. This is
 * that door — a `Manage Products`-gated READ ({@see index()}) and two `Edit Products`-gated WRITES
 * ({@see storeDefault()}, {@see promise()}) — reusing the existing authority entirely
 * ({@see BackorderPromises}) and inventing no business rule.
 *
 * -------------------------------------------------------------------------------------------------
 * NEITHER THE READ NOR A WRITE CAN CHANGE WHETHER A SALE IS PERMITTED
 * -------------------------------------------------------------------------------------------------
 *
 * Like the web twin, **no door here changes a single product's oversell permission.** The two readers
 * that decide whether a sale happens ({@see \App\Services\ProductStockService::mustNotOversell()} and
 * {@see \App\Http\Controllers\PaymentController::assertStockAvailable()}, both through
 * {@see BackorderPolicy::permitsOversell()}) read neither the list nor the document these doors write:
 * the store default applies only to products created from here on, and a promised date is INFORMATION
 * about an already-permitted sale. Changing a live product's `stock_order_status` in bulk would be the
 * stock-rule change `CLAUDE.md` §2 reserves to the owner, and no door here does it.
 *
 * The list the read returns is the web screen's list: ONLY the products whose own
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
 * -------------------------------------------------------------------------------------------------
 * THE WRITE DOORS, ADDED FOR FULL PARITY — AND THEY CANNOT CHANGE A PRODUCT'S PERMISSION EITHER
 * -------------------------------------------------------------------------------------------------
 *
 * {@see storeDefault()} (`POST api/admin/backorder-policy/default`) and {@see promise()}
 * (`POST api/admin/backorder-policy/products/{product}/promise`) mirror the web twin's own
 * `Edit Products`-gated handlers ({@see \App\Http\Controllers\BackorderPolicyController::storeDefault()}
 * and `::promise()`). They invent NO rule and reuse the SAME authority
 * ({@see BackorderPromises::rememberDefault()} and `::rememberPromise()`), so what the owner rulings
 * guarantee of the web screen holds here BYTE FOR BYTE:
 *
 *   - **The default applies to products created from here on, NOT to existing rows.** No sweep over
 *     `products.stock_order_status` — that would be the live stock-rule change `CLAUDE.md` §2 reserves
 *     to the owner. A product's oversell permission is untouched by either write.
 *   - **A promised date is INFORMATION about an already-permitted sale, never a permission.** The two
 *     readers that decide whether a sale happens do not read the document these doors write.
 *   - **The product id is the ROUTE parameter, never a body key.** `Request::__get` reads `all()`
 *     before route parameters, so a posted `product` would authorise one row while the handler mutated
 *     another; `promise()` takes it as a method argument, and `rememberPromise()` re-checks the
 *     product's store (a foreign id is refused AS foreign, an unknown one AS unknown) before storing.
 *
 * The write gate is the web twin's own **`Edit Products`** (seeded; the tenant owner's admin role
 * holds it), with the SAME safe operator-first limb the read door takes — `AdminApiStore::forPrincipal`
 * never returns store 1 by a literal, so the hazard that keeps the web twin operator-less is absent.
 * A success answers the SAME `backorder_policy` envelope the read door does, read back through the one
 * authority, with `outcome: saved`, so the app adopts the authoritative state. NEVER a 401.
 *
 * @see \App\Http\Controllers\BackorderPolicyController::index()  the web twin this mirrors
 * @see \App\Services\Commerce\BackorderPromises                  the readers and writers both doors call
 */
class BackorderPolicyApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin's read screen requires. No new name is introduced. */
    public const PERMISSION = 'Manage Products';

    /** The permission the web twin's WRITE handlers require. Seeded; held by the tenant owner's role. */
    public const PERMISSION_WRITE = 'Edit Products';

    /** The web screen's page size, reused so the two surfaces page identically. */
    private const DEFAULT_PER_PAGE = 25;

    /** A caller who is not an authorised merchant/operator for this store. */
    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';

    /** An operator who has named no store, or a principal that resolves to none. */
    private const OUTCOME_NO_STORE = 'no_store';

    private const OUTCOME_SAVED = 'saved';
    private const OUTCOME_INVALID_CHOICE = 'invalid_choice';
    private const OUTCOME_INVALID_DATE = 'invalid_date';
    private const OUTCOME_DATE_IN_PAST = 'date_in_past';
    private const OUTCOME_DATE_TOO_FAR = 'date_too_far';
    private const OUTCOME_PRODUCT_NOT_IN_STORE = 'product_not_in_store';
    private const OUTCOME_UNKNOWN_PRODUCT = 'unknown_product';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view the backorder policy.';
    private const REFUSED_NOT_AUTHORISED_WRITE = 'You do not have permission to change the backorder policy.';
    private const REFUSED_NO_STORE = 'Choose a store first.';
    private const REFUSED_INVALID_CHOICE = 'Choose one of the backorder options.';
    private const REFUSED_INVALID_DATE = 'Give a date as a real calendar day.';
    private const REFUSED_DATE_IN_PAST = 'Choose a date that has not already passed.';
    private const REFUSED_DATE_TOO_FAR = 'That date is too far ahead to promise a shopper.';
    private const REFUSED_PRODUCT_NOT_IN_STORE = 'That product is not in your store.';
    private const REFUSED_UNKNOWN_PRODUCT = 'That product no longer exists.';
    private const SAVED_DEFAULT = 'Saved. New products will start with this choice; the products you already have are unchanged.';
    private const SAVED_DATE = 'Date saved.';
    private const SAVED_DATE_CLEARED = 'Date removed.';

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
        [$refusal, $principal, $storeId] = $this->resolve($request, self::PERMISSION, self::REFUSED_NOT_AUTHORISED);

        if ($refusal !== null) {
            return $refusal;
        }

        return $this->success($this->policyPayload($request, $storeId), 'backorder_policy');
    }

    /**
     * `POST api/admin/backorder-policy/default` — the store's default backorder choice for products
     * created from here on. It does NOT touch an existing product's `stock_order_status`.
     *
     *     choice     required; one of {@see BackorderPolicy::CHOICES}.
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     */
    public function storeDefault(Request $request): JsonResponse
    {
        [$refusal, $principal, $storeId] =
            $this->resolve($request, self::PERMISSION_WRITE, self::REFUSED_NOT_AUTHORISED_WRITE);

        if ($refusal !== null) {
            return $refusal;
        }

        // The web twin's own writer. Returns '' on success, else a reason (an invalid choice is the
        // only one a well-formed store id can produce here).
        $outcome = BackorderPromises::rememberDefault($storeId, $request->input('choice'), (int) $principal->id);

        if ($outcome !== '') {
            return $this->refuse($request, $principal, self::OUTCOME_INVALID_CHOICE, self::REFUSED_INVALID_CHOICE);
        }

        return $this->saved($request, $storeId, self::SAVED_DEFAULT);
    }

    /**
     * `POST api/admin/backorder-policy/products/{product}/promise` — promise a date for one product,
     * or clear it with an empty date. `$productId` is the ROUTE parameter, never a body key.
     *
     *     available_from   the promised date (`Y-m-d`); absent/empty clears the promise.
     *     store_id         optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     */
    public function promise(Request $request, string $productId): JsonResponse
    {
        [$refusal, $principal, $storeId] =
            $this->resolve($request, self::PERMISSION_WRITE, self::REFUSED_NOT_AUTHORISED_WRITE);

        if ($refusal !== null) {
            return $refusal;
        }

        $date = $request->input('available_from');
        $cleared = $date === null || $date === '';

        // The web twin's own writer, which re-checks the product's store (a foreign id refused AS
        // foreign, an unknown one AS unknown) before storing. Returns '' on success, else a reason.
        $outcome = BackorderPromises::rememberPromise($storeId, $productId, $date, (int) $principal->id);

        if ($outcome !== '') {
            [$code, $phrase] = match ($outcome) {
                BackorderPromises::IN_THE_PAST => [self::OUTCOME_DATE_IN_PAST, self::REFUSED_DATE_IN_PAST],
                BackorderPromises::TOO_FAR_AHEAD => [self::OUTCOME_DATE_TOO_FAR, self::REFUSED_DATE_TOO_FAR],
                BackorderPromises::FOREIGN_PRODUCT => [self::OUTCOME_PRODUCT_NOT_IN_STORE, self::REFUSED_PRODUCT_NOT_IN_STORE],
                BackorderPromises::UNKNOWN_PRODUCT => [self::OUTCOME_UNKNOWN_PRODUCT, self::REFUSED_UNKNOWN_PRODUCT],
                default => [self::OUTCOME_INVALID_DATE, self::REFUSED_INVALID_DATE],
            };

            return $this->refuse($request, $principal, $code, $phrase);
        }

        return $this->saved($request, $storeId, $cleared ? self::SAVED_DATE_CLEARED : self::SAVED_DATE);
    }

    // =============================================================================================

    /**
     * The shared gate+store resolution for all three handlers. Mirrors the read door's own order:
     * a non-`User` principal is refused first, then the operator-first permission check, then the
     * store from the PRINCIPAL (never the request body). Returns `[refusal, null, null]` on any
     * refusal, else `[null, principal, storeId]`.
     *
     * @return array{0: ?JsonResponse, 1: ?User, 2: ?int}
     */
    private function resolve(Request $request, string $permission, string $notAuthorised): array
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return [$this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, $notAuthorised), null, null];
        }

        if (! UserPolicy::isOperator($principal) && ! $principal->isAbleTo($permission)) {
            return [$this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, $notAuthorised), null, null];
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return [$this->refuse($request, $principal, self::OUTCOME_NO_STORE, self::REFUSED_NO_STORE), null, null];
        }

        return [null, $principal, $storeId];
    }

    /**
     * The `backorder_policy` envelope both the read door and a successful write answer: the store
     * default, the choice vocabulary, and the page of backorder-permitting products with their
     * promised dates. Read back through the one authority, so a write's response carries the state the
     * gate will enforce rather than the posted value.
     *
     * @return array<string, mixed>
     */
    private function policyPayload(Request $request, int $storeId): array
    {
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

        return [
            'store_default' => BackorderPromises::defaultChoiceFor($storeId),
            'choices' => BackorderPolicy::CHOICES,
            'products' => $products,
            'page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ];
    }

    /** A confirmed write: the refreshed read envelope with `outcome: saved` and the merchant's sentence. */
    private function saved(Request $request, int $storeId, string $phrase): JsonResponse
    {
        $payload = $this->policyPayload($request, $storeId);
        $payload['outcome'] = self::OUTCOME_SAVED;
        $payload['message'] = StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, auth('web')->user()));

        return $this->success($payload, 'backorder_policy');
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
