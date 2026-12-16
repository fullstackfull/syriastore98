<?php

namespace App\Support\Commerce;

use App\Support\Database\PriceListSchema;
use Illuminate\Support\Facades\DB;

/**
 * `PRICE-002` — THE MERCHANT-FACING CRUD OVER `store_markets`, IN ONE PLACE.
 * =================================================================================================
 *
 * A market is a region a merchant sells into and names for themselves ("Gulf", "الشام"). This class
 * is every write and every read of that list, so the table's raw-SQL footprint is confined to one
 * file and its tenant predicate is auditable in one place.
 *
 * `DB::table()` AND NOT AN ELOQUENT MODEL, for the two reasons `PriceListDirectory` gives and a
 * third of its own. (1) A `Cachable` model on a money path serves a pre-write row to a later read,
 * and this list decides which price applies. (2) `app/Models/` carries a census that asserts the
 * cached/not-cached split, so a model here would be a CLAUDE.md edit as well as a feature — and two
 * earlier workstreams met that and were right to choose a raw directory on the merits. (3) The
 * neighbouring half of this very vertical already works this way, and a second idiom inside one
 * feature is how a reader comes to believe there are two mechanisms.
 *
 * TENANCY — every statement names `store_id`, taken from the resolved store and never from request
 * input. `store_markets` is covered by no global scope, so `store_id` is both the read filter and
 * part of the WHERE on every write: a merchant cannot reach another store's market by posting its
 * id, because the row must be in the caller's store or the write affects nothing.
 *
 * It validates the SHAPE and takes no position on who may call it: `MarketController` gates
 * (operator → tenant owner → `Manage Product`) and resolves the store before any method here runs.
 *
 * @see \App\Support\Commerce\ShopperMarket   the one resolver that answers which market prices a basket
 * @see \App\Support\Commerce\PriceListReader the read seam the pricing engine consults
 */
final class MarketDirectory
{
    /** The longest a merchant-typed name and handle may be, matching the migration's columns. */
    public const NAME_LIMIT = 120;

    public const CODE_LIMIT = 40;

    /**
     * This store's markets, the default first and then by name, so a switcher renders in a stable
     * order and the row a shopper gets by doing nothing is the one at the top.
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    public static function forStore(int $storeId): \Illuminate\Support\Collection
    {
        if ($storeId <= 0) {
            return collect();
        }

        try {
            return DB::table('store_markets')
                ->where('store_id', $storeId)
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get();
        } catch (\Throwable) {
            /* The table is absent (a tree where this migration has not run). A store with no market
               list is exactly a store that prices store-wide, which is what every store did before
               this feature, so an empty list is the correct answer rather than an error. */
            return collect();
        }
    }

    /**
     * The markets a SHOPPER may be offered: active ones only.
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    public static function activeForStore(int $storeId): \Illuminate\Support\Collection
    {
        return self::forStore($storeId)->filter(fn ($row) => (bool) $row->is_active)->values();
    }

    /** Is this market one of THIS store's, and usable? The predicate every caller-supplied id meets. */
    public static function knows(int $storeId, int $marketId): bool
    {
        if ($storeId <= 0 || $marketId <= 0) {
            return false;
        }

        try {
            return DB::table('store_markets')
                ->where('store_id', $storeId)
                ->where('id', $marketId)
                ->where('is_active', 1)
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * IS THIS MARKET THIS STORE'S AT ALL — WITHDRAWN ONES INCLUDED. The ASSIGNMENT predicate.
     *
     * TWO PREDICATES, NOT ONE, AND THE SPLIT IS THE WHOLE POINT:
     *
     *   {@see knows()}      may this market PRICE a line or be PINNED by a shopper? Requires
     *                       `is_active = 1`, because a withdrawn market must stop pricing — that is
     *                       what withdrawing one means.
     *   {@see belongsTo()}  is this market one of this store's rows? Used where a merchant ASSIGNS a
     *                       market to a price row, which is a different question.
     *
     * COLLAPSING THEM LOCKED A MERCHANT OUT OF THEIR OWN PRICE ROW. With `knows()` on the update
     * door, a row whose market had since been withdrawn could not be saved AT ALL — not even to
     * change its price — because the market it already carried failed the active test and the
     * handler refused with *"that market is not in this store"*, which was not true either.
     *
     * THE TENANT PROPERTY IS IDENTICAL. Both name `store_id`, so neither admits another store's
     * market; the only thing dropped here is `is_active`, and a price row pointing at a withdrawn
     * market prices NOTHING until the market is reopened — `ShopperMarket::current()` can only ever
     * return an active id, so the reader never matches such a row. Assigning one is therefore a
     * merchant preparing a region they have closed, and it is inert until they reopen it.
     */
    public static function belongsTo(int $storeId, int $marketId): bool
    {
        if ($storeId <= 0 || $marketId <= 0) {
            return false;
        }

        try {
            return DB::table('store_markets')
                ->where('store_id', $storeId)
                ->where('id', $marketId)
                ->exists();
        } catch (\Throwable) {
            /* The table is absent, so this store has no markets and nothing belongs to it. Refusing
               is the safe direction: the caller then leaves the row's market alone. */
            return false;
        }
    }

    /**
     * The market a shopper is priced in before they choose anything — a guest included.
     *
     * `null` when the store has named no default, which is the state every store is in until a
     * merchant creates one. A null default means store-wide pricing, i.e. exactly today's behaviour.
     */
    public static function defaultFor(int $storeId): ?int
    {
        if ($storeId <= 0) {
            return null;
        }

        try {
            $row = DB::table('store_markets')
                ->where('store_id', $storeId)
                ->where('is_default', 1)
                ->where('is_active', 1)
                ->orderBy('id')
                ->first(['id']);
        } catch (\Throwable) {
            return null;
        }

        return $row === null ? null : (int) $row->id;
    }

    /** This store's market names by id, for rendering a row or a switcher. @return array<int, string> */
    public static function namesFor(int $storeId): array
    {
        $names = [];

        foreach (self::forStore($storeId) as $row) {
            $names[(int) $row->id] = (string) $row->name;
        }

        return $names;
    }

    /**
     * Create a market for this store. Returns the new id, or 0 when the shape is refused.
     *
     * The `code` is normalised to a lowercase handle, because it is a stable key a feed or an import
     * may name later and a merchant typing "Gulf " and "gulf" means one market, not two. The UNIQUE
     * index on (`store_id`, `code`) is what finally enforces that; this normalisation is what makes
     * the index agree with what the merchant meant.
     */
    public static function create(int $storeId, string $name, string $code, bool $isDefault = false, bool $active = true): int
    {
        $name = trim($name);
        $code = self::normaliseCode($code);

        if ($storeId <= 0 || $name === '' || $code === '') {
            return 0;
        }

        if (mb_strlen($name) > self::NAME_LIMIT || mb_strlen($code) > self::CODE_LIMIT) {
            return 0;
        }

        try {
            $exists = DB::table('store_markets')
                ->where('store_id', $storeId)
                ->where('code', $code)
                ->exists();

            if ($exists) {
                return 0;
            }

            $id = (int) DB::table('store_markets')->insertGetId([
                'store_id' => $storeId,
                'name' => $name,
                'code' => $code,
                'is_default' => false,
                'is_active' => $active,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable) {
            return 0;
        }

        /* SET THROUGH THE ONE METHOD THAT CLEARS THE OTHERS, rather than by writing `is_default`
           above: exactly one row per store may carry it, and a second writer of that column is how
           two defaults come to exist. */
        if ($id > 0 && $isDefault) {
            self::makeDefault($storeId, $id);
        }

        return $id;
    }

    /** Rename a market or change its active flag. The code is immutable: it is the stable handle. */
    public static function update(int $storeId, int $id, string $name, bool $active): bool
    {
        $name = trim($name);

        if ($storeId <= 0 || $id <= 0 || $name === '' || mb_strlen($name) > self::NAME_LIMIT) {
            return false;
        }

        try {
            return DB::table('store_markets')
                ->where('store_id', $storeId)
                ->where('id', $id)
                ->update([
                    'name' => $name,
                    'is_active' => $active,
                    'updated_at' => now(),
                ]) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Make this market the store's default, and clear the flag from every other row of the SAME
     * store in the same statement set.
     *
     * TWO WRITES, NOT ONE, AND THE ORDER IS THE CONTROL: clear first, then set. Setting first would
     * leave two defaults visible to any read that interleaved, and `defaultFor()` would answer
     * whichever the engine returned first — a store silently pricing in a market the merchant did not
     * choose. Both statements name `store_id`.
     */
    public static function makeDefault(int $storeId, int $id): bool
    {
        if ($storeId <= 0 || $id <= 0 || ! self::knows($storeId, $id)) {
            return false;
        }

        try {
            DB::table('store_markets')
                ->where('store_id', $storeId)
                ->update(['is_default' => false, 'updated_at' => now()]);

            return DB::table('store_markets')
                ->where('store_id', $storeId)
                ->where('id', $id)
                ->update(['is_default' => true, 'updated_at' => now()]) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Delete a market, and RETURN ITS PRICE ROWS TO THE STORE-WIDE RATE rather than leaving them
     * pointing at nothing.
     *
     * This is the fallback the migration's "no foreign key" note describes, written here where it can
     * be read and tested. A `price_lists` row whose market has gone becomes `market_id = NULL`, which
     * means *every market* — so the configured price keeps applying instead of vanishing. The
     * alternative, deleting those rows, would remove a merchant's prices as a side effect of tidying a
     * region list, and a constraint would simply refuse the delete and explain nothing.
     */
    public static function delete(int $storeId, int $id): bool
    {
        if ($storeId <= 0 || $id <= 0) {
            return false;
        }

        try {
            $deleted = DB::table('store_markets')
                ->where('store_id', $storeId)
                ->where('id', $id)
                ->delete();

            /*
             * THE SCHEMA PROBE IS LOAD-BEARING AND WAS MISSING, which an independent review of this
             * axis found. On a tree that carries `store_markets` but not `price_lists.market_id` —
             * the one-migration-apart state, which `2026_12_15_000100` and `_000200` make reachable
             * — this statement threw AFTER the delete above had already committed, the method
             * returned false, and `StoreMarketController::destroy()` flashed *"That market was not
             * found in this store"* about a market it had just removed. Every other site in this
             * class asks first; this one did not.
             *
             * The failure was inert rather than dangerous — `ShopperMarket::current()` can never
             * return a deleted id, so a price row left pointing at one simply stops matching — but
             * it told the merchant the opposite of what happened, which is its own defect.
             */
            if ($deleted > 0 && PriceListSchema::marketColumnExists()) {
                DB::table('price_lists')
                    ->where('store_id', $storeId)
                    ->where('market_id', $id)
                    ->update(['market_id' => null, 'updated_at' => now()]);
            }

            return $deleted > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /** A lowercase handle: letters, digits and single hyphens. */
    public static function normaliseCode(string $code): string
    {
        $code = strtolower(trim($code));
        $code = (string) preg_replace('/[^a-z0-9]+/', '-', $code);

        return trim($code, '-');
    }
}
