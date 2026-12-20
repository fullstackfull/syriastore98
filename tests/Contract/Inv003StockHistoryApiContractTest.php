<?php

namespace Tests\Contract;

use App\Models\User;
use App\Services\StockCorrections;
use App\Services\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-003` — THE SHAPE REPO B WILL PARSE FOR THE STOCK-HISTORY SCREEN, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/inventory-history?product=<id>` is new, so nothing parses it yet — which is when the
 * contract is worth pinning. The admin app reads keys through helpers that do not throw on a missing
 * one, so a server-side rename yields a NULL or an empty list rather than an error, and a merchant is
 * shown an empty or wrong history when real rows are waiting. This file holds the envelope so that a
 * rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `product`, `variants`, `records_available`, `history`, `store_id`,
 *      `locale`, `limit`.
 *   2. **THE PRODUCT HEADER** — `id`, `name`, `variant_product`, `product_stock`.
 *   3. **`records_available`** — `movements`, `corrections` (the two dev-only tables' three-state
 *      reader, so a zero-row history reads as "no record available" and not "nothing happened").
 *   4. **A HISTORY ROW** — the whole {@see \App\Support\Commerce\StockHistory::forProduct()} shape:
 *      `kind`, `id`, `at`, `variant_id`, `direction`, `quantity`, `applied`, `order_id`, `reason`,
 *      `outcome`, `before`, `after`, `source`, `event`, `actor_id`, `note` — with a movement and a
 *      correction each carrying their own half and nulls in the other's columns.
 *   5. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 *
 * READ ONLY, AND NO MONEY TRAVELS ON THIS DOOR. A movement is a direction and a unit count, a
 * correction a pair of counts; the ONLY numeric on the raw envelope is `ApiResponser::success()`'s
 * own `max_price => 0` — pinned here as a constant so a real figure cannot slip in beside it unseen,
 * the same control the sibling doors keep.
 */
class Inv003StockHistoryApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;
    private const CATEGORY_A = 31;
    private const PRODUCT_A = 501;

    private const URI = '/api/admin/inventory-history';

    /** The top-level keys under `data`. A rename of any one reddens this file. */
    private const DATA_KEYS = ['product', 'variants', 'records_available', 'history', 'store_id', 'locale', 'limit'];

    /** The product header keys. */
    private const PRODUCT_KEYS = ['id', 'name', 'variant_product', 'product_stock'];

    /** Every key on one history row — the full StockHistory shape, both kinds flattened to one map. */
    private const ROW_KEYS = [
        'kind', 'id', 'at', 'variant_id', 'direction', 'quantity', 'applied', 'order_id',
        'reason', 'outcome', 'before', 'after', 'source', 'event', 'actor_id', 'note',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
        $this->seedCatalogueAndHistory();
    }

    public function test_the_envelope_carries_every_key_the_app_reads(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI . '?product=' . self::PRODUCT_A);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertIsString($response->json('message'));

        foreach (self::DATA_KEYS as $key) {
            $this->assertTrue(array_key_exists($key, $response->json('data')),
                "the envelope is missing `$key`, which the app reads");
        }

        foreach (self::PRODUCT_KEYS as $key) {
            $this->assertArrayHasKey($key, $response->json('data.product'), "the product header is missing `$key`");
        }

        $this->assertIsArray($response->json('data.history'));
        $this->assertIsArray($response->json('data.variants'));
        $this->assertIsInt($response->json('data.limit'));
        $this->assertSame(self::STORE_A, (int) $response->json('data.store_id'));

        foreach (['movements', 'corrections'] as $key) {
            $this->assertIsBool($response->json("data.records_available.$key"), "records_available.$key must be a bool");
        }
    }

    public function test_a_movement_row_and_a_correction_row_carry_every_key(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI . '?product=' . self::PRODUCT_A);
        $response->assertOk();

        $rows = $response->json('data.history');
        $this->assertCount(2, $rows, 'the seeded movement and correction both appear');

        foreach ($rows as $row) {
            foreach (self::ROW_KEYS as $key) {
                $this->assertArrayHasKey($key, $row, "a history row is missing `$key`");
            }
        }

        $movement = collect($rows)->firstWhere('kind', 'movement');
        $this->assertNotNull($movement, 'a movement row must appear');
        $this->assertSame('out', $movement['direction']);
        $this->assertSame(3, $movement['quantity']);
        $this->assertSame(4242, $movement['order_id']);
        $this->assertNull($movement['before'], 'a movement has no before/after');
        $this->assertNull($movement['after']);

        $correction = collect($rows)->firstWhere('kind', 'correction');
        $this->assertNotNull($correction, 'a correction row must appear');
        $this->assertSame(9, $correction['before']);
        $this->assertSame(10, $correction['after']);
        $this->assertNull($correction['direction'], 'a correction has no direction/quantity');
        $this->assertNull($correction['quantity']);

        // `at` is a string on every row, so the client can sort/display it without a type guard.
        foreach ($rows as $row) {
            $this->assertIsString($row['at'], 'every row carries `at` as a string');
        }
    }

    public function test_the_raw_envelope_carries_no_money(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI . '?product=' . self::PRODUCT_A);
        $response->assertOk();

        /* No money travels on this door. `ApiResponser::success()`'s own `max_price => 0` is the ONLY
           numeric on the raw envelope, pinned so a real figure cannot slip in unseen. */
        $this->assertSame(0, $response->json('max_price'));

        foreach ($response->json('data.history') as $row) {
            foreach (['price', 'cost', 'cost_price', 'amount', 'currency', 'currency_code', 'value'] as $money) {
                $this->assertArrayNotHasKey($money, $row, "a history row carried a money key `$money`");
            }
        }
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* A driver's token PASSES `custom.auth` but is not a `User`, so this is a refusal with an
           outcome and no 401 — the shipped app force-clears its session on a 401. */
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-invhc@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI . '?product=' . self::PRODUCT_A);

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
            'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a-invhc@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a-invhc@example.test',
            'theme_id' => '1', 'slug' => 'store-a-invhc', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }

    private function seedCatalogueAndHistory(): void
    {
        \App\Models\Category::withoutGlobalScopes()->forceCreate([
            'id' => self::CATEGORY_A, 'name' => 'Cat', 'slug' => 'cat-invhc-' . uniqid(),
            'store_id' => self::STORE_A,
        ]);

        DB::table('products')->insert([
            'id' => self::PRODUCT_A, 'name' => 'Widget', 'slug' => 'widget-invhc-' . uniqid(),
            'category_id' => self::CATEGORY_A, 'price' => 10, 'track_stock' => 1, 'product_stock' => 7,
            'variant_product' => 0, 'store_id' => self::STORE_A, 'created_by' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        StockCorrections::record([
            'store_id' => self::STORE_A, 'product_id' => self::PRODUCT_A,
            'quantity_before' => 9, 'quantity_after' => 10,
            'source' => StockCorrections::SOURCE_MERCHANT_FORM,
            'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
        ]);
        StockMovement::record([
            'store_id' => self::STORE_A, 'product_id' => self::PRODUCT_A, 'order_id' => 4242,
            'direction' => StockMovement::OUT, 'quantity' => 3, 'applied' => true,
            'reason' => StockMovement::REASON_ORDER_PLACE,
        ]);
    }
}
