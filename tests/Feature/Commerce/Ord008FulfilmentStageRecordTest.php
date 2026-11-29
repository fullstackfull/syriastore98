<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Services\OrderFulfilment;
use App\Services\WarehouseInventory;
use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `ORD-008` — THE STORE OF RECORD FOR THE PICKED AND PACKED STAGES.
 *
 * {@see \App\Services\OrderFulfilment} is the only writer of `order_fulfilment_stages`, and these
 * cases pin the two properties the whole additive design rests on:
 *
 *   1. **`orders.delivered_status` IS NEVER WRITTEN.** Asserted on the raw table rather than
 *      through Eloquent, because `Order` is `Cachable` and CLAUDE.md records three measured false
 *      readings from a stale cached row.
 *   2. **EVERY STATEMENT NAMES `store_id`.** `Order` is not in `config/tenancy.php`'s
 *      `scoped_models` and `null_tenant => 'open'` means an unresolved scope adds no predicate at
 *      all, so the store predicate is written at each call site and the store always arrives from
 *      the ORDER rather than from request input.
 */
class Ord008FulfilmentStageRecordTest extends TestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const STORE_B = 22;
    private const ACTOR = 7;

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_migration_created_the_table_and_its_columns(): void
    {
        /*
         * THE PREMISE. CLAUDE.md: *a precondition that was never met* is one of the measured ways a
         * test passes for the wrong reason — every case below would read "nothing is recorded" if
         * the table were absent, and `available()` answers false there by design, so the service
         * would return its empty answers and every absence assertion would hold vacuously.
         */
        $this->assertTrue(Schema::hasTable(OrderFulfilment::TABLE));
        $this->assertTrue(OrderFulfilment::available());

        foreach ([
            'store_id', 'order_id', 'stage', 'warehouse_id',
            'picked_at', 'packed_at', 'recorded_by',
        ] as $column) {
            $this->assertTrue(
                Schema::hasColumn(OrderFulfilment::TABLE, $column),
                OrderFulfilment::TABLE . ' has no ' . $column . ' column'
            );
        }

        /* AND NO `notes`, which a first draft had and nothing ever collected or displayed. The
           migration's own header carries the argument: a second place for order text on a screen
           that already has the Order Notes card. */
        $this->assertFalse(Schema::hasColumn(OrderFulfilment::TABLE, 'notes'));
    }

    public function test_an_order_with_no_row_is_not_started(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);

        $this->assertSame(
            FulfilmentStage::NOT_STARTED,
            $this->service()->stageFor(self::STORE_A, $order->id)
        );
        $this->assertNull($this->service()->rowFor(self::STORE_A, $order->id));
    }

    public function test_recording_picked_then_packed_leaves_one_row_and_both_timestamps(): void
    {
        /*
         * THE CLOCK IS MOVED BETWEEN THE TWO WRITES, AND THAT IS WHAT MAKES THE CASE ABLE TO FAIL.
         * CLAUDE.md's measured failure mode: *the test cannot tell the two readings apart* — a
         * placeholder that posted `0` for every jurisdiction level let a mutant that read `0` as a
         * selection survive, because with every level `0` the two behaviours give the same answer.
         * MEASURED HERE: a mutant rewriting `picked_at` to `now()` on the pack SURVIVED this case,
         * because both writes landed in the same second and SQLite stores the stamp to the second,
         * so "the pick's stamp was kept" and "the pick's stamp was overwritten" produced identical
         * strings. Two pinned, distinct times separate them.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        \Illuminate\Support\Carbon::setTestNow('2026-11-29 09:00:00');

        $this->assertTrue($this->service()->record(
            self::STORE_A, $order->id, FulfilmentStage::PICKED, self::ACTOR
        ));

        $picked = $this->service()->rowFor(self::STORE_A, $order->id);
        $this->assertSame(FulfilmentStage::PICKED, $picked->stage);
        $this->assertNotNull($picked->picked_at, 'the pick is stamped');
        $this->assertNull($picked->packed_at, 'nothing has been packed yet');
        $this->assertSame(self::ACTOR, (int) $picked->recorded_by);

        \Illuminate\Support\Carbon::setTestNow('2026-11-29 11:30:00');

        $this->assertTrue($this->service()->record(
            self::STORE_A, $order->id, FulfilmentStage::PACKED, self::ACTOR
        ));

        $this->assertSame(
            1,
            DB::table(OrderFulfilment::TABLE)->where('order_id', $order->id)->count(),
            'a second stage REPLACES the row rather than appending one, so no reader has to '
            . 'resolve a disagreement between two rows — the posture `ReturnInspection` takes '
            . 'and for the same reason'
        );

        $packed = $this->service()->rowFor(self::STORE_A, $order->id);
        $this->assertSame(FulfilmentStage::PACKED, $packed->stage);
        $this->assertStringStartsWith('2026-11-29 11:30:00', (string) $packed->packed_at);
        $this->assertStringStartsWith(
            '2026-11-29 09:00:00',
            (string) $packed->picked_at,
            'the pack must not restamp the pick: the two times are 150 minutes apart, so a '
            . 'rewrite is visible'
        );
        $this->assertSame(
            $picked->picked_at,
            $packed->picked_at,
            'THE TIME OF THE PICK SURVIVES THE PACK. `updateOrInsert()` applies one array to both '
            . 'the insert and the update, which is how `ReturnInspection` lost `created_at` on a '
            . 're-inspection; the pick stamp is the same shape of fact.'
        );
    }

    public function test_reverting_to_picked_clears_only_the_packing_stamp(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);

        $this->service()->record(self::STORE_A, $order->id, FulfilmentStage::PICKED, self::ACTOR);
        $this->service()->record(self::STORE_A, $order->id, FulfilmentStage::PACKED, self::ACTOR);
        $this->service()->record(self::STORE_A, $order->id, FulfilmentStage::PICKED, self::ACTOR);

        $row = $this->service()->rowFor(self::STORE_A, $order->id);

        $this->assertSame(FulfilmentStage::PICKED, $row->stage);
        $this->assertNull(
            $row->packed_at,
            'a reopened parcel is not packed, and a stamp that outlived its stage would be a '
            . 'column that says nothing while looking as though it says when the parcel was closed'
        );
        $this->assertNotNull($row->picked_at);
    }

    public function test_clearing_the_stage_removes_the_row_because_not_started_is_an_absence(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);

        $this->service()->record(self::STORE_A, $order->id, FulfilmentStage::PICKED, self::ACTOR);
        $this->assertTrue($this->service()->clear(self::STORE_A, $order->id));

        $this->assertSame(
            FulfilmentStage::NOT_STARTED,
            $this->service()->stageFor(self::STORE_A, $order->id)
        );
        $this->assertSame(0, DB::table(OrderFulfilment::TABLE)->count());
    }

    public function test_an_unrecognised_stage_is_refused_rather_than_stored(): void
    {
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);

        foreach ([FulfilmentStage::NOT_STARTED, 'Picked', 'picking', '', 'shipped'] as $junk) {
            $this->assertFalse(
                $this->service()->record(self::STORE_A, $order->id, $junk, self::ACTOR),
                var_export($junk, true) . ' must not be storable'
            );
        }

        $this->assertSame(
            0,
            DB::table(OrderFulfilment::TABLE)->count(),
            'the writer accepts only the two RECORDED stages, which is what lets '
            . 'FulfilmentStage::stageOf() treat anything else as hand-written'
        );
    }

    public function test_the_stage_is_filed_under_the_store_it_is_given_and_is_invisible_to_another(): void
    {
        $orderA = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);

        $this->service()->record(self::STORE_A, $orderA->id, FulfilmentStage::PICKED, self::ACTOR);

        $this->assertSame(
            FulfilmentStage::NOT_STARTED,
            $this->service()->stageFor(self::STORE_B, $orderA->id),
            'EVERY read names store_id, so store B asking about store A\'s order id sees nothing. '
            . 'Without the predicate this would answer "picked" — the shape of a cross-tenant read, '
            . 'and no global scope would have supplied it (Order is not in scoped_models).'
        );

        $this->assertNull($this->service()->rowFor(self::STORE_B, $orderA->id));
        $this->assertFalse($this->service()->clear(self::STORE_B, $orderA->id));

        $this->assertSame(
            FulfilmentStage::PICKED,
            $this->service()->stageFor(self::STORE_A, $orderA->id),
            'and the control: the owning store still sees it, so the refusal above is the '
            . 'predicate and not a write that never happened'
        );
    }

    public function test_recording_a_stage_writes_nothing_to_delivered_status(): void
    {
        /*
         * THE WHOLE COMPATIBILITY ARGUMENT, AS AN ASSERTION. Read from the RAW table, because
         * `Order` is `Cachable`: an Eloquent read here could serve the pre-write row and report
         * "unchanged" whether or not the service touched the column.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::STATE_CONFIRMED);
        $before = DB::table('orders')->where('id', $order->id)->first();

        $this->service()->record(self::STORE_A, $order->id, FulfilmentStage::PICKED, self::ACTOR);
        $this->service()->record(self::STORE_A, $order->id, FulfilmentStage::PACKED, self::ACTOR);
        $this->service()->clear(self::STORE_A, $order->id);

        $after = DB::table('orders')->where('id', $order->id)->first();

        $this->assertEquals(
            (array) $before,
            (array) $after,
            'NOT ONE COLUMN OF `orders` may move. An old client sees exactly the row it would '
            . 'have seen had this feature never shipped, which is what makes the representation '
            . 'additive in the strongest available sense.'
        );
        $this->assertSame(
            FulfilmentStateMachine::STATE_CONFIRMED,
            (int) $after->delivered_status
        );
    }

    /*
    |--------------------------------------------------------------------------
    | The multi-warehouse coordination point
    |--------------------------------------------------------------------------
    */

    public function test_a_warehouse_of_the_orders_own_store_is_recorded(): void
    {
        $this->assertTrue(
            WarehouseInventory::available(),
            'premise: the warehouse tables exist in this environment, so the case below can store one'
        );

        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);
        $warehouseId = WarehouseInventory::createWarehouse(self::STORE_A, [
            'name' => 'Shelf row 3', 'is_default' => 0,
        ]);

        $this->assertTrue($this->service()->record(
            self::STORE_A, $order->id, FulfilmentStage::PICKED, self::ACTOR, $warehouseId
        ));

        $this->assertSame(
            $warehouseId,
            (int) $this->service()->rowFor(self::STORE_A, $order->id)->warehouse_id
        );
    }

    public function test_another_stores_warehouse_is_not_recorded_and_the_stage_still_is(): void
    {
        /*
         * THE TENANCY QUESTION IS ASKED OF THE **ORDER'S** STORE, never of request input: a
         * predicate built from caller-supplied values only compares the caller's own two numbers,
         * which CLAUDE.md records as having produced four separate defects.
         * `WarehouseInventory::ownsWarehouse()` is the one definition, so this cannot drift from
         * the warehouse workstream's own rule.
         *
         * The STAGE still lands. A foreign warehouse id is a wrong attribution, not a reason to
         * refuse the picking record a merchant actually made — the same direction
         * `WarehouseInventory::sourceFrom()` takes, where a sourcing write that does not happen
         * leaves a consistent record rather than failing the order.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);
        $foreign = WarehouseInventory::createWarehouse(self::STORE_B, [
            'name' => 'Another store\'s shelf', 'is_default' => 0,
        ]);

        $this->assertTrue($this->service()->record(
            self::STORE_A, $order->id, FulfilmentStage::PICKED, self::ACTOR, $foreign
        ));

        $row = $this->service()->rowFor(self::STORE_A, $order->id);

        $this->assertSame(FulfilmentStage::PICKED, $row->stage);
        $this->assertNull(
            $row->warehouse_id,
            'a warehouse belonging to another store must not be attributed to this pick'
        );
    }

    public function test_a_pack_that_names_no_warehouse_keeps_the_picks(): void
    {
        /*
         * FOUND BY REVIEW, NOT BY A FAILING TEST, AND IT IS THE SAME FAMILY AS THE PICK STAMP.
         * `warehouse_id` records where the goods were PICKED FROM, so a later step that does not
         * mention a warehouse must not erase it — a merchant who picked from Bay 1 and then pressed
         * "Mark as packed" would have lost the attribution, and nothing else records it.
         *
         * THE THREE CASES ARE DISTINGUISHED BY ABSENT vs EMPTY vs NAMED, because "keep what is
         * there" alone would make the warehouse unclearable: the screen's picker has a blank option
         * and posting it must be able to remove a wrong attribution.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);
        $bay = WarehouseInventory::createWarehouse(self::STORE_A, ['name' => 'Bay 1', 'is_default' => 0]);

        $this->service()->record(self::STORE_A, $order->id, FulfilmentStage::PICKED, self::ACTOR, $bay);

        /* ABSENT: the pack names no warehouse, so the pick's survives. */
        $this->service()->record(self::STORE_A, $order->id, FulfilmentStage::PACKED, self::ACTOR);
        $this->assertSame(
            $bay,
            (int) $this->service()->rowFor(self::STORE_A, $order->id)->warehouse_id,
            'the pack erased the warehouse the pick recorded'
        );

        /* NAMED: a different warehouse wins. */
        $other = WarehouseInventory::createWarehouse(self::STORE_A, ['name' => 'Bay 2', 'is_default' => 0]);
        $this->service()->record(self::STORE_A, $order->id, FulfilmentStage::PICKED, self::ACTOR, $other);
        $this->assertSame(
            $other,
            (int) $this->service()->rowFor(self::STORE_A, $order->id)->warehouse_id
        );

        /* EMPTY: the screen's blank option clears it. */
        $this->service()->record(self::STORE_A, $order->id, FulfilmentStage::PACKED, self::ACTOR, '');
        $this->assertNull(
            $this->service()->rowFor(self::STORE_A, $order->id)->warehouse_id,
            'the blank option could not clear a wrong attribution'
        );
    }

    public function test_a_foreign_warehouse_does_not_erase_the_one_already_recorded(): void
    {
        /*
         * THE TWO RULES COMPOSE IN THE SAFE DIRECTION. A foreign warehouse id is dropped — the
         * ownership question, asked of the ORDER's store — and dropping it must not then be read as
         * "the caller named nothing", because that would let another store's id wipe this store's
         * attribution. Refused means refused: the stored value stands.
         */
        $order = $this->makeOrder(self::STORE_A, FulfilmentStateMachine::PENDING);
        $mine = WarehouseInventory::createWarehouse(self::STORE_A, ['name' => 'Mine', 'is_default' => 0]);
        $foreign = WarehouseInventory::createWarehouse(self::STORE_B, ['name' => 'Theirs', 'is_default' => 0]);

        $this->service()->record(self::STORE_A, $order->id, FulfilmentStage::PICKED, self::ACTOR, $mine);
        $this->service()->record(self::STORE_A, $order->id, FulfilmentStage::PACKED, self::ACTOR, $foreign);

        $this->assertSame(
            $mine,
            (int) $this->service()->rowFor(self::STORE_A, $order->id)->warehouse_id,
            'another store\'s warehouse id wiped this store\'s own attribution'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    private function service(): OrderFulfilment
    {
        return app(OrderFulfilment::class);
    }

    private function makeOrder(int $storeId, $deliveredStatus): Order
    {
        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . uniqid('', false),
            'order_date' => now(),
            'customer_id' => 1,
            'product_json' => json_encode([[
                'product_id' => 1, 'variant_id' => 0, 'qty' => 1,
                'price' => 10, 'final_price' => 10, 'name' => 'Line',
            ]]),
            'product_id' => '1',
            'final_price' => 10, 'product_price' => 10, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'cod',
            'payment_status' => 'Paid', 'delivered_status' => $deliveredStatus,
            'store_id' => $storeId,
        ]);
        $order->save();

        return $order;
    }
}
