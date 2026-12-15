<?php

namespace Tests\Feature\Commerce;

use App\Support\Channels\ChannelDataOwnership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P04-CH-01` OBLIGATION 2 AT THE DOORS — the inbound half of «مزامنة ثنائية محكومة».
 * =================================================================================================
 *
 * `ChannelDataOwnershipTest` pins the RULE. This file pins its APPLICATION at the three inbound
 * doors that exist, which is where the obligation is either met or not:
 *
 *   `ZidProcessEvents::saveOrder()`     the channel's order payload, updating a row the platform
 *                                      also writes. Driven end to end here, because it is a console
 *                                      command and needs no credential.
 *   `ShopifyProductController::edit()`  the product resync. Not drivable without a Shopify token
 *                                      and a live shop, so its guard is asserted from source --
 *                                      and the SOURCE assertion is the honest instrument here, not
 *                                      a substitute for one: a test that drove the handler with no
 *                                      credential would take the `$response == false` branch and
 *                                      never reach the assignment, which is CLAUDE.md's
 *                                      "a precondition was never met" trap exactly.
 *   `WoocomProductController::edit()`   the same.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE ZID CASE IS A PIN RATHER THAN A DISCOVERY, SAID PLAINLY
 * -------------------------------------------------------------------------------------------------
 *
 * `saveOrder()`'s `$data` array is assembled from explicit `data_get()` calls and contains no
 * parcel column, so the first test below PASSED BEFORE the filter was added. That is honest and it
 * is the point: the implicit rule — a comment saying the update preserves `parcel_status` — is now
 * explicit, and the pin is what makes a future mapping that grows a parcel key a failure instead of
 * a silent money event (a reset `parcel_status` re-dispatches a parcel; `ChannelOrderConflicts`'s C1
 * is the state that produces).
 *
 * **SO THE GUARD IS PROVED BY MUTATION, NOT BY THIS TEST PASSING.** Measured: adding
 * `'parcel_status' => data_get($o, 'order_status.code')` to `saveOrder()`'s mapping leaves this file
 * GREEN with the filter in place, and turns it RED with the filter removed. Both directions are
 * recorded in the commit message, because only the pair is evidence.
 */
final class ChannelInboundOwnershipTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    protected function setUp(): void
    {
        parent::setUp();

        // Nothing here should reach a courier; if the dispatcher ever selects one of these rows the
        // fake makes that visible instead of letting a real request be attempted.
        Http::preventStrayRequests();
    }

    private function dispatchedZidOrder(int $zidOrderId = 55001): int
    {
        return (int) DB::table('zid_orders')->insertGetId([
            'zid_order_id' => $zidOrderId,
            'store_id' => 'zid-store-7',
            'customer_name' => 'Before',
            'customer_mobile' => '0990000000',
            'city' => 'دمشق',
            'address' => 'somewhere',
            'total' => 100.0,
            'payment_method' => 'cod',
            'status_code' => 'ready',
            'raw' => '{}',
            'parcel_status' => 'sent',
            'parcel_tracking' => 'TRK-1',
            'parcel_error' => null,
            'attempts' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function event(int $zidOrderId, string $statusCode, string $customerName): void
    {
        DB::table('zid_events')->insert([
            'store_id' => 'zid-store-7',
            'event' => 'order.status.update',
            'payload' => json_encode([
                'id' => $zidOrderId,
                'store_id' => 'zid-store-7',
                'order_status' => ['code' => $statusCode],
                'consignee' => ['name' => $customerName, 'mobile' => '0991111111'],
                'order_total' => 120.0,
                'payment' => ['method' => ['code' => 'cod']],
                'shipping' => ['address' => ['city' => ['name' => 'دمشق'], 'formatted_address' => 'x']],
            ]),
            'processed_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * THE BEHAVIOURAL CASE. The channel owns its own order status and the customer's details; the
     * platform owns the parcel. A later payload moves the first and may not touch the second.
     */
    public function test_a_later_channel_payload_does_not_touch_the_platforms_parcel_bookkeeping(): void
    {
        $id = $this->dispatchedZidOrder();
        $this->event(55001, 'cancelled', 'After');

        $this->artisan('zid:process-events')->assertExitCode(0);

        $row = DB::table('zid_orders')->where('id', $id)->first();

        // The premise: the channel's own fields really did move, so the assertions below are not
        // satisfied by the update never happening.
        $this->assertSame('cancelled', $row->status_code, 'the channel payload was not applied at all');
        $this->assertSame('After', $row->customer_name);

        // The platform's parcel bookkeeping, untouched.
        $this->assertSame('sent', $row->parcel_status);
        $this->assertSame('TRK-1', $row->parcel_tracking);
        $this->assertSame(2, (int) $row->attempts);
    }

    /** The event is acted on once, which is obligation 4's guarantee and this one's premise. */
    public function test_the_event_is_stamped_so_a_second_run_changes_nothing(): void
    {
        $id = $this->dispatchedZidOrder(55002);
        $this->event(55002, 'cancelled', 'After');

        $this->artisan('zid:process-events')->assertExitCode(0);
        DB::table('zid_orders')->where('id', $id)->update(['customer_name' => 'Edited by us']);
        $this->artisan('zid:process-events')->assertExitCode(0);

        $this->assertSame(
            'Edited by us',
            DB::table('zid_orders')->where('id', $id)->value('customer_name'),
            'a processed event was replayed'
        );
        $this->assertSame(0, DB::table('zid_events')->whereNull('processed_at')->count());
    }

    /**
     * THE GUARD IS IN THE PATH. Keyed on the method and on the call, never on a line: CLAUDE.md
     * records 147 hard-stale line citations across 104 test files, and a `\Log::warning` that moved
     * 82 lines inside one file was reported as undocumented because *the key* rotted.
     */
    public function test_the_zid_order_update_passes_its_payload_through_the_ownership_filter(): void
    {
        $source = $this->sourceWithoutComments('app/Console/Commands/ZidProcessEvents.php');

        $this->assertStringContainsString('ChannelDataOwnership', $source,
            'ZidProcessEvents no longer consults the ownership rule, so a payload can write the parcel columns');
        $this->assertStringContainsString("filterPlatformOwned('zid_orders'", $source);

        // The filter is applied to the array that is WRITTEN, before either branch uses it.
        $this->assertLessThan(
            strpos($source, "DB::table('zid_orders')->where('zid_order_id'"),
            strpos($source, 'filterPlatformOwned'),
            'the payload is filtered after it is written, which is not a filter'
        );
    }

    /**
     * BOTH PRODUCT RESYNC DOORS CONSULT THE RULE, and the census DISCOVERS them rather than naming
     * them. CLAUDE.md: *"a list of dangerous spellings is always short by the one nobody thought
     * of"* — and `ImportResyncOwnershipCompletenessTest` records the same mistake one level up,
     * where a hardcoded list of four resync handlers was short by three real doors.
     */
    public function test_every_product_resync_door_applies_the_ownership_rule(): void
    {
        $doors = glob(base_path('app/Http/Controllers/{Shopify,Woocom}Product*.php'), GLOB_BRACE) ?: [];

        $this->assertNotEmpty($doors, 'the product resync doors are not where this expects them: the census is vacuous');

        foreach ($doors as $door) {
            $source = $this->sourceWithoutComments('app/Http/Controllers/' . basename($door));
            $name = basename($door);

            $this->assertStringContainsString('ChannelDataOwnership', $source,
                $name . ' re-syncs a product without consulting the ownership rule, so the channel '
                . 'sets the merchant price and stock with nothing deciding that it may');
            $this->assertStringContainsString("applyInbound(", $source, $name);

            /*
             * AND THE GOVERNED COLUMNS ARE NO LONGER ASSIGNED DIRECTLY ON THE RESYNC PATH. The
             * import (create) path still assigns them and must: ownership governs an OVERWRITE, and
             * on a first import there is no platform value to protect. So the assertion is on the
             * COUNT of direct assignments -- one per governed column, in the create path -- which
             * goes up the moment a second ungoverned assignment appears.
             */
            foreach (['price', 'product_stock'] as $column) {
                $direct = preg_match_all('/\$product->' . $column . '\s*=/', $source);

                $this->assertLessThanOrEqual(1, $direct,
                    $name . " assigns \$product->{$column} {$direct} times. One is the create path, "
                    . 'which is ungoverned by design; a second is a resync assignment that bypasses '
                    . 'applyInbound().');
            }
        }
    }

    /** The absolute set really is absolute, read through the public rule rather than the constant. */
    public function test_the_parcel_columns_are_platform_owned_whatever_any_setting_says(): void
    {
        $ownership = new ChannelDataOwnership(DB::connection());

        foreach (['parcel_status', 'parcel_tracking', 'parcel_error', 'attempts'] as $column) {
            $this->assertTrue($ownership->platformOnly('zid_orders', $column), $column);
        }

        $this->assertFalse($ownership->platformOnly('zid_orders', 'status_code'),
            'the channel owns its own order status: governing it would stop the integration working');
    }
}
