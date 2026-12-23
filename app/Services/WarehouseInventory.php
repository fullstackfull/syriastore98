<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * `INV-001` / `INV-002` / `INV-009` — THE WAREHOUSE DIMENSION ON STOCK.
 *
 * The approved decisions, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md`
 * §04-B (المخزون والمستودعات):
 *
 *     INV-001  مستودع افتراضي واحد مع إمكانية تعدد المستودعات.
 *              One default warehouse, with multi-warehouse capability
 *     INV-002  مصدر موحد للكميات الفعلية والمحجوزة والمتاحة.
 *              A single source for actual, reserved and available quantities
 *     INV-009  عدم اعتبار المخزون السالب متاحاً للبيع الفوري.
 *              Negative stock is not available for immediate sale
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE ONE INVARIANT EVERYTHING HERE PRESERVES
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 *     Σ(breakdown quantities) === products.product_stock   (or product_variants.stock)
 *
 * because the DEFAULT warehouse's figure is the REMAINDER and not a stored number:
 *
 *     default = total − Σ(allocations at this store's named warehouses)
 *
 * `products.product_stock` therefore remains the **single authoritative sellable total**, which is
 * both `INV-002`'s "single source" for the actual quantity and `ARCH-002`'s «عدم تكرار محركات
 * ... المخزون ...» / *no duplicate inventory engine*. A table that stored the default's figure too
 * could disagree with `product_stock`, and once two numbers can disagree something has to reconcile
 * them — which is the parallel engine `ARCH-002` and `EX-002` forbid.
 *
 * **OVERSELL BEHAVIOUR IS UNTOUCHED.** `ProductStockService`'s conditional
 * `UPDATE ... WHERE product_stock >= ?` is still the only thing that decides whether a sale may
 * proceed, and its predicate still names `product_stock`. Nothing here is consulted to refuse a
 * sale. This dimension answers **where the units are**, never **whether they may be sold** — which
 * is why adding it cannot change what any shopper is charged or whether any order is accepted.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY RAW `DB::table()` AND NO ELOQUENT MODEL
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Two independent reasons that happen to agree, which is the comfortable case:
 *
 *   1. **MEASURED BLOCKER.** `tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest::
 *      test_claude_md_states_the_measured_totals` asserts that CLAUDE.md contains the literal
 *      `"<N> of the <M> models"` where M is `count(glob('app/Models/*.php'))`. **Any** new file
 *      there turns a required CI test red, and this workstream may not edit CLAUDE.md. Putting a
 *      model in a subdirectory would evade that census, which is the one thing this project
 *      forbids doing to a ratchet.
 *   2. **ON THE MERITS, THE SAME ANSWER.** Most models in `app/Models` are `Cachable` (CLAUDE.md
 *      carries the measured figure; do not restate it here). This table is read on the checkout
 *      path *immediately after* a stock write, and a `Cachable` model would serve the pre-write row
 *      — CLAUDE.md's three measured false readings. `App\Services\StockMovement` and
 *      `App\Services\ReturnInspection` are raw services for exactly this reason.
 *
 * Neither table is in `config/tenancy.php`'s `scoped_models`, so **no global scope would supply a
 * predicate even if a model existed**, and `null_tenant => 'open'` means none is added when no
 * tenant resolves. **Every statement below names `store_id`**, and every store id arrives as an
 * argument derived from an authenticated principal or from the product row itself — never from
 * request input. `ServiceLayerRawQueryInventoryTest` ratchets that property for this whole
 * directory.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * FAILURE POSTURE: THIS CLASS NEVER BREAKS A CHECKOUT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * {@see available()} answers false where the tables do not exist — which is production until an
 * owner runs the migration — and every order-path entry point checks it first. {@see sourceFrom()}
 * returns 0 rather than throwing on any database trouble, for the reason
 * `StockMovement::record()`'s docblock gives: the stock write has already happened by the time it
 * is called, so raising here would turn a successful order into an error after money may have been
 * taken. **The degraded state is CONSISTENT, not merely survivable:** a sourcing write that does
 * not happen leaves the units attributed to the default's remainder, which is a true statement
 * about a store that has not recorded otherwise, and the invariant above still holds exactly.
 */
class WarehouseInventory
{
    public const WAREHOUSES = 'warehouses';
    public const ALLOCATIONS = 'product_warehouse_stock';

    /** This codebase's own spelling for "the product itself, not a variant". */
    public const NO_VARIANT = 0;

    /** {@see allocate()} outcomes. A refusal names its reason; a caller may print it. */
    public const ALLOCATED = 'allocated';
    public const REFUSED_NEGATIVE = 'refused_negative';
    public const REFUSED_BEYOND_TOTAL = 'refused_beyond_total';
    public const REFUSED_FOREIGN_WAREHOUSE = 'refused_foreign_warehouse';
    public const REFUSED_FOREIGN_PRODUCT = 'refused_foreign_product';
    public const REFUSED_UNAVAILABLE = 'refused_unavailable';

    /**
     * The DEFAULT warehouse holds the derived remainder, so it has no allocation row to set.
     *
     * **THIS REFUSAL IS A DEFECT FOUND IN THIS CLASS'S OWN FIRST FORM**, while enumerating what a
     * mutation could break. {@see breakdownFor()} computes the default's figure as
     * `total − Σ(allocations)`; a row FOR the default would be inside that sum, so the default's
     * figure would be reduced by its own allocation and the breakdown would sum to
     * `total − (that row)`. Measured: total 100, 30 allocated to the default, breakdown summed to
     * **70**. The one invariant this design rests on, broken by a merchant typing into the wrong
     * box. Pinned by `WarehouseDimensionTest::test_allocating_to_the_default_warehouse_is_refused`.
     */
    public const REFUSED_DEFAULT_WAREHOUSE = 'refused_default_warehouse';

    /**
     * `INV-003`: a transfer whose source does not hold the quantity asked for. Nothing moved.
     *
     * DISTINCT FROM {@see REFUSED_BEYOND_TOTAL}, which `allocate()` answers when a merchant types a
     * figure that would make the explicit allocations exceed the product's own stock. This one is
     * about the SOURCE side of a move: the depot holds 7 and the merchant asked to move 10.
     * Collapsing them would tell a merchant their total is wrong when their lorry is.
     */
    public const REFUSED_BEYOND_HELD = 'refused_beyond_held';

    /** `INV-003`: a transfer from a warehouse to itself. Not an error to swallow silently. */
    public const REFUSED_SAME_WAREHOUSE = 'refused_same_warehouse';

    /**
     * Are both tables installed?
     *
     * **THIS IS THE METHOD THAT MAKES THE WHOLE CHANGE SAFE IN PRODUCTION.** The migration is
     * development-and-test only, so in production neither table exists and every entry point here
     * returns its empty answer without touching the database beyond this check. No caller may infer
     * anything from a false answer except "there is no dimension recorded"; in particular nothing
     * may refuse a sale on it.
     *
     * Deliberately not memoised, matching `StockMovement::available()`. A static memo would outlive
     * a test's schema and is the "memoised container bindings" pollution this project's
     * systematic-debugging notes name; the cost is a question for a measurement, not a guess.
     */
    public static function available(): bool
    {
        try {
            return Schema::hasTable(self::WAREHOUSES) && Schema::hasTable(self::ALLOCATIONS);
        } catch (\Throwable $theSchemaIsUnreadable) {
            return false;
        }
    }

    /**
     * `INV-001`: this store's warehouses, in automatic-selection order.
     *
     * @return list<array{id:int,name:string,code:?string,is_default:bool,is_active:bool,priority:int,address:?string}>
     */
    public static function warehousesFor(int $storeId): array
    {
        if (! self::available() || $storeId <= 0) {
            return [];
        }

        $rows = DB::table(self::WAREHOUSES)
            ->where('store_id', $storeId)
            ->orderBy('priority')
            ->orderBy('id')
            ->get(['id', 'name', 'code', 'is_default', 'is_active', 'priority', 'address']);

        return $rows->map(fn ($row) => [
            'id' => (int) $row->id,
            'name' => (string) $row->name,
            'code' => $row->code === null ? null : (string) $row->code,
            'is_default' => (bool) $row->is_default,
            'is_active' => (bool) $row->is_active,
            'priority' => (int) $row->priority,
            'address' => $row->address === null ? null : (string) $row->address,
        ])->all();
    }

    /** `INV-001`: the one default, or null for a store that has configured none. */
    public static function defaultWarehouseId(int $storeId): ?int
    {
        if (! self::available() || $storeId <= 0) {
            return null;
        }

        $id = DB::table(self::WAREHOUSES)
            ->where('store_id', $storeId)
            ->where('is_default', 1)
            ->orderBy('id')
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /** Does this warehouse id belong to this store? The write-side tenancy check. */
    public static function ownsWarehouse(int $storeId, int $warehouseId): bool
    {
        if (! self::available() || $storeId <= 0 || $warehouseId <= 0) {
            return false;
        }

        return DB::table(self::WAREHOUSES)
            ->where('store_id', $storeId)
            ->where('id', $warehouseId)
            ->exists();
    }

    /**
     * The named allocations for one product or variant.
     *
     * @return array<int,int> warehouse id => allocated units
     */
    public static function allocationsFor(int $storeId, int $productId, int $variantId = self::NO_VARIANT): array
    {
        if (! self::available() || $storeId <= 0 || $productId <= 0) {
            return [];
        }

        $rows = DB::table(self::ALLOCATIONS)
            ->where('store_id', $storeId)
            ->where('product_id', $productId)
            ->where('variant_id', max(0, $variantId))
            ->orderBy('warehouse_id')
            ->get(['warehouse_id', 'quantity']);

        $allocations = [];

        foreach ($rows as $row) {
            $allocations[(int) $row->warehouse_id] = (int) $row->quantity;
        }

        return $allocations;
    }

    /**
     * `INV-002`: THE AUTHORITATIVE TOTAL, READ FROM THE ROW ITSELF.
     *
     * Deliberately not a parameter anywhere in this class's public surface. A caller-supplied total
     * would be a second source for the figure `INV-002` requires to have exactly one, and a wrong
     * one would silently move the derived remainder. The store predicate is here too, so a product
     * id from somewhere else answers null rather than another tenant's figure.
     *
     * @return int|null null when the row does not exist, or does not belong to this store
     */
    public static function totalFor(int $storeId, int $productId, int $variantId = self::NO_VARIANT): ?int
    {
        if ($storeId <= 0 || $productId <= 0) {
            return null;
        }

        if ($variantId > 0) {
            $total = DB::table('product_variants')
                ->where('store_id', $storeId)
                ->where('id', $variantId)
                ->where('product_id', $productId)
                ->value('stock');

            return $total === null ? null : (int) $total;
        }

        $total = DB::table('products')
            ->where('store_id', $storeId)
            ->where('id', $productId)
            ->value('product_stock');

        return $total === null ? null : (int) $total;
    }

    /**
     * `INV-001` + `INV-009`: the per-warehouse breakdown, with the default's DERIVED remainder.
     *
     * `quantity` is the real figure, which for the default can be negative when a merchant has
     * allocated more than the product holds. `available` is `INV-009`'s answer: a negative figure is
     * **not available for immediate sale** and reads 0.
     *
     * Both are present because they fail in opposite directions. Clamping `quantity` would hide the
     * merchant's only signal that an allocation is wrong; leaving `available` negative would let a
     * caller subtract it from a sellable figure.
     *
     * A store with no warehouse rows gets `[]` — there is no breakdown to show, not a breakdown of
     * one. The caller prints the product's own figure, exactly as it does today.
     *
     * @return list<array{warehouse_id:int,name:string,is_default:bool,is_active:bool,quantity:int,available:int}>
     */
    public static function breakdownFor(int $storeId, int $productId, int $variantId = self::NO_VARIANT): array
    {
        $warehouses = self::warehousesFor($storeId);

        if ($warehouses === []) {
            return [];
        }

        $total = self::totalFor($storeId, $productId, $variantId);

        if ($total === null) {
            /* The product is not this store's. Not an error and not an empty breakdown of a real
               product — there is nothing to break down, and saying so is the honest answer. */
            return [];
        }

        $allocations = self::allocationsFor($storeId, $productId, $variantId);

        /*
         * THE DEFAULT'S OWN ROW IS EXCLUDED FROM THE REMAINDER, AND THAT IS A FIX, NOT A
         * REFINEMENT (2026-11-29).
         *
         * `$allocated` used to be `array_sum($allocations)` — every row, the default's included.
         * Since the default's figure IS `total − $allocated`, a row belonging to the default was
         * subtracted from the default's own remainder, and the breakdown stopped summing to
         * `products.product_stock` — the one invariant this whole class exists to preserve.
         *
         * HOW SUCH A ROW ARISES, because `allocate()` refuses to create one. It does not have to
         * be created: the FLAG can move under a row that already exists. A merchant allocates 30
         * units to warehouse B and then ticks "Make this the default warehouse" on B's edit
         * screen. `updateWarehouse()` moves the flag and leaves the row. Measured: total 100, 30
         * on the newly-promoted default, breakdown summed to **70** — 30 units gone from the
         * merchant's screen while the "In stock" column beside it still read 100. That is
         * byte-for-byte the state {@see self::REFUSED_DEFAULT_WAREHOUSE} was added to prevent,
         * reached through the flag rather than through a write.
         *
         * AND IT WAS UNRECOVERABLE BY THE MERCHANT, which is why this is a read-side fix: with the
         * row in place, `allocate()` refused every figure for the default, so the stale row could
         * not be cleared; and `WarehouseSelector::candidates()`/`::overrideLines()` both skip the
         * default, so it was never sourced away either.
         *
         * WHY HERE AND NOT IN `updateWarehouse()`. Deleting the promoted warehouse's rows would
         * also restore the sum, and it was rejected twice over: it is correct only for the paths
         * somebody remembered to guard, whereas this is correct for ANY future path that moves the
         * flag; and it destroys the record, so a later DEMOTION would read 0 where the merchant
         * had put 30. `WarehouseDimensionTest::test_demoting_it_again_brings_the_preserved_row_back`
         * is the case that distinguishes the two, and it is the reason this one was chosen.
         */
        $defaultId = null;
        foreach ($warehouses as $warehouse) {
            if ($warehouse['is_default']) {
                $defaultId = $warehouse['id'];

                break;
            }
        }

        $allocated = 0;
        foreach ($allocations as $warehouseId => $quantity) {
            if ($warehouseId === $defaultId) {
                continue;
            }

            $allocated += $quantity;
        }

        $breakdown = [];

        foreach ($warehouses as $warehouse) {
            /*
             * KEYED ON `$defaultId`, NOT ON THE ROW'S OWN FLAG, and that is the second half of
             * this method's hardening (2026-11-29). `is_default` is not unique in the schema --
             * the migration declines a partial unique index because MySQL cannot express "unique
             * among rows where is_default = 1", and says the invariant is asserted instead. So two
             * defaults ARE representable, and reading the flag per row gave EACH of them the full
             * remainder: measured shape, total 100 with 30 named elsewhere, A=70 B=70 C=30, a sum
             * of 170. Keying on the single resolved `$defaultId` means a duplicated flag can no
             * longer multiply the remainder -- the sum stays the total and the spare default reads
             * as holding only what is allocated to it by name.
             *
             * This does not make a duplicated flag correct, and it is not a substitute for the
             * write-side locking below; it bounds the damage of a state the schema permits.
             */
            $quantity = $warehouse['id'] === $defaultId
                ? $total - $allocated
                : ($allocations[$warehouse['id']] ?? 0);

            $breakdown[] = [
                'warehouse_id' => $warehouse['id'],
                'name' => $warehouse['name'],
                'is_default' => $warehouse['is_default'],
                'is_active' => $warehouse['is_active'],
                'quantity' => $quantity,
                'available' => self::availableUnits($quantity),
            ];
        }

        return $breakdown;
    }

    /**
     * `INV-009`: «عدم اعتبار المخزون السالب متاحاً للبيع الفوري.»
     *
     * One line, in one place, so no reader invents a second reading of the same decision.
     */
    public static function availableUnits(int $quantity): int
    {
        return max(0, $quantity);
    }

    /**
     * `INV-009`: the units available for immediate sale across this store's warehouses.
     *
     * The sum of the CLAMPED figures, which is not the same as clamping the sum: a negative
     * remainder is excluded rather than subtracted from the named warehouses' real units, because
     * units that are physically at a depot are available whatever arithmetic says about the pool
     * they were over-allocated from.
     *
     * This is a REPORT, never a sale gate. Nothing in the order path consults it.
     */
    public static function availableAcross(int $storeId, int $productId, int $variantId = self::NO_VARIANT): int
    {
        $sum = 0;

        foreach (self::breakdownFor($storeId, $productId, $variantId) as $line) {
            $sum += $line['available'];
        }

        return $sum;
    }

    /**
     * Create a warehouse for a store. `INV-001`'s "one default" is enforced here.
     *
     * @param  array{name?:string,code?:?string,is_default?:mixed,is_active?:mixed,priority?:mixed,address?:?string,created_by?:?int} $attributes
     * @return int the new warehouse's id, or 0 when the dimension is not installed
     */
    public static function createWarehouse(int $storeId, array $attributes): int
    {
        if (! self::available() || $storeId <= 0) {
            return 0;
        }

        /* THE FIRST WAREHOUSE A STORE CREATES IS ITS DEFAULT whether it asked or not. A store with
           allocations but no default would have nowhere for the remainder to live, so the breakdown
           would not sum to the total and the invariant this class exists to keep would be broken by
           a merchant forgetting a checkbox. */
        /*
         * THE "IS THIS THE FIRST WAREHOUSE?" READ IS INSIDE THE TRANSACTION AND LOCKED
         * (2026-11-29). It used to sit outside, which made an ordinary double-click enough to
         * create two defaults: both requests read `$isFirst = true` against zero rows, both
         * demoted nothing, and both inserted `is_default = 1`. Laravel does not serialise requests
         * per session unless a route opts in, so no user-level control prevented it.
         *
         * `lockForUpdate()` on `where('store_id', …)` takes a next-key/gap lock on InnoDB even
         * with no matching rows, which is what serialises the two. **It is a no-op on SQLite**, so
         * the suite cannot prove the serialisation and does not claim to -- the concurrency
         * evidence belongs in `tests/Support/Security/bin/verify-warehouse-allocation-on-mysql.php`,
         * which already measures a real MariaDB race on the allocation upsert. What the suite DOES
         * prove is the read-side bound in `breakdownFor()`, which holds whatever the flag count is.
         */
        $isDefaultRequested = ! empty($attributes['is_default']);

        return (int) DB::transaction(function () use ($storeId, $attributes, $isDefaultRequested) {
            $isFirst = ! DB::table(self::WAREHOUSES)
                ->where('store_id', $storeId)
                ->lockForUpdate()
                ->exists();

            $wantsDefault = $isFirst || $isDefaultRequested;

            if ($wantsDefault) {
                self::demoteDefaults($storeId);
            }

            return DB::table(self::WAREHOUSES)->insertGetId([
                'store_id' => $storeId,
                'name' => (string) ($attributes['name'] ?? ''),
                'code' => $attributes['code'] ?? null,
                'is_default' => $wantsDefault ? 1 : 0,
                'is_active' => array_key_exists('is_active', $attributes)
                    ? (int) (bool) $attributes['is_active']
                    : 1,
                'priority' => (int) ($attributes['priority'] ?? 0),
                'address' => $attributes['address'] ?? null,
                'created_by' => $attributes['created_by'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    /**
     * Update one of a store's warehouses. Refuses a warehouse the store does not own.
     *
     * @param  array<string,mixed> $attributes
     */
    public static function updateWarehouse(int $storeId, int $warehouseId, array $attributes): bool
    {
        if (! self::ownsWarehouse($storeId, $warehouseId)) {
            return false;
        }

        $wantsDefault = ! empty($attributes['is_default']);

        return (bool) DB::transaction(function () use ($storeId, $warehouseId, $attributes, $wantsDefault) {
            if ($wantsDefault) {
                /*
                 * LOCK THE STORE'S WAREHOUSE ROWS BEFORE DEMOTING (2026-11-29), for the same
                 * reason `createWarehouse()` now locks its own decision read: two concurrent
                 * promotions both demoted and both set `is_default = 1`, leaving two defaults.
                 * A no-op on SQLite -- see that method's note on where the concurrency evidence
                 * lives.
                 */
                DB::table(self::WAREHOUSES)->where('store_id', $storeId)->lockForUpdate()->get();

                self::demoteDefaults($storeId);
            }

            $update = ['updated_at' => now()];

            foreach (['name', 'code', 'address'] as $text) {
                if (array_key_exists($text, $attributes)) {
                    $update[$text] = $attributes[$text];
                }
            }

            if (array_key_exists('priority', $attributes)) {
                $update['priority'] = (int) $attributes['priority'];
            }

            if (array_key_exists('is_active', $attributes)) {
                $update['is_active'] = (int) (bool) $attributes['is_active'];
            }

            if ($wantsDefault) {
                $update['is_default'] = 1;
            }

            DB::table(self::WAREHOUSES)
                ->where('store_id', $storeId)
                ->where('id', $warehouseId)
                ->update($update);

            /* THE LAST DEFAULT CANNOT BE GIVEN UP WITHOUT A SUCCESSOR. Clearing it would leave the
               remainder homeless; see createWarehouse(). A merchant who wants a different default
               sets it on the OTHER warehouse, which demotes this one. */
            return true;
        });
    }

    /**
     * Delete one of a store's warehouses.
     *
     * Its allocations go with it, which moves those units into the default's remainder — the honest
     * reading: the merchant has said that place no longer exists, so its units are back in the pool.
     * The sellable total is untouched either way, which is why this cannot lose or mint stock.
     *
     * The DEFAULT warehouse cannot be deleted while another warehouse exists: the remainder needs
     * somewhere to live.
     */
    public static function deleteWarehouse(int $storeId, int $warehouseId): bool
    {
        if (! self::ownsWarehouse($storeId, $warehouseId)) {
            return false;
        }

        $isDefault = (bool) DB::table(self::WAREHOUSES)
            ->where('store_id', $storeId)
            ->where('id', $warehouseId)
            ->value('is_default');

        $others = (int) DB::table(self::WAREHOUSES)
            ->where('store_id', $storeId)
            ->where('id', '!=', $warehouseId)
            ->count();

        if ($isDefault && $others > 0) {
            return false;
        }

        return (bool) DB::transaction(function () use ($storeId, $warehouseId) {
            DB::table(self::ALLOCATIONS)
                ->where('store_id', $storeId)
                ->where('warehouse_id', $warehouseId)
                ->delete();

            DB::table(self::WAREHOUSES)
                ->where('store_id', $storeId)
                ->where('id', $warehouseId)
                ->delete();

            return true;
        });
    }

    /**
     * SET a named warehouse's allocation for one product or variant.
     *
     * SET, not add: the merchant types a figure into a box that already shows one, so accumulating
     * would land the sum of what they saw and what they typed.
     *
     * Refused, each with its own reason so a caller can tell them apart and a test can assert which
     * rule fired (CLAUDE.md §3: a refusal asserted without its reason is satisfied by any refusal):
     *
     *   - a negative figure — it would mint units at a place;
     *   - a warehouse this store does not own — the write-side tenancy check;
     *   - a product this store does not own — likewise, via {@see totalFor()} answering null;
     *   - a figure that would put the store's named allocations above the authoritative total,
     *     because the remainder would then be negative by the merchant's own instruction rather than
     *     by a later stock edit. `INV-009` tolerates a negative remainder that ARRIVES; it is no
     *     reason to let one be created on purpose.
     *
     * @return string one of the outcome constants
     */
    public static function allocate(
        int $storeId,
        int $warehouseId,
        int $productId,
        int $variantId,
        int $quantity
    ): string {
        if (! self::available()) {
            return self::REFUSED_UNAVAILABLE;
        }

        if ($quantity < 0) {
            return self::REFUSED_NEGATIVE;
        }

        if (! self::ownsWarehouse($storeId, $warehouseId)) {
            return self::REFUSED_FOREIGN_WAREHOUSE;
        }

        /* See REFUSED_DEFAULT_WAREHOUSE: the default's figure is derived, and a row for it would be
           inside the sum that derives it. */
        if (self::defaultWarehouseId($storeId) === $warehouseId) {
            return self::REFUSED_DEFAULT_WAREHOUSE;
        }

        $variantId = max(0, $variantId);
        $total = self::totalFor($storeId, $productId, $variantId);

        if ($total === null) {
            return self::REFUSED_FOREIGN_PRODUCT;
        }

        $allocations = self::allocationsFor($storeId, $productId, $variantId);
        unset($allocations[$warehouseId]);

        if (array_sum($allocations) + $quantity > $total) {
            return self::REFUSED_BEYOND_TOTAL;
        }

        if ($quantity === 0) {
            DB::table(self::ALLOCATIONS)
                ->where('store_id', $storeId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_id', $productId)
                ->where('variant_id', $variantId)
                ->delete();

            return self::ALLOCATED;
        }

        /*
         * AN UPSERT, NOT `updateOrInsert()`, AND THAT CHOICE IS A MEASURED DEFECT IN THIS METHOD'S
         * FIRST FORM. `updateOrInsert()` is SELECT-then-INSERT and is therefore not atomic: two
         * merchants saving the same product's allocation in the same instant both see "no row" and
         * both insert. Driven on MariaDB 10.11.14 by
         * `tests/Support/Security/bin/verify-warehouse-allocation-on-mysql.php` §F — both callers
         * read `false`, and the second INSERT raised `SQLSTATE[23000] 1062 Duplicate entry
         * '3-11-0'`. The unique index contained the damage (one row, never two), so the stock
         * figures stayed correct — but the losing merchant's save became a 500. **SQLITE COULD NOT
         * HAVE SHOWN THIS**: it serialises writers at the database level, so the race does not
         * occur under the suite.
         *
         * `upsert()` is ONE statement — `INSERT ... ON DUPLICATE KEY UPDATE` on MySQL/MariaDB,
         * `INSERT ... ON CONFLICT DO UPDATE` on SQLite 3.24+ — so the engine resolves the race and
         * the last writer wins, which is the correct answer for a merchant typing a figure.
         *
         * THE CONFLICT TARGET IS THE UNIQUE INDEX AND NOT `store_id`, AND THAT IS THE ONE STATEMENT
         * HERE WHOSE TENANCY IS AN ARGUMENT RATHER THAN A PREDICATE. Both limbs are proven above
         * and neither is a caller's claim:
         *
         *   - `ownsWarehouse($storeId, $warehouseId)` returned true, and a warehouse row has
         *     exactly one `store_id`, so `warehouse_id` DETERMINES the store;
         *   - `totalFor($storeId, $productId, $variantId)` returned non-null, which it only does
         *     under `where('store_id', $storeId)` on the product or variant row.
         *
         * So the key `(warehouse_id, product_id, variant_id)` can only name a row of this store,
         * and `store_id` is written from the verified value. `store_id` is deliberately NOT in the
         * update list: a conflict means the row already exists for that place, and its tenant
         * cannot have changed.
         */
        DB::table(self::ALLOCATIONS)->upsert(
            [[
                'store_id' => $storeId,
                'warehouse_id' => $warehouseId,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'quantity' => $quantity,
                'created_at' => now(),
                'updated_at' => now(),
            ]],
            ['warehouse_id', 'product_id', 'variant_id'],
            ['quantity', 'updated_at']
        );

        return self::ALLOCATED;
    }

    /**
     * Take units off a named warehouse's allocation, clamped at what it holds, and answer how many
     * were really taken.
     *
     * **THE CLAMP IS WHAT KEEPS THE INVARIANT.** Sourcing more than a warehouse holds would drive
     * its allocation below zero while the authoritative total fell by the full quantity, so the
     * derived remainder would RISE — inventing units at the default. The conditional
     * `WHERE quantity >= ?` is also what makes two concurrent checkouts sourcing the same depot
     * produce one success and one clamp rather than a lost update; it is the same argument
     * `ProductStockService`'s docblock makes for its own single conditional UPDATE.
     *
     * Never throws. See the class docblock's failure posture: a sourcing write that does not happen
     * leaves those units attributed to the default's remainder, which is consistent.
     */
    public static function sourceFrom(
        int $storeId,
        int $warehouseId,
        int $productId,
        int $variantId,
        int $quantity
    ): int {
        if (! self::available() || $quantity <= 0 || $storeId <= 0 || $warehouseId <= 0 || $productId <= 0) {
            return 0;
        }

        $variantId = max(0, $variantId);

        try {
            $held = DB::table(self::ALLOCATIONS)
                ->where('store_id', $storeId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_id', $productId)
                ->where('variant_id', $variantId)
                ->value('quantity');

            if ($held === null) {
                return 0;
            }

            $take = min($quantity, (int) $held);

            if ($take <= 0) {
                return 0;
            }

            /* The conditional decrement. `quantity >= $take` makes "zero rows affected" the
               authoritative answer that somebody else got there first, exactly as
               `ProductStockService` reads it for `product_stock`. */
            $affected = DB::table(self::ALLOCATIONS)
                ->where('store_id', $storeId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_id', $productId)
                ->where('variant_id', $variantId)
                ->where('quantity', '>=', $take)
                ->decrement('quantity', $take);

            if ($affected === 0) {
                return 0;
            }

            DB::table(self::ALLOCATIONS)
                ->where('store_id', $storeId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_id', $productId)
                ->where('variant_id', $variantId)
                ->where('quantity', '<=', 0)
                ->delete();

            return $take;
        } catch (\Throwable $theWriteFailed) {
            \App\Support\Database\RetriedTransaction::rethrowIfLost($theWriteFailed);
            Log::warning('Warehouse sourcing could not be recorded', [
                'store_id' => $storeId,
                'warehouse_id' => $warehouseId,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'quantity' => $quantity,
                'error' => $theWriteFailed->getMessage(),
            ]);

            return 0;
        }
    }

    /**
     * `INV-003` — MOVE UNITS FROM ONE WAREHOUSE TO ANOTHER. THE TOTAL DOES NOT CHANGE.
     * =============================================================================================
     *
     * Plan text, verbatim from `MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md` §04-B:
     *
     *     INV-003  حركات المخزون والجرد والتحويلات والتعديلات.
     *              stock MOVEMENTS, STOCKTAKES, TRANSFERS and ADJUSTMENTS
     *
     * THIS IS THE TRANSFER, AND DELIBERATELY NOT THE OTHER THREE. A stocktake and an adjustment
     * both change how many units the business believes it has — they move
     * `products.product_stock`, which is the figure
     * `ProductStockService`'s conditional `UPDATE ... WHERE product_stock >= ?` compares against
     * and therefore the only oversell control on this platform. Changing it from a new surface is a
     * change to a stock business rule, which `CLAUDE.md` §2 reserves to the owner. A TRANSFER is
     * different in kind: **Σ is invariant**, so it needs no such authority, and that is why it is
     * the buildable third.
     *
     * ---------------------------------------------------------------------------------------------
     * WHY Σ IS PRESERVED BY CONSTRUCTION, IN ALL THREE SHAPES
     * ---------------------------------------------------------------------------------------------
     *
     * The default warehouse's figure is DERIVED — `total − Σ(explicit allocations)`, see
     * {@see breakdownFor()} — and `allocate()` refuses to create a row for it
     * ({@see REFUSED_DEFAULT_WAREHOUSE}). So a transfer is only ever a change to the EXPLICIT side,
     * and the arithmetic falls out:
     *
     *   explicit -> explicit   A−q and B+q: Σ explicit unchanged, so the default's remainder is
     *                          unchanged. The total is untouched.
     *   default  -> explicit   B+q: Σ explicit rises by q, so the derived default FALLS by q.
     *   explicit -> default    A−q: Σ explicit falls by q, so the derived default RISES by q.
     *
     * In every case `products.product_stock` (or `product_variants.stock`) is NEVER WRITTEN. That
     * is the strongest statement available about this method and it is asserted directly:
     * `WarehouseTransferTest` reads the authoritative column before and after every transfer.
     *
     * ---------------------------------------------------------------------------------------------
     * IT REFUSES RATHER THAN CLAMPS, WHICH IS THE OPPOSITE OF {@see sourceFrom()}
     * ---------------------------------------------------------------------------------------------
     *
     * `sourceFrom()` clamps, because it serves a sale that is already happening and the consistent
     * failure is to attribute the remainder to the default. A TRANSFER is a merchant's instruction
     * about where their goods are, and moving 7 of a requested 10 would silently make a different
     * instruction — the merchant believes the lorry carried 10. So a short source is
     * {@see REFUSED_BEYOND_HELD} and nothing moves.
     *
     * ---------------------------------------------------------------------------------------------
     * CONCURRENCY, AND EXACTLY WHAT IS AND IS NOT PROVEN
     * ---------------------------------------------------------------------------------------------
     *
     * The whole move runs in ONE transaction, and the source side is a CONDITIONAL decrement whose
     * affected-row count is checked — `WHERE quantity >= ?`, so "zero rows affected" is the
     * authoritative answer that somebody else got there first. Two concurrent transfers out of the
     * same depot therefore cannot both succeed beyond what it holds, and the loser moves nothing
     * rather than driving the allocation negative (which would make the derived default RISE,
     * inventing units — the failure `sourceFrom()`'s clamp exists to prevent).
     *
     * THE DEFAULT-AS-SOURCE CASE CANNOT BE A SINGLE CONDITIONAL STATEMENT, because its constraint
     * is a SUM (`Σ explicit + q ≤ total`) and no `WHERE` on one row expresses that. It is
     * serialised with `lockForUpdate()` on the authoritative product row inside the transaction, so
     * two concurrent transfers out of the default queue rather than racing.
     *
     * **AND THE EXACT LIMIT OF THAT CLAIM, BECAUSE OVERSTATING IT WOULD BE WORSE THAN NOT MAKING
     * IT.** The lock serialises TRANSFERS against each other, since every transfer takes it. It
     * does NOT serialise a transfer against a concurrent {@see allocate()}, which performs the same
     * sum check as a plain read and then writes, outside any transaction, and so takes no lock to
     * conflict with. That is `allocate()`'s own pre-existing read-then-write and is not made worse
     * here; this method deliberately does not reach into it, because wrapping a merchant's
     * save-a-figure path in a new transaction is a change to an existing stock write and belongs to
     * whoever owns that decision. The harness measures BOTH pairs and records which one holds, so
     * the boundary is a measurement rather than a hope.
     *
     * **SQLITE CANNOT SHOW ANY OF THIS AND THE SUITE RUNS ON SQLITE.** Laravel's SQLite grammar
     * compiles `lockForUpdate()` to nothing, and SQLite serialises writers at the database level so
     * the race does not occur — the same reason the `updateOrInsert()` defect in `allocate()` above
     * was invisible until it was driven on a real server. So the concurrency claims here are proved
     * by `tests/Support/Security/bin/verify-warehouse-transfer-on-mysql.php` on MariaDB, with two
     * real connections, and NOT by the Feature suite. The suite proves the arithmetic, the
     * refusals and the Σ invariant; the harness proves the locking.
     *
     * @return string one of ALLOCATED, REFUSED_UNAVAILABLE, REFUSED_NEGATIVE, REFUSED_SAME_WAREHOUSE,
     *                REFUSED_FOREIGN_WAREHOUSE, REFUSED_FOREIGN_PRODUCT, REFUSED_BEYOND_HELD
     */
    public static function transfer(
        int $storeId,
        int $fromWarehouseId,
        int $toWarehouseId,
        int $productId,
        int $variantId,
        int $quantity
    ): string {
        if (! self::available()) {
            return self::REFUSED_UNAVAILABLE;
        }

        /* ZERO IS NOT A TRANSFER. `allocate()` treats 0 as "delete the row", which is a meaningful
           instruction there; here it would be a move of nothing, and reporting it as ALLOCATED
           would tell a merchant their goods had been moved. */
        if ($quantity <= 0) {
            return self::REFUSED_NEGATIVE;
        }

        if ($fromWarehouseId === $toWarehouseId) {
            return self::REFUSED_SAME_WAREHOUSE;
        }

        /* BOTH SIDES, and `ownsWarehouse()` rather than a `store_id` comparison on a caller value:
           a warehouse row has exactly one `store_id`, so this is what makes `warehouse_id`
           determine the tenant for the writes below. */
        if (! self::ownsWarehouse($storeId, $fromWarehouseId)
            || ! self::ownsWarehouse($storeId, $toWarehouseId)) {
            return self::REFUSED_FOREIGN_WAREHOUSE;
        }

        $variantId = max(0, $variantId);
        $defaultId = self::defaultWarehouseId($storeId);

        try {
            return DB::transaction(static function () use (
                $storeId, $fromWarehouseId, $toWarehouseId, $productId, $variantId, $quantity, $defaultId
            ) {
                /*
                 * THE AUTHORITATIVE ROW IS LOCKED FIRST, and it is locked for EVERY shape rather
                 * than only for the default-as-source one. Two reasons: the total is read below in
                 * all three shapes, so a concurrent stocktake moving `product_stock` between the
                 * read and the write would let the pair pass a check that is no longer true; and a
                 * lock taken conditionally is a lock ordering that differs between callers, which
                 * is how deadlocks are built.
                 *
                 * `totalFor()` is NOT reused here precisely because it does not lock. The duplicate
                 * read is deliberate and the two must agree, which the harness asserts.
                 */
                $total = $variantId > 0
                    ? DB::table('product_variants')->where('store_id', $storeId)
                        ->where('id', $variantId)->where('product_id', $productId)
                        ->lockForUpdate()->value('stock')
                    : DB::table('products')->where('store_id', $storeId)
                        ->where('id', $productId)
                        ->lockForUpdate()->value('product_stock');

                if ($total === null) {
                    return self::REFUSED_FOREIGN_PRODUCT;
                }

                $total = (int) $total;

                if ($fromWarehouseId === $defaultId) {
                    /*
                     * OUT OF THE DEFAULT: nothing is decremented, because the default has no row.
                     * What it "holds" is `total − Σ explicit`, so the constraint is that the
                     * explicit side may not grow past the total. Under the lock above this read is
                     * stable, which is the whole reason the lock is taken.
                     */
                    $explicit = array_sum(self::allocationsFor($storeId, $productId, $variantId));

                    if ($explicit + $quantity > $total) {
                        return self::REFUSED_BEYOND_HELD;
                    }
                } else {
                    /*
                     * THE CONDITIONAL DECREMENT. `quantity >= $quantity` makes zero-rows-affected
                     * the authoritative "somebody else got there first", and it is equally the
                     * answer for "no such allocation row" — which is correct: a warehouse with no
                     * row holds nothing and cannot be the source of anything.
                     */
                    $affected = DB::table(self::ALLOCATIONS)
                        ->where('store_id', $storeId)
                        ->where('warehouse_id', $fromWarehouseId)
                        ->where('product_id', $productId)
                        ->where('variant_id', $variantId)
                        ->where('quantity', '>=', $quantity)
                        ->decrement('quantity', $quantity);

                    if ($affected === 0) {
                        return self::REFUSED_BEYOND_HELD;
                    }

                    /* A row that has reached zero is removed, so the breakdown does not print a
                       warehouse holding nothing — the same tidy-up `sourceFrom()` performs, and the
                       reason `allocate(0)` deletes rather than storing a zero. */
                    DB::table(self::ALLOCATIONS)
                        ->where('store_id', $storeId)
                        ->where('warehouse_id', $fromWarehouseId)
                        ->where('product_id', $productId)
                        ->where('variant_id', $variantId)
                        ->where('quantity', '<=', 0)
                        ->delete();
                }

                if ($toWarehouseId === $defaultId) {
                    /* INTO THE DEFAULT: the source decrement above already did it. Σ explicit fell
                       by `$quantity`, so the derived remainder rose by exactly that. There is no
                       row to write and writing one would be REFUSED_DEFAULT_WAREHOUSE's defect. */
                    return self::ALLOCATED;
                }

                /*
                 * INTO AN EXPLICIT WAREHOUSE. An upsert and not `updateOrInsert()`, for the measured
                 * reason `allocate()` records: the latter is SELECT-then-INSERT, so two callers both
                 * read "no row" and the second INSERT raises a duplicate-key 500 — driven on
                 * MariaDB, and invisible under SQLite because it serialises writers.
                 *
                 * `quantity` is added rather than replaced, because a transfer INTO a warehouse that
                 * already holds units must not overwrite them. `allocate()` SETS a figure a merchant
                 * typed; this MOVES units onto whatever is there.
                 *
                 * **AND THE READ-THEN-BRANCH BELOW IS SAFE ONLY BECAUSE OF THE LOCK TAKEN AT THE
                 * TOP OF THIS TRANSACTION. DO NOT REMOVE THAT LOCK FOR THE EXPLICIT-TO-EXPLICIT
                 * CASE ON THE GROUNDS THAT ITS DECREMENT IS ALREADY CONDITIONAL.** Choosing between
                 * `upsert` and `increment` on a `value('quantity')` read is exactly the
                 * read-then-write shape that made `updateOrInsert()` a defect in `allocate()`: two
                 * transfers landing on the same EMPTY destination would both read null, both take
                 * the `upsert` arm, and the second's `ON DUPLICATE KEY UPDATE quantity = <its own>`
                 * would DISCARD the first's units — which, with the total unchanged, leaks them
                 * into the derived default. The product-row lock is what makes the second
                 * transaction's read happen after the first has committed, so it takes the
                 * `increment` arm instead. `verify-warehouse-transfer-on-mysql.php` §C drives
                 * exactly that pair on a real engine and asserts the destination holds BOTH moves.
                 */
                $existing = DB::table(self::ALLOCATIONS)
                    ->where('store_id', $storeId)
                    ->where('warehouse_id', $toWarehouseId)
                    ->where('product_id', $productId)
                    ->where('variant_id', $variantId)
                    ->value('quantity');

                if ($existing === null) {
                    DB::table(self::ALLOCATIONS)->upsert(
                        [[
                            'store_id' => $storeId,
                            'warehouse_id' => $toWarehouseId,
                            'product_id' => $productId,
                            'variant_id' => $variantId,
                            'quantity' => $quantity,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]],
                        ['warehouse_id', 'product_id', 'variant_id'],
                        ['quantity', 'updated_at']
                    );
                } else {
                    /* An INCREMENT, which is one statement and therefore cannot lose a concurrent
                       addition the way read-add-write would. */
                    DB::table(self::ALLOCATIONS)
                        ->where('store_id', $storeId)
                        ->where('warehouse_id', $toWarehouseId)
                        ->where('product_id', $productId)
                        ->where('variant_id', $variantId)
                        ->increment('quantity', $quantity, ['updated_at' => now()]);
                }

                return self::ALLOCATED;
            });
        } catch (\Throwable $theTransferFailed) {
            /*
             * UNLIKE `sourceFrom()`, A FAILURE HERE IS LOGGED **AND REPORTED**. That method serves a
             * sale in flight and its consistent failure is to leave units attributed to the
             * default; this is a merchant pressing a button, and telling them nothing happened is
             * the only honest answer. The transaction has already rolled the whole move back, so
             * there is no half-transfer to describe.
             */
            Log::warning('Warehouse transfer could not be recorded', [
                'store_id' => $storeId,
                'from_warehouse_id' => $fromWarehouseId,
                'to_warehouse_id' => $toWarehouseId,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'quantity' => $quantity,
                'error' => $theTransferFailed->getMessage(),
            ]);

            return self::REFUSED_UNAVAILABLE;
        }
    }

    /** Demote whichever warehouse currently holds the default flag. */
    private static function demoteDefaults(int $storeId): void
    {
        DB::table(self::WAREHOUSES)
            ->where('store_id', $storeId)
            ->where('is_default', 1)
            ->update(['is_default' => 0, 'updated_at' => now()]);
    }
}
