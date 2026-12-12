<?php

namespace App\Support\Commerce;

use Illuminate\Support\Facades\DB;

/**
 * `PRICE-002` — THE MERCHANT-FACING CRUD OVER `price_lists`, IN ONE PLACE.
 * =================================================================================================
 *
 * Every `price_lists` write a merchant surface performs lives here, so the table's raw-SQL footprint
 * is confined to two files (this and `PriceListReader`) and its tenant predicate is auditable in one
 * place rather than copied across controller actions. `DB::table()` and not an Eloquent model, for
 * the reason `PriceListReader` gives (the `Cachable` stale-read hazard and the model-caching census).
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
    public static function create(int $storeId, int $productId, ?int $customerGroupId, float $unitPrice, int $priority = 0, bool $active = true): int
    {
        if ($storeId <= 0 || $productId <= 0 || $unitPrice <= 0.0) {
            return 0;
        }

        return (int) DB::table('price_lists')->insertGetId([
            'store_id' => $storeId,
            'product_id' => $productId,
            'variant_id' => 0,
            'customer_group_id' => ($customerGroupId !== null && $customerGroupId > 0) ? $customerGroupId : null,
            'unit_price' => $unitPrice,
            'is_active' => $active ? 1 : 0,
            'priority' => $priority,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Update the mutable fields of one row OF THIS STORE. The `store_id` in the WHERE is the tenant
     * control: a posted `{id}` that is not this store's matches nothing and changes nothing.
     */
    public static function update(int $storeId, int $id, float $unitPrice, int $priority, bool $active): bool
    {
        if ($storeId <= 0 || $id <= 0 || $unitPrice <= 0.0) {
            return false;
        }

        return DB::table('price_lists')
            ->where('store_id', $storeId)
            ->where('id', $id)
            ->update([
                'unit_price' => $unitPrice,
                'priority' => $priority,
                'is_active' => $active ? 1 : 0,
                'updated_at' => now(),
            ]) > 0;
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
