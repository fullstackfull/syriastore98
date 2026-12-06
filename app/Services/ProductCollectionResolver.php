<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\ProductCollectionPlacement;
use App\Support\Catalogue\CollectionKind;
use App\Support\Catalogue\CollectionRule;
use App\Support\Catalogue\CollectionSlot;
use App\Support\Catalogue\CollectionSort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `PRD-006` — THE ONE PLACE A COLLECTION BECOMES PRODUCTS, AND THE ONLY TENANCY CONTROL THERE IS.
 * =================================================================================================
 *
 *     PRD-006  مجموعات منتجات يدوية وذكية وربطها بالثيمات.
 *              Manual and smart product collections, linked to themes
 *
 * -------------------------------------------------------------------------------------------------
 * READ THIS BEFORE ADDING A SECOND READER
 * -------------------------------------------------------------------------------------------------
 *
 * `Product` registers `StoreScope` and is **NOT** in `config/tenancy.php`'s `scoped_models`, so
 * `StoreScope::isActiveFor()` short-circuits and the scope adds **no predicate for any principal**.
 * `getGlobalScopes()` answers `[StoreScope]` for it all the same, so checking that asks the wrong
 * question. `Product::find($id)` reaches every tenant's catalogue — that is the S19 cross-tenant
 * stock drain — and `ProductCollection` is in exactly the same position by the same deliberate
 * choice. `null_tenant => 'open'` then means nothing is added when no tenant resolves, which is
 * every storefront request.
 *
 * **So the `store_id` predicates written out below are the whole control.** Every statement in this
 * class names one, and every one is taken from the COLLECTION ROW or from a `$storeId` the caller
 * resolved — never from `$request->store_id`, which is not a tenant check but a comparison of the
 * caller's own two values and has produced four separate defects here.
 *
 * `tests/Feature/Commerce/ProductCollectionResolverTest` drives each predicate through a path that
 * would succeed without it: a membership row planted directly in the pivot naming a foreign
 * product, a rule naming another store's category, and a smart collection with NO rules — which
 * without a store predicate is every product on the platform.
 *
 * -------------------------------------------------------------------------------------------------
 * FAIL CLOSED ON AN UNRESOLVABLE TENANT — THE OPPOSITE OF THE GLOBAL SCOPE
 * -------------------------------------------------------------------------------------------------
 *
 * `StoreScope` must not blank a working storefront, so it adds nothing when no tenant resolves.
 * An EXPLICIT call is a statement of intent to isolate, so it must deny instead:
 * {@see forStore()} with a null, blank or non-numeric store answers ZERO rows. That is the same
 * asymmetry `BelongsToStore::scopeForStore()` documents, and it is deliberate on both sides.
 */
final class ProductCollectionResolver
{
    /**
     * Whether `PRD-006`'s tables are present.
     *
     * ALL THREE, not any: the migration's statements are not transactional (schema grammars here
     * inherit `$transactions = false`), so a lock-wait timeout halfway leaves a prefix. Every entry
     * point asks this first, which makes a half-run leave the feature simply ABSENT rather than
     * half-wired — the posture `OrderFulfilment::available()` already takes.
     */
    public static function available(): bool
    {
        /*
         * Memoised per process: three `hasTable()` round trips on every storefront page view is a
         * real cost. In a STATIC PROPERTY rather than a function-static, so {@see forget()} can
         * clear it — a `static $x` inside a method cannot be reset from outside, and a suite that
         * migrates and rolls back inside one process would otherwise carry the first answer into
         * every later test.
         */
        if (self::$available === null) {
            self::$available = Schema::hasTable('product_collections')
                && Schema::hasTable('product_collection_products')
                && Schema::hasTable('product_collection_placements');
        }

        return self::$available;
    }

    /** For a test or a console command that creates or drops the tables inside one process. */
    public static function forget(): void
    {
        self::$available = null;
    }

    /** The memo behind {@see available()}. Null means "not asked yet". */
    private static ?bool $available = null;

    /**
     * This store's collections, newest first. FAILS CLOSED on an unresolvable store.
     *
     * @param  int|string|null  $storeId
     */
    public static function forStore($storeId): Builder
    {
        $query = ProductCollection::query();

        if (! self::isResolvableStore($storeId)) {
            // Zero rows, not every row. An explicit call that cannot name its tenant must deny.
            return $query->whereRaw('1 = 0');
        }

        return $query->where('product_collections.store_id', (int) $storeId)
            ->orderByDesc('product_collections.id');
    }

    /** This store's collection with this id, or null. Never another store's. */
    public static function find($storeId, $id): ?ProductCollection
    {
        $key = filter_var($id, FILTER_VALIDATE_INT);

        // FILTER_VALIDATE_INT and not is_numeric: `is_numeric` accepts '5.9' and rejects '5abc',
        // while MySQL coerces '5abc' to row 5 in a `WHERE id = ?`.
        if ($key === false || ! self::isResolvableStore($storeId)) {
            return null;
        }

        return ProductCollection::query()
            ->where('product_collections.store_id', (int) $storeId)
            ->where('product_collections.id', $key)
            ->first();
    }

    /**
     * The products this collection selects, in its own order.
     *
     * @param  int|null  $limit  a storefront row shows a handful; null is every one
     */
    public static function products(ProductCollection $collection, ?int $limit = null): Collection
    {
        $query = self::productQuery($collection);

        if ($limit !== null && $limit > 0) {
            $query->limit($limit);
        }

        return $query->get();
    }

    /**
     * The query behind {@see products()}, for a caller that needs to paginate or count.
     *
     * THE STORE PREDICATE IS THE FIRST THING APPLIED AND IT COMES FROM THE COLLECTION ROW. Not from
     * `getCurrentStore()`, which is null on every storefront request and answers for the wrong
     * tenant for a merchant who also holds a shopper session; and not from request input.
     */
    public static function productQuery(ProductCollection $collection): Builder
    {
        $storeId = (int) $collection->store_id;

        $query = self::uncachedProducts()->where('products.store_id', $storeId);

        if ($storeId <= 0) {
            // A collection row with no store is not a tenant. Deny rather than disclose.
            return $query->whereRaw('1 = 0');
        }

        return $collection->isSmart()
            ? self::applySmartRules($query, $collection)
            : self::applyManualMembership($query, $collection);
    }

    /**
     * MANUAL — join the membership pivot, in the merchant's own order.
     *
     * The join carries its OWN store predicate as well as the product's. Belt and braces, and it is
     * not noise: a pivot row written before this service existed, or by an import, could name a
     * collection in one store and a product in another, and the two predicates disagree exactly
     * then. The pivot's unique key stops a duplicate, not a mismatch.
     */
    private static function applyManualMembership(Builder $query, ProductCollection $collection): Builder
    {
        $storeId = (int) $collection->store_id;

        $query->join('product_collection_products as pcp', function ($join) use ($collection, $storeId) {
            $join->on('pcp.product_id', '=', 'products.id')
                ->where('pcp.collection_id', '=', (int) $collection->id)
                ->where('pcp.store_id', '=', $storeId);
        })->select('products.*');

        $sort = CollectionSort::column((string) $collection->product_sort);

        return $sort === null
            ? $query->orderBy('pcp.position')->orderBy('products.id')
            : $query->orderBy($sort[0], $sort[1]);
    }

    /** SMART — the merchant's rules, re-evaluated on every read. */
    private static function applySmartRules(Builder $query, ProductCollection $collection): Builder
    {
        $rules = CollectionRule::clean($collection->rules);
        $any = CollectionRule::normaliseMatch($collection->rule_match) === CollectionRule::MATCH_ANY;

        if ($rules !== []) {
            /*
             * THE CLAUSES GO IN A NESTED GROUP, ALWAYS. With `any`, an un-grouped `orWhere` would
             * sit beside the store predicate at the top level and compile to
             * `store_id = A OR <rule>` — which is every matching product on the PLATFORM. That is
             * one missing closure from a cross-tenant leak, so the group is unconditional rather
             * than applied only in the `any` case: a conditional would be one `if` away from the
             * same defect, and the grouping costs nothing for `all`.
             */
            $query->where(function (Builder $group) use ($rules, $any) {
                foreach ($rules as $rule) {
                    $any
                        ? $group->orWhere(fn (Builder $clause) => self::applyRule($clause, $rule))
                        : $group->where(fn (Builder $clause) => self::applyRule($clause, $rule));
                }
            });
        }

        $sort = CollectionSort::column((string) $collection->product_sort)
            // `manual` has no meaning for a smart collection: there is no membership row to order
            // by. Fall back rather than return nothing.
            ?? CollectionSort::column(CollectionSort::NEWEST);

        return $query->orderBy($sort[0], $sort[1]);
    }

    /**
     * ONE RULE, AS A PREDICATE.
     *
     * The column is a KEY OF `CollectionRule::fields()` — it has already been through the safe-set
     * filter and is never the posted string. Every value is BOUND.
     *
     * @param  array{field: string, operator: string, value: string}  $rule
     */
    private static function applyRule(Builder $query, array $rule): Builder
    {
        $column = 'products.' . $rule['field'];
        $value = $rule['value'];

        return match ($rule['operator']) {
            'equals' => $query->where($column, $value),
            'not_equals' => $query->where($column, '!=', $value),
            'greater_than' => $query->where($column, '>', $value),
            'less_than' => $query->where($column, '<', $value),
            'at_least' => $query->where($column, '>=', $value),
            'at_most' => $query->where($column, '<=', $value),
            'contains', 'starts_with', 'ends_with' => self::whereLike(
                $query,
                $rule['field'],
                CollectionRule::likePattern($rule['operator'], $value),
                true
            ),
            'not_contains' => self::whereLike(
                $query,
                $rule['field'],
                CollectionRule::likePattern('contains', $value),
                false
            ),
            'has_tag' => self::whereTagged($query, $column, $value, true),
            'not_has_tag' => self::whereTagged($query, $column, $value, false),
            default => $query,
        };
    }

    /**
     * A `LIKE` WITH AN EXPLICIT `ESCAPE`, AND THE REASON IS A MEASURED ENGINE DIFFERENCE.
     * ---------------------------------------------------------------------------------------------
     *
     * `CollectionRule::likePattern()` escapes `%` and `_` so that a merchant searching for `50%`
     * gets the characters `50%` and not every product. **MySQL applies a backslash escape by
     * default; SQLite applies NONE**, so the clause has to be explicit or the suite and production
     * disagree — the P01-SEC-13 shape running backwards. And the escape character is
     * {@see CollectionRule::LIKE_ESCAPE}, which is `!` and not `\`, because the two engines need
     * DIFFERENT LITERAL TEXT for a backslash inside a string: that docblock has both measurements.
     *
     * WHY THIS IS A `whereRaw` AND WHY THAT IS NOT A HOLE. Laravel's builder has no way to attach
     * an `ESCAPE` to a `like`. The SQL is a CONSTANT chosen by `match`, the pattern is BOUND, and
     * the column is a key of `CollectionRule::fields()` — re-checked against that map HERE, at the
     * raw boundary, rather than trusted from the caller. CLAUDE.md's rule is to enumerate the SAFE
     * set rather than hunt for dangerous spellings; this is that check written twice, on purpose,
     * because the second one is the one standing next to the string concatenation.
     *
     * This fragment cannot widen a row set beyond its store: it is a filter, and the store
     * predicate ANDs with the whole rule group at the top level — `ProductCollectionResolverTest`'s
     * ruleless and foreign-category cases are what prove that.
     */
    private static function whereLike(Builder $query, string $field, string $pattern, bool $like): Builder
    {
        // DEFAULT DENY at the raw boundary. An undeclared field never reaches a concatenation.
        if (! array_key_exists($field, CollectionRule::fields())) {
            return $query->whereRaw('1 = 0');
        }

        $column = '`products`.`' . $field . '`';

        if (! in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            // SQLite and PostgreSQL quote an identifier with double quotes; MySQL with backticks.
            $column = '"products"."' . $field . '"';
        }

        return $like
            ? $query->whereRaw($column . " LIKE ? ESCAPE '" . CollectionRule::LIKE_ESCAPE . "'", [$pattern])
            : $query->whereRaw($column . " NOT LIKE ? ESCAPE '" . CollectionRule::LIKE_ESCAPE . "'", [$pattern]);
    }

    /**
     * MEMBERSHIP OF A COMMA-JOINED ID LIST, ON A COMMA BOUNDARY.
     *
     * `products.tag_id` holds `'2,1,3'` — the product editor reads it with
     * `explode(',', $product->tag_id)` — so a naive `LIKE '%1%'` matches tags 1, 11, 21 and 100.
     *
     * FOUR BOUND `LIKE`s AND NOT `FIND_IN_SET`, deliberately: `FIND_IN_SET` does not exist on
     * SQLite, so the suite could not drive this at all and the behaviour would only ever be seen in
     * production. A `whereRaw` with `CONCAT` versus `||` is the same problem wearing a raw-SQL
     * costume, and this repository counts dynamic raw SQL for a reason (`GAP-338`, `GAP-341`).
     * These four cover "the whole list", "the first entry", "the last entry" and "in the middle";
     * the id has already been through `FILTER_VALIDATE_INT`, so it holds no `%` or `_` to escape —
     * and `CollectionRule::likePattern()` would escape them if it ever did.
     */
    private static function whereTagged(Builder $query, string $column, string $id, bool $tagged): Builder
    {
        $clauses = static function (Builder $group) use ($column, $id) {
            $group->where($column, $id)
                ->orWhere($column, 'like', $id . ',%')
                ->orWhere($column, 'like', '%,' . $id)
                ->orWhere($column, 'like', '%,' . $id . ',%');
        };

        return $tagged
            ? $query->where($clauses)
            : $query->where(fn (Builder $group) => $group->whereNot($clauses)->orWhereNull($column));
    }

    /**
     * THE THEME LINK — the published collections placed in one slot of one theme, in order.
     *
     * TWO SWITCHES AND THE STRICTER WINS: the PLACEMENT may be off, and the COLLECTION may be
     * unpublished. A merchant who unpublishes a collection expects it to leave every shop front,
     * not to stay wherever a placement is still on — so the collection's own status is joined and
     * asked, rather than left for the caller.
     *
     * @return Collection<int, ProductCollectionPlacement>
     */
    public static function placements($storeId, string $themeId, string $slot): Collection
    {
        $slotToken = CollectionSlot::normalise($slot);

        if (! self::available() || ! self::isResolvableStore($storeId) || $slotToken === null) {
            return collect();
        }

        $theme = trim($themeId);

        if ($theme === '') {
            return collect();
        }

        return ProductCollectionPlacement::query()
            ->with('collection')
            ->where('product_collection_placements.store_id', (int) $storeId)
            ->where('product_collection_placements.theme_id', $theme)
            ->where('product_collection_placements.slot', $slotToken)
            ->where('product_collection_placements.status', 1)
            ->whereExists(function ($exists) use ($storeId) {
                $exists->selectRaw('1')
                    ->from('product_collections')
                    ->whereColumn('product_collections.id', 'product_collection_placements.collection_id')
                    ->where('product_collections.store_id', (int) $storeId)
                    ->where('product_collections.status', 1);
            })
            ->orderBy('product_collection_placements.position')
            ->orderBy('product_collection_placements.id')
            ->get();
    }

    /**
     * Everything one slot should render: each placement's heading and its products, in two queries
     * rather than N. The single call a theme makes.
     *
     * @return list<array{placement: ProductCollectionPlacement, heading: string, products: Collection}>
     */
    public static function slotContent($storeId, string $themeId, string $slot, int $limit = 8): array
    {
        $out = [];

        foreach (self::placements($storeId, $themeId, $slot) as $placement) {
            $collection = $placement->collection;

            if ($collection === null) {
                continue;
            }

            $out[] = [
                'placement' => $placement,
                'heading' => $placement->headingText(),
                'products' => self::products($collection, $limit),
            ];
        }

        return $out;
    }

    /**
     * THE ONE CALL A STOREFRONT VIEW MAKES, AND THE ONLY PLACE THE RENDERED THEME IS DECIDED FOR IT.
     *
     * `PRD-006`'s merchant side has shipped since 2026-12-05 and {@see slotContent()} was tested,
     * but **no storefront template rendered a placement** — measured by grep before this slice. A
     * merchant could place a collection in a slot and nothing appeared anywhere.
     *
     * -------------------------------------------------------------------------------------------
     * WHY THIS WRAPPER EXISTS AND THE VIEWS DO NOT PASS A THEME THEMSELVES
     * -------------------------------------------------------------------------------------------
     *
     * A placement is keyed on `theme_id`, so the lookup has to use the theme the page is REALLY
     * being rendered from — and for a store with no theme chosen that is **not** `stores.theme_id`.
     * `stores.theme_id` is NOT NULL and such a store carries the empty STRING, while
     * `ViewServiceProvider`'s composer renders it with `config('theme.active')` (`stylique`) and
     * `ProductCollectionController::installedThemes()` therefore always offers that slug to the
     * merchant. A view that passed `$store->theme_id` would look up placements under the empty
     * string and find none, silently, for exactly the stores whose merchants were offered the
     * default in the form.
     *
     * That rule — `theme_id` or else the configured default — is already written out in three
     * places (the composer, the theme middleware and `getThemeSetting()`), and `CLAUDE.md`'s
     * standing lesson is that a duplicated rule is only safe if something checks it. So the FOURTH
     * copy is here, behind one method, with `ProductCollectionStorefrontSlotTest` asserting a
     * themeless store resolves the default; the five include sites pass no theme at all and cannot
     * disagree with each other.
     *
     * THE STORE IS THE ROUTE'S OWN ROW. Every caller is a storefront view, where `$store` is the
     * row `ViewServiceProvider`'s composer resolved from the URL's slug. Never `getCurrentStore()`,
     * which reads the `web` guard: null for a shopper, and the WRONG store for a shopper who also
     * holds a merchant login. `$slot` is a constant written in the template, never request input.
     *
     * @param  mixed  $store  the storefront's own `$store`, or anything carrying `id` / `theme_id`
     * @return list<array{placement: ProductCollectionPlacement, heading: string, products: Collection}>
     */
    public static function slotContentFor($store, string $slot, int $limit = 8): array
    {
        if (! is_object($store) || empty($store->id)) {
            return [];
        }

        return self::slotContent($store->id, self::renderedTheme($store), $slot, $limit);
    }

    /**
     * The theme a storefront page for this store is really rendered from.
     *
     * See {@see slotContentFor()} for why this is not simply `theme_id`. A non-object or a store
     * with no theme both answer the configured default rather than the empty string, which is what
     * keeps the placement lookup aligned with the view that will render its products.
     *
     * @param  mixed  $store
     */
    public static function renderedTheme($store): string
    {
        $chosen = is_object($store) ? trim((string) ($store->theme_id ?? '')) : '';

        return $chosen !== '' ? $chosen : (string) config('theme.active', 'stylique');
    }

    /**
     * `Product::query()` WITH THE MODEL CACHE TURNED OFF, AND THIS IS A MEASURED DEFECT RATHER
     * THAN A PERFORMANCE PREFERENCE.
     * ---------------------------------------------------------------------------------------------
     *
     * `genealabs/laravel-model-caching` builds its key from the query's where clauses, and
     * `CacheKey::getNestedClauses()` writes `"-" . strtolower($where["type"])` for a nested group —
     * the type, and NOT the boolean that joins it. So a group of `A AND B` and a group of
     * `A OR B` produce the SAME KEY. Measured on 2026-12-05, two smart collections over one
     * catalogue, keys printed and compared byte for byte:
     *
     *     …-products.store_id_=_101-nested-nested-products.price_<_20-nested-products.name_like_%whale%_orderBy_products.name_asc
     *
     * identical for both, and the second collection was served the first's cached rows. The `all`
     * collection correctly matched nothing; the `any` collection, which must match two products,
     * answered NOTHING — and answered correctly the instant `flushCache()` ran between them.
     *
     * THAT IS A WRONG SHOP FRONT, not a slow one: a merchant's "Summer" row showing the products of
     * their "Clearance" row, on a public page, for the cache's lifetime. It is worse in production
     * than in the suite, because `CACHE_STORE=database` outlives the request while
     * `CACHE_STORE=array` dies with it.
     *
     * TURNING THE CACHE OFF FOR THIS QUERY IS THE NARROW FIX AND IS CORRECT ON ITS OWN MERITS: a
     * smart collection is a QUESTION re-asked on every read, so there is no stable row to cache,
     * and a manual one joins a pivot whose `sync()` writes fire no model event. Nothing else in the
     * codebase is changed, because the key builder is a vendored package and a repair there is a
     * decision for whoever owns the dependency — the finding is recorded here and pinned by
     * `tests/Feature/Commerce/ProductCollectionCacheTest`, which fails if the package is ever fixed
     * so that nobody carries this note longer than they have to.
     */
    private static function uncachedProducts(): Builder
    {
        $query = Product::query();

        // `disableModelCaching()` lives on the package's `CachedBuilder`. Guarded rather than
        // assumed: `Product` could stop being `Cachable`, and a hard call would then be a fatal on
        // every storefront page rather than a missing optimisation.
        return method_exists($query, 'disableModelCaching')
            ? $query->disableModelCaching()
            : $query;
    }

    // ---------------------------------------------------------------------------------------------
    // The write side. It is here, beside the read predicates, on purpose.
    // ---------------------------------------------------------------------------------------------

    /**
     * Of the ids handed in, the ones that really are this store's products — in the order given.
     *
     * THE WHOLE REASON THIS METHOD EXISTS is that `Product` is registered with `StoreScope` and is
     * NOT in `config/tenancy.php`'s `scoped_models`, so `Product::whereIn('id', $ids)` reaches
     * every tenant's catalogue and would happily confirm all of them. The predicate is written
     * out, and the store comes from the caller's own session rather than from the form.
     *
     * The ORDER is the caller's, because a manual collection's order is the merchant's
     * arrangement; `array_values(array_intersect(...))` would keep the table's order instead.
     *
     * @param  array<array-key, mixed>  $ids
     * @return list<int>
     */
    public static function ownedProductIds($storeId, array $ids): array
    {
        $wanted = [];

        foreach ($ids as $id) {
            $key = filter_var($id, FILTER_VALIDATE_INT);

            if ($key !== false && $key > 0 && ! in_array($key, $wanted, true)) {
                $wanted[] = $key;
            }
        }

        if ($wanted === [] || ! self::isResolvableStore($storeId)) {
            return [];
        }

        $owned = self::uncachedProducts()
            ->where('products.store_id', (int) $storeId)
            ->whereIn('products.id', $wanted)
            ->pluck('products.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return array_values(array_filter(
            $wanted,
            static fn (int $id): bool => in_array($id, $owned, true)
        ));
    }

    /**
     * Replace a collection's manual membership, keeping the caller's order as `position`.
     *
     * THE STORE COMES FROM THE COLLECTION ROW, not from a parameter and not from the session. The
     * row was already fetched through `find($storeId, $id)`, so by the time anything reaches here
     * the tenant question has been answered once, in one place; taking it again from the caller
     * would be a second chance to get it wrong.
     *
     * `sync()` and not a raw `DB::table()` write: the pivot rows are written through the relation
     * so the attached models' caches are flushed. `product_collection_products.store_id` is
     * written too — a pivot that only knew its two foreign keys could be read without a tenant
     * predicate, and that is exactly how a planted row becomes a cross-tenant read.
     *
     * @param  array<array-key, mixed>  $productIds
     * @return list<int> the ids actually attached
     */
    public static function syncMembership(ProductCollection $collection, array $productIds): array
    {
        $owned = self::ownedProductIds($collection->store_id, $productIds);

        $pivot = [];

        foreach ($owned as $position => $id) {
            $pivot[$id] = ['store_id' => (int) $collection->store_id, 'position' => $position];
        }

        $collection->products()->sync($pivot);

        return $owned;
    }

    /**
     * Of the rules handed in, the ones whose referenced row really belongs to this store.
     *
     * A rule naming another store's `category_id` selects nothing — the product query always
     * carries `products.store_id` — so this is not closing a product leak. It closes a NAME leak:
     * the edit form resolves each id to its label so the merchant can read their own rule back,
     * and an id from another tenant would print that tenant's category name on this merchant's
     * screen. `fieldsNamingAnotherRow()` says which fields can do it and `tableFor()` says where
     * to look; every other field passes through untouched.
     *
     * @param  list<array{field: string, operator: string, value: string}>  $rules
     * @return list<array{field: string, operator: string, value: string}>
     */
    public static function rulesNamingOwnRows($storeId, array $rules): array
    {
        if (! self::isResolvableStore($storeId)) {
            return [];
        }

        $kept = [];

        foreach ($rules as $rule) {
            $table = CollectionRule::tableFor((string) $rule['field']);

            if ($table === null) {
                $kept[] = $rule;

                continue;
            }

            $key = filter_var($rule['value'], FILTER_VALIDATE_INT);

            if ($key === false || $key <= 0) {
                continue;
            }

            $exists = DB::table($table)
                ->where('id', $key)
                ->where('store_id', (int) $storeId)
                ->exists();

            if ($exists) {
                $kept[] = $rule;
            }
        }

        return $kept;
    }

    /** A store id that can be compared. Blank, null and non-numeric all answer false — fail closed. */
    private static function isResolvableStore($storeId): bool
    {
        return $storeId !== null
            && $storeId !== ''
            && filter_var($storeId, FILTER_VALIDATE_INT) !== false
            && (int) $storeId > 0;
    }
}
