<?php

namespace App\Http\Controllers;

use App\Policies\UserPolicy;
use App\Support\Commerce\MarketDirectory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `PRICE-002` — THE MERCHANT SURFACE FOR THE MARKETS A STORE SELLS INTO.
 * =================================================================================================
 *
 * CRUD for `store_markets`: a named region, a stable handle, an active flag, and exactly one default
 * per store. The rows this screen writes are what `price_lists.market_id` points at, so a market
 * named here becomes a column on the price-list screen and an option in the storefront switcher.
 *
 * AUTHORIZATION, in the order this codebase needs (CLAUDE.md §1): the OPERATOR first (`isAbleTo()`
 * alone refuses them, because Laratrust has no super-admin bypass here), then the tenant OWNER (so a
 * merchant created before the permission name existed is not locked out of their own pricing), then
 * the `Manage Product` permission for delegated staff. The SAME three-limb `permits()` and the same
 * permission name as `PriceListController`, deliberately: a market is a pricing concept, and a staff
 * member who may set prices must be able to name the regions those prices are for, or the price
 * screen offers a dropdown they cannot populate.
 *
 * TENANCY: the store is `OperatorStoreSelection::reportStoreId()` — never request input — and every
 * statement the directory runs names it. A posted market `{id}` is made safe by the directory's own
 * `where('store_id', …)`: a foreign id updates, deletes and defaults NOTHING and returns false, which
 * is why every action branches its flash on that bool rather than reporting success unconditionally.
 *
 * @see \App\Support\Commerce\MarketDirectory
 * @see \App\Support\Commerce\ShopperMarket  the one resolver that decides which market prices a basket
 */
class StoreMarketController extends Controller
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

        $markets = MarketDirectory::forStore($resolved);

        /* HOW MANY PRICES EACH MARKET CARRIES, so a merchant can see before deleting one that it is
           not an empty label.
           COUNTED IN PHP OVER ONE PLUCKED COLUMN, NOT WITH `selectRaw('COUNT(*)')`: this repository
           keeps a census of raw-SQL sites in `app/` (`RawQueryTenancyInventoryTest`,
           `BuilderRawQueryVisibilityTest`), and a grouped aggregate here would add one for a count a
           merchant screen can do in memory. The set is a single store's own price rows, bounded by
           its catalogue, and the statement names `store_id`. */
        $priceCounts = [];

        try {
            foreach (
                DB::table('price_lists')
                    ->where('store_id', $resolved)
                    ->whereNotNull('market_id')
                    ->pluck('market_id') as $marketId
            ) {
                $marketId = (int) $marketId;
                $priceCounts[$marketId] = ($priceCounts[$marketId] ?? 0) + 1;
            }
        } catch (\Throwable) {
            // No table or no column yet: every market simply shows no prices, which is true.
            $priceCounts = [];
        }

        return view('store_markets.index', [
            'markets' => $markets,
            'priceCounts' => $priceCounts,
        ]);
    }

    public function store(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $data = $request->validate([
            'name' => 'required|string|max:' . MarketDirectory::NAME_LIMIT,
            'code' => 'required|string|max:' . MarketDirectory::CODE_LIMIT,
            'is_default' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $wantsDefault = (bool) ($data['is_default'] ?? false);
        $wantsActive = (bool) ($data['is_active'] ?? true);

        /*
         * REFUSED RATHER THAN SILENTLY IGNORED. `makeDefault()` requires `is_active = 1` — the
         * default has to be a market a shopper can actually be priced in — so asking for a market
         * that is both the default and withdrawn produced a market that was NOT the default while
         * the screen said "Market saved." An independent review of this axis found it; the shipped
         * form cannot reach it (its own default for an unticked Active box is `true`), so this is a
         * hand-made POST, and naming the contradiction is cheaper than leaving a flash that lies.
         */
        if ($wantsDefault && ! $wantsActive) {
            return redirect()->route('store-markets.index')
                ->with('error', __('A withdrawn market cannot be the default one. Reopen it first, or save it without making it the default.'));
        }

        $id = MarketDirectory::create(
            $resolved,
            (string) $data['name'],
            (string) $data['code'],
            $wantsDefault,
            $wantsActive,
        );

        return $id > 0
            ? redirect()->route('store-markets.index')->with('success', __('Market saved.'))
            : redirect()->route('store-markets.index')->with('error', __('That market could not be saved. A market with the same handle may already exist in this store.'));
    }

    public function update(Request $request, $id)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $data = $request->validate([
            'name' => 'required|string|max:' . MarketDirectory::NAME_LIMIT,
            'is_active' => 'nullable|boolean',
        ]);

        $ok = MarketDirectory::update(
            $resolved,
            (int) $id,
            (string) $data['name'],
            (bool) ($data['is_active'] ?? false),
        );

        return $ok
            ? redirect()->route('store-markets.index')->with('success', __('Market updated.'))
            : redirect()->route('store-markets.index')->with('error', __('That market was not found in this store.'));
    }

    /** Make one market this store's default. Clears the flag from every other row of the same store. */
    public function makeDefault(Request $request, $id)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $ok = MarketDirectory::makeDefault($resolved, (int) $id);

        return $ok
            ? redirect()->route('store-markets.index')->with('success', __('Default market updated.'))
            : redirect()->route('store-markets.index')->with('error', __('That market was not found in this store, or it is not active.'));
    }

    public function destroy(Request $request, $id)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        // The directory returns this market's price rows to the store-wide rate rather than deleting
        // them; see MarketDirectory::delete(). A merchant's prices are not lost to tidying a list.
        $ok = MarketDirectory::delete($resolved, (int) $id);

        return $ok
            ? redirect()->route('store-markets.index')->with('success', __('Market removed. Any prices set for it now apply in every market.'))
            : redirect()->route('store-markets.index')->with('error', __('That market was not found in this store.'));
    }
}
