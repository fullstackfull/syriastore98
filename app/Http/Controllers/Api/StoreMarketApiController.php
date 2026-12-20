<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Commerce\MarketDirectory;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `PRICE-002(c)` — THE STORE'S MARKETS ON A PHONE, READ-ONLY.
 * =================================================================================================
 *
 * A market is a region a store sells into and names for itself ("Gulf", "الشام") — `PRICE-002`'s
 * fourth axis, the one a `price_lists` row targets with its `market_id`. The merchant web panel has
 * had the markets screen since `PRICE-002` ({@see \App\Http\Controllers\StoreMarketController::index()}):
 * the store's markets, which one is the default a shopper is priced in before choosing, and how many
 * price rows each one carries. The admin API had NO door and the admin app NO screen, so a merchant
 * away from a desk could not SEE the regions their price lists target. This is that door, and it
 * reuses the web screen's own reader entirely — {@see MarketDirectory::forStore()} for the rows and
 * the same single-table price-row count the web `index()` performs — inventing no business rule and
 * writing nothing.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, AND IT CANNOT CREATE, RENAME, (DE)ACTIVATE OR DELETE A MARKET
 * -------------------------------------------------------------------------------------------------
 *
 * This is the READ half of the markets axis. {@see MarketDirectory::create()}, `update()`,
 * `makeDefault()` and `delete()` are not referenced here; nothing here moves a store's default or
 * returns a price row to the store-wide rate. No money travels on this door at all — a market is a
 * name, a handle and two flags, and the only number is the COUNT of price rows that point at it
 * (itself not a figure a shopper is charged).
 *
 * It takes **no `market_id` from the request** — the caller cannot name a market; the door lists the
 * principal's whole set. The only inputs are the page window and `store_id`, and `store_id` selects
 * only among the PRINCIPAL's own stores ({@see AdminApiStore::forPrincipal()}).
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION, MIRRORING THE WEB TWIN'S THREE LIMBS EXACTLY
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **OPERATOR FIRST.** `permissions_as_gates => false`, so `isAbleTo()` ALONE refuses the
 *      platform operator; {@see UserPolicy::isOperator()} decides them by the `users.type` string.
 *      The store is {@see AdminApiStore::forPrincipal()}, which refuses an operator who has NAMED no
 *      store (→ `no_store`), never store 1 by a literal.
 *   2. **THEN THE TENANT OWNER.** `creatorId() === id` admits a type-`admin` merchant for their own
 *      store — the same limb the web twin keeps, reproduced so the two surfaces admit the same
 *      callers. Tenant isolation does not rest on it: `forPrincipal()` still resolves only the
 *      caller's own store.
 *   3. **THEN `Manage Product`** — the web twin's permission (a seeded name is not required for the
 *      owner-reachable arrangement; the owner limb is what keeps it reachable, exactly as
 *      `StoreMarketController` records).
 *
 * **`custom.auth` IS NOT THE GATE.** A `Customer`'s and a `DeliveryBoy`'s token both PASS it while
 * `auth('web')` stays null, so a non-`User` principal is refused before any store or row is resolved.
 *
 * **NEVER A 401 ON ANY PATH** (the shipped app force-clears its session on one). Every refusal is
 * HTTP 200 + `status: 0` keyed on `data.outcome`, translated into the MERCHANT's language through
 * {@see StockHoldPayload::phraseFor()} with {@see AdminApiStore::locale()}.
 *
 * @see \App\Http\Controllers\StoreMarketController::index()  the web twin this mirrors
 * @see \App\Support\Commerce\MarketDirectory::forStore()     the reader both doors call
 */
class StoreMarketApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin requires. Singular 'Product'; no new row. */
    public const PERMISSION = 'Manage Product';

    private const DEFAULT_PER_PAGE = 25;

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const OUTCOME_NO_STORE = 'no_store';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view markets.';
    private const REFUSED_NO_STORE = 'Choose a store first.';

    /**
     * `GET api/admin/store-markets` — the store's markets, the default first and then by name.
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

        /* The web screen's own reader, verbatim: the store's markets, default first then by name,
           every statement naming `store_id`. `store_markets` is in no `scoped_models` list, so that
           predicate (inside `forStore()`) is the whole tenancy control. */
        $all = MarketDirectory::forStore($storeId);
        $total = $all->count();
        $lastPage = (int) max(1, (int) ceil($total / $perPage));
        $window = $all->slice(($page - 1) * $perPage, $perPage)->values();

        $priceCounts = $this->priceCounts($storeId);

        $markets = [];

        foreach ($window as $row) {
            $marketId = (int) $row->id;

            $markets[] = [
                'id' => $marketId,
                'name' => (string) $row->name,
                'code' => (string) $row->code,
                'is_default' => (bool) $row->is_default,
                'is_active' => (bool) $row->is_active,
                /* How many of the store's price rows target this market — a visibility figure (so a
                   merchant sees a market is not an empty label), NOT a price a shopper is charged. */
                'price_count' => (int) ($priceCounts[$marketId] ?? 0),
            ];
        }

        return $this->success([
            'markets' => $markets,
            'default_market_id' => MarketDirectory::defaultFor($storeId),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
        ], 'store_markets');
    }

    /**
     * How many price-list rows of THIS store target each market, counted in PHP over one plucked,
     * `store_id`-scoped column — the web twin's own approach, and for its stated reason: a grouped
     * `selectRaw('COUNT(*)')` would add a raw-SQL site to this repository's census for a count a
     * merchant screen can do in memory. The set is a single store's own price rows.
     *
     * @return array<int, int>
     */
    private function priceCounts(int $storeId): array
    {
        $counts = [];

        try {
            foreach (
                DB::table('price_lists')
                    ->where('store_id', $storeId)
                    ->whereNotNull('market_id')
                    ->pluck('market_id') as $marketId
            ) {
                $marketId = (int) $marketId;
                $counts[$marketId] = ($counts[$marketId] ?? 0) + 1;
            }
        } catch (\Throwable) {
            // No table or no column yet: every market simply shows no prices, which is true.
            $counts = [];
        }

        return $counts;
    }

    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
