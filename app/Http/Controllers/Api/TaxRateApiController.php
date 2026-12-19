<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Country;
use App\Models\Setting;
use App\Models\State;
use App\Models\Tax;
use App\Models\TaxMethod;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `TAX-RATES` — THE STORE'S TAX CLASSES AND THEIR RATES ON A PHONE, READ-ONLY.
 * =================================================================================================
 *
 * The merchant web panel has had the tax screens since the WorkDo base: `taxes.index`
 * ({@see \App\Http\Controllers\TaxController::index()}) lists the store's tax CLASSES (the
 * `taxes` table, which carries only a `name`), and `taxes.show`
 * ({@see \App\Http\Controllers\TaxController::show()}) opens one class and lists its METHODS — the
 * actual RATES, each with a priority, a shipping flag and a country/state/city jurisdiction
 * (the `tax_methods` table, rendered by {@see \App\DataTables\TaxMethodDataTable}). The admin API
 * exposed only the bare class NAMES ({@see \App\Http\Controllers\DashboardController::TaxList()},
 * `api/admin/taxlist`); nothing anywhere surfaced the RATES. So a merchant holding only the phone
 * could see that a "VAT" class exists and not what percentage it charges or where it applies.
 *
 * This door closes that gap. It lists the store's tax classes, each carrying its methods inline, so
 * the app renders in ONE read what the web needs two screens for. It writes nothing; the create,
 * edit and delete of a class or a method all stay on the web panel.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY — THE WHOLE CONTROL IS THE EXPLICIT `store_id` PREDICATE, STATED BECAUSE IT HAS TO BE
 * -------------------------------------------------------------------------------------------------
 *
 * `Tax` and `TaxMethod` register NO global scope and are absent from `config/tenancy.php`'s
 * `scoped_models`, so `StoreScope` adds no predicate for any principal — a bare `Tax::find($id)`
 * reaches every tenant's rows, which is the cross-tenant leak the `callerOwnsTax()` guard on the web
 * controller and the F263 docblock on {@see TaxMethod::tax_methods()} both record. This door never
 * relies on a scope: BOTH queries carry an explicit `->where('store_id', $storeId)` where `$storeId`
 * is resolved from the authenticated PRINCIPAL ({@see AdminApiStore::forPrincipal()}), never from
 * request input. The method query mirrors the web datatable's own ({@see TaxMethodDataTable::query()},
 * `where('tax_id', …)->where('store_id', getCurrentStore())`) — a strict store match, not the
 * null-tolerant one the pricing-path `tax_methods()` accessor uses, because this is a display of the
 * merchant's own configured rows and a null-store legacy row is neither theirs to edit nor shown on
 * `taxes.show`.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, AND NO CURRENCY TRAVELS
 * -------------------------------------------------------------------------------------------------
 *
 * A tax RATE is a percentage — a policy parameter, not a monetary amount — so no money travels on
 * this door: it surfaces no price, no order total and no computed tax figure, only the configured
 * rate itself. The one numeric on the raw envelope beyond the rates is `ApiResponser::success()`'s
 * own `max_price => 0`, pinned as a constant by the contract test. The door creates, edits and
 * deletes nothing; `TaxController`'s and `TaxMethodController`'s writers are not referenced here.
 *
 * -------------------------------------------------------------------------------------------------
 * AUTHORIZATION — THE WEB `index()` GATE, THREE LIMBS
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **OPERATOR FIRST.** `permissions_as_gates => false`, so `isAbleTo()` ALONE refuses the
 *      platform operator; {@see UserPolicy::isOperator()} decides them by the `users.type` string.
 *      There is no literal-store-1 hazard: the store is {@see AdminApiStore::forPrincipal()}, which
 *      refuses an operator who NAMED no store rather than defaulting to 1.
 *   2. **THEN THE TENANT OWNER.** `creatorId() === id` admits a type-`admin` merchant for their own
 *      store, so a merchant created before the `Manage Tax` permission name existed is not locked
 *      out of their OWN taxes. Tenant isolation does not rest on this limb: `forPrincipal()` still
 *      resolves only the caller's own store.
 *   3. **THEN `Manage Tax`** — the web `index()`'s own permission; a seeded name, no new row. This
 *      is the limb a delegated staff member passes.
 *
 * **`custom.auth` IS NOT THE GATE.** A `Customer`'s and a `DeliveryBoy`'s token both PASS it while
 * `auth('web')` stays null, so a non-`User` principal is refused before any store or row is resolved.
 *
 * **NEVER A 401 ON ANY PATH** (the shipped app force-clears its session on one). Every refusal is
 * HTTP 200 + `status: 0` keyed on `data.outcome`, translated into the MERCHANT's language through
 * {@see StockHoldPayload::phraseFor()} with {@see AdminApiStore::locale()}.
 *
 * @see \App\Http\Controllers\TaxController::index()  the web twin whose gate this mirrors
 * @see \App\DataTables\TaxMethodDataTable::query()   the method query this mirrors, store-scoped
 */
class TaxRateApiController extends Controller
{
    use ApiResponser;

    /** The permission the web `index()` requires. A seeded name; no new row. */
    public const PERMISSION = 'Manage Tax';

    /** A page size for the admin app; the web screen lists all classes, this door bounds the payload. */
    private const DEFAULT_PER_PAGE = 25;

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const OUTCOME_NO_STORE = 'no_store';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view tax rates.';
    private const REFUSED_NO_STORE = 'Choose a store first.';

    /**
     * `GET api/admin/tax-rates` — the store's tax classes, each with its rate methods, class name A→Z.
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

        /* The store's tax classes. Explicit `store_id`: `Tax` is in no `scoped_models` list, so this
           predicate is the whole tenancy control. Ordered by name for a stable page. */
        $classQuery = Tax::where('store_id', $storeId)->orderBy('name')->orderBy('id');
        $total = (clone $classQuery)->count();
        $lastPage = (int) max(1, (int) ceil($total / $perPage));
        $classes = $classQuery->forPage($page, $perPage)->get(['id', 'name']);

        /* Every method of this page's classes, in ONE store-scoped query (no N+1). `tax_id` AND the
           explicit `store_id` mirror `TaxMethodDataTable::query()` exactly — a strict store match, so
           a method row belonging to another tenant (or a null-store legacy row the web screen does
           not show) can never travel. */
        $classIds = $classes->pluck('id')->map(fn ($id) => (int) $id)->all();
        $methods = TaxMethod::where('store_id', $storeId)
            ->whereIn('tax_id', $classIds ?: [0])
            ->orderBy('priority')
            ->orderBy('id')
            ->get(['id', 'tax_id', 'name', 'tax_rate', 'country_id', 'state_id', 'city_id', 'priority', 'enable_shipping']);

        /* Jurisdiction NAMES resolved in bulk from the GLOBAL reference tables (countries/states/
           cities are platform data, not tenant data), so a method naming no jurisdiction reads
           `null` — "applies everywhere", the web datatable's `*`. */
        $countryNames = $this->namesFor(Country::class, $methods->pluck('country_id'));
        $stateNames = $this->namesFor(State::class, $methods->pluck('state_id'));
        $cityNames = $this->namesFor(City::class, $methods->pluck('city_id'));

        $methodsByClass = [];

        foreach ($methods as $method) {
            $taxId = (int) $method->tax_id;
            $countryId = $method->country_id === null ? null : (int) $method->country_id;
            $stateId = $method->state_id === null ? null : (int) $method->state_id;
            $cityId = $method->city_id === null ? null : (int) $method->city_id;

            $methodsByClass[$taxId][] = [
                'id' => (int) $method->id,
                'name' => (string) $method->name,
                'tax_rate' => $this->rate($method->tax_rate),
                'priority' => (int) $method->priority,
                /* `enable_shipping` is a nullable string ('1' when the rate also taxes shipping). */
                'shipping_taxed' => $this->truthy($method->enable_shipping),
                'country' => $countryId === null ? null : ($countryNames[$countryId] ?? null),
                'state' => $stateId === null ? null : ($stateNames[$stateId] ?? null),
                'city' => $cityId === null ? null : ($cityNames[$cityId] ?? null),
                /* THE RAW JURISDICTION IDS, null = everywhere. The NAMES above are for display; these
                   are what the edit WRITE door (TAX-RATES(b) UpdateTaxMethod) must round-trip, because
                   that handler writes `country_id = $request->country_id ?: null` — so an edit form
                   that re-saved without them would silently reset a regional rate to "everywhere", a
                   money-path data loss. No store_id is carried (these are global reference ids), and
                   no money travels (an id is not a currency amount). */
                'country_id' => $countryId,
                'state_id' => $stateId,
                'city_id' => $cityId,
            ];
        }

        $rows = [];

        foreach ($classes as $class) {
            $classId = (int) $class->id;
            $classMethods = $methodsByClass[$classId] ?? [];

            $rows[] = [
                'id' => $classId,
                'name' => (string) $class->name,
                'method_count' => count($classMethods),
                'methods' => $classMethods,
            ];
        }

        return $this->success([
            'tax_enabled' => $this->taxEnabled($storeId),
            'classes' => $rows,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
            'store_id' => $storeId,
            'locale' => AdminApiStore::locale($request, $principal),
        ], 'tax_rates');
    }

    /**
     * Whether tax is switched ON for this store, read the same way the web `index()` reads it
     * (`getAdminAllSetting()['taxes'] == 'on'`) but store-scoped directly. Informational only: the
     * door returns the configured classes either way, so the app can show a "tax is off" notice
     * without being denied the data — the opposite of the web screen, which redirects.
     */
    private function taxEnabled(int $storeId): bool
    {
        return Setting::where('store_id', $storeId)->where('name', 'taxes')->value('value') === 'on';
    }

    /**
     * The merchant-facing presentation of a stored `tax_rate` (a STRING column, e.g. "15" or "7.5"):
     * the stored value as a trimmed decimal string, trailing zeros and a trailing dot removed, so
     * "15.00" reads "15" and "7.50" reads "7.5". A percentage, not a currency amount.
     */
    private function rate($value): string
    {
        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
    }

    /** A nullable string flag ('1'/'0'/null) read as a bool. '0' and '' are false. */
    private function truthy($value): bool
    {
        return ! in_array((string) $value, ['', '0'], true);
    }

    /**
     * `id => name` for a global reference model, over the distinct non-null ids given. Reference
     * tables (countries/states/cities) carry no `store_id`; they are platform data.
     *
     * @param  class-string  $model
     */
    private function namesFor(string $model, $ids): array
    {
        $distinct = collect($ids)
            ->filter(fn ($id) => $id !== null && $id !== '')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($distinct === []) {
            return [];
        }

        return $model::whereIn('id', $distinct)
            ->pluck('name', 'id')
            ->map(fn ($name) => (string) $name)
            ->all();
    }

    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
