<?php

namespace Tests\Contract;

use App\Http\Controllers\HomeController;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-002` — THE SHAPE REPO B PARSES FOR THE ORDER-STATUS COUNT, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/order-status-report` is new, so nothing is installed against it yet — which is
 * exactly when the contract is worth pinning. The admin app reads keys through helpers that do not
 * throw on a missing one, so a server-side rename yields a ZERO, an empty list or a NULL rather than
 * an error, and a merchant is shown an empty chart when orders exist. This file holds the envelope so
 * that rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE ENVELOPE** — `counts`, `total`, `period`.
 *   2. **A COUNT ROW** — exactly `status` and `count`, AND NO MONEY KEY, so a future change that
 *      adds a per-status figure must change this file and be seen.
 *   3. **THE PERIOD ECHO** — `key`, `from`, `to`, `all_time`, `clamped`.
 *   4. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 */
class OrderStatusAnalyticsApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;

    private const URI = '/api/admin/order-status-report';

    /** The envelope keys repo B reads. A rename of any one reddens this file. */
    private const ENVELOPE_KEYS = ['counts', 'total', 'period'];

    /** The keys on one count row — exactly these two, nothing else. */
    private const COUNT_KEYS = ['status', 'count'];

    /** The keys on the period echo. */
    private const PERIOD_KEYS = ['key', 'from', 'to', 'all_time', 'clamped'];

    /** No count row may carry any of these — money is `RefundIntegrityService`'s, never a status count. */
    private const FORBIDDEN_MONEY_KEYS = [
        'price', 'final_price', 'refund', 'amount', 'credit', 'entitlement', 'revenue', 'total_price',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    public function test_the_envelope_carries_every_key_the_app_reads(): void
    {
        $this->order(HomeController::ORDER_STATUS_PENDING);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertIsString($response->json('message'));

        foreach (self::ENVELOPE_KEYS as $key) {
            $this->assertTrue(
                array_key_exists($key, $response->json('data')),
                "the envelope is missing `$key`, which the app reads"
            );
        }

        $this->assertIsArray($response->json('data.counts'));
        $this->assertIsInt($response->json('data.total'));
        $this->assertIsArray($response->json('data.period'));
    }

    public function test_a_count_row_is_a_status_and_a_count_and_no_money(): void
    {
        $this->order(HomeController::ORDER_STATUS_PENDING);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $row = $response->json('data.counts.0');
        $this->assertIsArray($row, 'the counts list carries at least one row');

        $this->assertSame(self::COUNT_KEYS, array_keys($row), 'a count row is exactly a status and a count');
        $this->assertIsInt($row['status']);
        $this->assertIsInt($row['count']);

        foreach ($response->json('data.counts') as $r) {
            foreach (self::FORBIDDEN_MONEY_KEYS as $forbidden) {
                $this->assertArrayNotHasKey($forbidden, $r, "a count row must carry no `$forbidden`");
            }
        }
    }

    public function test_the_period_echo_matches_the_documented_shape(): void
    {
        $this->order(HomeController::ORDER_STATUS_PENDING);

        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::URI . '?' . \App\Support\Analytics\AnalyticsPeriod::KEY_PERIOD . '=last_30_days');
        $response->assertOk();

        $period = $response->json('data.period');
        foreach (self::PERIOD_KEYS as $key) {
            $this->assertArrayHasKey($key, $period, "the period echo is missing `$key`");
        }

        $this->assertIsString($period['key']);
        $this->assertIsString($period['from']);
        $this->assertIsString($period['to']);
        $this->assertIsBool($period['all_time']);
        $this->assertIsBool($period['clamped']);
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
            'id' => 4, 'name' => \App\Http\Controllers\Api\OrderStatusAnalyticsApiController::PERMISSION,
            'display_name' => \App\Http\Controllers\Api\OrderStatusAnalyticsApiController::PERMISSION,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permission_role')->insert(['permission_id' => 4, 'role_id' => 3]);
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

    private function order(int $deliveredStatus): Order
    {
        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . uniqid('', false), 'order_date' => now(),
            'customer_id' => 1,
            'product_json' => json_encode([['product_id' => 501, 'variant_id' => 0, 'qty' => 1, 'name' => 'Line']]),
            'product_id' => '501',
            'final_price' => 100, 'product_price' => 100, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'stripe',
            'payment_status' => 'Paid', 'delivered_status' => $deliveredStatus,
            'store_id' => self::STORE_A,
        ]);
        $order->save();

        return $order;
    }
}
