<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `PRD-005` — COMPLEMENTARY PRODUCTS («منتجات مكملة»). THE ONLY READER AND WRITER OF
 * `product_complements`.
 * =================================================================================================
 *
 * The requirement and what was there before it are in
 * `database/migrations/2026_12_05_000300_create_product_complements_table.php`'s header. In one
 * line: the only "goes together" surface in the product is `packages/workdo/FrequentlyProduct`'s
 * strip, whose members are `inRandomOrder()` over the same category, so a merchant cannot say that
 * THIS product goes with THAT one. Here they can.
 *
 * -------------------------------------------------------------------------------------------------
 * NO MODEL, AND THE REASON IS NOT THE CENSUS
 * -------------------------------------------------------------------------------------------------
 *
 * This class takes the shape of `App\Services\OrderFulfilment` (`ORD-008`): a plain builder over
 * one table with `store_id` named in **every** statement, and no Eloquent model. Two reasons, in
 * this order:
 *
 *   1. **A table with no model has no stale-read hazard.** `CLAUDE.md` records that a raw write
 *      leaves Eloquent reads — route-model binding included — serving the pre-write row under
 *      `CACHE_STORE=array`, three measured false readings. That hazard exists because a model's
 *      reads are cached; it cannot arise for a table nothing reads through a model. The rows here
 *      are a short ordered list read once per page, so a model would buy nothing and cost that.
 *   2. The model census (`CLAUDE.md` §1) is the second reason, stated rather than hidden: a new
 *      file in `app/Models/` obliges an edit to an instruction file this workstream does not own.
 *      It is NOT the reason on its own — making something a non-model to dodge a census would be
 *      the evasion that paragraph forbids — and the first reason stands without it.
 *
 * `Product` IS read through Eloquent, because the storefront needs real `Product` instances for
 * `<x-product-card>` and because `Product` is `Cachable`, so that read is the cheap one.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TENANCY RULE, WHICH IS THE WHOLE OF THIS CLASS'S DANGER
 * -------------------------------------------------------------------------------------------------
 *
 * `Product` registers `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so the
 * scope adds **no predicate for any principal** — `Product::find($id)` reaches every tenant's
 * catalogue (the S19 stock drain, `GAP-242`, `GAP-243`). `null_tenant => 'open'` adds nothing when
 * no tenant resolves either. So:
 *
 *   - every statement in this file names `store_id` explicitly;
 *   - the store id is supplied by the CALLER from the authenticated principal (`getCurrentStore()`
 *     on the merchant side) or from the ROUTE'S OWN STORE (`getStore($slug)` on the storefront
 *     side), never from `$request->store_id`, which is not a tenant check but a comparison of the
 *     caller's own two values;
 *   - a null or unparseable store resolves NOTHING rather than everything. Both read methods
 *     return an empty list and both write methods refuse. That is the `null_tenant => 'open'`
 *     failure mode written out by hand, and `ProductComplementsTest` drives it.
 *
 * **THE WRITE SIDE ASKS ABOUT THE ROW, NOT ABOUT THE VALUE.** {@see add()} looks the candidate up
 * with NO store filter and then compares the row's own `store_id`, which is the question
 * `.claude/skills/store-syria-laravel-tenancy` §4 says to ask: a `where('store_id', $storeId)`
 * that finds nothing cannot tell "no such product" from "another tenant's product", and under
 * MySQL's default collation a value comparison is not the engine's comparison either.
 *
 * **AND THE READ SIDE DOES NOT TRUST THE WRITE SIDE.** {@see forStorefront()} and
 * {@see chosenFor()} both JOIN `products` and re-apply `products.store_id`, so a row written
 * before this guard existed — or by anything else that ever reaches this table — cannot put
 * another tenant's product on a shop front. That is the lesson of `PRD-005`'s own fixed-bundle
 * half, where the write side was guarded first and an unscoped READ still rendered historical
 * rows on a **public** page for another two days.
 */
final class ProductComplements
{
    public const TABLE = 'product_complements';

    /**
     * The ceiling on suggestions per product.
     *
     * A LIMIT RATHER THAN NONE, because this list renders on a public page: without one, a bulk
     * write could put an unbounded number of product cards on a product page, and the cost lands
     * on every shopper. Twelve is four rows of three on the storefront grid. It is enforced in
     * {@see add()} and asserted; it is NOT enforced on READ, so a store that somehow holds more
     * still renders all of them rather than silently losing a merchant's row.
     */
    public const MAX_PER_PRODUCT = 12;

    /** Outcome vocabulary. Each is a distinct FACT, so a refusal can be asserted by its reason. */
    public const ADDED = 'added';
    public const REMOVED = 'removed';
    public const REORDERED = 'reordered';
    public const UNAVAILABLE = 'unavailable';
    public const BAD_REQUEST = 'bad_request';
    public const NOT_THIS_STORE = 'not_this_store';
    public const ITSELF = 'itself';
    public const ALREADY_CHOSEN = 'already_chosen';
    public const FULL = 'full';
    public const NOT_CHOSEN = 'not_chosen';

    /**
     * Is the feature wired at all?
     *
     * The migration is one `CREATE TABLE`, so "absent" and "present" are the only states a partial
     * run can leave. Every entry point asks this first, exactly as `OrderFulfilment::available()`
     * leaves `ORD-008` simply absent where its table has not been created: the merchant screen
     * refuses with its own reason, the storefront section renders nothing, and no other order,
     * stock or price path behaves differently.
     */
    public static function available(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * The merchant's chosen complements for a product, in their order.
     *
     * Returns one entry per stored row: `['id' => <row id>, 'product_id' => <complement>,
     * 'name' => <product name or null>, 'status' => <0|1|null>, 'position' => <int>]`.
     *
     * A LEFT JOIN, deliberately. The merchant must be able to SEE and REMOVE a row whose target no
     * longer resolves — a product they deleted, or a historical row naming another tenant's
     * product — and an inner join would hide it from the only screen that can clear it. The
     * `products.store_id` predicate is on the JOIN rather than on the WHERE for the same reason:
     * a foreign target yields a null name instead of removing the row from the list.
     *
     * @return list<array<string, mixed>>
     */
    public static function chosenFor($storeId, $productId): array
    {
        $store = self::id($storeId);
        $product = self::id($productId);

        if (! self::available() || $store === null || $product === null) {
            return [];
        }

        return DB::table(self::TABLE)
            ->leftJoin('products', function ($join) use ($store) {
                $join->on('products.id', '=', self::TABLE . '.complement_product_id')
                    ->where('products.store_id', '=', $store);
            })
            ->where(self::TABLE . '.store_id', $store)
            ->where(self::TABLE . '.product_id', $product)
            ->orderBy(self::TABLE . '.position')
            ->orderBy(self::TABLE . '.id')
            ->get([
                self::TABLE . '.id as id',
                self::TABLE . '.complement_product_id as product_id',
                self::TABLE . '.position as position',
                'products.name as name',
                'products.status as status',
            ])
            ->map(static fn ($row): array => [
                'id' => (int) $row->id,
                'product_id' => (int) $row->product_id,
                'position' => (int) $row->position,
                'name' => $row->name === null ? null : (string) $row->name,
                'status' => $row->status === null ? null : (int) $row->status,
            ])
            ->all();
    }

    /**
     * What a shopper sees: this store's PUBLISHED complements for this product, in the merchant's
     * order, as real `Product` models.
     *
     * Three filters and each one is a separate fact:
     *   - `product_complements.store_id` — the row belongs to the store whose page this is;
     *   - `products.store_id` — and so does its TARGET. Defence in depth; see the class header;
     *   - `products.status = 1` — an unpublished product is not offered to a shopper. Without
     *     this, withdrawing a product from sale would leave it advertised on every page that
     *     suggested it, with a card whose link 404s.
     *
     * @return list<Product>
     */
    public static function forStorefront($storeId, $productId): array
    {
        $store = self::id($storeId);
        $product = self::id($productId);

        if (! self::available() || $store === null || $product === null) {
            return [];
        }

        $ordered = DB::table(self::TABLE)
            ->where('store_id', $store)
            ->where('product_id', $product)
            ->orderBy('position')
            ->orderBy('id')
            ->pluck('complement_product_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if ($ordered === []) {
            return [];
        }

        /*
         * Eloquent, so the cards get real models — and `whereIn` on the ids the merchant chose,
         * with the store predicate written out, because `Product` is outside `scoped_models`.
         */
        $products = Product::query()
            ->where('products.store_id', $store)
            ->where('products.status', 1)
            ->whereIn('products.id', $ordered)
            ->get()
            ->keyBy('id');

        $out = [];

        foreach ($ordered as $id) {
            if ($products->has($id)) {
                $out[] = $products->get($id);
            }
        }

        return $out;
    }

    /**
     * The picker's options: this store's other products that are not already chosen.
     *
     * `id => name`, ordered by name. Scoped to the store, excludes the parent, and excludes what is
     * already on the list so a merchant cannot be shown an option whose only outcome is
     * {@see ALREADY_CHOSEN}.
     *
     * @return array<int, string>
     */
    public static function candidatesFor($storeId, $productId, int $limit = 300): array
    {
        $store = self::id($storeId);
        $product = self::id($productId);

        if ($store === null || $product === null) {
            return [];
        }

        $taken = self::available()
            ? DB::table(self::TABLE)
                ->where('store_id', $store)
                ->where('product_id', $product)
                ->pluck('complement_product_id')
                ->map(static fn ($id): int => (int) $id)
                ->all()
            : [];

        $query = Product::query()
            ->where('products.store_id', $store)
            ->where('products.id', '!=', $product);

        if ($taken !== []) {
            $query->whereNotIn('products.id', $taken);
        }

        return $query->orderBy('products.name')
            ->limit($limit)
            ->pluck('products.name', 'products.id')
            ->map(static fn ($name): string => (string) $name)
            ->all();
    }

    /**
     * Add one suggestion. Returns a reason from the vocabulary above — never a bare boolean,
     * because "refused" is four different facts here and a screen that cannot tell them apart
     * cannot say anything useful to a merchant.
     *
     * THE ORDER OF THE CHECKS IS PART OF THE CONTRACT and a test drives each limb:
     *   1. the table exists;
     *   2. both ids parse as positive integers (`filter_var`, not `is_numeric`: that accepts
     *      `'5.9'` and rejects `'5abc'`, while MySQL coerces `'5abc'` to row 5);
     *   3. the parent is this store's product;
     *   4. the candidate is not the parent — a product cannot complement itself;
     *   5. **the candidate ROW's own `store_id` is this store** — asked of the row, not of the
     *      value, so another tenant's product is refused with its own reason rather than being
     *      indistinguishable from a typo;
     *   6. it is not already chosen;
     *   7. the list is not full.
     */
    public static function add($storeId, $productId, $candidateId): string
    {
        if (! self::available()) {
            return self::UNAVAILABLE;
        }

        $store = self::id($storeId);
        $product = self::id($productId);
        $candidate = self::id($candidateId);

        if ($store === null || $product === null || $candidate === null) {
            return self::BAD_REQUEST;
        }

        if (! self::isProductOfStore($product, $store)) {
            return self::BAD_REQUEST;
        }

        if ($candidate === $product) {
            return self::ITSELF;
        }

        if (! self::isProductOfStore($candidate, $store)) {
            return self::NOT_THIS_STORE;
        }

        $existing = DB::table(self::TABLE)
            ->where('store_id', $store)
            ->where('product_id', $product)
            ->get(['complement_product_id', 'position']);

        foreach ($existing as $row) {
            if ((int) $row->complement_product_id === $candidate) {
                return self::ALREADY_CHOSEN;
            }
        }

        if ($existing->count() >= self::MAX_PER_PRODUCT) {
            return self::FULL;
        }

        $next = 1 + (int) $existing->max('position');

        DB::table(self::TABLE)->insert([
            'store_id' => $store,
            'product_id' => $product,
            'complement_product_id' => $candidate,
            'position' => $next,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return self::ADDED;
    }

    /**
     * Remove one suggestion, by the TARGET product's id.
     *
     * Keyed on the pair and not on the row id: the pair is what the merchant sees and what the
     * unique key enforces, and a row id in a form is one more identifier to check. The three
     * predicates are the store, the parent and the target, so a crafted post naming another
     * store's row deletes nothing.
     */
    public static function remove($storeId, $productId, $candidateId): string
    {
        if (! self::available()) {
            return self::UNAVAILABLE;
        }

        $store = self::id($storeId);
        $product = self::id($productId);
        $candidate = self::id($candidateId);

        if ($store === null || $product === null || $candidate === null) {
            return self::BAD_REQUEST;
        }

        $deleted = DB::table(self::TABLE)
            ->where('store_id', $store)
            ->where('product_id', $product)
            ->where('complement_product_id', $candidate)
            ->delete();

        return $deleted > 0 ? self::REMOVED : self::NOT_CHOSEN;
    }

    /**
     * Write the merchant's order.
     *
     * `$positions` is `complement_product_id => position`, straight off the screen's number
     * inputs. Every key and value is parsed, every statement names the store and the parent, and a
     * key that is not already on this product's list is IGNORED rather than inserted — a reorder
     * form must not be an add door, which is the shape that let a settings writer take every
     * posted name.
     */
    public static function reorder($storeId, $productId, $positions): string
    {
        if (! self::available()) {
            return self::UNAVAILABLE;
        }

        $store = self::id($storeId);
        $product = self::id($productId);

        if ($store === null || $product === null || ! is_array($positions)) {
            return self::BAD_REQUEST;
        }

        $known = DB::table(self::TABLE)
            ->where('store_id', $store)
            ->where('product_id', $product)
            ->pluck('complement_product_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        foreach ($positions as $complementId => $position) {
            $complement = self::id($complementId);
            $value = filter_var($position, FILTER_VALIDATE_INT);

            if ($complement === null || $value === false || $value < 0) {
                continue;
            }

            if (! in_array($complement, $known, true)) {
                continue;
            }

            DB::table(self::TABLE)
                ->where('store_id', $store)
                ->where('product_id', $product)
                ->where('complement_product_id', $complement)
                ->update([
                    'position' => min($value, 65535),
                    'updated_at' => now(),
                ]);
        }

        return self::REORDERED;
    }

    /** How many suggestions this product carries. */
    public static function countFor($storeId, $productId): int
    {
        $store = self::id($storeId);
        $product = self::id($productId);

        if (! self::available() || $store === null || $product === null) {
            return 0;
        }

        return (int) DB::table(self::TABLE)
            ->where('store_id', $store)
            ->where('product_id', $product)
            ->count();
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * Does this id name a product of this store?
     *
     * SCOPED AT THE CALL SITE. This read was unfiltered until integration 2026-12-05, on a stated
     * rationale an independent review refuted: the docblock said an unfiltered lookup kept "no such
     * product" distinguishable from "another tenant's product", which {@see add()} would refuse with
     * its own reason. **`add()` collapses them anyway** — it answers `NOT_THIS_STORE` whenever this
     * method is false, which is equally true of an absent row, no outcome in the vocabulary
     * distinguishes the two, and no test asserted the distinction. The collation half of the
     * rationale did not apply either: `products.store_id` is `unsignedBigInteger` and the
     * comparison was integer, not string.
     *
     * So the filter is free. It gives the IDENTICAL answer in all four states — own product,
     * foreign product, absent id, orphan `store_id IS NULL` — and the `where($col, null)` →
     * `whereNull()` trap cannot apply, because `$storeId` is a non-null positive int by the time
     * any caller reaches here ({@see id()}, plus the controller's own null guard). `Product` is
     * outside `scoped_models` and adds no predicate for any principal, so writing the predicate
     * here is the only thing that scopes it.
     */
    private static function isProductOfStore(int $productId, int $storeId): bool
    {
        return DB::table('products')
            ->where('store_id', $storeId)
            ->where('id', $productId)
            ->exists();
    }

    /** A positive integer, or null. `filter_var`, never `is_numeric` — see {@see add()}. */
    private static function id($value): ?int
    {
        if (is_string($value)) {
            $value = trim($value);
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return $parsed === false || $parsed <= 0 ? null : $parsed;
    }
}
