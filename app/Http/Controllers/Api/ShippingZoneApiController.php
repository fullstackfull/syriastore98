<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `SHIP-ZONES(a)` — THE STORE'S SHIPPING ZONES ON A PHONE, READ-ONLY.
 * =================================================================================================
 *
 * A shipping zone is a region a store ships to ("الشام", "Gulf") and the set of shipping methods it
 * offers there. The merchant web panel has had the zones screen since the platform shipped
 * ({@see \App\Http\Controllers\ShippingZoneController::index()}): the store's zones, the country/state
 * each covers, and the names of the methods attached. The admin API had NO door and the admin app NO
 * screen, so a merchant away from a desk could not SEE which regions their store ships to or which
 * methods each region offers. This is that door, and it reuses the web screen's own reader approach
 * — the store's `shipping_zones` rows and the method names resolved from `shipping_methods` — inventing
 * no business rule and writing nothing.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, AND NO MONEY TRAVELS ON IT
 * -------------------------------------------------------------------------------------------------
 *
 * This is the READ half of the zones surface. It cannot create, rename or delete a zone, and it
 * cannot add, remove or re-price a method. **No charge is published at all** — `shipping_methods.cost`
 * and `product_cost` are never read here; a zone is a NAME, a REGION and a list of method NAMES, and
 * the only number is the COUNT of methods attached (itself not a figure a shopper is charged). The
 * per-method charges are a separate surface (`ShippingMethodController`), deliberately not mirrored
 * here, so a change to what a shopper pays cannot ride in on this door.
 *
 * It takes **no `zone_id` and no `method_id` from the request** — the caller cannot name a zone or a
 * method; the door lists the principal's whole set. The only inputs are the page window and
 * `store_id`, and `store_id` selects only among the PRINCIPAL's own stores
 * ({@see AdminApiStore::forPrincipal()}).
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY: `ShippingZone` AND `ShippingMethod` ARE BOTH ABSENT FROM `scoped_models`
 * -------------------------------------------------------------------------------------------------
 *
 * `StoreScope` adds no predicate to either (the class docblock on `ShippingZoneController` records
 * the account-takeover this produced when a `find($id)` took its id from the route). So the explicit
 * `where('store_id', $storeId)` on the zone read is the WHOLE tenancy control. The method names are
 * resolved by `zone_id IN (this store's zone ids)` — confined through the zones, which are already
 * confined to the store — so a method whose own `store_id` is NULL (the column is nullable and only
 * the product form fills it) cannot leak another tenant's method name and cannot hide the store's own
 * legacy method either. A method id in a zone's CSV that resolves to no such row is simply dropped,
 * never shown as another store's name.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION, MIRRORING THE WEB TWIN'S LIMBS
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **OPERATOR FIRST.** `permissions_as_gates => false`, so `isAbleTo()` ALONE refuses the
 *      platform operator; {@see UserPolicy::isOperator()} decides them by the `users.type` string.
 *      The store is {@see AdminApiStore::forPrincipal()}, which refuses an operator who has NAMED no
 *      store (→ `no_store`), never store 1 by a literal.
 *   2. **THEN THE TENANT OWNER.** `creatorId() === id` admits a type-`admin` merchant for their own
 *      store. Tenant isolation does not rest on it: `forPrincipal()` still resolves only the caller's
 *      own store.
 *   3. **THEN `Manage Shipping Zone`** — the web twin's permission, and a SEEDED one
 *      ({@see \App\Models\Utility}'s role seeders), so the tenant owner's admin role already holds it;
 *      unlike the singular `Manage Product`, this name is real for a merchant.
 *
 * **`custom.auth` IS NOT THE GATE.** A `Customer`'s and a `DeliveryBoy`'s token both PASS it while
 * `auth('web')` stays null, so a non-`User` principal is refused before any store or row is resolved.
 *
 * **NEVER A 401 ON ANY PATH** (the shipped app force-clears its session on one). Every refusal is
 * HTTP 200 + `status: 0` keyed on `data.outcome`, translated into the MERCHANT's language through
 * {@see StockHoldPayload::phraseFor()} with {@see AdminApiStore::locale()}.
 *
 * @see \App\Http\Controllers\ShippingZoneController::index()  the web twin this mirrors
 */
class ShippingZoneApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin requires. Seeded, and held by the tenant owner's admin role. */
    public const PERMISSION = 'Manage Shipping Zone';

    private const DEFAULT_PER_PAGE = 25;

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const OUTCOME_NO_STORE = 'no_store';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view shipping zones.';
    private const REFUSED_NO_STORE = 'Choose a store first.';

    /**
     * `GET api/admin/shipping-zones` — the store's shipping zones, oldest first (the web order).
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

        /* The store's own zones. `shipping_zones` is in no `scoped_models` list, so this predicate is
           the whole tenancy control. Ordered by id — the web screen's own order. */
        $base = DB::table('shipping_zones')->where('store_id', $storeId)->orderBy('id');

        $total = (int) $base->count();
        $lastPage = (int) max(1, (int) ceil($total / $perPage));

        $window = $base->forPage($page, $perPage)
            ->get(['id', 'zone_name', 'country_id', 'state_id', 'shipping_method']);

        $zoneIds = $window->pluck('id')->map(fn ($id) => (int) $id)->all();

        $methodNames = $this->methodNames($storeId, $zoneIds);
        $countryNames = $this->countryNames($window->pluck('country_id')->all());
        $stateNames = $this->stateNames($window->pluck('state_id')->all());

        $zones = [];

        foreach ($window as $row) {
            $countryId = $row->country_id !== null ? (int) $row->country_id : null;
            $stateId = $row->state_id !== null ? (int) $row->state_id : null;

            $methodIds = $this->parseMethodIds($row->shipping_method);
            $names = [];
            foreach ($methodIds as $methodId) {
                if (isset($methodNames[$methodId])) {
                    $names[] = $methodNames[$methodId];
                }
            }

            $zones[] = [
                'id' => (int) $row->id,
                'zone_name' => (string) $row->zone_name,
                'country_id' => $countryId,
                'country_name' => $countryId !== null ? ($countryNames[$countryId] ?? null) : null,
                'state_id' => $stateId,
                'state_name' => $stateId !== null ? ($stateNames[$stateId] ?? null) : null,
                'method_names' => $names,
                /* How many methods this zone offers — a visibility figure, NOT a charge. */
                'method_count' => count($names),
            ];
        }

        return $this->success([
            'zones' => $zones,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
        ], 'shipping_zones');
    }

    /**
     * The method ids a zone's `shipping_method` CSV column names, as ints, in order and de-duplicated.
     *
     * @return array<int, int>
     */
    private function parseMethodIds(?string $csv): array
    {
        if ($csv === null || trim($csv) === '') {
            return [];
        }

        $ids = [];
        foreach (explode(',', $csv) as $part) {
            $id = AdminApiStore::integer(trim($part));
            if ($id !== null && $id > 0 && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * method id → `method_name`, for every method attached to one of THIS store's zones in the
     * window. Confined by `zone_id IN (store's zone ids)` rather than by `shipping_methods.store_id`,
     * which is nullable: that keeps it tenant-safe (the zone ids are the store's own) without dropping
     * a legacy method whose own store id was never filled. **No charge column is read.**
     *
     * @param  array<int, int>  $zoneIds
     * @return array<int, string>
     */
    private function methodNames(int $storeId, array $zoneIds): array
    {
        if ($zoneIds === []) {
            return [];
        }

        $names = [];

        try {
            foreach (
                DB::table('shipping_methods')
                    ->whereIn('zone_id', $zoneIds)
                    ->get(['id', 'method_name']) as $method
            ) {
                $names[(int) $method->id] = (string) $method->method_name;
            }
        } catch (\Throwable) {
            $names = [];
        }

        return $names;
    }

    /**
     * country id → name, over the window's country ids. One plucked read rather than a relation per
     * row; `countries` is a platform reference table, not tenant data.
     *
     * @param  array<int, mixed>  $ids
     * @return array<int, string>
     */
    private function countryNames(array $ids): array
    {
        return $this->referenceNames('countries', $ids);
    }

    /**
     * state id → name, over the window's state ids.
     *
     * @param  array<int, mixed>  $ids
     * @return array<int, string>
     */
    private function stateNames(array $ids): array
    {
        return $this->referenceNames('states', $ids);
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return array<int, string>
     */
    private function referenceNames(string $table, array $ids): array
    {
        $clean = [];
        foreach ($ids as $id) {
            if ($id !== null) {
                $clean[] = (int) $id;
            }
        }

        if ($clean === []) {
            return [];
        }

        $names = [];

        try {
            foreach (
                DB::table($table)->whereIn('id', array_unique($clean))->get(['id', 'name']) as $row
            ) {
                $names[(int) $row->id] = (string) $row->name;
            }
        } catch (\Throwable) {
            $names = [];
        }

        return $names;
    }

    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
