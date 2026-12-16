<?php

namespace App\Support\Commerce;

use App\Support\Database\PriceListSchema;
use Illuminate\Support\Facades\DB;

/**
 * `PRICE-002` — THE MERCHANT-FACING CRUD OVER `price_lists`, IN ONE PLACE.
 * =================================================================================================
 *
 * Every `price_lists` WRITE a merchant surface performs lives here, so its tenant predicate is
 * auditable in one place rather than copied across controller actions. `DB::table()` and not an
 * Eloquent model, for the reason `PriceListReader` gives (the `Cachable` stale-read hazard and the
 * model-caching census).
 *
 * THE TABLE'S RAW FOOTPRINT IS FOUR FILES, NOT TWO, and this sentence said two until an independent
 * review counted them: this one and `PriceListReader` (the read), plus `MarketDirectory::delete()`
 * (the market-withdrawal fallback, a WRITE) and `StoreMarketController::index()` (a per-market count
 * for the screen, a read). `RawQueryTenancyInventoryTest`'s `'price_lists' => [7, 0]` is the figure
 * that is actually asserted; a count written in prose is the duplicated-figure hazard this project
 * keeps measuring, so trust that row and not this paragraph.
 *
 * TENANCY — every statement names `store_id`, taken from the resolved store (never request input):
 * `price_lists` is not covered by any global scope, and `store_id` is both the read filter and part
 * of the WHERE on every write, so a merchant cannot touch another store's row by posting its id. A
 * write's own `where('store_id', $storeId)` is what makes a posted `{id}` safe — the row must be in
 * the caller's store or the update/delete affects nothing.
 *
 * It validates the SHAPE but takes no position on who may call it: `PriceListController` gates
 * (operator → tenant owner → `Manage Product`) and resolves the store before any method here runs.
 *
 * @see \App\Support\Commerce\PriceListReader   the read seam the pricing engine consults
 * @see \App\Http\Controllers\PriceListController
 */
final class PriceListDirectory
{
    /**
     * This store's price-list rows, newest first. A plain scoped read — product and segment NAMES
     * are resolved by the caller through Eloquent, so this statement stays a single-table select the
     * raw-query census can classify as a conjunctive store-scoped filter.
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    public static function forStore(int $storeId): \Illuminate\Support\Collection
    {
        if ($storeId <= 0) {
            return collect();
        }

        return DB::table('price_lists')
            ->where('store_id', $storeId)
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Create a price-list row for this store. Returns the new id, or 0 when the shape is refused.
     *
     * `$productId` must be one of THIS store's products and `$customerGroupId`, when given, one of
     * THIS store's segments — the caller verifies both against the resolved store before calling, so
     * a posted id that names another tenant's row cannot be stored here. `unit_price` must be
     * positive (the `J17` discipline: a 0 is "not configured", so storing one would be a row that
     * never applies).
     */
    public static function create(int $storeId, int $productId, ?int $customerGroupId, float $unitPrice, int $priority = 0, bool $active = true, ?int $marketId = null): int
    {
        if ($storeId <= 0 || $productId <= 0 || $unitPrice <= 0.0) {
            return 0;
        }

        $row = [
            'product_id' => $productId,
            'variant_id' => 0,
            'customer_group_id' => ($customerGroupId !== null && $customerGroupId > 0) ? $customerGroupId : null,
            'unit_price' => $unitPrice,
            'is_active' => $active ? 1 : 0,
            'priority' => $priority,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        /* THE MARKET IS WRITTEN ONLY WHERE THE COLUMN IS THERE. Naming it unconditionally would make
           every save on a tree without `2026_12_15_000200` throw instead of storing a price, which is
           a worse outcome than a row that applies in every market. Asked in one place, so this and
           the reader cannot disagree. */
        if (PriceListSchema::marketColumnExists()) {
            $row['market_id'] = ($marketId !== null && $marketId > 0) ? $marketId : null;
        }

        /* THE TENANT KEY IS NAMED IN THE STATEMENT ITSELF, not only inside `$row`, and that is a
           MEASUREMENT fix rather than a style one. `RawQueryTenancyInventoryTest` classifies a raw
           site by reading from the builder entry point to the first semicolon, so when the market
           axis moved this insert's columns into a `$row` variable -- needed because `market_id` is
           written conditionally -- `store_id` left that window and the census reported `price_lists`
           as carrying ONE rawly-unscoped site where there are none. The predicate was never absent;
           it had become invisible to the instrument. Satisfying the census with a comment naming the
           column would be the comment-census trap CLAUDE.md §3 records, so the column is spelled in
           the call instead, which is what the census asks for in so many words: *"a NEW site needs an
           explicit `store_id` predicate written at the call site"*.

           AND THE FIRST DRAFT OF THIS VERY COMMENT TRIPPED THE OTHER HALF OF THAT TRAP, which is why
           the entry point is described here rather than spelled. It wrote the builder call literally,
           and `codeLines()` skips a line only when its FIRST non-space character is `*`, `//`, `/*`
           or `#` -- so a continuation line of a block comment in this codebase's own house style IS
           read as code. The app-wide entry-point total moved 588 -> 589 on a comment. Measured, not
           reasoned: the count returned to 588 when the literal left this sentence. */
        return (int) DB::table('price_lists')->insertGetId(['store_id' => $storeId] + $row);
    }

    /**
     * Update the mutable fields of one row OF THIS STORE. The `store_id` in the WHERE is the tenant
     * control: a posted `{id}` that is not this store's matches nothing and changes nothing.
     */
    public static function update(int $storeId, int $id, float $unitPrice, int $priority, bool $active, int|false|null $marketId = false): bool
    {
        if ($storeId <= 0 || $id <= 0 || $unitPrice <= 0.0) {
            return false;
        }

        $changes = [
            'unit_price' => $unitPrice,
            'priority' => $priority,
            'is_active' => $active ? 1 : 0,
            'updated_at' => now(),
        ];

        /* `false` MEANS "LEAVE THE MARKET ALONE" AND `null` MEANS "SET IT TO EVERY MARKET", which are
           two different instructions and would collapse into one if the parameter were plain `?int`.
           A caller that does not mention the market (an older call site, a form without the field)
           must not silently move a region's price to every region. */
        if ($marketId !== false && PriceListSchema::marketColumnExists()) {
            $changes['market_id'] = ($marketId !== null && $marketId > 0) ? $marketId : null;
        }

        return DB::table('price_lists')
            ->where('store_id', $storeId)
            ->where('id', $id)
            ->update($changes) > 0;
    }

    /** Delete one row OF THIS STORE. The `store_id` WHERE is the tenant control, as for update(). */
    public static function delete(int $storeId, int $id): bool
    {
        if ($storeId <= 0 || $id <= 0) {
            return false;
        }

        return DB::table('price_lists')
            ->where('store_id', $storeId)
            ->where('id', $id)
            ->delete() > 0;
    }
}
