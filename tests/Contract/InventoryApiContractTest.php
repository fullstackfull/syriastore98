<?php

namespace Tests\Contract;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-002` / `INV-009` — THE SHAPE REPO B WILL PARSE FOR THE STOCK-LEVELS SCREEN, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/inventory` is new, so nothing parses it yet — which is when the contract is worth
 * pinning. The admin app reads keys through helpers that do not throw on a missing one, so a
 * server-side rename yields a NULL, a ZERO or an empty list rather than an error, and a merchant is
 * shown an empty or wrong stock screen when real figures are waiting. This file holds the envelope so
 * that rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `products`, `warehouses_installed`, `ledger_installed`, `store_id`,
 *      `locale`, `page`, `per_page`, `total`, `last_page`.
 *   2. **A PRODUCT ROW WRAPPER** — `product` (a line), `variants` (a list of lines), `promised_until`.
 *   3. **A STOCK LINE** — the shared `StockHoldPayload::line()` shape: `line_key`, `product_id`,
 *      `variant_id`, `name`, the nine figures (`recorded`, `available`, `held`, `over_committed`,
 *      `reserved`, `on_hand`, `undetermined_orders`, `tracked`, `exists`), the two agreement booleans
 *      (`reserved_agrees`, `held_agrees`) and `over_committed_sentence`.
 *   4. **`available` IS CLAMPED (`INV-009`)** — a negative `recorded` yields `available: 0`.
 *   5. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 *
 * READ ONLY, AND NO MONEY TRAVELS ON THIS DOOR. Every figure is a unit count; the ONLY numeric on the
 * raw envelope is `ApiResponser::success()`'s own `max_price => 0` — pinned here as a constant so a
 * real figure cannot slip in beside it unseen, the same control the sibling doors keep.
 */
class InventoryApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;
    private const CATEGORY_A = 31;
    private const PRODUCT_A = 501;
    private const PRODUCT_NEG = 502;

    private const URI = '/api/admin/inventory';

    /** The top-level keys under `data`. A rename of any one reddens this file. */
    private const DATA_KEYS = [
        'products', 'warehouses_installed', 'ledger_installed', 'store_id', 'locale',
        'page', 'per_page', 'total', 'last_page',
    ];

    /** The wrapper around one product and its variants. */
    private const ROW_KEYS = ['product', 'variants', 'promised_until'];

    /** The keys on one stock line — the shared StockHoldPayload::line() shape. */
    private const LINE_KEYS = [
        'line_key', 'product_id', 'variant_id', 'name',
        'recorded', 'available', 'held', 'over_committed', 'reserved', 'on_hand',
        'undetermined_orders', 'tracked', 'exists',
        'reserved_agrees', 'held_agrees', 'over_committed_sentence',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
        $this->seedCatalogue();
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

        $this->assertIsArray($response->json('data.products'));
        $this->assertIsBool($response->json('data.warehouses_installed'));
        $this->assertIsBool($response->json('data.ledger_installed'));
        $this->assertIsInt($response->json('data.total'));
        $this->assertIsInt($response->json('data.per_page'));
        $this->assertIsInt($response->json('data.last_page'));
        $this->assertSame(self::STORE_A, (int) $response->json('data.store_id'));
    }

    public function test_a_product_row_and_its_line_carry_every_key(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $rows = $response->json('data.products');
        $this->assertNotEmpty($rows, 'a store with products must list at least one row');

        $row = collect($rows)->firstWhere('product.product_id', self::PRODUCT_A);
        $this->assertNotNull($row, 'the seeded product must appear');

        foreach (self::ROW_KEYS as $key) {
            $this->assertArrayHasKey($key, $row, "a product row is missing `$key`");
        }
        $this->assertIsArray($row['variants']);

        $line = $row['product'];
        foreach (self::LINE_KEYS as $key) {
            $this->assertArrayHasKey($key, $line, "a stock line is missing `$key`");
        }

        $this->assertIsInt($line['product_id']);
        $this->assertIsInt($line['variant_id']);
        $this->assertIsString($line['name']);
        $this->assertIsInt($line['recorded']);
        $this->assertIsInt($line['available']);
        $this->assertIsInt($line['held']);
        $this->assertIsInt($line['over_committed']);
        $this->assertIsInt($line['reserved']);
        $this->assertIsInt($line['on_hand']);
        $this->assertIsBool($line['tracked']);
        $this->assertIsBool($line['exists']);
        $this->assertIsBool($line['reserved_agrees']);
        $this->assertIsBool($line['held_agrees']);

        $this->assertSame(15, $line['recorded']);
        $this->assertSame(15, $line['available']);
    }

    public function test_a_negative_recorded_clamps_available_to_zero(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $row = collect($response->json('data.products'))->firstWhere('product.product_id', self::PRODUCT_NEG);
        $this->assertNotNull($row);

        /* INV-009: «عدم اعتبار المخزون السالب متاحاً للبيع الفوري». The negative survives in recorded
           (the merchant's oversell signal); available is clamped to 0. */
        $this->assertSame(-4, $row['product']['recorded']);
        $this->assertSame(0, $row['product']['available'], 'INV-009: a negative stock is never available');
    }

    public function test_the_raw_envelope_carries_no_money(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        /* No money travels on this door; every figure is a unit count. `ApiResponser::success()`'s
           own `max_price => 0` is the ONLY numeric on the raw envelope, pinned so a real figure
           cannot slip in unseen. */
        $this->assertSame(0, $response->json('max_price'));
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* A driver's token PASSES `custom.auth` but is not a `User`, so this is a refusal with an
           outcome and no 401 — the shipped app force-clears its session on a 401. */
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-invc@example.test',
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
            'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a-invc@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a-invc@example.test',
            'theme_id' => '1', 'slug' => 'store-a-invc', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }

    private function seedCatalogue(): void
    {
        \App\Models\Category::withoutGlobalScopes()->forceCreate([
            'id' => self::CATEGORY_A, 'name' => 'Cat', 'slug' => 'cat-invc-' . uniqid(),
            'store_id' => self::STORE_A,
        ]);

        DB::table('products')->insert([
            'id' => self::PRODUCT_A, 'name' => 'Widget', 'slug' => 'widget-invc-' . uniqid(),
            'category_id' => self::CATEGORY_A, 'price' => 10, 'track_stock' => 1, 'product_stock' => 15,
            'variant_product' => 0, 'store_id' => self::STORE_A, 'created_by' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('products')->insert([
            'id' => self::PRODUCT_NEG, 'name' => 'Oversold', 'slug' => 'oversold-invc-' . uniqid(),
            'category_id' => self::CATEGORY_A, 'price' => 10, 'track_stock' => 1, 'product_stock' => -4,
            'variant_product' => 0, 'store_id' => self::STORE_A, 'created_by' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
