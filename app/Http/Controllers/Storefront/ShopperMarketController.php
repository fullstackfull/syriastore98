<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Support\Commerce\ShopperMarket;
use Illuminate\Http\Request;

/**
 * `PRICE-002` — THE SHOPPER CHOOSES WHICH MARKET THEY ARE SHOPPING IN.
 * =================================================================================================
 *
 * One POST. It pins a market for the store named by the ROUTE, after `ShopperMarket::choose()` has
 * proved the posted id is one of THAT store's own active markets.
 *
 * THE STORE COMES FROM THE ROUTE AND NOTHING ELSE (`getRouteStoreId()`), for the reason `CLAUDE.md`
 * §1 states and `P1-SEC-18 F4` measured: `getCurrentStore()` and `auth()->user()` read the DEFAULT
 * (`web`) guard, which is null for a shopper — and, for a shopper who also holds a panel login,
 * answers for THAT MERCHANT. A storefront handler that took its store from the session would let a
 * merchant-shopper pin a market belonging to their own store while browsing somebody else's.
 *
 * A POST AND NOT A GET, deliberately: it changes which price this session is quoted for every
 * product, so a GET would be both a CSRF door and a `StateChangingGetInventoryTest` entry. It is
 * covered by the `web` group's CSRF, like every other storefront form.
 *
 * NO PRICE IS COMPUTED HERE. The handler stores a choice; every price is still resolved by
 * `PriceListReader` from that choice on the next request, so this endpoint cannot set a price even
 * if it is driven with a forged id — the worst a forged id achieves is no change at all.
 *
 * NO `market_id` AT ALL MEANS "CLEAR THE CHOICE", which returns the shopper to the merchant's
 * default market rather than to no market: a store that has named a default has decided what an
 * undecided shopper pays, and ignoring it would price them differently from a first-time visitor.
 *
 * @see \App\Support\Commerce\ShopperMarket
 */
class ShopperMarketController extends Controller
{
    public function choose(Request $request, $storeSlug = null)
    {
        $storeId = (int) (getRouteStoreId() ?? 0);

        if ($storeId <= 0) {
            // An unknown slug. Back where they came from, with nothing changed.
            return redirect()->back();
        }

        $data = $request->validate([
            'market_id' => 'nullable|integer|min:1',
        ]);

        $marketId = isset($data['market_id']) ? (int) $data['market_id'] : 0;

        if ($marketId <= 0) {
            ShopperMarket::forget($storeId);

            return redirect()->back()->with('success', __('Showing prices for every region.'));
        }

        // `choose()` refuses an id that is not this store's own active market, so a forged or
        // cross-tenant value leaves the pin exactly as it was.
        if (! ShopperMarket::choose($storeId, $marketId)) {
            return redirect()->back()->with('error', __('That region is not available in this store.'));
        }

        return redirect()->back()->with('success', __('Showing prices for :market.', [
            'market' => (string) (ShopperMarket::currentName($storeId) ?? __('your region')),
        ]));
    }
}
