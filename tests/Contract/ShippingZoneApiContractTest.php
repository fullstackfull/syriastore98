<?php

namespace Tests\Contract;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `SHIP-ZONES(a)` — THE SHAPE REPO B WILL PARSE FOR THE SHIPPING-ZONES SCREEN, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/shipping-zones` is new, so nothing parses it yet — which is when the contract is
 * worth pinning. The admin app reads keys through helpers that do not throw on a missing one, so a
 * server-side rename yields a NULL, a ZERO or an empty list rather than an error, and a merchant is
 * shown an empty zones screen when real zones are waiting. This file holds the envelope so that rename
 * reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `zones`, `page`, `per_page`, `total`, `last_page`.
 *   2. **A ZONE ROW** — `id`, `zone_name`, `country_id`, `country_name`, `state_id`, `state_name`,
 *      `method_names`, `method_count`.
 *   3. **`method_names` IS A LIST OF STRINGS AND `method_count` ITS INTEGER LENGTH** — names, never
 *      charges.
 *   4. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 *
 * READ ONLY, AND NO MONEY TRAVELS ON THIS DOOR. A zone is a name, a region and a list of method
 * NAMES; the only number on a row is the method COUNT. So the ONLY numeric anywhere on the raw
 * envelope is `ApiResponser::success()`'s own `max_price => 0` — pinned here as a constant so a real
 * figure cannot slip in beside it unseen, and the body is asserted to contain no `cost` key at all,
 * the same control the store-markets and price-list contracts keep.
 */
class ShippingZoneApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;
    private const ZONE_A = 71;

    private const URI = '/api/admin/shipping-zones';

    /** The top-level keys under `data`. A rename of any one reddens this file. */
    private const DATA_KEYS = ['zones', 'page', 'per_page', 'total', 'last_page'];

    /** The keys on one zone row. */
    private const ROW_KEYS = ['id', 'zone_name', 'country_id', 'country_name', 'state_id', 'state_name', 'method_names', 'method_count'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
        $this->seedZoneAndMethods();
    }

    public function test_the_envelope_carries_every_key_the_app_reads(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertIsString($response->json('message'));

        foreach (self::DATA_KEYS as $key) {
            $this->assertTrue(array_key_exists($key, $response->json('data')),
                "the envelope is missing `$key`, which the app reads");
        }

        $this->assertIsArray($response->json('data.zones'));
        $this->assertIsInt($response->json('data.total'));
        $this->assertIsInt($response->json('data.per_page'));
        $this->assertIsInt($response->json('data.last_page'));
    }

    public function test_a_row_carries_every_key_and_the_method_names(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $zones = $response->json('data.zones');
        $this->assertNotEmpty($zones, 'a store with a zone must list at least one row');

        $row = $zones[0];
        foreach (self::ROW_KEYS as $key) {
            $this->assertArrayHasKey($key, $row, "a zone row is missing `$key`");
        }

        $this->assertIsInt($row['id']);
        $this->assertIsString($row['zone_name']);
        $this->assertIsArray($row['method_names']);
        $this->assertIsInt($row['method_count']);

        $this->assertSame(self::ZONE_A, (int) $row['id']);
        $this->assertSame('Gulf', $row['zone_name']);
        /* Two methods attached, named in CSV order — strings, not charges. */
        $this->assertSame(['Flat Rate', 'Free shipping'], $row['method_names']);
        $this->assertSame(2, $row['method_count']);

        foreach ($row['method_names'] as $name) {
            $this->assertIsString($name, 'a method name must travel as a string, never a charge');
        }
    }

    public function test_the_raw_envelope_carries_no_money(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        /* No money travels on this door at all. `ApiResponser::success()`'s own `max_price => 0` is
           the ONLY numeric on the raw envelope; pinned so a real figure cannot slip in unseen. */
        $this->assertSame(0, $response->json('max_price'));

        /* And no charge key exists anywhere in the zones payload — a method here is a NAME only. */
        $this->assertStringNotContainsStringIgnoringCase(
            'cost',
            (string) json_encode($response->json('data.zones')),
            'no charge key may appear on this door'
        );
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* A driver's token PASSES `custom.auth` but is not a `User`, so this is a refusal with an
           outcome and no 401 — the shipped app force-clears its session on a 401. */
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-sz-contract@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $this->assertSame('not_authorised', $response->json('data.outcome'));
        $this->assertIsString($response->json('message'));
        $this->assertNotSame(401, $response->status());
    }

    // =============================================================================================

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    private function seedPrincipals(): void
    {
        DB::table('users')->insert([
            'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a-sz@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a-sz@example.test',
            'theme_id' => '1', 'slug' => 'store-a-sz', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }

    private function seedZoneAndMethods(): void
    {
        DB::table('shipping_zones')->insert([
            'id' => self::ZONE_A, 'zone_name' => 'Gulf', 'country_id' => null, 'state_id' => null,
            'shipping_method' => '', 'store_id' => self::STORE_A, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $flat = DB::table('shipping_methods')->insertGetId([
            'method_name' => 'Flat Rate', 'zone_id' => self::ZONE_A, 'cost' => 5.00,
            'store_id' => self::STORE_A, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $free = DB::table('shipping_methods')->insertGetId([
            'method_name' => 'Free shipping', 'zone_id' => self::ZONE_A, 'cost' => 0.00,
            'store_id' => self::STORE_A, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('shipping_zones')->where('id', self::ZONE_A)->update(['shipping_method' => "$flat,$free"]);
    }
}
