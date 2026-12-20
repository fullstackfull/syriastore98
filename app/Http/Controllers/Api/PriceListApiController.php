<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerSegment;
use App\Models\Product;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Commerce\MarketDirectory;
use App\Support\Commerce\PriceListDirectory;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `PRICE-002` — THE STORE'S CONFIGURED PRICE LISTS ON A PHONE, READ-ONLY.
 * =================================================================================================
 *
 * The merchant web panel has had the price-list screen since `PRICE-002`
 * ({@see \App\Http\Controllers\PriceListController::index()}) — a store's per-product base prices,
 * each optionally targeted at a customer segment ({@see \App\Models\CustomerSegment}) and a market
 * ({@see \App\Support\Commerce\MarketDirectory}), with a priority and an active flag. The admin API
 * had NO door and the admin app NO screen, so a merchant away from a desk could not SEE the price
 * lists their shoppers are charged against. This is that door, and it reuses the web screen's own
 * readers entirely — {@see PriceListDirectory::forStore()} for the rows, and the same store-scoped
 * name resolvers the web `index()` uses — inventing no business rule and writing nothing.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, AND IT CANNOT CHANGE A SINGLE PRICE
 * -------------------------------------------------------------------------------------------------
 *
 * This is the READ half of `PRICE-002`. It does not create, edit, re-price, activate or delete a
 * row; the directory's write methods ({@see PriceListDirectory::create()}, `update()`, `delete()`)
 * are not referenced here. The pricing engine's own reader ({@see \App\Support\Commerce\PriceListReader})
 * — the thing that decides what a shopper is charged — does not read this door. A `unit_price`
 * legitimately TRAVELS on the payload (a merchant looking at their price list must see the price),
 * exactly as the price-explanation door shows the money it explains; but nothing here can move one.
 *
 * It takes **no `market_id` and no segment id from the request** — the caller cannot steer which
 * rows come back by naming a market or a segment, which is the property `PRICE-002`'s traceability
 * row protects on the storefront pricing path. The only inputs are the page window and `store_id`,
 * and `store_id` selects only among the PRINCIPAL's own stores ({@see AdminApiStore::forPrincipal()}).
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION, MIRRORING THE WEB TWIN'S THREE LIMBS EXACTLY
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **OPERATOR FIRST.** `permissions_as_gates => false`, so `isAbleTo()` ALONE refuses the
 *      platform operator; {@see UserPolicy::isOperator()} decides them by the `users.type` string.
 *      Unlike the web twin's `getCurrentStore()` there is no literal-store-1 hazard here: the store
 *      is {@see AdminApiStore::forPrincipal()}, which refuses an operator who has NAMED no store.
 *   2. **THEN THE TENANT OWNER.** `creatorId() === id` admits a type-`admin` merchant for their own
 *      store — the web twin keeps this limb so a merchant created before the `Manage Product`
 *      permission name existed is not locked out of their OWN pricing, and this door reproduces it
 *      so the two surfaces admit exactly the same callers. Tenant isolation does not rest on this
 *      limb: `forPrincipal()` still resolves only the caller's own store.
 *   3. **THEN `Manage Product`** (the web twin's permission; a seeded name, singular, not the
 *      product module's plural `Manage Products`). This is the limb a delegated staff member passes.
 *
 * **`custom.auth` IS NOT THE GATE.** A `Customer`'s and a `DeliveryBoy`'s token both PASS it while
 * `auth('web')` stays null, so a non-`User` principal is refused before any store or row is resolved,
 * and all three kinds are driven by {@see \Tests\Feature\Commerce\PriceListApiDoorTest}.
 *
 * **NEVER A 401 ON ANY PATH** (the shipped app force-clears its session on one). Every refusal is
 * HTTP 200 + `status: 0` keyed on `data.outcome`, translated into the MERCHANT's language through
 * {@see StockHoldPayload::phraseFor()} with {@see AdminApiStore::locale()}.
 *
 * @see \App\Http\Controllers\PriceListController::index()  the web twin this mirrors
 * @see \App\Support\Commerce\PriceListDirectory::forStore()  the reader both doors call
 */
class PriceListApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin requires. Singular 'Product', a seeded name; no new row. */
    public const PERMISSION = 'Manage Product';

    /** A page size for the admin app; the web screen lists all rows, this door bounds the payload. */
    private const DEFAULT_PER_PAGE = 25;

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const OUTCOME_NO_STORE = 'no_store';
    private const OUTCOME_PRODUCT_REQUIRED = 'product_required';
    private const OUTCOME_PRODUCT_FOREIGN = 'product_not_in_store';
    private const OUTCOME_PRICE_INVALID = 'price_invalid';
    private const OUTCOME_SEGMENT_FOREIGN = 'segment_not_in_store';
    private const OUTCOME_MARKET_FOREIGN = 'market_not_in_store';
    private const OUTCOME_NOT_FOUND = 'not_found';
    private const OUTCOME_SAVE_FAILED = 'save_failed';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view price lists.';
    private const REFUSED_NOT_AUTHORISED_WRITE = 'You do not have permission to manage price lists.';
    private const REFUSED_NO_STORE = 'Choose a store first.';
    private const REFUSED_PRODUCT_REQUIRED = 'Choose a product for this price.';
    private const REFUSED_PRODUCT_FOREIGN = 'That product is not in this store.';
    private const REFUSED_PRICE_INVALID = 'Enter a unit price greater than zero.';
    private const REFUSED_SEGMENT_FOREIGN = 'That customer group is not in this store.';
    private const REFUSED_MARKET_FOREIGN = 'That market is not in this store.';
    private const REFUSED_NOT_FOUND = 'That price list was not found in this store.';
    private const REFUSED_SAVE_FAILED = 'That price list could not be saved.';

    /**
     * `GET api/admin/price-lists` — the store's configured price-list rows, newest first.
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
        $resolved = $this->authorise($request, self::REFUSED_NOT_AUTHORISED);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        /* The same list envelope the write doors return, so the read and every write show the
           merchant one shape. `price_lists` is in no `scoped_models` list, so the store-scoped
           `forStore()` predicate inside `listPayload()` is the whole tenancy control. */
        return $this->success($this->listPayload($resolved, $request), 'price_lists');
    }

    /**
     * `POST api/admin/price-lists` — create a per-product price row, the WRITE twin of
     * {@see \App\Http\Controllers\PriceListController::store()}.
     *
     *     product_id         required; must be one of THIS store's products.
     *     unit_price         required; numeric, > 0. Rounded to 2 dp before storing (see below).
     *     customer_group_id  optional; a segment of this store, or omitted/empty for every customer.
     *     market_id          optional; a market of this store, or omitted/empty for every market.
     *     priority           optional; integer, defaults 0.
     *     is_active          optional; boolean, defaults true.
     *     store_id           optional; selects among the PRINCIPAL's own stores only.
     *     lang               optional; the language the confirmation/refusal comes back in.
     *
     * Reuses {@see PriceListDirectory::create()} whole — the same store-scoped writer the web twin
     * calls — inventing no pricing rule. The three ownership checks are the web twin's own, so a
     * caller cannot attach a foreign product, segment or market to their own store's price list.
     */
    public function store(Request $request): JsonResponse
    {
        $resolved = $this->authorise($request, self::REFUSED_NOT_AUTHORISED_WRITE);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $storeId = $resolved;

        $productId = AdminApiStore::integer($request->input('product_id'));

        if ($productId === null || $productId < 1) {
            return $this->refuse($request, auth('web')->user(), self::OUTCOME_PRODUCT_REQUIRED, self::REFUSED_PRODUCT_REQUIRED);
        }

        $price = $this->validPrice($request->input('unit_price'));

        if ($price === null) {
            return $this->refuse($request, auth('web')->user(), self::OUTCOME_PRICE_INVALID, self::REFUSED_PRICE_INVALID);
        }

        if (! $this->ownsProduct($storeId, $productId)) {
            return $this->refuse($request, auth('web')->user(), self::OUTCOME_PRODUCT_FOREIGN, self::REFUSED_PRODUCT_FOREIGN);
        }

        $groupId = $this->optionalId($request->input('customer_group_id'));

        if ($groupId !== null && ! $this->ownsSegment($storeId, $groupId)) {
            return $this->refuse($request, auth('web')->user(), self::OUTCOME_SEGMENT_FOREIGN, self::REFUSED_SEGMENT_FOREIGN);
        }

        $marketId = $this->optionalId($request->input('market_id'));

        if ($marketId !== null && ! MarketDirectory::belongsTo($storeId, $marketId)) {
            return $this->refuse($request, auth('web')->user(), self::OUTCOME_MARKET_FOREIGN, self::REFUSED_MARKET_FOREIGN);
        }

        /* ROUND TO 2 dp BEFORE STORING, exactly as the web twin: the column is decimal(14,4) but money
           is 2-dp here, and a sub-cent unit price can flip `PriceExplanation` to `reconciled => false`.
           The validator above only checked numeric/> 0. */
        $id = PriceListDirectory::create(
            $storeId,
            $productId,
            $groupId,
            round($price, 2),
            $this->intInput($request->input('priority'), 0),
            $this->boolInput($request->input('is_active'), true),
            $marketId,
        );

        if ($id <= 0) {
            return $this->refuse($request, auth('web')->user(), self::OUTCOME_SAVE_FAILED, self::REFUSED_SAVE_FAILED);
        }

        return $this->success($this->listPayload($storeId, $request), 'price_list_saved');
    }

    /**
     * `POST api/admin/price-lists/{priceList}` — re-price / re-target an existing row, the WRITE twin
     * of {@see \App\Http\Controllers\PriceListController::update()}. The row id is taken from the
     * ROUTE, never the body, and {@see PriceListDirectory::update()}'s own `where('store_id', ...)`
     * means a foreign or missing id updates NOTHING and returns false — reported as "not found", never
     * success, so the door cannot confirm a write it did not make.
     *
     * THE `market_id` KEY IS READ WITH `has()`, NOT `isset()`, and this is a money write. An absent
     * key leaves the row's market alone; a PRESENT key (even empty = "every market") clears it. The
     * `false` sentinel {@see PriceListDirectory::update()} carries is exactly that distinction, and
     * the web twin's own comment records the regional-price-charged-store-wide defect that conflating
     * the two caused. The admin app always sends the field when editing, so the merchant's "every
     * market" choice clears it and an untouched field is impossible from the shipped client; the
     * `has()` reading is what keeps a hand-built request honest.
     */
    public function update(Request $request, $priceList): JsonResponse
    {
        $resolved = $this->authorise($request, self::REFUSED_NOT_AUTHORISED_WRITE);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $storeId = $resolved;

        $id = $this->strictInt($priceList);

        if ($id === null) {
            return $this->refuse($request, auth('web')->user(), self::OUTCOME_NOT_FOUND, self::REFUSED_NOT_FOUND);
        }

        $price = $this->validPrice($request->input('unit_price'));

        if ($price === null) {
            return $this->refuse($request, auth('web')->user(), self::OUTCOME_PRICE_INVALID, self::REFUSED_PRICE_INVALID);
        }

        $marketId = $this->optionalId($request->input('market_id'));

        if ($marketId !== null && ! MarketDirectory::belongsTo($storeId, $marketId)) {
            return $this->refuse($request, auth('web')->user(), self::OUTCOME_MARKET_FOREIGN, self::REFUSED_MARKET_FOREIGN);
        }

        $mentionsMarket = $request->has('market_id');

        $ok = PriceListDirectory::update(
            $storeId,
            $id,
            round($price, 2),
            $this->intInput($request->input('priority'), 0),
            $this->boolInput($request->input('is_active'), true),
            $mentionsMarket ? $marketId : false,
        );

        if (! $ok) {
            return $this->refuse($request, auth('web')->user(), self::OUTCOME_NOT_FOUND, self::REFUSED_NOT_FOUND);
        }

        return $this->success($this->listPayload($storeId, $request), 'price_list_updated');
    }

    /**
     * `DELETE api/admin/price-lists/{priceList}` — remove a row, the WRITE twin of
     * {@see \App\Http\Controllers\PriceListController::destroy()}. The id is from the ROUTE, and the
     * directory's `where('store_id', ...)` is the whole tenancy control: a foreign or missing id
     * deletes NOTHING and returns false, reported as "not found" rather than success.
     */
    public function destroy(Request $request, $priceList): JsonResponse
    {
        $resolved = $this->authorise($request, self::REFUSED_NOT_AUTHORISED_WRITE);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $storeId = $resolved;

        $id = $this->strictInt($priceList);

        if ($id === null) {
            return $this->refuse($request, auth('web')->user(), self::OUTCOME_NOT_FOUND, self::REFUSED_NOT_FOUND);
        }

        $ok = PriceListDirectory::delete($storeId, $id);

        if (! $ok) {
            return $this->refuse($request, auth('web')->user(), self::OUTCOME_NOT_FOUND, self::REFUSED_NOT_FOUND);
        }

        return $this->success($this->listPayload($storeId, $request), 'price_list_removed');
    }

    /**
     * The gate the read and write doors share, mirroring the web twin's three limbs exactly: operator
     * first ({@see UserPolicy::isOperator()}, because `isAbleTo()` alone refuses the operator), then
     * the type-`admin` tenant owner, then `Manage Product`. A non-`User` principal (a shopper's or
     * driver's token through `custom.auth`) is refused before any store or row resolves. Returns the
     * resolved store id, or a refusal `JsonResponse` — NEVER a 401. `$phrase` lets the read door say
     * "view" and the write doors say "manage" while running the identical check.
     */
    private function authorise(Request $request, string $phrase): int|JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, $phrase);
        }

        $isOperator = UserPolicy::isOperator($principal);
        $isTenantOwner = (int) $principal->creatorId() === (int) $principal->id;

        if (! $isOperator && ! $isTenantOwner && ! $principal->isAbleTo(self::PERMISSION)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, $phrase);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, self::REFUSED_NO_STORE);
        }

        return $storeId;
    }

    /**
     * The read door's list envelope, extracted so a write can return the store's price lists as they
     * now stand (first page) and the admin app shows the server's state after every write, never a
     * client-side guess. Identical to what {@see index()} returns.
     */
    private function listPayload(int $storeId, Request $request): array
    {
        $perPage = AdminApiStore::integer($request->query('per_page')) ?? self::DEFAULT_PER_PAGE;
        $perPage = max(1, min(100, $perPage));
        $page = max(1, AdminApiStore::integer($request->query('page')) ?? 1);

        $all = PriceListDirectory::forStore($storeId);
        $total = $all->count();
        $lastPage = (int) max(1, (int) ceil($total / $perPage));
        $window = $all->slice(($page - 1) * $perPage, $perPage)->values();

        $productIds = $window->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->all();
        $productNames = Product::where('store_id', $storeId)
            ->whereIn('id', $productIds ?: [0])
            ->pluck('name', 'id');

        $segmentNames = CustomerSegment::forStore($storeId)->get(['id', 'name'])->pluck('name', 'id');
        $marketNames = MarketDirectory::namesFor($storeId);

        $rows = [];

        foreach ($window as $row) {
            $productId = (int) $row->product_id;
            $segmentId = $row->customer_group_id === null ? null : (int) $row->customer_group_id;
            $marketId = $row->market_id === null ? null : (int) $row->market_id;

            $rows[] = [
                'id' => (int) $row->id,
                'product_id' => $productId,
                'product_name' => (string) ($productNames[$productId] ?? ''),
                'variant_id' => (int) $row->variant_id,
                'customer_group_id' => $segmentId,
                'segment_name' => $segmentId === null ? null : (string) ($segmentNames[$segmentId] ?? ''),
                'market_id' => $marketId,
                'market_name' => $marketId === null ? null : (string) ($marketNames[$marketId] ?? ''),
                'unit_price' => $this->price($row->unit_price),
                'is_active' => (bool) $row->is_active,
                'priority' => (int) $row->priority,
            ];
        }

        return [
            'rows' => $rows,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
        ];
    }

    /**
     * A positive integer from a ROUTE segment, or null for anything else (an array, a bool, a float,
     * a non-numeric string, or a value that is not a whole number). Copied from the warehouse write
     * door's `strictInt`: a price-list id is a positive key, so `0`, `-1` and `1.5` are "not found",
     * not a lookup.
     */
    private function strictInt($value): ?int
    {
        if (is_array($value) || is_bool($value) || $value === null) {
            return null;
        }

        $int = filter_var($value, FILTER_VALIDATE_INT);

        return ($int === false || $int < 1) ? null : $int;
    }

    /**
     * An optional owned-entity id (segment or market): a positive integer, or null when the field is
     * absent, empty or "every" (`0`/empty). A present-but-unparseable value also becomes null — the
     * ownership check that follows is the real guard, and the admin app sends clean ids. Mirrors the
     * web twin's `nullable|integer|min:1` collapse of "absent" and "every" onto null.
     */
    private function optionalId($value): ?int
    {
        if ($value === null || $value === '' || is_array($value)) {
            return null;
        }

        $int = filter_var($value, FILTER_VALIDATE_INT);

        return ($int === false || $int < 1) ? null : $int;
    }

    /**
     * A strictly-positive price from request input, rounded nowhere yet, or null for anything the web
     * twin's `required|numeric|gt:0` would reject (absent, non-numeric, zero or negative).
     */
    private function validPrice($value): ?float
    {
        if ($value === null || is_array($value) || is_bool($value) || ! is_numeric($value)) {
            return null;
        }

        $price = (float) $value;

        return $price > 0 ? $price : null;
    }

    /** An integer from request input with a default when absent/empty, mirroring the web twin's `(int) ($x ?? 0)`. */
    private function intInput($value, int $default): int
    {
        if ($value === null || $value === '' || is_array($value) || is_bool($value)) {
            return $default;
        }

        $int = filter_var($value, FILTER_VALIDATE_INT);

        return $int === false ? $default : $int;
    }

    /**
     * A boolean from request input with a default when absent, mirroring the web twin's
     * `(bool) ($x ?? true)`. Accepts the JSON and form shapes the app sends (`true`/`false`, `1`/`0`,
     * `"1"`/`"0"`, `"true"`/`"false"`); an unrecognised present value falls back to the default.
     */
    private function boolInput($value, bool $default): bool
    {
        if ($value === null) {
            return $default;
        }

        $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $bool === null ? $default : $bool;
    }

    /** Is `$productId` one of this store's products? `Product` is unscoped, so the predicate is explicit. */
    private function ownsProduct(int $storeId, int $productId): bool
    {
        return Product::where('store_id', $storeId)->where('id', $productId)->exists();
    }

    /** Is `$segmentId` one of this store's customer segments? */
    private function ownsSegment(int $storeId, int $segmentId): bool
    {
        return CustomerSegment::forStore($storeId)->where('id', $segmentId)->exists();
    }

    /**
     * The merchant-facing presentation of a stored `unit_price`, copied from the web screen's own
     * form value ({@see resources/views/price_lists/index.blade.php}): the four stored decimal places
     * with trailing zeros (and a trailing dot) trimmed, so `12.3450` reads `12.345` and `12.0000`
     * reads `12`. Copying the web's formatter rather than inventing a rounding keeps the two surfaces
     * showing a merchant the same number and introduces no financial semantic.
     */
    private function price($value): string
    {
        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
    }

    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
