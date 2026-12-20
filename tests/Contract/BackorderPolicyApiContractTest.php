<?php

namespace Tests\Contract;

use App\Models\User;
use App\Services\Commerce\BackorderPromises;
use App\Support\Commerce\BackorderPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-006` — THE SHAPE REPO B WILL PARSE FOR THE BACKORDER-POLICY SCREEN, FIELD BY FIELD.
 * =================================================================================================
 *
 * The `backorder-policy` doors are new, so nothing is installed against them yet — which is exactly
 * when the contract is worth pinning. The admin app reads keys through helpers that do not throw on
 * a missing one, so a server-side rename yields a NULL, a ZERO or an empty list rather than an
 * error, and a merchant is shown a blank policy when a real one is waiting. This file holds the
 * envelope so that rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `store_default`, `choices`, `products`, `page`, `per_page`,
 *      `total`, `last_page`.
 *   2. **THE CHOICE SET** — exactly {@see BackorderPolicy::CHOICES}, so the app's three radio values
 *      cannot drift from the server's vocabulary.
 *   3. **A PRODUCT ROW** — `id`, `name`, `stock_order_status`, `promised_date` (a `Y-m-d` string or
 *      null; a promise is NOT money, so no amount key rides with it).
 *   4. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401** — on the read and on the two writes.
 *   5. **A WRITE ANSWERS THE SAME ENVELOPE** with `outcome: saved`, so the app adopts the
 *      authoritative state the gate read back rather than the value it posted.
 *
 * No money travels on any of these doors (a backorder policy is permissions and dates, not a
 * figure), and `ApiResponser::success()`'s own `max_price => 0` is the only numeric on the raw
 * envelope — pinned as a constant so a future figure cannot slip in beside it.
 */
class BackorderPolicyApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;
    private const CATEGORY_A = 31;
    private const PRODUCT_A = 501;

    private const URI = '/api/admin/backorder-policy';
    private const DEFAULT_URI = '/api/admin/backorder-policy/default';

    /** The top-level keys under `data`. A rename of any one reddens this file. */
    private const DATA_KEYS = ['store_default', 'choices', 'products', 'page', 'per_page', 'total', 'last_page'];

    /** The keys on one product row. */
    private const PRODUCT_KEYS = ['id', 'name', 'stock_order_status', 'promised_date'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
        $this->seedProductAndPolicy();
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

        $this->assertIsString($response->json('data.store_default'));
        $this->assertIsArray($response->json('data.products'));
        $this->assertIsInt($response->json('data.total'));
        $this->assertIsInt($response->json('data.per_page'));
    }

    public function test_the_choice_set_is_exactly_the_server_vocabulary(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $this->assertSame(
            BackorderPolicy::CHOICES,
            $response->json('data.choices'),
            'the choice set drifted from BackorderPolicy::CHOICES, so the app would offer a word the '
            . 'server does not recognise or miss one it does'
        );
    }

    public function test_a_product_row_carries_the_four_keys_and_a_promised_date(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $products = $response->json('data.products');
        $this->assertNotEmpty($products, 'a store with a permissive product lists at least one row');

        $row = $products[0];
        foreach (self::PRODUCT_KEYS as $key) {
            $this->assertArrayHasKey($key, $row, "a product row is missing `$key`");
        }

        $this->assertIsInt($row['id']);
        $this->assertIsString($row['stock_order_status']);
        $this->assertSame(now()->addDays(20)->format('Y-m-d'), $row['promised_date'],
            'the promised date did not travel as a Y-m-d string');

        /* A promise is permissions-and-dates, never money. No amount key rides with a product row. */
        foreach (['price', 'amount', 'final_price', 'cost', 'refund', 'credit'] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $row, "a backorder row must carry no `$forbidden`");
        }
    }

    public function test_the_raw_envelope_carries_no_money_beyond_the_frameworks_max_price(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        /* `ApiResponser::success()` stamps `max_price => 0` on EVERY envelope on this API; it is the
           only numeric that is not this door's own, pinned here so a real figure cannot slip in
           beside it unseen. */
        $this->assertSame(0, $response->json('max_price'));
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* A driver's token PASSES `custom.auth` but is not a `User`, so this is a refusal with an
           outcome and no 401 — the shipped app force-clears its session on a 401. */
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $this->assertSame('not_authorised', $response->json('data.outcome'));
        $this->assertIsString($response->json('message'));
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_default_write_answers_the_policy_envelope_with_outcome_saved(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->postJson(self::DEFAULT_URI, ['choice' => BackorderPolicy::ALLOW]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertSame('saved', $response->json('data.outcome'));
        $this->assertIsString($response->json('data.message'));

        foreach (self::DATA_KEYS as $key) {
            $this->assertTrue(array_key_exists($key, $response->json('data')),
                "a write envelope is missing `$key`, which the app reads back");
        }
        $this->assertSame(BackorderPolicy::ALLOW, $response->json('data.store_default'));
    }

    public function test_a_promise_write_answers_the_policy_envelope_with_outcome_saved(): void
    {
        $date = now()->addDays(40)->format('Y-m-d');

        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(
            '/api/admin/backorder-policy/products/' . self::PRODUCT_A . '/promise',
            ['available_from' => $date]
        );

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertSame('saved', $response->json('data.outcome'));

        $row = collect($response->json('data.products'))->firstWhere('id', self::PRODUCT_A);
        $this->assertNotNull($row, 'the promised product must appear in the refreshed envelope');
        $this->assertSame($date, $row['promised_date'], 'the new date did not travel back as Y-m-d');
    }

    public function test_a_write_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-w@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->postJson(self::DEFAULT_URI, ['choice' => BackorderPolicy::ALLOW]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $this->assertSame('not_authorised', $response->json('data.outcome'));
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_write_envelope_carries_no_money_beyond_the_frameworks_max_price(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->postJson(self::DEFAULT_URI, ['choice' => BackorderPolicy::ALLOW]);

        $response->assertOk();
        $this->assertSame(0, $response->json('max_price'),
            'a write envelope must carry no money beyond the framework max_price default');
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
            'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('roles')->insert([
            'id' => 3, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
            'store_id' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permissions')->insert([
            ['id' => 4, 'name' => 'Manage Products', 'display_name' => 'Manage Products',
                'created_at' => now(), 'updated_at' => now()],
            ['id' => 5, 'name' => 'Edit Products', 'display_name' => 'Edit Products',
                'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('permission_role')->insert([
            ['permission_id' => 4, 'role_id' => 3],
            ['permission_id' => 5, 'role_id' => 3],
        ]);
        DB::table('role_user')->insert([
            'role_id' => 3, 'user_id' => self::MERCHANT_A, 'user_type' => User::class,
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a@example.test',
            'theme_id' => '1', 'slug' => 'store-a', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }

    private function seedProductAndPolicy(): void
    {
        \App\Models\Category::withoutGlobalScopes()->forceCreate([
            'id' => self::CATEGORY_A, 'name' => 'Cat', 'slug' => 'cat-' . uniqid(),
            'store_id' => self::STORE_A,
        ]);

        DB::table('products')->insert([
            'id' => self::PRODUCT_A, 'name' => 'BP-' . self::PRODUCT_A, 'slug' => 'bp-' . uniqid(),
            'category_id' => self::CATEGORY_A, 'price' => 10, 'track_stock' => 1, 'product_stock' => 0,
            'stock_order_status' => BackorderPolicy::ALLOW, 'store_id' => self::STORE_A,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('settings')->insert([
            'name' => BackorderPromises::SETTING_NAME,
            'value' => json_encode([
                BackorderPromises::DEFAULT_KEY => BackorderPolicy::NOTIFY_CUSTOMER,
                BackorderPromises::PROMISED_KEY => [(string) self::PRODUCT_A => now()->addDays(20)->format('Y-m-d')],
            ]),
            'store_id' => self::STORE_A, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
