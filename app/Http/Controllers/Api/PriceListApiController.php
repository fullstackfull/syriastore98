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

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view price lists.';
    private const REFUSED_NO_STORE = 'Choose a store first.';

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
        $principal = auth('web')->user();

        /* A non-`User` principal (a shopper's or driver's token through `custom.auth`) learns
           nothing: refused before any store or row is resolved. */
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

        $perPage = AdminApiStore::integer($request->query('per_page')) ?? self::DEFAULT_PER_PAGE;
        $perPage = max(1, min(100, $perPage));
        $page = max(1, AdminApiStore::integer($request->query('page')) ?? 1);

        /* The web screen's own reader, verbatim: a single-table, store-scoped SELECT, newest first.
           `price_lists` is in no `scoped_models` list, so that `store_id` predicate (inside
           `forStore()`) is the whole tenancy control. */
        $all = PriceListDirectory::forStore($storeId);
        $total = $all->count();
        $lastPage = (int) max(1, (int) ceil($total / $perPage));
        $window = $all->slice(($page - 1) * $perPage, $perPage)->values();

        /* Product, segment and market NAMES, resolved through the store's OWN catalogue so a row
           naming a foreign id (from a restored dump) renders blank rather than leaking another
           tenant's name — the same resolution the web `index()` performs. */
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
                /* null segment = every customer; a named segment resolves through the store's own
                   segments so a foreign id renders blank, never another tenant's segment name. */
                'segment_name' => $segmentId === null ? null : (string) ($segmentNames[$segmentId] ?? ''),
                'market_id' => $marketId,
                /* null market = every market, which is what every row written before the market
                   axis is (the `PRICE-002` default). */
                'market_name' => $marketId === null ? null : (string) ($marketNames[$marketId] ?? ''),
                'unit_price' => $this->price($row->unit_price),
                'is_active' => (bool) $row->is_active,
                'priority' => (int) $row->priority,
            ];
        }

        return $this->success([
            'rows' => $rows,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
        ], 'price_lists');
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
