<?php

namespace App\Services;

use App\Support\Orders\FulfilmentStage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * `ORD-008` — THE STORE OF RECORD FOR AN ORDER'S PICKED AND PACKED STAGE.
 *
 * The owner's decision of 2026-11-29 approved *"Add stages, additively"* and authorised a
 * *"backward-compatible additive fulfilment representation"* where extending `delivered_status`
 * cannot preserve compatibility and clear state semantics. {@see FulfilmentStage} carries the
 * measurement that it cannot, and the transition rules. This class is the only writer of
 * `order_fulfilment_stages` and the only reader a caller needs.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE ONE PROPERTY THAT MAKES THE WHOLE CHANGE SAFE FOR EVERY SHIPPED CLIENT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 *     NOTHING HERE WRITES `orders`.
 *
 * Not `delivered_status`, not `picked_date`, not a column at all. So an order in the `picked` or
 * `packed` stage reports exactly the `delivered_status` it already held, and no client — shipped or
 * future — can be shown a value it does not already understand, because no new value exists. The
 * shipped Flutter admin app renders `'status_unrecognised'.tr` for anything outside 0..8
 * (`order_status_badge.dart`, `getOrderLabel`'s `default:`), which is precisely why the owner's
 * decision refused the assumption that unknown values are safely ignored.
 * `Ord008FulfilmentStageRecordTest::test_recording_a_stage_writes_nothing_to_delivered_status`
 * asserts the whole `orders` row byte-for-byte, read from the RAW table because `Order` is
 * `Cachable` and CLAUDE.md records three measured false readings from a stale cached row.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * NO ELOQUENT MODEL, AND TWO INDEPENDENT REASONS THAT AGREE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   1. **MEASURED BLOCKER.** `tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest` asserts CLAUDE.md
 *      against `count(glob('app/Models/*.php'))`, so **any** new file there turns a required CI
 *      test red, and this workstream may not edit CLAUDE.md. Putting a model in a subdirectory
 *      would evade a census whose whole purpose is to say which models are cached, which is the one
 *      thing this project forbids doing to a ratchet. `WarehouseInventory` and `ReturnInspection`
 *      record the same constraint.
 *   2. **ON THE MERITS, THE SAME ANSWER.** Most models in `app/Models` are `Cachable` (CLAUDE.md
 *      carries the measured figure; do not restate it here). This row is written and then read back
 *      in the same request by the door that writes it and by the screen it redirects to, and a
 *      `Cachable` model can serve the pre-write row — so a merchant would press "Mark as packed"
 *      and see "Picked".
 *
 * Neither consequence of a model would be a tenancy control anyway: `order_fulfilment_stages` is
 * not in `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` would
 * short-circuit and the registered scope would add **no predicate** while `getGlobalScopes()`
 * reported one — the `Product`/`Category` trap verbatim. **Every statement below names
 * `store_id`**, and every store id arrives as an argument derived from the ORDER row or from an
 * authenticated principal, never from request input: a predicate built from caller-supplied values
 * only compares the caller's own two numbers, which CLAUDE.md records as having produced four
 * separate defects. `ServiceLayerRawQueryInventoryTest` ratchets that property for this directory.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * FAILURE POSTURE: ABSENT MEANS "NOT STARTED", AND A READ FAILURE MEANS THE SAME
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * {@see available()} answers false where the table does not exist — which is production until an
 * owner runs the migration — and every entry point checks it first. A read that cannot answer
 * reports {@see FulfilmentStage::NOT_STARTED}, which is a TRUE statement about a store that has
 * recorded nothing, and that is the entire platform today. It fails in this direction rather than
 * `RefundPolicy`'s because this record GATES NOTHING: no money, no stock, no order transition
 * depends on it, so there is no action to withhold. A WRITE that cannot happen answers `false` and
 * the merchant is told nothing was stored — telling them a parcel was recorded as packed when it
 * was not is how an unpacked parcel reaches a courier.
 */
class OrderFulfilment
{
    public const TABLE = 'order_fulfilment_stages';

    /**
     * Is the table installed?
     *
     * **THIS IS THE METHOD THAT MAKES THE WHOLE CHANGE SAFE IN PRODUCTION**, following
     * `WarehouseInventory::available()` and `StockMovement::available()`: the migration has NOT been
     * run against production and **production execution is not authorised** (the owner's 2026-11-30
     * decision promotes it into the development and test sequence and withholds exactly that), so
     * there the table does not exist and every entry point here returns its empty answer without
     * touching the database beyond this check.
     *
     * Deliberately not memoised, matching its two siblings: a static memo would outlive a
     * `RefreshDatabase` rollback and answer for the previous test's schema.
     */
    public static function available(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable $theSchemaCouldNotBeRead) {
            return false;
        }
    }

    /**
     * The stage recorded for this order, exactly as stored, or {@see FulfilmentStage::NOT_STARTED}.
     *
     * Returns the RAW stored string so that {@see FulfilmentStage::stageOf()} can judge it: a value
     * outside the vocabulary must read as unrecognised rather than be normalised away here, because
     * this writer never produces one and a reader needs to be able to see that somebody else did.
     *
     * @param  mixed  $storeId  the ORDER's store, never the caller's and never request input
     * @param  mixed  $orderId
     */
    public function stageFor($storeId, $orderId): string
    {
        $row = $this->rowFor($storeId, $orderId);

        if ($row === null) {
            return FulfilmentStage::NOT_STARTED;
        }

        return is_string($row->stage) ? $row->stage : FulfilmentStage::NOT_STARTED;
    }

    /**
     * EVERY ORDER'S STAGE IN ONE QUERY, so a list screen is not an N+1.
     *
     * {@see self::stageFor()} is the right call for one order and the wrong call for a page of
     * them: the follow-up centre pages 25 rows and the order list more, and a per-row read would
     * put a query behind each. This returns `[order_id => raw stored stage]` for the ids it was
     * given, and OMITS the ones with no row — an absence is {@see FulfilmentStage::NOT_STARTED}
     * and the caller says so once, rather than this method inventing 25 identical values.
     *
     * The store id is the caller's resolved tenant and is compared in SQL, never trusted from
     * request input; ids that are not positive integers are dropped rather than passed to the
     * driver. An unreadable table answers `[]`, which degrades every caller to "no stage known"
     * rather than to a 500.
     *
     * @param  mixed  $storeId  the ORDERS' store, derived from the authenticated principal
     * @param  array<int, mixed>  $orderIds
     * @return array<int, string>
     */
    public function stagesFor($storeId, array $orderIds): array
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($store === false || $store <= 0 || $orderIds === [] || ! self::available()) {
            return [];
        }

        $ids = [];

        foreach ($orderIds as $candidate) {
            $id = filter_var($candidate, FILTER_VALIDATE_INT);

            if ($id !== false && $id > 0) {
                $ids[$id] = $id;
            }
        }

        if ($ids === []) {
            return [];
        }

        try {
            $rows = DB::table(self::TABLE)
                ->where('store_id', $store)
                ->whereIn('order_id', array_values($ids))
                ->get(['order_id', 'stage']);
        } catch (\Throwable $theReadFailed) {
            Log::warning('Order fulfilment stages could not be read; they read as not started', [
                'store_id' => $store,
                'orders' => count($ids),
                'error' => $theReadFailed->getMessage(),
            ]);

            return [];
        }

        $stages = [];

        foreach ($rows as $row) {
            if (is_string($row->stage)) {
                $stages[(int) $row->order_id] = $row->stage;
            }
        }

        return $stages;
    }

    /**
     * The whole stage row for this order, or `null` when none is recorded.
     *
     * @param  mixed  $storeId
     * @param  mixed  $orderId
     */
    public function rowFor($storeId, $orderId): ?object
    {
        $key = $this->orderKey($storeId, $orderId);

        if ($key === null || ! self::available()) {
            return null;
        }

        try {
            return DB::table(self::TABLE)
                ->where('store_id', $key['store_id'])
                ->where('order_id', $key['order_id'])
                ->first();
        } catch (\Throwable $theReadFailed) {
            Log::warning('An order fulfilment stage could not be read; it reads as not started', [
                'store_id' => $key['store_id'],
                'order_id' => $key['order_id'],
                'error' => $theReadFailed->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Record (or replace) this order's fulfilment stage.
     *
     * @param  mixed   $storeId      the ORDER's store
     * @param  mixed   $orderId
     * @param  mixed   $stage        one of {@see FulfilmentStage::RECORDED}. Anything else, including
     *                               `not_started`, is refused — that one is {@see clear()}'s job,
     *                               because an absence is a deletion and not a value.
     * @param  mixed   $actorId      `users.id` of whoever recorded it, or null
     * @param  mixed   $warehouseId  the warehouse the goods came off. **ABSENT (`null`) KEEPS
     *                               WHATEVER IS ALREADY RECORDED; an EMPTY STRING CLEARS IT; a
     *                               number names one.** See {@see self::warehouseFor()} for why
     *                               the three cases are told apart.
     * @return bool                  whether a row was written
     */
    public function record(
        $storeId,
        $orderId,
        $stage,
        $actorId = null,
        $warehouseId = null
    ): bool {
        if (! is_string($stage) || ! in_array($stage, FulfilmentStage::RECORDED, true)) {
            /*
             * REFUSED RATHER THAN STORED, and this is what lets `FulfilmentStage::stageOf()` treat
             * anything outside the vocabulary as hand-written: if this writer could store a junk
             * stage, the default-deny rule in the machine would be refusing rows the product
             * itself had created. `not_started` is refused here too — see the parameter note.
             */
            Log::warning('An order fulfilment stage was refused: it is not one this platform records', [
                'store_id' => $storeId,
                'order_id' => $orderId,
                'stage' => is_scalar($stage) ? $stage : gettype($stage),
                'known' => FulfilmentStage::RECORDED,
            ]);

            return false;
        }

        $key = $this->orderKey($storeId, $orderId);

        if ($key === null || ! self::available()) {
            return false;
        }

        $existing = $this->rowFor($key['store_id'], $key['order_id']);
        $now = now();

        /*
         * THE TWO STAMPS ARE DERIVED FROM THE STAGE AND NEVER FROM THE CALLER, so they cannot
         * disagree with it. A pack KEEPS the pick's stamp — `updateOrInsert()` applies one array to
         * both the insert and the update, which is how `ReturnInspection` lost `created_at` on a
         * re-inspection — and reverting to `picked` CLEARS `packed_at`, because a stamp that
         * outlived its stage is a column that says nothing while looking as though it says when the
         * parcel was closed.
         */
        $pickedAt = $existing !== null && ! empty($existing->picked_at) ? $existing->picked_at : $now;
        $packedAt = $stage === FulfilmentStage::PACKED ? $now : null;

        $warehouse = $this->warehouseFor($key['store_id'], $warehouseId, $existing);

        try {
            /*
             * THE TWO KEY COLUMNS ARE SPELLED OUT RATHER THAN PASSED AS AN `$key` VARIABLE, and
             * that is not style: `ServiceLayerRawQueryInventoryTest` refused exactly that in
             * `ReturnInspection`'s first version, because the statement named `store_id` NOWHERE
             * and the census could not tell a scoped write from a platform-wide one. The census was
             * right about more than itself — a reader of the statement could not see the tenancy
             * predicate either.
             *
             * `upsert()` rather than `updateOrInsert()` so that the third argument can name exactly
             * the columns an existing row may change, with `created_at` deliberately absent from
             * it. (This needs the unique index the migration declares; without it MySQL would
             * insert duplicates and SQLite would raise on the `ON CONFLICT` target, so
             * `Ord008FulfilmentStageRecordTest::test_recording_picked_then_packed_leaves_one_row_and_both_timestamps`
             * is the premise test for the index as much as for this call.)
             */
            DB::table(self::TABLE)->upsert([[
                'store_id' => $key['store_id'],
                'order_id' => $key['order_id'],
                'stage' => $stage,
                'warehouse_id' => $warehouse,
                'picked_at' => $pickedAt,
                'packed_at' => $packedAt,
                'recorded_by' => is_numeric($actorId) && (int) $actorId > 0 ? (int) $actorId : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]], [
                'store_id', 'order_id',
            ], [
                'stage', 'warehouse_id', 'picked_at', 'packed_at', 'recorded_by', 'updated_at',
            ]);
        } catch (\Throwable $theWriteFailed) {
            /*
             * `\Throwable` and not `QueryException`, for the reason `ReturnInspection::record()`
             * gives: a narrow catch defends against one CAUSE of the outcome rather than the
             * outcome. An absent table, a renamed column, a lost connection and an `\Error` from
             * the logger all end the same way, and the caller needs to be told nothing was stored.
             */
            Log::error('An order fulfilment stage could not be recorded', [
                'store_id' => $key['store_id'],
                'order_id' => $key['order_id'],
                'stage' => $stage,
                'error' => $theWriteFailed->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * Take this order back to {@see FulfilmentStage::NOT_STARTED} by removing its row.
     *
     * An absence is a deletion rather than a stored value, so that "no stage recorded" has exactly
     * one representation and no reader has to tell a missing row from a row saying nothing. The
     * trail of who undid a pick and when is `AuditLog::record()`'s, the same split
     * `order_return_inspections` made.
     *
     * @param  mixed  $storeId
     * @param  mixed  $orderId
     * @return bool   whether a row was removed
     */
    public function clear($storeId, $orderId): bool
    {
        $key = $this->orderKey($storeId, $orderId);

        if ($key === null || ! self::available()) {
            return false;
        }

        try {
            return DB::table(self::TABLE)
                ->where('store_id', $key['store_id'])
                ->where('order_id', $key['order_id'])
                ->delete() > 0;
        } catch (\Throwable $theDeleteFailed) {
            Log::error('An order fulfilment stage could not be cleared', [
                'store_id' => $key['store_id'],
                'order_id' => $key['order_id'],
                'error' => $theDeleteFailed->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * WHICH WAREHOUSE THE ROW SHOULD CARRY AFTER THIS WRITE. Three cases, told apart.
     *
     * FOUND BY REVIEW RATHER THAN BY A FAILING TEST, and it is the same family as the pick stamp
     * above: `warehouse_id` records where the goods were PICKED FROM, so a later step that does
     * not mention a warehouse must not erase it. A merchant who picked from Bay 1 and then pressed
     * "Mark as packed" would have lost the attribution, and nothing else in the schema records it.
     *
     *     ABSENT (`null`)  the caller named no warehouse  -> keep whatever the row already has
     *     EMPTY (`''`)     the screen's blank option      -> clear it
     *     a number         a named warehouse              -> set it IF this store owns it
     *
     * THE EMPTY CASE IS NOT PEDANTRY. "Keep what is there whenever nothing useful arrives" would
     * make a wrong attribution unclearable, and the card's picker has a blank option precisely so
     * a merchant can remove one. `$request->warehouse_id` is `null` when the key is absent from
     * the body and `''` when the blank option is posted, so the two really do arrive differently.
     *
     * AND A REFUSED WAREHOUSE DOES NOT FALL THROUGH TO "NAMED NOTHING", which is the direction
     * that would have been a cross-tenant defect rather than a cosmetic one: another store's id
     * would have wiped this store's own attribution. Refused means refused — the stored value
     * stands.
     *
     * @param  mixed  $warehouseId
     * @param  object|null  $existing  the row as it stands, or null
     */
    private function warehouseFor(int $storeId, $warehouseId, ?object $existing): ?int
    {
        $stored = $existing !== null && $existing->warehouse_id !== null
            ? (int) $existing->warehouse_id
            : null;

        if ($warehouseId === null) {
            return $stored;
        }

        if (is_string($warehouseId) && trim($warehouseId) === '') {
            return null;
        }

        return $this->warehouseOfThisStore($storeId, $warehouseId) ?? $stored;
    }

    /**
     * THE MULTI-WAREHOUSE COORDINATION POINT. The warehouse id, only if it is this store's.
     *
     * The owner's decision says *"Coordinate this implementation with the multi-warehouse merchant
     * workflow"*, and picking is a warehouse activity. The ownership question is asked through
     * {@see WarehouseInventory::ownsWarehouse()} — that workstream's own rule rather than a second
     * copy of it — of the **ORDER's** store, which arrives as an argument from the order row. A
     * predicate built from caller-supplied values would only compare the caller's own two numbers.
     *
     * A foreign or unknown warehouse answers `null`: a wrong attribution is dropped, and the
     * picking record a merchant actually made still lands. That is the direction
     * `WarehouseInventory::sourceFrom()` takes — a sourcing write that does not happen leaves a
     * consistent record rather than failing the work around it.
     *
     * @param  mixed  $warehouseId
     */
    private function warehouseOfThisStore(int $storeId, $warehouseId): ?int
    {
        $id = filter_var($warehouseId, FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0 || ! WarehouseInventory::available()) {
            return null;
        }

        return WarehouseInventory::ownsWarehouse($storeId, $id) ? $id : null;
    }

    /**
     * The two key values as positive integers, or `null` when either is not one.
     *
     * `filter_var(..., FILTER_VALIDATE_INT)` and not `is_numeric`: the skill records that
     * `is_numeric` accepts `'5.9'` and rejects `'5abc'` while MySQL coerces `'5abc'` to row 5 in a
     * `WHERE id = ?` comparison.
     *
     * @param  mixed  $storeId
     * @param  mixed  $orderId
     * @return array{store_id: int, order_id: int}|null
     */
    private function orderKey($storeId, $orderId): ?array
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $order = filter_var($orderId, FILTER_VALIDATE_INT);

        if ($store === false || $store <= 0 || $order === false || $order <= 0) {
            return null;
        }

        return ['store_id' => $store, 'order_id' => $order];
    }
}
