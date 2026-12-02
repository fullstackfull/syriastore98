<?php

namespace Tests\Feature\Commerce;

use App\Support\Channels\ExternalOrderImport;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `P04-CH-01` OBLIGATION 4 — «استيراد الطلبات الخارجية دون تكرار», DRIVEN.
 * =================================================================================================
 *
 * *Importing external orders WITHOUT DUPLICATION.* §04-G's fourth bullet.
 *
 * `P04-CH-01`'s row calls this *"the one obligation with real coverage"* and is right about the
 * mechanism: `ZidProcessEvents::saveNewEvents()` acts only on `zid_events` rows whose
 * `processed_at` is NULL and stamps it afterwards, and `saveOrder()` keys on the EXTERNAL id with a
 * UNIQUE index behind it.
 *
 * **AND NOTHING ASSERTED ANY OF IT.** Measured 2026-12-02: `grep -rl` over `tests/` for the Zid
 * order import returns the OAuth install test and the conflict detector's, neither of which drives
 * a duplicate. So a correct mechanism with no instrument — and CLAUDE.md records what that costs:
 * *"That is how 3,660 lines with zero `payment_status` predicates and an 18-site date-boundary bug
 * survived 9,112 tests."*
 *
 * -------------------------------------------------------------------------------------------------
 * THE ENGINE IS ASKED ABOUT THE INDEX, NOT THE SOURCE
 * -------------------------------------------------------------------------------------------------
 *
 * The duplicate guarantee is a UNIQUE index in `2026_11_02_001400_create_zid_orders_table.php`, not
 * a branch. A test that only drove two events would still pass if the index were dropped and the
 * `exists()` branch left in place — and the branch alone races. So the index is asserted by making
 * the database refuse a duplicate, which is the only form of that claim that cannot decay.
 *
 * -------------------------------------------------------------------------------------------------
 * THE LEDGER RECORDS AND DOES NOT DECIDE
 * -------------------------------------------------------------------------------------------------
 *
 * `ExternalOrderImport` is the cross-channel claim point a second importer would use. Zid writes to
 * it and still decides duplication at its own index, because two mechanisms that can disagree need
 * a reconciler — `ARCH-002`, `EX-002`. That separation is asserted by EMPTYING the ledger and
 * re-running the same event: if the ledger were the decider, the order would be imported twice.
 */
final class ZidExternalOrderImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Nothing here should reach a courier. Every fixture order is already `sent` or is refused
        // for a missing `zid_stores` row, so `sendPendingOrders()` dials nothing -- and if that ever
        // stops being true, this makes it visible instead of attempting a real request.
        Http::preventStrayRequests();
    }

    private function event(int $zidOrderId, string $customerName, float $total = 100.0): void
    {
        DB::table('zid_events')->insert([
            'store_id' => 'zid-store-7',
            'event' => 'order.create',
            'payload' => json_encode([
                'id' => $zidOrderId,
                'store_id' => 'zid-store-7',
                'order_status' => ['code' => 'ready'],
                'consignee' => ['name' => $customerName, 'mobile' => '0991111111'],
                'order_total' => $total,
                'payment' => ['method' => ['code' => 'cod']],
                'shipping' => ['address' => ['city' => ['name' => 'دمشق'], 'formatted_address' => 'x']],
            ]),
            'processed_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function ledger(): ExternalOrderImport
    {
        return new ExternalOrderImport(DB::connection());
    }

    // ---- THE OBLIGATION ITSELF -------------------------------------------------------------- //

    public function test_one_external_order_arriving_twice_makes_exactly_one_row(): void
    {
        $this->event(70001, 'First delivery');
        $this->event(70001, 'Second delivery');

        $this->artisan('zid:process-events')->assertExitCode(0);

        $this->assertSame(1, DB::table('zid_orders')->where('zid_order_id', 70001)->count(),
            'the same external order was imported twice');

        // The premise: BOTH events really were processed, so the single row is the duplicate guard
        // working and not one event being dropped.
        $this->assertSame(2, DB::table('zid_events')->whereNotNull('processed_at')->count());
        $this->assertSame(
            'Second delivery',
            DB::table('zid_orders')->where('zid_order_id', 70001)->value('customer_name'),
            'the later payload was not applied, so the second event was not really handled'
        );
    }

    public function test_two_different_external_orders_make_two_rows(): void
    {
        $this->event(70002, 'A');
        $this->event(70003, 'B');

        $this->artisan('zid:process-events')->assertExitCode(0);

        $this->assertSame(2, DB::table('zid_orders')->count(),
            'the duplicate guard is refusing distinct orders: the key is wrong');
    }

    /** THE GUARANTEE IS THE SCHEMA'S. Asked of the engine, so a dropped index fails here. */
    public function test_the_external_id_is_unique_at_the_schema_level(): void
    {
        $this->event(70004, 'A');
        $this->artisan('zid:process-events')->assertExitCode(0);

        $row = (array) DB::table('zid_orders')->where('zid_order_id', 70004)->first();
        unset($row['id']);

        $this->expectException(QueryException::class);

        DB::table('zid_orders')->insert($row);
    }

    public function test_a_processed_event_is_never_acted_on_again(): void
    {
        $this->event(70005, 'A');
        $this->artisan('zid:process-events')->assertExitCode(0);

        DB::table('zid_orders')->where('zid_order_id', 70005)->update(['customer_name' => 'Edited by us']);

        $this->artisan('zid:process-events')->assertExitCode(0);

        $this->assertSame(
            'Edited by us',
            DB::table('zid_orders')->where('zid_order_id', 70005)->value('customer_name'),
            'a stamped event was replayed and overwrote a later local edit'
        );
    }

    // ---- THE LEDGER ------------------------------------------------------------------------- //

    public function test_the_import_is_recorded_in_the_ledger_against_the_channels_own_store_id(): void
    {
        $this->event(70006, 'A');
        $this->artisan('zid:process-events')->assertExitCode(0);

        $row = DB::table(ExternalOrderImport::TABLE)->where('external_order_id', '70006')->first();

        $this->assertNotNull($row, 'the import was not recorded in the cross-channel ledger');
        $this->assertSame('zid', $row->channel_code);
        $this->assertSame('zid-store-7', $row->channel_store_id);
        $this->assertSame('zid_orders', $row->local_table);
        $this->assertSame(
            (int) DB::table('zid_orders')->where('zid_order_id', 70006)->value('id'),
            (int) $row->local_id
        );
    }

    /**
     * THE TENANT IS NULL AND THAT IS THE RECORDED LIMITATION. `zid_stores` ties a channel store to a
     * Delivery Syria account and not to a tenant, so there is no `stores.id` to write — and the
     * merchant-scoped reader must therefore show nobody this row rather than everybody.
     */
    public function test_a_zid_import_records_no_tenant_and_is_shown_to_no_merchant(): void
    {
        $this->event(70007, 'A');
        $this->artisan('zid:process-events')->assertExitCode(0);

        $this->assertNull(
            DB::table(ExternalOrderImport::TABLE)->where('external_order_id', '70007')->value('store_id'),
            'a StoreSyria tenant was invented for a Zid store, which nothing ties to one'
        );

        // Every plausible merchant id, and none of them is shown it.
        foreach ([1, 7, 99] as $storeId) {
            $this->assertSame([], $this->ledger()->importsForStore($storeId));
        }

        // The operator-level question is still answerable, which is the whole point of two readers.
        $this->assertTrue($this->ledger()->isImported('zid', 'zid-store-7', '70007'));
    }

    public function test_a_repeat_sighting_adds_no_second_ledger_row(): void
    {
        $this->event(70008, 'A');
        $this->event(70008, 'B');

        $this->artisan('zid:process-events')->assertExitCode(0);

        $this->assertSame(
            1,
            DB::table(ExternalOrderImport::TABLE)->where('external_order_id', '70008')->count()
        );
    }

    /**
     * THE SEPARATION, ASSERTED RATHER THAN COMMENTED. Emptying the ledger must change nothing about
     * Zid's duplicate handling: if the ledger were the decider, the order would arrive twice.
     */
    public function test_the_ledger_does_not_decide_whether_a_zid_order_is_new(): void
    {
        $this->event(70009, 'First');
        $this->artisan('zid:process-events')->assertExitCode(0);

        $this->assertSame(1, DB::table(ExternalOrderImport::TABLE)->count(), 'premise: the ledger was written');

        DB::table(ExternalOrderImport::TABLE)->delete();
        DB::table('zid_events')->update(['processed_at' => null]);

        $this->artisan('zid:process-events')->assertExitCode(0);

        $this->assertSame(1, DB::table('zid_orders')->where('zid_order_id', 70009)->count(),
            'with the ledger emptied the order was imported again: the ledger is deciding duplication');
    }

    /**
     * OBLIGATION 5 APPLIED TO THE LEDGER. The migration is development-and-test only, so in
     * production the table is absent; and a ledger error must not lose an order that has already
     * been written.
     */
    public function test_a_ledger_failure_does_not_stop_an_order_import(): void
    {
        Schema::drop(ExternalOrderImport::TABLE);

        $this->event(70010, 'A');
        $this->artisan('zid:process-events')->assertExitCode(0);

        $this->assertSame(1, DB::table('zid_orders')->where('zid_order_id', 70010)->count(),
            'the order was lost because the ledger was not installed');
        $this->assertSame(
            'A',
            DB::table('zid_orders')->where('zid_order_id', 70010)->value('customer_name')
        );
    }
}
