<?php

namespace Tests\Contract;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `RET-002` — THE SHAPE REPO B PARSES FOR THE RETURN WORKLIST, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/order-returns` is new, so nothing is installed against it yet — which is exactly
 * when the contract is worth pinning. The admin app reads keys through helpers that do not throw on
 * a missing one, so a server-side rename yields a FALSE, a ZERO, a NULL or an empty list rather than
 * an error, and a merchant is shown an empty worklist when returns are waiting. This file holds the
 * envelope so that rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE WORKLIST ENVELOPE** — `available`, `readable`, `inspection_required`, `state`,
 *      `orders`, `total_orders`, `awaiting_on_this_page`, `page`, `per_page`, `pages`.
 *   2. **AN ORDER ROW** — `order_id`, `order_reference`, `return_status`, `lines`, `awaiting`,
 *      `readable`.
 *   3. **A LINE** — `product_id`, `variant_id`, `quantity`, `name`, `variant_name`,
 *      `shopper_flagged`, `verdict`, `condition` — AND NO MONEY KEY, which is the builder's property
 *      (2) made part of the wire contract so a future change that adds a per-line figure must change
 *      this file and be seen.
 *   4. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 */
class OrderReturnQueueApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;

    private const URI = '/api/admin/order-returns';
    private const INSPECT_URI = '/api/admin/order-return-inspection';

    /** The keys repo B reads off a recorded-verdict envelope. A rename reddens this file. */
    private const INSPECT_KEYS = ['order_id', 'product_id', 'variant_id', 'verdict', 'resellable', 'condition', 'message'];

    /** The worklist envelope keys repo B reads. A rename of any one reddens this file. */
    private const ENVELOPE_KEYS = [
        'available', 'readable', 'inspection_required', 'state', 'orders',
        'total_orders', 'awaiting_on_this_page', 'page', 'per_page', 'pages',
    ];

    /** The keys on one order row. */
    private const ROW_KEYS = ['order_id', 'order_reference', 'return_status', 'lines', 'awaiting', 'readable'];

    /** The keys on one returned line. */
    private const LINE_KEYS = [
        'product_id', 'variant_id', 'quantity', 'name', 'variant_name',
        'shopper_flagged', 'verdict', 'condition',
    ];

    /** No line may carry any of these — money is `RefundIntegrityService`'s, never the worklist's. */
    private const FORBIDDEN_MONEY_KEYS = [
        'price', 'final_price', 'refund', 'amount', 'credit', 'entitlement', 'total_price',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    public function test_the_worklist_envelope_carries_every_key_the_app_reads(): void
    {
        $this->returnOrder();

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertIsString($response->json('message'));

        foreach (self::ENVELOPE_KEYS as $key) {
            $this->assertTrue(
                array_key_exists($key, $response->json('data')),
                "the worklist envelope is missing `$key`, which the app reads"
            );
        }

        $this->assertIsBool($response->json('data.available'));
        $this->assertIsBool($response->json('data.readable'));
        $this->assertIsBool($response->json('data.inspection_required'));
        $this->assertIsArray($response->json('data.orders'));
        $this->assertIsInt($response->json('data.total_orders'));
        $this->assertIsInt($response->json('data.page'));
        $this->assertIsInt($response->json('data.per_page'));
        $this->assertIsInt($response->json('data.pages'));
    }

    public function test_an_order_row_and_its_lines_match_the_documented_shape(): void
    {
        $this->returnOrder();

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $row = $response->json('data.orders.0');
        $this->assertIsArray($row, 'the worklist lists at least one returned order');

        foreach (self::ROW_KEYS as $key) {
            $this->assertArrayHasKey($key, $row, "an order row is missing `$key`");
        }

        $this->assertIsInt($row['order_id']);
        $this->assertIsInt($row['return_status']);
        $this->assertIsArray($row['lines']);
        $this->assertIsBool($row['readable']);

        $line = $row['lines'][0];
        $this->assertIsArray($line, 'the returned order carries at least one line');

        foreach (self::LINE_KEYS as $key) {
            $this->assertArrayHasKey($key, $line, "a return line is missing `$key`");
        }

        $this->assertIsInt($line['product_id']);
        $this->assertIsInt($line['quantity']);
        $this->assertIsBool($line['shopper_flagged']);

        foreach (self::FORBIDDEN_MONEY_KEYS as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $line, "a return line must carry no `$forbidden`");
        }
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

    public function test_the_recorded_verdict_envelope_matches_the_documented_shape(): void
    {
        $order = $this->returnOrder();

        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::INSPECT_URI, [
            'order_id' => $order->id, 'product_id' => 501, 'verdict' => 'resellable',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertIsString($response->json('message'));

        foreach (self::INSPECT_KEYS as $key) {
            $this->assertTrue(
                array_key_exists($key, $response->json('data')),
                "the recorded-verdict envelope is missing `$key`, which the app reads"
            );
        }

        $this->assertIsInt($response->json('data.order_id'));
        $this->assertIsInt($response->json('data.product_id'));
        $this->assertIsInt($response->json('data.variant_id'));
        $this->assertSame('resellable', $response->json('data.verdict'));
        $this->assertIsBool($response->json('data.resellable'));
        $this->assertIsString($response->json('data.condition'));
        $this->assertIsString($response->json('data.message'));

        /* The write envelope carries no money either — a verdict is a condition, not a credit. */
        foreach (self::FORBIDDEN_MONEY_KEYS as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $response->json('data'), "the verdict envelope must carry no `$forbidden`");
        }
    }

    public function test_a_write_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        $order = $this->returnOrder();

        /* A driver's token PASSES `custom.auth` but is not a `User`: a refusal with an outcome and no
           401, the same discriminator the read door uses, so the app branches identically. */
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'wdriver@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->postJson(self::INSPECT_URI, [
            'order_id' => $order->id, 'product_id' => 501, 'verdict' => 'resellable',
        ]);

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
            'id' => 4, 'name' => 'Manage Order', 'display_name' => 'Manage Order',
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

    private function returnOrder(): Order
    {
        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . uniqid('', false), 'order_date' => now(),
            'customer_id' => 1,
            'product_json' => json_encode([
                [
                    'product_id' => 501, 'variant_id' => 0, 'qty' => 2,
                    'final_price' => 200, 'name' => 'Returned line', 'return' => 1,
                ],
            ]),
            'product_id' => '501',
            'final_price' => 200, 'product_price' => 180, 'delivery_price' => 20,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'stripe',
            'payment_status' => 'Paid', 'delivered_status' => 1,
            'return_status' => 1, 'store_id' => self::STORE_A,
        ]);
        $order->save();

        return $order;
    }
}
