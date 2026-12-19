<?php

namespace Tests\Contract;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-002(c)` — THE SHAPE REPO B WILL PARSE FOR THE STORE-MARKETS SCREEN, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/store-markets` is new, so nothing parses it yet — which is when the contract is
 * worth pinning. The admin app reads keys through helpers that do not throw on a missing one, so a
 * server-side rename yields a NULL, a ZERO or an empty list rather than an error, and a merchant is
 * shown an empty markets screen when real markets are waiting. This file holds the envelope so that
 * rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `markets`, `default_market_id`, `page`, `per_page`, `total`,
 *      `last_page`.
 *   2. **A MARKET ROW** — `id`, `name`, `code`, `is_default`, `is_active`, `price_count`.
 *   3. **`price_count` IS AN INTEGER AND IS THIS STORE'S OWN** — a visibility figure, not a price a
 *      shopper is charged.
 *   4. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 *
 * READ ONLY, AND NO MONEY TRAVELS ON THIS DOOR. A market is a name, a handle and two flags; the only
 * number on a row is the COUNT of price rows that point at it. So the ONLY numeric anywhere on the
 * raw envelope is `ApiResponser::success()`'s own `max_price => 0` — pinned here as a constant so a
 * real figure cannot slip in beside it unseen, the same control the price-list contract keeps.
 */
class StoreMarketApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;
    private const CATEGORY_A = 31;
    private const PRODUCT_A = 501;
    private const MARKET_A = 91;

    private const URI = '/api/admin/store-markets';

    /** The top-level keys under `data`. A rename of any one reddens this file. */
    private const DATA_KEYS = ['markets', 'default_market_id', 'page', 'per_page', 'total', 'last_page'];

    /** The keys on one market row. */
    private const ROW_KEYS = ['id', 'name', 'code', 'is_default', 'is_active', 'price_count'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
        $this->seedMarketAndPrices();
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

        $this->assertIsArray($response->json('data.markets'));
        $this->assertIsInt($response->json('data.total'));
        $this->assertIsInt($response->json('data.per_page'));
        $this->assertIsInt($response->json('data.last_page'));
        $this->assertSame(self::MARKET_A, (int) $response->json('data.default_market_id'),
            'the default-market id must travel so the app can mark the default');
    }

    public function test_a_row_carries_every_key_and_the_price_count(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $markets = $response->json('data.markets');
        $this->assertNotEmpty($markets, 'a store with a market must list at least one row');

        $row = $markets[0];
        foreach (self::ROW_KEYS as $key) {
            $this->assertArrayHasKey($key, $row, "a market row is missing `$key`");
        }

        $this->assertIsInt($row['id']);
        $this->assertIsString($row['name']);
        $this->assertIsString($row['code']);
        $this->assertIsBool($row['is_default']);
        $this->assertIsBool($row['is_active']);
        $this->assertIsInt($row['price_count']);

        $this->assertSame(self::MARKET_A, (int) $row['id']);
        $this->assertSame('Gulf', $row['name']);
        $this->assertSame('gulf', $row['code']);
        $this->assertTrue($row['is_default']);
        $this->assertTrue($row['is_active']);

        /* Two price rows target this market, so the count is 2 — an integer, this store's own. */
        $this->assertSame(2, $row['price_count'], 'the price count did not travel as the store\'s own integer');
    }

    public function test_the_raw_envelope_carries_no_money(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        /* No money travels on this door at all. `ApiResponser::success()`'s own `max_price => 0` is
           the ONLY numeric on the raw envelope; pinned so a real figure cannot slip in unseen. */
        $this->assertSame(0, $response->json('max_price'));
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* A driver's token PASSES `custom.auth` but is not a `User`, so this is a refusal with an
           outcome and no 401 — the shipped app force-clears its session on a 401. */
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-smk@example.test',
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
            'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a-smk@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a-smk@example.test',
            'theme_id' => '1', 'slug' => 'store-a-smk', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }

    private function seedMarketAndPrices(): void
    {
        \App\Models\Category::withoutGlobalScopes()->forceCreate([
            'id' => self::CATEGORY_A, 'name' => 'Cat', 'slug' => 'cat-smk-' . uniqid(),
            'store_id' => self::STORE_A,
        ]);

        DB::table('products')->insert([
            'id' => self::PRODUCT_A, 'name' => 'Widget', 'slug' => 'widget-smk-' . uniqid(),
            'category_id' => self::CATEGORY_A, 'price' => 10, 'track_stock' => 1, 'product_stock' => 0,
            'store_id' => self::STORE_A, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('store_markets')->insert([
            'id' => self::MARKET_A, 'store_id' => self::STORE_A, 'name' => 'Gulf', 'code' => 'gulf',
            'is_default' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Two price rows target this market, so its count must read 2.
        foreach ([12.00, 9.50] as $unit) {
            DB::table('price_lists')->insert([
                'store_id' => self::STORE_A, 'product_id' => self::PRODUCT_A, 'variant_id' => 0,
                'customer_group_id' => null, 'market_id' => self::MARKET_A,
                'unit_price' => $unit, 'is_active' => 1, 'priority' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
