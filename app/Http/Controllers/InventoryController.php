<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\MerchantPermissions;
use App\Support\Commerce\InventoryQuantities;
use App\Support\Tenancy\OperatorStoreSelection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `INV-002` / `INV-009` — THE MERCHANT'S DOOR ONTO THE THREE QUANTITIES.
 * =================================================================================================
 *
 * Plan text, verbatim from `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md`
 * §04-B:
 *
 *     INV-002  مصدر موحد للكميات الفعلية والمحجوزة والمتاحة.
 *     INV-009  عدم اعتبار المخزون السالب متاحاً للبيع الفوري.
 *
 * Before this screen a merchant could see ONE number — `products.product_stock` — and had no way to
 * tell the difference between *"I hold twelve units"* and *"I hold twelve units, five of which are
 * already promised to orders I have not posted yet"*. Those are different facts and the second is
 * the one a reorder decision needs. And a product whose column had gone negative was printed as a
 * negative "in stock" figure on every screen that showed it, which is what `INV-009` forbids.
 *
 * -------------------------------------------------------------------------------------------------
 * THIS CLASS IS A DOOR AND NOTHING ELSE — the same posture as `WarehouseController`
 * -------------------------------------------------------------------------------------------------
 *
 * Every figure comes out of {@see InventoryQuantities}; there is no arithmetic here, no new table,
 * no new model (so `ClaudeMdCachableModelClaimTest`'s census of `app/Models/` is untouched) and
 * **not one write to any column**. The handler is a GET and the class declares no other verb.
 *
 * `ARCH-002` «عدم تكرار محركات المنتجات والمخزون والطلبات والتسعير» forbids a second inventory
 * engine, and the reason that matters here is narrower: `ProductStockService`'s conditional
 * `UPDATE ... WHERE product_stock >= ?` is the only oversell control on this platform and it names
 * `product_stock`. A screen that wrote that column would be changing a stock business rule, which
 * CLAUDE.md §2 reserves to the owner. This one reads it.
 *
 * -------------------------------------------------------------------------------------------------
 * AUTHORIZATION: THREE PRINCIPALS, IN THE ORDER THIS CODEBASE GETS WRONG BY DEFAULT
 * -------------------------------------------------------------------------------------------------
 *
 *   1. THE PLATFORM OPERATOR FIRST. Laratrust has no super-admin bypass here: operator status is a
 *      string comparison on `users.type`, and `isAbleTo()` ALONE REFUSES the one principal who may
 *      see every store. `UserPolicy::isOperator()` is reused rather than re-derived.
 *   2. THE TENANT OWNER. A merchant created before a permission name existed holds no Laratrust role
 *      at all, so a permission-only check would lock them out of their own stock figures — the exact
 *      lockout this repository has already paid for once, when six finance permission names were
 *      gated on while none of them was seeded.
 *   3. `Manage Products`, WHICH IS SEEDED, asked through `MerchantPermissions::allows()` so the
 *      grant is evaluated against THIS store. No new permission name is introduced: a name absent
 *      from `Utility::addNewData()` cannot exist as a row, can be held by no role, and evaluates
 *      FALSE for everybody. It is the same name `/product` and `/warehouses/stock` require, which is
 *      the right comparison — this screen says how many units a product really has.
 *
 * `permissions_as_gates => false`, so `@can()` and `$user->can()` are ALWAYS false here. Nothing in
 * this class or its view uses them.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STORE COMES FROM THE SESSION AND FROM NO REQUEST KEY
 * -------------------------------------------------------------------------------------------------
 *
 * `OperatorStoreSelection::reportStoreId()`, never `$request->store_id`. CLAUDE.md names a tenant
 * predicate built from caller-supplied input as this repository's most productive defect class —
 * four separate defects — and `Product` is in no `scoped_models` list, so the `where('store_id', …)`
 * the service applies on the store id this method resolves is the whole control.
 */
class InventoryController extends Controller
{
    /** The permission name. SEEDED by `Utility::addNewData()`; asserted as a premise by the suite. */
    private const PERMISSION = 'Manage Products';

    /** One page of the catalogue. A real store's product list is not a page. */
    private const PER_PAGE = 20;

    /**
     * THE STOCK-LEVELS SCREEN: recorded, available, reserved and on hand, per product and variant.
     *
     * One pass over the store's open order book builds every reserved figure
     * ({@see InventoryQuantities::reservedAcross()}), so the cost does not grow with the catalogue.
     * The per-row lookups below read that map rather than asking again, which is also what stops the
     * screen and the service being able to disagree.
     */
    public function index(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        /*
         * `Product` CARRIES A `StoreScope` AND IS NOT IN `scoped_models`, so `isActiveFor()`
         * short-circuits and the scope adds NO predicate for ANY principal — not a merchant, not the
         * operator. This `where` is the whole tenancy control for this list.
         */
        $products = Product::where('store_id', $resolved)
            ->orderBy('name')
            ->paginate(self::PER_PAGE);

        $reserved = InventoryQuantities::reservedAcross($resolved);

        /*
         * `INV-002`'s HELD figures, in ONE aggregate query for the whole store, for the same reason
         * `reservedAcross()` is one pass: asking per row would be a query per product and per
         * variant on a paged catalogue. It is a BATCHING read and not a second source -- the
         * arithmetic stays in `InventoryQuantities::availableUnits()`, and `figures()` below asserts
         * the batch and the single read agree, which is the check it already makes for `reserved`.
         */
        $held = \App\Services\StockHolds::heldAcross($resolved);

        $rows = [];

        foreach ($products as $product) {
            $rows[$product->id] = [
                'product' => $this->figures($resolved, (int) $product->id, InventoryQuantities::NO_VARIANT, $reserved, $held),
                'variants' => $product->variant_product
                    ? $this->variantFigures($resolved, (int) $product->id, $reserved, $held)
                    : [],
            ];
        }

        return view('inventory.index', [
            'products' => $products,
            'rows' => $rows,
            /* Only so the screen can offer the link, never to decide a figure. The triple is
               answered for every store whether or not the warehouse dimension is installed — it is
               a different question from *where* the units are. */
            'warehousesInstalled' => \App\Services\WarehouseInventory::available(),
            /*
             * `INV-006`. The dates this store has promised, as `productId => 'Y-m-d'`, for the hint
             * in each product's name cell. A READ, consistent with this class's stated posture:
             * nothing here writes the document, and the date decides no figure and no permission —
             * `BackorderPolicy::permitsOversell()` is still the whole sale decision and does not
             * read it. `promises()` drops a date that has already passed, so a stale promise is
             * never printed and no sweep exists to forget.
             */
            'promises' => \App\Services\Commerce\BackorderPromises::promises($resolved),
        ]);
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * One row's figures, taking the reserved half out of the single pass.
     *
     * @param  array<string, array{reserved: int, undetermined_orders: int}>  $reserved
     * @param  array<string, int>  $held  `INV-002`: {@see \App\Services\StockHolds::heldAcross()}
     * @return array<string, mixed>
     */
    private function figures(int $storeId, int $productId, int $variantId, array $reserved, array $held = []): array
    {
        $figures = InventoryQuantities::forProduct($storeId, $productId, $variantId, $held);

        /*
         * ASSERTED RATHER THAN ASSUMED, in the one place both numbers exist at once: the batch pass
         * and the single read must agree, or the screen is a second source of truth for a figure the
         * merchant will act on. They are the same function; this is cheap and it is the difference
         * between "they cannot disagree" being a claim and being a check.
         */
        $fromBatch = $reserved[InventoryQuantities::key($productId, $variantId)]['reserved'] ?? 0;

        $figures['reserved_agrees'] = (int) $fromBatch === (int) $figures['reserved'];

        /*
         * THE SAME CHECK FOR `INV-002`'s HELD FIGURE, and it asks a sharper question than the one
         * above: the batch map and the per-line read are DIFFERENT queries here (a grouped `SUM` and
         * a single `SUM`), where `reserved` is the same function called twice. So this is the place a
         * disagreement between the aggregate and the line would surface, and a held figure the
         * merchant acts on must not have two values.
         */
        $figures['held_agrees'] = (int) \App\Services\StockHolds::heldFor($storeId, $productId, $variantId)
            === (int) $figures['held'];

        return $figures;
    }

    /**
     * Each variant's own figures.
     *
     * A variant sells from `product_variants.stock` and its order lines carry its own `variant_id`,
     * so this is a DIFFERENT dimension with its own arithmetic — the figures here do not come to the
     * product's own and must not be expected to, exactly as the warehouse breakdown screen records
     * for its own per-variant list.
     *
     * @param  array<string, array{reserved: int, undetermined_orders: int}>  $reserved
     * @return list<array<string, mixed>>
     */
    private function variantFigures(int $storeId, int $productId, array $reserved, array $held = []): array
    {
        /* `DB::table()` READ, so a large variant set is not pulled through the model cache. A raw
           read is safe; CLAUDE.md's hazard is a raw WRITE leaving Eloquent reads stale. Both ids are
           named: `store_id` is the tenancy control and `product_id` stops a caller reading another
           product's variant figure under this product's heading. */
        $variants = DB::table('product_variants')
            ->where('store_id', $storeId)
            ->where('product_id', $productId)
            ->orderBy('id')
            ->get(['id', 'variant', 'sku']);

        $out = [];

        foreach ($variants as $variant) {
            $out[] = [
                'id' => (int) $variant->id,
                'label' => trim((string) ($variant->variant ?? '')) !== ''
                    ? (string) $variant->variant
                    : (string) ($variant->sku ?? ''),
                'figures' => $this->figures($storeId, $productId, (int) $variant->id, $reserved, $held),
            ];
        }

        return $out;
    }

    /**
     * The store this request may read, or a refusal.
     *
     * The ordering and each of its three reasons are the class docblock's; this is the single place
     * the question is asked, because seven copies of a counter-intuitive ordering is seven chances
     * to get it wrong once.
     *
     * @return int|\Illuminate\Http\RedirectResponse
     */
    private function resolveStore()
    {
        /*
         * `auth('web')` NAMED, NOT `auth()`. The DEFAULT guard is whatever was last signed in:
         * `actingAs($customer, 'customers')` calls `shouldUse('customers')`, and a visitor holds a
         * `web` and a `customers` session at once because registration is open and the guards are
         * separate — `GAP-307` is what that cost. And `instanceof User` on top, because a `Customer`
         * and a `DeliveryBoy` are not Laratrust subjects and `isAbleTo()` on one is a FATAL.
         */
        $user = auth('web')->user();

        if (! $user instanceof User) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        $storeId = OperatorStoreSelection::reportStoreId();

        if ($storeId <= 0) {
            /* NO STORE, NO SCREEN — rather than store 1's figures. BEFORE the permission, because
               the permission cannot be asked honestly without a store to ask it in: `allows($user,
               …, 0)` would evaluate store-scoped roles against a store that matches none of them and
               answer "no" for a reason that has nothing to do with the grant. */
            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        if (! $this->permits($user, $storeId)) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        return $storeId;
    }

    /** Operator, then the tenant owner, then the seeded permission scoped to this store. */
    private function permits(User $user, int $storeId): bool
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
}
