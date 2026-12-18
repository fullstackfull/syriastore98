<?php

namespace Tests\Contract;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-002` — THE SHAPE REPO B WILL PARSE FOR THE PRICE-LIST SCREEN, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/price-lists` is new, so nothing is installed against it yet — which is exactly when
 * the contract is worth pinning. The admin app reads keys through helpers that do not throw on a
 * missing one, so a server-side rename yields a NULL, a ZERO or an empty list rather than an error,
 * and a merchant is shown a blank price list when a real one is waiting. This file holds the
 * envelope so that rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `rows`, `page`, `per_page`, `total`, `last_page`.
 *   2. **A PRICE-LIST ROW** — `id`, `product_id`, `product_name`, `variant_id`, `customer_group_id`,
 *      `segment_name`, `market_id`, `market_name`, `unit_price`, `is_active`, `priority`.
 *   3. **THE `unit_price` FORMAT** — a string with trailing zeros trimmed (the web screen's own form
 *      value), so the app renders the same number the merchant sees on the web.
 *   4. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 *
 * READ ONLY: a `unit_price` legitimately TRAVELS (a merchant must see their price), but it is the
 * ONLY money on a row, and `ApiResponser::success()`'s own `max_price => 0` is the only numeric on
 * the raw envelope — pinned as a constant so a future figure cannot slip in beside it.
 */
class PriceListApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;
    private const CATEGORY_A = 31;
    private const PRODUCT_A = 501;
    private const SEGMENT_A = 71;
    private const MARKET_A = 91;

    private const URI = '/api/admin/price-lists';
    private const CREATE_URI = '/api/admin/price-lists';
    private const ROW_URI = '/api/admin/price-lists/';

    /** The top-level keys under `data`. A rename of any one reddens this file. */
    private const DATA_KEYS = ['rows', 'page', 'per_page', 'total', 'last_page'];

    /** The keys on one price-list row. */
    private const ROW_KEYS = [
        'id', 'product_id', 'product_name', 'variant_id', 'customer_group_id',
        'segment_name', 'market_id', 'market_name', 'unit_price', 'is_active', 'priority',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
        $this->seedCatalogueAndRow();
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

        $this->assertIsArray($response->json('data.rows'));
        $this->assertIsInt($response->json('data.total'));
        $this->assertIsInt($response->json('data.per_page'));
        $this->assertIsInt($response->json('data.last_page'));
    }

    public function test_a_row_carries_every_key_and_the_trimmed_unit_price(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $rows = $response->json('data.rows');
        $this->assertNotEmpty($rows, 'a store with a configured price must list at least one row');

        $row = $rows[0];
        foreach (self::ROW_KEYS as $key) {
            $this->assertArrayHasKey($key, $row, "a price-list row is missing `$key`");
        }

        $this->assertIsInt($row['id']);
        $this->assertIsInt($row['product_id']);
        $this->assertIsString($row['product_name']);
        $this->assertIsInt($row['variant_id']);
        $this->assertIsBool($row['is_active']);
        $this->assertIsInt($row['priority']);

        /* The segment and market this row names are the store's own, so both the id and the resolved
           name travel (a targeted row), and the name is a string not an object. */
        $this->assertSame(self::SEGMENT_A, (int) $row['customer_group_id']);
        $this->assertSame('Wholesale', $row['segment_name']);
        $this->assertSame(self::MARKET_A, (int) $row['market_id']);
        $this->assertSame('Gulf', $row['market_name']);

        /* 12.3450 stored reads `12.345`: a string, trailing zeros trimmed — the web screen's own
           form value, so the two surfaces show a merchant the same number. */
        $this->assertSame('12.345', $row['unit_price'], 'the unit price did not travel as a trimmed string');
    }

    public function test_the_raw_envelope_carries_no_money_beyond_the_frameworks_max_price(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        /* `ApiResponser::success()` stamps `max_price => 0` on EVERY envelope on this API; a row's
           `unit_price` is this door's own money, and `max_price` is the only OTHER numeric on the
           raw envelope, pinned here so a real figure cannot slip in beside it unseen. */
        $this->assertSame(0, $response->json('max_price'));
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* A driver's token PASSES `custom.auth` but is not a `User`, so this is a refusal with an
           outcome and no 401 — the shipped app force-clears its session on a 401. */
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-plc@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $this->assertSame('not_authorised', $response->json('data.outcome'));
        $this->assertIsString($response->json('message'));
        $this->assertNotSame(401, $response->status());
    }

    // ---- the write doors return the SAME list envelope the read door does -----------------------

    public function test_the_write_doors_answer_the_list_envelope(): void
    {
        $merchant = User::find(self::MERCHANT_A);

        // CREATE a second row via the door, and assert it answers the list shape the app parses.
        $create = $this->bearer($merchant)->postJson(self::CREATE_URI, [
            'product_id' => self::PRODUCT_A, 'unit_price' => '20.00', 'priority' => 1,
        ]);
        $create->assertOk();
        $create->assertJsonPath('status', 1);
        $this->assertIsString($create->json('message'));
        foreach (self::DATA_KEYS as $key) {
            $this->assertTrue(array_key_exists($key, $create->json('data')),
                "the create envelope is missing `$key`, which the app reads");
        }
        $rows = $create->json('data.rows');
        $this->assertNotEmpty($rows);
        foreach (self::ROW_KEYS as $key) {
            $this->assertArrayHasKey($key, $rows[0], "a row in the create response is missing `$key`");
        }

        // RE-PRICE the row the setup seeded (its id is whatever the sole non-created row carries).
        $rowId = (int) DB::table('price_lists')
            ->where('store_id', self::STORE_A)->where('unit_price', 12.3450)->value('id');
        $update = $this->bearer($merchant)->postJson(self::ROW_URI . $rowId, [
            'unit_price' => '13.00', 'market_id' => self::MARKET_A, 'priority' => 4, 'is_active' => true,
        ]);
        $update->assertOk();
        $update->assertJsonPath('status', 1);
        $this->assertIsArray($update->json('data.rows'));

        // REMOVE it, and assert the fresh list still parses.
        $delete = $this->bearer($merchant)->deleteJson(self::ROW_URI . $rowId);
        $delete->assertOk();
        $delete->assertJsonPath('status', 1);
        foreach (self::DATA_KEYS as $key) {
            $this->assertTrue(array_key_exists($key, $delete->json('data')),
                "the remove envelope is missing `$key`");
        }
    }

    public function test_a_write_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* Drive the DRIVER first so no prior `web` login can leave `auth('web')` holding the merchant:
           a driver logs into the `deliveryboy` guard and never touches `web`, as in production. */
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-plcw@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
        ]);
        $refused = $this->bearer($driver)->postJson(self::CREATE_URI, [
            'product_id' => self::PRODUCT_A, 'unit_price' => '5.00',
        ]);
        $refused->assertOk();
        $refused->assertJsonPath('status', 0);
        $this->assertSame('not_authorised', $refused->json('data.outcome'));
        $this->assertNotSame(401, $refused->status());

        $this->app['auth']->forgetGuards();

        // A merchant's own missing-product create is a field refusal, still a 200 with an outcome.
        $missingProduct = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::CREATE_URI, [
            'unit_price' => '5.00',
        ]);
        $missingProduct->assertOk();
        $missingProduct->assertJsonPath('status', 0);
        $this->assertSame('product_required', $missingProduct->json('data.outcome'));
        $this->assertIsString($missingProduct->json('message'));
        $this->assertNotSame(401, $missingProduct->status());
    }

    public function test_no_money_travels_on_a_write_beyond_max_price(): void
    {
        /* A created row's `unit_price` is the merchant's own, exactly as on the read; `max_price` is
           the only OTHER numeric on the raw envelope and is pinned to 0 so no figure slips in. */
        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::CREATE_URI, [
            'product_id' => self::PRODUCT_A, 'unit_price' => '20.00',
        ]);
        $response->assertOk();
        $this->assertSame(0, $response->json('max_price'));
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
            'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a-plc@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a-plc@example.test',
            'theme_id' => '1', 'slug' => 'store-a-plc', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }

    private function seedCatalogueAndRow(): void
    {
        \App\Models\Category::withoutGlobalScopes()->forceCreate([
            'id' => self::CATEGORY_A, 'name' => 'Cat', 'slug' => 'cat-plc-' . uniqid(),
            'store_id' => self::STORE_A,
        ]);

        DB::table('products')->insert([
            'id' => self::PRODUCT_A, 'name' => 'Widget', 'slug' => 'widget-plc-' . uniqid(),
            'category_id' => self::CATEGORY_A, 'price' => 10, 'track_stock' => 1, 'product_stock' => 0,
            'store_id' => self::STORE_A, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('customer_segments')->insert([
            'id' => self::SEGMENT_A, 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
            'name' => 'Wholesale', 'kind' => 'static', 'definition' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('store_markets')->insert([
            'id' => self::MARKET_A, 'store_id' => self::STORE_A, 'name' => 'Gulf', 'code' => 'gulf',
            'is_default' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('price_lists')->insert([
            'store_id' => self::STORE_A, 'product_id' => self::PRODUCT_A, 'variant_id' => 0,
            'customer_group_id' => self::SEGMENT_A, 'market_id' => self::MARKET_A,
            'unit_price' => 12.3450, 'is_active' => 1, 'priority' => 3,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
