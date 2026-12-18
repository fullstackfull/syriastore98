<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\MerchantPermissions;
use App\Services\WarehouseInventory;
use App\Support\Tenancy\OperatorStoreSelection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * `P04-P4-02` / `INV-001` — THE MERCHANT'S DOOR ONTO THE WAREHOUSE DIMENSION.
 * =================================================================================================
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` recorded the gap this closes in one sentence:
 * *"`INV-001`'s capability is delivered at the service layer only — a merchant cannot create a
 * warehouse through the product. No route, API handler or Flutter contract surface is touched."*
 *
 * SO THIS CLASS IS A DOOR AND NOTHING ELSE. Every mutation is a call to
 * {@see \App\Services\WarehouseInventory}; there is no arithmetic here, no second inventory table,
 * no Eloquent model for either warehouse table and **not one write to `products.product_stock`**.
 * `ARCH-002` «عدم تكرار محركات المنتجات والمخزون والطلبات والتسعير.» / *no duplicate product,
 * inventory, order or pricing engines* and `EX-002` forbid a parallel engine, and the service's own
 * header explains why a stored default figure would be one. The reason that matters HERE is
 * narrower and sharper: `ProductStockService`'s conditional `UPDATE ... WHERE product_stock >= ?`
 * is the only oversell control on the platform and it names `product_stock`. A bookkeeping screen
 * that moved that column would be changing a stock business rule, which CLAUDE.md §2 reserves to
 * the owner.
 *
 * -------------------------------------------------------------------------------------------------
 * AUTHORIZATION: THREE PRINCIPALS, IN THE ORDER THIS CODEBASE GETS WRONG BY DEFAULT
 * -------------------------------------------------------------------------------------------------
 *
 * {@see permits()} is ONE method and every handler calls it through {@see resolveStore()}, because
 * seven copies of an ordering that is counter-intuitive is seven chances to get it wrong once.
 *
 *   1. THE PLATFORM OPERATOR FIRST. Laratrust has no super-admin bypass in this codebase: operator
 *      status is a string comparison on `users.type`, and `isAbleTo()` ALONE REFUSES the one
 *      principal who may see every store. `UserPolicy::isOperator()` is reused rather than
 *      re-derived — it `rtrim`s SPACE only, matching MySQL's PAD SPACE collation, and
 *      `OperatorCheckCensusTest` holds the line against new local copies of that comparison.
 *   2. THE TENANT OWNER. A merchant created before a permission name existed holds no Laratrust
 *      role at all, so a permission-only check would lock them out of their own stock locations.
 *      That exact lockout has happened in this repository, when six finance permission names were
 *      gated on while none of them was seeded.
 *   3. `Manage Products`, WHICH IS SEEDED, ASKED THROUGH `MerchantPermissions::allows()`. No new
 *      permission name is introduced, deliberately: a name absent from `Utility::addNewData()`
 *      cannot exist as a row, can be held by no role, and evaluates FALSE for everybody. It is the
 *      same name `/product` requires, which is the right comparison — this screen says where a
 *      product's units are, and the product screen says how many there are.
 *      `WarehouseScreenTest::test_the_seeded_permission_admits_a_staff_member` asserts the seeding
 *      as a PREMISE, because `grantPermission()` creates the row on demand and the case would
 *      otherwise be green for a name production refuses.
 *
 * `permissions_as_gates => false`, so `@can()` and `$user->can()` are ALWAYS false here. Nothing in
 * this class or its views uses them. `isAbleTo()` is not called directly either: it is
 * STORE-BLIND — `allPermissions()` unions every role the user holds with no store predicate at all
 * — and {@see permits()} says what that costs.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STORE IS NEVER A PARAMETER, AND THE WAREHOUSE'S OWNERSHIP IS ASKED OF THE SERVICE
 * -------------------------------------------------------------------------------------------------
 *
 * The store comes from `OperatorStoreSelection::reportStoreId()`, so an operator who has selected
 * nothing is refused rather than editing store 1's warehouses — `getCurrentStore()` ends in a
 * hard-coded literal 1 for a `super admin`, and store 1 belongs to an ordinary merchant
 * (GAP-223(b)). A `store_id` posted in the body is read by nothing here. CLAUDE.md names a tenant
 * predicate built from caller-supplied input as this repository's most productive defect class, and
 * `WarehouseScreenTest` posts the other tenant's id on every hostile case to prove it is ignored.
 *
 * NEITHER WAREHOUSE TABLE IS IN `config/tenancy.php`'s `scoped_models` — there is no model for them
 * at all — and `null_tenant => 'open'` means a global scope would add no predicate even if there
 * were. `WarehouseInventory::ownsWarehouse($storeId, $warehouseId)` is the write-side check and it
 * is asked before every read and every mutation of a NAMED warehouse. `Product` is the same shape
 * for a different reason: it DOES carry a `StoreScope` and is NOT in `scoped_models`, so the scope
 * short-circuits and `Product::find($id)` reaches every tenant's catalogue — the live cross-tenant
 * stock drain of S19. Every product query below writes `where('store_id', $storeId)` itself.
 *
 * -------------------------------------------------------------------------------------------------
 * A REFUSAL CARRIES ITS REASON
 * -------------------------------------------------------------------------------------------------
 *
 * `WarehouseInventory::allocate()` answers with one of six outcome constants rather than a boolean,
 * *so that a caller can print which rule fired*. {@see allocationRefusal()} is the one place that
 * turns each into a sentence a merchant can act on. CLAUDE.md §1: a 302 from a missing row and a
 * 302 from a gate are the same status and opposite facts, so each message is distinct and
 * `WarehouseScreenTest` keys its refusal assertions on the wording rather than on the status.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DIMENSION IS NOT INSTALLED IN PRODUCTION, AND THIS SCREEN SAYS SO RATHER THAN BREAKING
 * -------------------------------------------------------------------------------------------------
 *
 * The migration is development-and-test only until an owner runs it, so `WarehouseInventory::
 * available()` is false in production and every service entry point answers its empty value.
 * {@see index()} therefore renders with `$installed = false` and an explicit notice — a screen that
 * redirected would be a dead menu item with no explanation, and one that rendered an empty list
 * would be a confident lie about a store with no warehouses. The mutations refuse, naming that
 * reason too.
 */
class WarehouseController extends Controller
{
    /** Seeded by `Utility::addNewData()`. See the class docblock before changing this. */
    public const PERMISSION = 'Manage Products';

    /*
     * THE THREE REFUSALS, AS CONSTANTS, BECAUSE A SECOND DOOR NOW GIVES THEM.
     * `Api\WarehouseApiController` is the phone's twin of this screen and imports these rather than
     * re-typing them, so the browser and the app cannot come to describe one refusal differently --
     * the discipline `OrderPickListApiController` records and the reason its web twin carries
     * constants too. The SENTENCES are unchanged; only their spelling here moved, and they are
     * already in `resources/lang/ar.json` because this file is one of
     * `WarehouseStringsAreTranslatedTest`'s SOURCES.
     *
     * The third has no site in THIS class -- the two screens print it from their own Blade, where
     * the dimension's absence is a rendering decision rather than a refusal. It lives here so the
     * API door, which has no Blade, says the same thing; `WarehouseApiDoorTest` asserts the two
     * views and this constant carry one sentence, so they cannot drift.
     */
    public const REFUSED_NOT_AUTHORISED = 'Permission denied.';

    public const REFUSED_NO_STORE = 'No store is selected.';

    public const REFUSED_NOT_INSTALLED =
        'Warehouses are not available on this installation yet. Ask your administrator to enable them.';

    /*
     * THE FOUR PARSE REFUSALS, PROMOTED FOR THE SAME REASON THE THREE ABOVE WERE, 2026-12-15.
     * `Api\WarehouseApiController` now carries the WRITE doors as well as the reads, and these are
     * the sentences a caller gets for a figure that is not a figure. A second copy of a sentence is
     * a second thing to translate and a second thing to drift: `WarehouseTransferTest` asserts two
     * of these as literals, so their VALUES are pinned and only their spelling here moved.
     *
     * They say "screen" and that is deliberate on both surfaces -- the phone has a screen too, and
     * one translation key for one refusal is worth more than a sentence tuned per client.
     */
    public const REFUSED_UNPARSEABLE_FIGURE = 'That is not a figure this screen can save.';

    public const REFUSED_UNPARSEABLE_VARIANT = 'That is not a variant this screen can save against.';

    public const REFUSED_UNPARSEABLE_MOVE_FIGURE = 'That is not a figure this screen can move.';

    public const REFUSED_UNPARSEABLE_MOVE_VARIANT = 'That is not a variant this screen can move.';

    /*
     * THE PLACE-CRUD REFUSALS, PROMOTED FOR `Api\WarehouseApiController`'s create/update/delete doors
     * (`INV-001(w)`, the warehouse-PLACE write parity the phone lacked while it already had the stock
     * moves). Four are the web `store()`/`update()`/`destroy()` handlers' OWN sentences, lifted from
     * their `__('literal')` call sites so the browser and the app describe one refusal identically and
     * `WarehouseStringsAreTranslatedTest` (which reflects every `REFUSED_` constant) keeps both locale
     * files honest; all four values are already in `en.json`/`ar.json`, so only their spelling here is
     * new. The three FIELD sentences are new and carry their own `en.json`/`ar.json` entries — the web
     * twin leaned on Laravel's own `Validator` messages, which this API cannot translate by request
     * locale (`SetLocate` runs on `web` only), so the door states the field rule as a constant instead.
     */
    public const REFUSED_WAREHOUSE_NOT_FOUND = 'Warehouse not found.';

    public const REFUSED_WAREHOUSE_SAVE_FAILED = 'This warehouse could not be saved.';

    public const REFUSED_WAREHOUSE_REMOVE_FAILED = 'This warehouse could not be removed.';

    public const REFUSED_WAREHOUSE_DEFAULT_LOCKED =
        'The default warehouse cannot be removed while another warehouse exists, because it holds whatever is left over.';

    public const REFUSED_WAREHOUSE_NAME_REQUIRED = 'A warehouse needs a name.';

    public const REFUSED_WAREHOUSE_FIELD_TOO_LONG =
        'A warehouse name, code or address is longer than this screen can save.';

    public const REFUSED_WAREHOUSE_BAD_PRIORITY = 'Priority must be a whole number from 0 to 9,999.';

    /** How many products the breakdown screen shows at once. */
    private const PER_PAGE = 20;

    /**
     * The three principals, in the order that works here. See the class docblock.
     *
     * `$storeId` IS A PARAMETER AND NOT RE-DERIVED, because the permission has to be evaluated in
     * the store whose rows are about to be served. That is `MerchantPermissions`' own condition and
     * it is not pedantry: `allPermissions()` unions the permissions of EVERY role a user holds with
     * no store predicate anywhere in it (Laratrust's team feature is disabled, so its `$team`
     * argument is dead), so for a merchant with two stores and one employee in each it reports the
     * union — the employee of store A would be told they hold store B's grants. `allows()` is the
     * corrected form and it is REUSED rather than copied, so this screen cannot drift from the
     * answer the rest of the product gives.
     */
    /*
     * PUBLIC AND STATIC AS OF 2026-12-15, so the admin-API door evaluates THIS method rather than a
     * copy of it. The docblock above already argued that `allows()` is reused and not copied "so
     * this screen cannot drift from the answer the rest of the product gives"; a second door
     * re-typing the three limbs would be exactly that drift, one level up. Nothing about the limbs
     * or their ORDER changed -- and the order IS the control, because `isAbleTo()` alone refuses the
     * platform operator.
     *
     * **THE PRECONDITION A CALLER MUST MEET, written down because `public` made it a contract.** Limb
     * 2 (`creatorId() === id`) says NOTHING about `$storeId`, so `permits($anyTenantRoot, <any store
     * id>)` answers true. This method decides *may this principal manage products*, never *does this
     * store belong to them*. **Call it only with a store you have already bounded to the principal**
     * -- `OperatorStoreSelection::reportStoreId()` here, `AdminApiStore::forPrincipal()` at the API
     * door, each of which intersects a requested id with the stores the principal actually owns
     * before this is reached. A caller passing `$request->store_id` straight through would be
     * reproducing the defect class CLAUDE.md records four separate instances of: a tenant predicate
     * built from caller input is not a tenant check.
     *
     * AND LIMB 1 IS A SHORT-CIRCUIT, NOT A DISTINCT DECISION -- measured 2026-12-15 by deleting it
     * and finding all 15 door cases still green. `MerchantPermissions::names()` answers `[WILDCARD]`
     * for any principal `UserPolicy::isOperator()` accepts, so limb 3 admits the operator too. Keep
     * it (it saves a role query on every operator request) but do not expect a test to isolate it;
     * `WarehouseApiDoorTest::test_each_gate_limb_is_driven_by_the_principal_that_alone_admits_it()`
     * records the mutation run and why the survival is correct rather than a coverage hole.
     */
    public static function permits(User $user, int $storeId): bool
    {
        if (UserPolicy::isOperator($user)) {
            return true;
        }

        // `creatorId()` returns `$this->id` for type admin/super admin, so this is "the root of
        // their own tenant" and not a second operator check.
        if ((int) $user->creatorId() === (int) $user->id) {
            return true;
        }

        return MerchantPermissions::allows($user, self::PERMISSION, $storeId);
    }

    /**
     * @return int|\Illuminate\Http\RedirectResponse the store id, or the refusal
     */
    private function resolveStore()
    {
        /*
         * `auth('web')` NAMED, NOT `auth()`. The DEFAULT guard is whatever was last signed in:
         * `actingAs($customer, 'customers')` calls `shouldUse('customers')`, and a visitor holds a
         * `web` and a `customers` session at once because registration is open and the guards are
         * separate. GAP-307 is what that costs — `PlanController::planDisable` admitted a
         * `Customer` typed `super admin`.
         *
         * AND `instanceof User` ON TOP OF THE NAMED GUARD, which is belt and braces about a
         * provider rather than about a request: a `Customer` and a `DeliveryBoy` are not Laratrust
         * subjects, `isAbleTo()` on one is a FATAL, and the absence of exactly this line once
         * turned 112 storefront tests into 500s (`MerchantPermissions::names()` records it).
         */
        $user = auth('web')->user();

        if (! $user instanceof User) {
            return redirect()->route('dashboard')->with('error', __(self::REFUSED_NOT_AUTHORISED));
        }

        $storeId = OperatorStoreSelection::reportStoreId();

        if ($storeId <= 0) {
            /* NO STORE, NO SCREEN — GAP-223(b)'s refusal rather than store 1's warehouses.
               `dashboard` and not `back()`, because `back()` on a refused GET resolves to this
               handler and loops.

               BEFORE THE PERMISSION AND NOT AFTER IT, because the permission cannot be asked
               honestly without a store to ask it in: `allows($user, …, 0)` would evaluate the
               merchant's store-scoped roles against a store that matches none of them, and answer
               "no" for a reason that has nothing to do with the grant. Both outcomes are a refusal
               to the same place, so the order costs the caller nothing. */
            return redirect()->route('dashboard')->with('error', __(self::REFUSED_NO_STORE));
        }

        if (! self::permits($user, $storeId)) {
            return redirect()->route('dashboard')->with('error', __(self::REFUSED_NOT_AUTHORISED));
        }

        return $storeId;
    }

    public function index(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        return view('warehouses.index', [
            'installed' => WarehouseInventory::available(),
            'warehouses' => WarehouseInventory::warehousesFor($resolved),
        ]);
    }

    public function store(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        if (! WarehouseInventory::available()) {
            return $this->backToIndexWith('error', __('Warehouses are not available on this installation yet.'));
        }

        $refusal = $this->invalidWarehouseFields($request);

        if ($refusal !== null) {
            return $this->backToIndexWith('error', $refusal);
        }

        /*
         * `is_default` IS PASSED THROUGH AND NOT DECIDED HERE. `createWarehouse()` makes a store's
         * FIRST warehouse its default whether the form asked or not — a store with allocations and
         * no default would have nowhere for the derived remainder to live, so the one invariant this
         * dimension rests on would be broken by a merchant forgetting a checkbox. Reproducing that
         * rule here would be a second copy of it, and two copies drift.
         */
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
            return $this->backToIndexWith('error', __('This warehouse could not be saved.'));
        }

        return $this->backToIndexWith('success', __('Warehouse created.'));
    }

    public function edit(Request $request, $id)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $warehouse = $this->ownWarehouse($resolved, $id);

        if ($warehouse === null) {
            return $this->backToIndexWith('error', __('Warehouse not found.'));
        }

        return view('warehouses.edit', ['warehouse' => $warehouse]);
    }

    /**
     * `$id` IS A METHOD ARGUMENT, so it is the ROUTE parameter and a posted `id` cannot change it.
     *
     * `Request::__get` reads `all()` before route parameters, so `$request->id` would resolve to
     * the posted body when both are present — a guard that authorised one row while the handler
     * mutated another. The tenancy skill records that as its own section because the two readings
     * are opposite answers to the same question.
     */
    public function update(Request $request, $id)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        if ($this->ownWarehouse($resolved, $id) === null) {
            return $this->backToIndexWith('error', __('Warehouse not found.'));
        }

        $refusal = $this->invalidWarehouseFields($request);

        if ($refusal !== null) {
            return redirect()->route('warehouses.edit', (int) $id)->with('error', $refusal);
        }

        /*
         * `is_active` IS SENT ON EVERY UPDATE, PRESENT OR NOT, and that is the whole reason an
         * unchecked box can take a location out of service: an unchecked checkbox posts NOTHING, so
         * a handler that only forwarded keys the request carried could activate a warehouse and
         * never deactivate one. `updateWarehouse()` reads the key's PRESENCE, so the decision about
         * what absence means has to be made here. `WarehouseScreenTest` drives both directions.
         *
         * `is_default` IS THE OPPOSITE and only ever sent as true: the service demotes the previous
         * holder inside its own transaction, and there is deliberately no way to clear the flag
         * without naming a successor — the remainder would be homeless. A merchant who wants a
         * different default sets it on the OTHER warehouse.
         */
        $attributes = [
            'name' => $this->text($request, 'name'),
            'code' => $this->optionalText($request, 'code'),
            'address' => $this->optionalText($request, 'address'),
            'priority' => (int) $request->input('priority', 0),
            'is_active' => $request->boolean('is_active'),
        ];

        if ($request->boolean('is_default')) {
            $attributes['is_default'] = true;
        }

        if (! WarehouseInventory::updateWarehouse($resolved, (int) $id, $attributes)) {
            return $this->backToIndexWith('error', __('This warehouse could not be saved.'));
        }

        return $this->backToIndexWith('success', __('Warehouse updated.'));
    }

    public function destroy(Request $request, $id)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $warehouse = $this->ownWarehouse($resolved, $id);

        if ($warehouse === null) {
            return $this->backToIndexWith('error', __('Warehouse not found.'));
        }

        /*
         * THE DEFAULT'S REFUSAL IS NAMED BEFORE THE CALL, because `deleteWarehouse()` answers
         * `false` for BOTH "not yours" and "it is the default and another exists", and those are
         * opposite facts — one is an attempt to reach another tenant and one is a question about
         * one's own store. Ownership is already settled above, so asking the remaining question
         * here is what lets the merchant be told which rule fired rather than "it did not work".
         */
        if ($warehouse['is_default'] && count(WarehouseInventory::warehousesFor($resolved)) > 1) {
            /* ONE LITERAL, NOT A CONCATENATION, and this line was a concatenation until the
               translation census read it. `__()` receives the joined string at runtime, so the
               translation KEY is the whole sentence — but a source census extracts the first
               literal only, so `WarehouseStringsAreTranslatedTest` demanded a translation for
               `'...because it '` and would have been satisfied by one, while the real key stayed
               untranslated and the Arabic merchant read English. A key is a single literal. */
            return $this->backToIndexWith('error', __('The default warehouse cannot be removed while another warehouse exists, because it holds whatever is left over.'));
        }

        if (! WarehouseInventory::deleteWarehouse($resolved, (int) $id)) {
            return $this->backToIndexWith('error', __('This warehouse could not be removed.'));
        }

        /* The allocations went with it, which moves those units into the default's remainder — the
           honest reading of "that place no longer exists". The sellable total is untouched either
           way, which is why this cannot lose or mint stock. */
        return $this->backToIndexWith('success', __('Warehouse removed.'));
    }

    /**
     * WHERE THIS STORE'S UNITS ARE, product by product.
     *
     * The DEFAULT warehouse's figure on this page is computed by `breakdownFor()` as
     * `total − Σ(named allocations)` and is **stored nowhere**. A screen that printed a stored
     * figure for it would be printing a second source of truth for the sellable total, which is
     * exactly the parallel engine `ARCH-002` forbids —
     * `WarehouseScreenTest::test_the_breakdown_screen_sums_to_the_authoritative_total` reads the
     * two figures off the rendered markup for that reason.
     */
    public function stock(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        /*
         * `Product` CARRIES A `StoreScope` AND IS NOT IN `scoped_models`, so `isActiveFor()`
         * short-circuits and the scope adds NO predicate for ANY principal — not a merchant, not
         * the operator. This `where` is the whole tenancy control for this list, and
         * `test_another_stores_product_is_not_on_the_breakdown_screen` drives it.
         *
         * PAGINATED, because a real store's catalogue is not a page and the loop below asks the
         * service for one breakdown per row.
         */
        $products = Product::where('store_id', $resolved)
            ->orderBy('name')
            ->paginate(self::PER_PAGE);

        $breakdowns = [];
        $variants = [];

        foreach ($products as $product) {
            $breakdowns[$product->id] = WarehouseInventory::breakdownFor($resolved, (int) $product->id);
            $variants[$product->id] = $product->variant_product
                ? $this->variantBreakdowns($resolved, (int) $product->id)
                : [];
        }

        return view('warehouses.stock', [
            'installed' => WarehouseInventory::available(),
            /* The whole list, DEFAULT INCLUDED, because the view needs to know which one it is in
               order to leave it out of the allocation select — a figure for the default is refused
               (its own is the derived remainder), so offering it would be offering a refusal. The
               default's id is deliberately NOT passed separately: one list, one `is_default` flag,
               no second thing to keep in step. */
            'warehouses' => WarehouseInventory::warehousesFor($resolved),
            'products' => $products,
            'breakdowns' => $breakdowns,
            /* Keyed by product id and EMPTY for a simple product, so the view asks one question
               (`is this list empty`) rather than re-deciding `variant_product` for itself. A second
               reader of that column would be a second place this screen could disagree with the
               engine about which dimension a product sells from. */
            'variants' => $variants,
        ]);
    }

    /**
     * `P04-P4-02` GAP (c) — EACH VARIANT'S OWN BREAKDOWN, WHICH IS A DIFFERENT DIMENSION.
     *
     * A variant line sells from `product_variants.stock`, and `ProductStockService` sources it from
     * a `product_warehouse_stock` row keyed on `variant_id` — not from the product's row. Before
     * this method existed the screen printed the PRODUCT's breakdown beside a sentence saying the
     * variants hold their own stock, so a variant sale moved a figure the merchant had never been
     * offered and could not read.
     *
     * `breakdownFor()` takes the variant id and reads `product_variants.stock` as the authoritative
     * total for it, so the per-variant invariant is `Σ(that variant's figures) === that variant's
     * stock`. Nothing is computed here; every number comes out of the service, for the reason the
     * view's header gives.
     *
     * THE STORE PREDICATE IS ON THE QUERY, not on a filter afterwards. `ProductVariant` is in no
     * `scoped_models` list, so there is no scope to rely on — and a variant row with a NULL or
     * drifted `store_id` is deliberately NOT listed: `WarehouseInventory::totalFor()` answers null
     * for it, so the engine can neither allocate to it nor source from it, and printing a figure
     * for a place no sale will ever debit would be the lie this screen exists to remove.
     * `ChoiceVariantCarriesItsStoreTest` is where such rows come from and how they self-heal.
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
                /* The merchant's own words where they gave any. `variant` is the combination label
                   the product form writes; `sku` is the fallback because a row with neither is
                   still a thing that sells and must be identifiable on this screen. */
                'label' => (string) ($row->variant ?: ($row->sku ?: ('#' . $variantId))),
                'stock' => (int) $row->stock,
                'breakdown' => WarehouseInventory::breakdownFor($storeId, $productId, $variantId),
            ];
        }

        return $variants;
    }

    /**
     * SET a named warehouse's figure for one product. SET, not add — see `allocate()`'s docblock:
     * the merchant types into a box that already shows a number, so accumulating would land the sum
     * of what they saw and what they typed.
     *
     * NOTHING HERE TOUCHES `products.product_stock`. The authoritative total is unchanged by every
     * path through this method, which is what makes the whole screen bookkeeping rather than a
     * stock edit.
     */
    public function allocate(Request $request, $product)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        /*
         * STRICT PARSING, not `is_numeric`: it accepts `'5.9'` and rejects `'5abc'`, while MySQL
         * coerces `'5abc'` to row 5 in a `WHERE id = ?` comparison (the tenancy skill, §4).
         */
        $productId = filter_var($product, FILTER_VALIDATE_INT);
        $warehouseId = filter_var($request->input('warehouse_id'), FILTER_VALIDATE_INT);
        $quantity = filter_var($request->input('quantity'), FILTER_VALIDATE_INT);

        if ($productId === false || $warehouseId === false || $quantity === false) {
            return $this->backToStockWith('error', __(self::REFUSED_UNPARSEABLE_FIGURE));
        }

        /*
         * `P04-P4-02` GAP (c) — WHICH DIMENSION THIS FIGURE IS ABOUT.
         *
         * ABSENT means the product itself, which is every simple product and is what this handler
         * did unconditionally before. Present means one of that product's variants, which sells
         * from `product_variants.stock` and is sourced from a `variant_id`-keyed row.
         *
         * THE VALUE IS NOT A TENANCY DECISION AND IS NOT TREATED AS ONE. It is handed to
         * `WarehouseInventory::allocate()`, whose `totalFor()` looks the variant up under
         * `where('store_id')->where('product_id')->where('id')` — all three together — and answers
         * `REFUSED_FOREIGN_PRODUCT` when any of them disagrees. So a posted variant cannot name
         * another tenant's row, and cannot name another of this merchant's own products' rows
         * either. Re-asking that here would be a second copy of the rule, which the method's own
         * docblock below explains is a trap rather than depth.
         *
         * A NEGATIVE IS REFUSED HERE RATHER THAN PASSED ON, and that is the one judgement this
         * block makes. The service does `max(0, $variantId)`, which would SILENTLY turn
         * `variant_id=-1` into a write to the PRODUCT's dimension and report it as a success — a
         * figure landing somewhere the merchant did not ask for. Refusing is the honest answer.
         */
        $postedVariant = $request->input('variant_id');
        $variantId = ($postedVariant === null || $postedVariant === '')
            ? WarehouseInventory::NO_VARIANT
            : filter_var($postedVariant, FILTER_VALIDATE_INT);

        if ($variantId === false || $variantId < 0) {
            return $this->backToStockWith('error', __(self::REFUSED_UNPARSEABLE_VARIANT));
        }

        /*
         * THE SERVICE IS THE ONLY MUTATOR, AND ITS OUTCOME IS WHAT DECIDES THE MESSAGE. It refuses
         * a foreign warehouse, a foreign product, a negative figure, a figure above the
         * authoritative total and a figure for the DEFAULT warehouse — each with its own constant,
         * and each is turned into its own sentence below. Re-asking any of those questions here
         * would be a second copy of a rule, and a check that can never disagree with the one before
         * it is a trap rather than depth: it cannot fail a test.
         */
        $outcome = WarehouseInventory::allocate($resolved, $warehouseId, $productId, $variantId, $quantity);

        if ($outcome !== WarehouseInventory::ALLOCATED) {
            return $this->backToStockWith('error', self::allocationRefusal($outcome, $variantId));
        }

        return $this->backToStockWith('success', __('Saved where those units are.'));
    }

    /**
     * `INV-003` — MOVE UNITS FROM ONE OF THIS STORE'S WAREHOUSES TO ANOTHER.
     *
     * THE COMPANION OF {@see allocate()} AND DELIBERATELY NOT THE SAME DOOR. That one SETS a
     * figure, which is the right shape for a merchant correcting a count on a screen that already
     * shows it. This one MOVES a quantity, which is the right shape for a lorry: the merchant knows
     * how many left and does not need to work out what each side's new figure should be. Expressing
     * a transfer as two `allocate()` calls is what this method exists to prevent — those are two
     * statements with no transaction between them, so a failure between them leaves the units in
     * neither place (or in both), and neither call can be conditional on the other's success.
     *
     * NOTHING HERE TOUCHES `products.product_stock` either, and that is the whole reason this is
     * buildable without an owner decision: `WarehouseInventory::transfer()` preserves Σ by
     * construction, so a transfer is bookkeeping about WHERE the units are and never a change to
     * HOW MANY there are. A stocktake and an adjustment — the other two words in `INV-003` — do
     * change that figure, and are therefore a change to a stock business rule.
     *
     * THE DEFAULT WAREHOUSE IS A LEGITIMATE SOURCE AND DESTINATION HERE, which is the one way this
     * door's vocabulary differs from `allocate()`'s. That method answers
     * `REFUSED_DEFAULT_WAREHOUSE` because a stored figure for the default would sit inside the sum
     * that derives it; a MOVE to or from the default needs no row of its own, because the
     * remainder changes on its own as the explicit side does.
     */
    public function transfer(Request $request, $product)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        /* Strict parsing for the same measured reason `allocate()` gives: `is_numeric` accepts
           `'5.9'`, and MySQL coerces `'5abc'` to row 5 in a `WHERE id = ?` comparison. */
        $productId = filter_var($product, FILTER_VALIDATE_INT);
        $fromId = filter_var($request->input('from_warehouse_id'), FILTER_VALIDATE_INT);
        $toId = filter_var($request->input('to_warehouse_id'), FILTER_VALIDATE_INT);
        $quantity = filter_var($request->input('quantity'), FILTER_VALIDATE_INT);

        if ($productId === false || $fromId === false || $toId === false || $quantity === false) {
            return $this->backToStockWith('error', __(self::REFUSED_UNPARSEABLE_MOVE_FIGURE));
        }

        /* The same negative-variant refusal, and for the same reason: the service does
           `max(0, $variantId)`, so `variant_id=-1` would SILENTLY move the PRODUCT's units and
           report success — a move the merchant did not ask for. */
        $postedVariant = $request->input('variant_id');
        $variantId = ($postedVariant === null || $postedVariant === '')
            ? WarehouseInventory::NO_VARIANT
            : filter_var($postedVariant, FILTER_VALIDATE_INT);

        if ($variantId === false || $variantId < 0) {
            return $this->backToStockWith('error', __(self::REFUSED_UNPARSEABLE_MOVE_VARIANT));
        }

        /*
         * THE SERVICE IS THE ONLY MUTATOR AND THE ONLY JUDGE. It owns both warehouses' ownership,
         * the same-warehouse case, the zero/negative case, the product's tenancy and whether the
         * source really holds the quantity — each with its own constant. Re-asking any of them here
         * would be a check that cannot disagree with the one after it, which this file's
         * `allocate()` records as a trap rather than depth: it cannot fail a test.
         */
        $outcome = WarehouseInventory::transfer(
            $resolved,
            $fromId,
            $toId,
            $productId,
            $variantId,
            $quantity
        );

        if ($outcome !== WarehouseInventory::ALLOCATED) {
            return $this->backToStockWith('error', self::transferRefusal($outcome, $variantId));
        }

        return $this->backToStockWith('success', __('Moved those units.'));
    }

    /**
     * ONE SENTENCE PER REFUSAL FOR THE MOVE, AND THEY ARE ALL DIFFERENT — the same argument
     * {@see allocationRefusal()} makes, applied to this door's own outcomes.
     *
     * `REFUSED_BEYOND_HELD` IS WHY THE SERVICE NEEDED ITS OWN CONSTANT. Collapsing it into
     * `REFUSED_BEYOND_TOTAL`'s sentence would tell a merchant their product's total is wrong when
     * what is wrong is the depot they picked, and those two facts send them to different screens.
     */
    public static function transferRefusal(string $outcome, int $variantId = WarehouseInventory::NO_VARIANT): string
    {
        return match ($outcome) {
            WarehouseInventory::REFUSED_SAME_WAREHOUSE
                => __('Those are the same warehouse, so there is nothing to move.'),
            WarehouseInventory::REFUSED_NEGATIVE
                => __('Enter how many units to move, as a whole number above zero.'),
            WarehouseInventory::REFUSED_BEYOND_HELD
                => __('That warehouse does not hold that many of this product right now.'),
            WarehouseInventory::REFUSED_FOREIGN_WAREHOUSE
                => __('Warehouse not found.'),
            /* The same two readings of one outcome `allocationRefusal()` documents: the service
               will not say WHICH of (store, product, variant) disagreed, because saying so would
               disclose whether another tenant's row exists. */
            WarehouseInventory::REFUSED_FOREIGN_PRODUCT
                => $variantId > 0 ? __('Variant not found.') : __('Product not found.'),
            default
                => __('Those units could not be moved. Nothing was changed.'),
        };
    }

    /**
     * ONE SENTENCE PER REFUSAL, AND THEY ARE ALL DIFFERENT.
     *
     * The service hands back a constant precisely so that a caller can say which rule fired. A
     * single "that did not work" would collapse five different facts — one of them an attempt to
     * reach another tenant — into a message that tells the merchant nothing and tells a test even
     * less: CLAUDE.md records that a refusal asserted without its reason is satisfied by any
     * refusal, including a crash.
     */
    public static function allocationRefusal(string $outcome, int $variantId = WarehouseInventory::NO_VARIANT): string
    {
        /*
         * `P04-P4-02` GAP (c) — ONE OUTCOME, TWO THINGS IT CAN MEAN.
         *
         * `REFUSED_FOREIGN_PRODUCT` is the service's answer when the `(store, product, variant)`
         * triple names nothing, which is the right shape for a predicate: it does not say WHICH of
         * the three disagreed, because saying so would tell a caller whether another tenant's row
         * exists. But "Product not found." is misleading to a merchant who can see the product on
         * the screen in front of them and asked about one of its variants.
         *
         * THIS IS NOT A SECOND COPY OF THE RULE. No question is re-asked and no row is looked up;
         * the SAME outcome is rendered with what the caller asked about, which only the caller
         * knows. The sentence still names no row and still does not distinguish the three limbs.
         */
        if ($outcome === WarehouseInventory::REFUSED_FOREIGN_PRODUCT && $variantId > 0) {
            return __('That product or variant could not be found.');
        }

        switch ($outcome) {
            case WarehouseInventory::REFUSED_BEYOND_TOTAL:
                return __('That would put more units at your warehouses than this product holds.');

            case WarehouseInventory::REFUSED_DEFAULT_WAREHOUSE:
                return __('The default warehouse holds whatever is left over, so its figure cannot be set by hand.');

            case WarehouseInventory::REFUSED_NEGATIVE:
                return __('A warehouse cannot hold fewer than zero units.');

            case WarehouseInventory::REFUSED_FOREIGN_WAREHOUSE:
                return __('Warehouse not found.');

            case WarehouseInventory::REFUSED_FOREIGN_PRODUCT:
                return __('Product not found.');

            case WarehouseInventory::REFUSED_UNAVAILABLE:
                return __('Warehouses are not available on this installation yet.');
        }

        return __('This figure could not be saved.');
    }

    /**
     * One of THIS store's warehouses, or null.
     *
     * `ownsWarehouse()` is the service's own write-side tenancy check and is asked FIRST, so a
     * warehouse id naming another tenant's row answers null before anything is read from it. The
     * row then comes out of `warehousesFor($storeId)`, which carries the same predicate.
     *
     * **THESE TWO ARE A DECLARED MASKED PAIR, AND SAYING SO IS THE POINT.** Measured, not reasoned:
     * `tests/Support/bin/mutate-p04-p4-02-warehouse-ui.py` mutations 04 and 05 each delete ONE of
     * them and BOTH SURVIVE, because they ask the same store-predicated question and either alone
     * still refuses a foreign id. Neither is individually observable by any test. Mutation 06
     * deletes BOTH in one change — it overwrites `$storeId` with whichever store really owns the
     * row — and it is CAUGHT, which is what proves the pair is load-bearing rather than dead code
     * and that the cross-tenant cases are not vacuous. That is the same structure, for the same
     * subsystem, that `mutate-p04-p4-02-warehouse.py` records for `sourceFrom()`'s two predicates
     * (its mutations 12, 13 and 30).
     *
     * The pair is KEPT rather than reduced to one, and the argument is narrower than "defence in
     * depth", which the tenancy skill rightly calls a trap when a second check can never disagree
     * with the first: the service offers no reader for ONE warehouse, so the alternative to the
     * named call is an ownership rule that exists only as a `foreach` condition — and an implicit
     * ownership rule is how a bare `find($id)` came to delete any store's review (GAP-242) and
     * price a quote from any customer's address (GAP-243). The named question is what a reviewer
     * looks for; the loop is what produces the row.
     *
     * @return array{id:int,name:string,code:?string,is_default:bool,is_active:bool,priority:int,address:?string}|null
     */
    private function ownWarehouse(int $storeId, $id): ?array
    {
        $warehouseId = filter_var($id, FILTER_VALIDATE_INT);

        if ($warehouseId === false || ! WarehouseInventory::ownsWarehouse($storeId, $warehouseId)) {
            return null;
        }

        foreach (WarehouseInventory::warehousesFor($storeId) as $warehouse) {
            if ($warehouse['id'] === $warehouseId) {
                return $warehouse;
            }
        }

        return null;
    }

    /** The field rules both writes share, or null when the fields are acceptable. */
    private function invalidWarehouseFields(Request $request): ?string
    {
        $validator = Validator::make(
            // The trimmed name, so a name of spaces is refused by `required` rather than stored as
            // a row with a blank label the merchant cannot tell apart from any other.
            ['name' => $this->text($request, 'name')] + $request->all(),
            [
                'name' => 'required|string|max:255',
                // 64 is the column's width; a code is a label for a packing slip, not a note.
                'code' => 'nullable|string|max:64',
                'address' => 'nullable|string|max:255',
                'priority' => 'nullable|integer|min:0|max:9999',
            ]
        );

        return $validator->fails() ? (string) $validator->getMessageBag()->first() : null;
    }

    /**
     * `is_string` FIRST, not a cast. `name[]=a&name[]=b` makes `input('name')` an ARRAY, and
     * `(string)` on one is a warning plus the literal `"Array"` — a name that would pass
     * `required|string` through the back door. Anything that is not a string reads as empty and is
     * refused by `required`.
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

    private function backToIndexWith(string $key, string $message)
    {
        return redirect()->route('warehouses.index')->with($key, $message);
    }

    private function backToStockWith(string $key, string $message)
    {
        return redirect()->route('warehouses.stock')->with($key, $message);
    }
}
