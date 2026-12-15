<?php

namespace App\Support\Commerce;

use Illuminate\Support\Facades\Session;

/**
 * `PRICE-002` — THE ONE SERVER-AUTHORITATIVE ANSWER TO "WHICH MARKET PRICES THIS BASKET".
 * =================================================================================================
 *
 * The measurement test this feature had to invert states the requirement in its own words, and this
 * class exists to meet it literally:
 *
 *   > the market is resolved by ONE server-authoritative function answering IDENTICALLY on the
 *   > catalogue page and at checkout. A market read from a delivery address is not that function:
 *   > the catalogue has no address.
 *
 * {@see current()} IS that function. Every priced surface calls it and nothing else: the catalogue,
 * the product page, the cart, the checkout total, the order that is finally written, and the
 * shopper-facing price explanation.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A SHOPPER-CHOSEN REGION AND NOT A DELIVERY COUNTRY OR A SEPARATE STOREFRONT
 * -------------------------------------------------------------------------------------------------
 * `GAP-186` left one question open — *is a market a shopper's chosen region, their delivery country,
 * or a separate storefront?* — and it is settled here under the delegated product authority, on the
 * evidence rather than on taste:
 *
 *   - A DELIVERY COUNTRY violates `J18` (*the same basket must produce the same financial result
 *     across every supported checkout and payment path*). The catalogue has no address, so a price
 *     shown on a product page and a price charged after an address is entered would differ for the
 *     same basket. That is precisely the class of defect `J18` exists to forbid.
 *   - A SEPARATE STOREFRONT needs a cross-store catalogue, which `CHAN-001` records as not built.
 *     Building one to answer a pricing question would be a second, larger programme.
 *   - A SHOPPER-CHOSEN REGION pinned to the basket is therefore the only option that satisfies `J18`
 *     with what exists: the choice is made before any price is read and does not change between the
 *     catalogue and the order, so every surface agrees by construction.
 *
 * And it is ONE currency. The traceability row warned that *a price per country under one currency,
 * or multi-currency pricing, which is a different programme and touches every money column* were
 * both readings of this row; the first is what is built. A market selects WHICH rate applies, never
 * which currency it is quoted in, so no money column changes meaning.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT MAKES IT SERVER-AUTHORITATIVE
 * -------------------------------------------------------------------------------------------------
 * The answer comes from exactly two places, in this order, and from NO request input:
 *
 *   1. the market this session has PINNED, written only by {@see choose()}, which refuses any id that
 *      is not one of THIS store's own active markets ({@see MarketDirectory::knows()}); and
 *   2. the store's default market, chosen by the merchant.
 *
 * A shopper cannot price a basket in a market by posting a parameter: a request value reaches this
 * class only through `choose()`, which validates it against the store and stores the RESULT, so the
 * worst a forged id achieves is no change at all. The pin is keyed BY STORE, so one browser session
 * shopping two stores carries two independent answers and neither leaks into the other.
 *
 * WHERE THERE IS NO SESSION (the `api/{slug}` storefront routes run without `StartSession`) the
 * answer is the store's default for every call — still one deterministic server-side answer, and
 * still unsteerable, because that path has no switcher to pin anything. A basket lives in one
 * channel, so a basket's catalogue read and its checkout read are both answered the same way.
 *
 * A STORE WITH NO MARKETS ANSWERS `null`, WHICH IS TODAY'S BEHAVIOUR EXACTLY. `null` means
 * store-wide: `PriceListReader` then matches only `market_id IS NULL` rows, i.e. every row that
 * exists today, and every stored configuration prices precisely as it did before this feature.
 *
 * @see \App\Support\Commerce\MarketDirectory  the merchant's market list
 * @see \App\Support\Commerce\PriceListReader  the reader that consults this
 */
final class ShopperMarket
{
    /** The session key holding this store's pinned market. Keyed by store; never a bare key. */
    public static function sessionKey(int $storeId): string
    {
        return 'store_syria.market.'.$storeId;
    }

    /**
     * THE one function. The market id that prices this basket, or `null` for store-wide.
     *
     * Answers identically on the catalogue page and at checkout because it reads neither the request
     * nor anything a later step supplies (no address, no shipping choice, no payment method) — only
     * the session pin and the merchant's default.
     */
    public static function current(int $storeId): ?int
    {
        if ($storeId <= 0) {
            return null;
        }

        $pinned = self::pinnedFor($storeId);

        /* STILL RE-VALIDATED ON EVERY READ, not only when it was written: a market that the merchant
           has since deleted or deactivated must stop pricing immediately, and a stale pin would
           otherwise keep charging a region's rate after the merchant withdrew it. */
        if ($pinned !== null && MarketDirectory::knows($storeId, $pinned)) {
            return $pinned;
        }

        return MarketDirectory::defaultFor($storeId);
    }

    /**
     * The market this session has pinned for the store, WITHOUT the default fallback — what the
     * switcher shows as selected. `null` means "the shopper has chosen nothing", which is not the
     * same statement as "no market applies".
     */
    public static function pinnedFor(int $storeId): ?int
    {
        if ($storeId <= 0) {
            return null;
        }

        try {
            $pinned = Session::get(self::sessionKey($storeId));
        } catch (\Throwable) {
            /* No session store on the request — the stateless storefront API. The default answers. */
            return null;
        }

        $pinned = (int) $pinned;

        return $pinned > 0 ? $pinned : null;
    }

    /**
     * Pin a market for this store, after proving it is one of the store's own active markets.
     *
     * Returns whether the choice was accepted. THE VALIDATION IS THE WHOLE POINT: this is the only
     * path by which a caller-supplied id reaches the pricing answer, so it is where a forged or
     * cross-tenant id is refused rather than stored.
     */
    public static function choose(int $storeId, int $marketId): bool
    {
        if ($storeId <= 0 || ! MarketDirectory::knows($storeId, $marketId)) {
            return false;
        }

        try {
            Session::put(self::sessionKey($storeId), $marketId);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /** Clear the pin, returning the shopper to the store's default market. */
    public static function forget(int $storeId): void
    {
        if ($storeId <= 0) {
            return;
        }

        try {
            Session::forget(self::sessionKey($storeId));
        } catch (\Throwable) {
            // Nothing to clear where there is no session.
        }
    }

    /** The name of the market pricing this basket, for a shopper-facing line. `null` when none. */
    public static function currentName(int $storeId): ?string
    {
        $id = self::current($storeId);

        if ($id === null) {
            return null;
        }

        return MarketDirectory::namesFor($storeId)[$id] ?? null;
    }
}
