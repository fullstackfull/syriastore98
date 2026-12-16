<?php

namespace App\Http\Controllers;

use App\Models\CustomerSegment;
use App\Models\Product;
use App\Policies\UserPolicy;
use App\Support\Commerce\MarketDirectory;
use App\Support\Commerce\PriceListDirectory;
use Illuminate\Http\Request;

/**
 * `PRICE-002` / `GAP-186` — THE MERCHANT CONFIGURATION SURFACE FOR FIRST-PARTY PRICE LISTS.
 * =================================================================================================
 *
 * CRUD for a store's price-list rows: a per-product base price, optionally targeted at a customer
 * segment (MKT-004). The rows this screen writes are read on the money path by `PriceListReader`
 * inside the ONE pricing engine (`Product::ProductPrice()` / the `WholesaleLinePrice` seam), so a
 * price set here reaches the shopper's cart, checkout and order totals.
 *
 * AUTHORIZATION, in the order this codebase needs (CLAUDE.md §1): the OPERATOR first
 * (`isAbleTo()` alone refuses them), then the tenant OWNER (so a merchant created before the
 * permission name existed is not locked out of their own pricing), then the `Manage Product`
 * permission for delegated staff. A permission that no row exists for can be held by nobody, so the
 * owner limb is what keeps this reachable; `Manage Product` is the product/pricing permission the
 * product module seeds. The same three-limb `permits()` as `CustomerSegmentController`, kept as one
 * method so the four actions cannot diverge.
 *
 * TENANCY: the store is `OperatorStoreSelection::reportStoreId()` — never request input — and every
 * row the directory writes names it. `Product` and `CustomerSegment` are NOT globally scoped here,
 * so a posted `product_id` / `customer_group_id` is verified to belong to the resolved store with an
 * explicit predicate before it is stored; a posted row `{id}` is made safe by the directory's own
 * `where('store_id', …)` on update/delete. A posted `market_id` is checked the same way, through
 * {@see \App\Support\Commerce\MarketDirectory::belongsTo()} — `store_markets` carries no global
 * scope either, so without that predicate a merchant could point their own price row at another
 * store's market and the two stores' price screens would read each other's region names.
 *
 * ASSIGNMENT USES `belongsTo()` AND PRICING USES `knows()`, WHICH IS A SPLIT WORTH READING ONCE.
 * `knows()` additionally requires `is_active`, which is right for the reader and for a shopper's
 * pin and WRONG here: with it on this door, a merchant whose market had since been withdrawn could
 * not save their own price row at all — not even to change its price — and was told the market was
 * not in their store, which was false. `belongsTo()` names the same `store_id`, so the cross-tenant
 * property is identical; a row pointing at a withdrawn market simply prices nothing until the
 * market is reopened, because `ShopperMarket::current()` can only ever return an active id.
 *
 * THE MARKET AXIS (`PRICE-002`): a row may name one of this store's markets, or none — and none
 * means EVERY market, which is what every row written before this axis existed is. The form's
 * default is therefore "All markets", so saving an untouched row never narrows it.
 */
class PriceListController extends Controller
{
    private const PERMISSION = 'Manage Product';

    private function permits(): bool
    {
        $user = auth('web')->user();

        if ($user === null) {
            return false;
        }

        if (UserPolicy::isOperator($user)) {
            return true;
        }

        if ((int) $user->creatorId() === (int) $user->id) {
            return true;
        }

        return (bool) $user->isAbleTo(self::PERMISSION);
    }

    /** @return int|\Illuminate\Http\RedirectResponse the store id, or the refusal */
    private function resolveStore()
    {
        if (! $this->permits()) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        $storeId = \App\Support\Tenancy\OperatorStoreSelection::reportStoreId();

        if ($storeId <= 0) {
            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        return $storeId;
    }

    public function index(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $rows = PriceListDirectory::forStore($resolved);

        // Product and segment NAMES, resolved through the store's own catalogue so a row naming a
        // foreign id (should one exist from a restored dump) renders as "unknown" rather than
        // leaking another tenant's product name.
        $productIds = $rows->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->all();
        $productNames = Product::where('store_id', $resolved)
            ->whereIn('id', $productIds ?: [0])
            ->pluck('name', 'id');

        $segments = CustomerSegment::forStore($resolved)->orderBy('name')->get(['id', 'name']);
        $segmentNames = $segments->pluck('name', 'id');

        // The store's markets. `forStore()` for the NAMES (so a row naming a market the merchant has
        // since deactivated still renders its name rather than "unknown"), and the ACTIVE ones for
        // the selects — an inactive market must not be offered as a new choice.
        $marketNames = MarketDirectory::namesFor($resolved);
        $markets = MarketDirectory::activeForStore($resolved);

        // The store's products, for the create form's select.
        $products = Product::where('store_id', $resolved)
            ->where('status', 1)
            ->orderBy('name')
            ->get(['id', 'name', 'price']);

        return view('price_lists.index', [
            'rows' => $rows,
            'productNames' => $productNames,
            'segmentNames' => $segmentNames,
            'products' => $products,
            'segments' => $segments,
            'markets' => $markets,
            'marketNames' => $marketNames,
        ]);
    }

    public function store(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $data = $request->validate([
            'product_id' => 'required|integer|min:1',
            'unit_price' => 'required|numeric|gt:0',
            'customer_group_id' => 'nullable|integer|min:1',
            'market_id' => 'nullable|integer|min:1',
            'priority' => 'nullable|integer',
            'is_active' => 'nullable|boolean',
        ]);

        if (! $this->ownsProduct($resolved, (int) $data['product_id'])) {
            return redirect()->route('price-lists.index')->with('error', __('That product is not in this store.'));
        }

        $groupId = isset($data['customer_group_id']) ? (int) $data['customer_group_id'] : null;

        if ($groupId !== null && ! $this->ownsSegment($resolved, $groupId)) {
            return redirect()->route('price-lists.index')->with('error', __('That customer group is not in this store.'));
        }

        $marketId = isset($data['market_id']) ? (int) $data['market_id'] : null;

        if ($marketId !== null && ! MarketDirectory::belongsTo($resolved, $marketId)) {
            return redirect()->route('price-lists.index')->with('error', __('That market is not in this store.'));
        }

        // ROUND TO 2 dp BEFORE STORING. The column is decimal(14,4), but money is 2-dp here; a
        // sub-cent unit times a large wholesale quantity would diverge from the 2-dp display and can
        // flip `PriceExplanation` to `reconciled => false`. The validator only checks `numeric|gt:0`.
        $id = PriceListDirectory::create(
            $resolved,
            (int) $data['product_id'],
            $groupId,
            round((float) $data['unit_price'], 2),
            (int) ($data['priority'] ?? 0),
            (bool) ($data['is_active'] ?? true),
            $marketId,
        );

        return $id > 0
            ? redirect()->route('price-lists.index')->with('success', __('Price list saved.'))
            : redirect()->route('price-lists.index')->with('error', __('That price list could not be saved.'));
    }

    public function update(Request $request, $id)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $data = $request->validate([
            'unit_price' => 'required|numeric|gt:0',
            'market_id' => 'nullable|integer|min:1',
            'priority' => 'nullable|integer',
            'is_active' => 'nullable|boolean',
        ]);

        $marketId = isset($data['market_id']) ? (int) $data['market_id'] : null;

        if ($marketId !== null && ! MarketDirectory::belongsTo($resolved, $marketId)) {
            return redirect()->route('price-lists.index')->with('error', __('That market is not in this store.'));
        }

        /*
         * `has()`, NOT `isset()`, AND THE DIFFERENCE IS A MONEY WRITE. An independent review of the
         * markets axis found this, and the comment that used to sit here asserted the premise that
         * made it safe -- *"the screen's row form ALWAYS submits this field"* -- which was FALSE.
         *
         * `isset()` answers false for a key that is PRESENT and null, and Laravel's global
         * `ConvertEmptyStringsToNull` has already turned the select's `<option value="">` into
         * null, so `isset()` collapses two opposite facts into one value: *"the merchant chose All
         * markets"* and *"this request never mentioned the market"*. `PriceListDirectory::update()`
         * was given a `false` sentinel for exactly that distinction and this, its only caller, never
         * used it -- so an absent field wrote `market_id = NULL`, which means EVERY market.
         *
         * Two one-click merchant paths reached it, both measured against the view: with no ACTIVE
         * market the row form renders no select at all (the `@if (count($markets) > 0)` below), and
         * a row whose own market is INACTIVE matches no rendered option, so the browser submits the
         * first one -- "All markets". Either way a Gulf-only rate became the store-wide rate, tied
         * at specificity 0 with the real store-wide row and won on the newer id, i.e. the regional
         * price was charged to every shopper of that store.
         *
         * `$request->has()` is true for a present-but-null key, so "All markets" still clears the
         * market and a request that does not mention it leaves the row's market alone. The same
         * rule this repository already recorded on `ProductTaxonomyOwnership`.
         *
         * `Price002PriceListUiTest::test_an_update_that_does_not_mention_the_market_leaves_it_alone`
         * drives both directions; the view's own repair is below.
         */
        $mentionsMarket = $request->has('market_id');

        // The directory's own `where('store_id', $resolved)` is the control: a posted id that is not
        // this store's updates NOTHING and returns false. Branch the flash on that bool so a no-op
        // (a nonexistent or foreign id — already cross-tenant-safe) is not reported as success.
        // `unit_price` rounded to 2 dp, as in store().
        $ok = PriceListDirectory::update(
            $resolved,
            (int) $id,
            round((float) $data['unit_price'], 2),
            (int) ($data['priority'] ?? 0),
            (bool) ($data['is_active'] ?? true),
            $mentionsMarket ? $marketId : false,
        );

        return $ok
            ? redirect()->route('price-lists.index')->with('success', __('Price list updated.'))
            : redirect()->route('price-lists.index')->with('error', __('That price list was not found in this store.'));
    }

    public function destroy(Request $request, $id)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        // Branch the flash on the directory's bool: a posted id that is not this store's deletes
        // NOTHING (the `where('store_id', $resolved)` control) and must not report success.
        $ok = PriceListDirectory::delete($resolved, (int) $id);

        return $ok
            ? redirect()->route('price-lists.index')->with('success', __('Price list removed.'))
            : redirect()->route('price-lists.index')->with('error', __('That price list was not found in this store.'));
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
}
