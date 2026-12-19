<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderExchange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `RET-003` / `RET-004` — WHO MAY RECORD AN EXCHANGE FROM THE PHONE, AND WHAT A REFUSAL LEAVES.
 * =================================================================================================
 *
 * `GET api/admin/order-exchanges` and `POST api/admin/order-exchange` are the admin-API door onto an
 * engine the web panel has driven since `RET-003`. The engine, its gate and its money are tested in
 * depth by `J41OrderExchangeDoorTest` AT THE HANDLER; this file asks the question only an HTTP test
 * can — *who gets through `custom.auth`, and what is written behind each refusal* — because a
 * `Customer`'s and a `DeliveryBoy`'s token both PASS that middleware while `auth('web')` stays null.
 *
 * THE THREE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_manage_order_is_refused} — the verdict (an unpermissioned
 *     staff member OF THE OWNING STORE, so `Manage Order` is a question that can be asked of them).
 *   - {@see test_the_owning_merchant_records_an_exchange_and_is_told_the_figures} — the positive
 *     control, so "nobody got in" cannot pass for a working gate.
 *   - {@see test_another_stores_merchant_is_refused_and_not_a_401} — the tenancy control.
 *
 * Refusals are keyed on the REASON (`data.outcome`) and on the ABSENCE of a written row, never on a
 * status code alone: `not_authorised`, `order_not_found` and a line refusal are opposite facts a
 * status cannot tell apart, and the shipped app force-clears its session on a 401, so every refusal
 * is asserted to be anything BUT 401.
 */
class OrderExchangeApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const STORE_B = 22;

    private const MERCHANT_A = 7;
    private const MERCHANT_B = 8;
    private const STAFF_A = 10;

    private const LIST_URI = '/api/admin/order-exchanges';
    private const RECORD_URI = '/api/admin/order-exchange';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    // ---- the three census legs ------------------------------------------------------------------

    public function test_a_staff_member_without_manage_order_is_refused(): void
    {
        [$order, $returned, $replacement] = $this->deliveredOrderWithAReturnedLine(self::STORE_A);

        $response = $this->bearer(User::find(self::STAFF_A))->postJson(self::RECORD_URI, [
            'order_id' => $order->id,
            'product_id' => $returned->id,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => 130,
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', OrderExchange::REFUSED_NOT_AUTHORISED);
        $this->assertNothingRecorded($order);
        $this->assertNotSame(401, $response->status());
    }

    public function test_the_owning_merchant_records_an_exchange_and_is_told_the_figures(): void
    {
        [$order, $returned, $replacement] = $this->deliveredOrderWithAReturnedLine(self::STORE_A);

        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::RECORD_URI, [
            'order_id' => $order->id,
            'product_id' => $returned->id,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => 130,
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.product_id', (int) $returned->id);

        $exchangeId = (int) $response->json('data.exchange_id');
        $this->assertGreaterThan(0, $exchangeId);

        /* The difference and direction are the whole commercial content, and money is a two-place
           string on both engines — the SQLite-affinity hazard the web success response records. */
        $this->assertSame('130.00', $response->json('data.replacement_price'));
        $this->assertIsString($response->json('data.difference'));
        $this->assertNotSame('', (string) $response->json('data.direction'));
        $this->assertSame(1, (int) DB::table(OrderExchange::TABLE)
            ->where('original_order_id', $order->id)->count());
    }

    public function test_another_stores_merchant_is_refused_and_not_a_401(): void
    {
        [$order, $returned, $replacement] = $this->deliveredOrderWithAReturnedLine(self::STORE_A);

        /* A valid token for a REAL merchant of another tenant — no middleware can catch this; only
           the policy's `sameStore` limb does, and both merchants hold `Manage Order`, so this is the
           OWNERSHIP refusal and not the permission one. */
        $response = $this->bearer(User::find(self::MERCHANT_B))->postJson(self::RECORD_URI, [
            'order_id' => $order->id,
            'product_id' => $returned->id,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => 130,
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', OrderExchange::REFUSED_NOT_AUTHORISED);
        $this->assertNothingRecorded($order);
        $this->assertNotSame(401, $response->status());
    }

    // ---- the token-boundary trap: a merchant alone proves nothing -------------------------------

    public function test_a_shoppers_token_is_refused_and_records_nothing(): void
    {
        [$order, $returned, $replacement] = $this->deliveredOrderWithAReturnedLine(self::STORE_A);

        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A,
        ]);

        $response = $this->bearer($customer)->postJson(self::RECORD_URI, [
            'order_id' => $order->id,
            'product_id' => $returned->id,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => 130,
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', OrderExchange::REFUSED_NOT_AUTHORISED);
        $this->assertNothingRecorded($order);
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_drivers_token_is_refused_and_records_nothing(): void
    {
        [$order, $returned, $replacement] = $this->deliveredOrderWithAReturnedLine(self::STORE_A);

        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A,
            'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->postJson(self::RECORD_URI, [
            'order_id' => $order->id,
            'product_id' => $returned->id,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => 130,
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', OrderExchange::REFUSED_NOT_AUTHORISED);
        $this->assertNothingRecorded($order);
        $this->assertNotSame(401, $response->status());
    }

    // ---- the read door, and the two different "no" answers --------------------------------------

    public function test_the_read_door_lists_this_orders_exchanges(): void
    {
        [$order, $returned, $replacement] = $this->deliveredOrderWithAReturnedLine(self::STORE_A);

        $this->bearer(User::find(self::MERCHANT_A))->postJson(self::RECORD_URI, [
            'order_id' => $order->id,
            'product_id' => $returned->id,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => 130,
        ])->assertJsonPath('status', 1);

        $list = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::LIST_URI . '?order_id=' . $order->id);

        $list->assertOk();
        $list->assertJsonPath('status', 1);
        $list->assertJsonPath('data.order_id', (int) $order->id);
        $list->assertJsonPath('data.available', true);
        $list->assertJsonCount(1, 'data.exchanges');
        $list->assertJsonPath('data.exchanges.0.product_id', (int) $returned->id);
    }

    public function test_another_stores_merchant_cannot_read_this_orders_exchanges(): void
    {
        [$order] = $this->deliveredOrderWithAReturnedLine(self::STORE_A);

        $response = $this->bearer(User::find(self::MERCHANT_B))
            ->getJson(self::LIST_URI . '?order_id=' . $order->id);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', OrderExchange::REFUSED_NOT_AUTHORISED);
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_missing_order_is_order_not_found_and_not_authorised_are_different(): void
    {
        $missing = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::LIST_URI . '?order_id=99999');

        $missing->assertOk();
        $missing->assertJsonPath('status', 0);
        $missing->assertJsonPath('data.outcome', 'order_not_found');

        /* A missing order and a foreign order are DIFFERENT answers — web parity (404 vs 403). */
        [$order] = $this->deliveredOrderWithAReturnedLine(self::STORE_A);
        $foreign = $this->bearer(User::find(self::MERCHANT_B))
            ->getJson(self::LIST_URI . '?order_id=' . $order->id);
        $foreign->assertJsonPath('data.outcome', OrderExchange::REFUSED_NOT_AUTHORISED);
    }

    public function test_a_line_that_is_not_returned_is_refused_by_its_own_reason(): void
    {
        /* The SECOND line of the fixture order is not returned, so an exchange against it is refused
           with the engine's own reason — proving the door carries the state through, not a generic
           error. */
        [$order, , $replacement] = $this->deliveredOrderWithAReturnedLine(self::STORE_A);

        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::RECORD_URI, [
            'order_id' => $order->id,
            'product_id' => $this->untouchedLineProductId($order),
            'replacement_product_id' => $replacement->id,
            'replacement_price' => 130,
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', OrderExchange::REFUSED_LINE_NOT_RETURNED);
        $this->assertNothingRecorded($order);
    }

    // =============================================================================================

    private function assertNothingRecorded(Order $order): void
    {
        $this->assertSame(0, (int) DB::table(OrderExchange::TABLE)
            ->where('original_order_id', $order->id)->count());
    }

    private function untouchedLineProductId(Order $order): int
    {
        $lines = json_decode((string) $order->product_json, true);

        foreach (is_array($lines) ? $lines : [] as $line) {
            if (is_array($line) && empty($line['return'])) {
                return (int) ($line['product_id'] ?? 0);
            }
        }

        return 0;
    }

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
            [
                'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::MERCHANT_B, 'name' => 'Merchant B', 'email' => 'b@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_B,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* Staff of store A, created_by the merchant, holding NO role — so `Manage Order` is
                   a question that can be asked of them and the answer is no. */
                'id' => self::STAFF_A, 'name' => 'Staff A', 'email' => 'staff@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now(),
            ],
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
            ['role_id' => 3, 'user_id' => self::MERCHANT_A, 'user_type' => User::class],
            ['role_id' => 3, 'user_id' => self::MERCHANT_B, 'user_type' => User::class],
        ]);

        DB::table('stores')->insert([
            [
                'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a@example.test',
                'theme_id' => '1', 'slug' => 'store-a', 'created_by' => self::MERCHANT_A,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::STORE_B, 'name' => 'Store B', 'email' => 'store-b@example.test',
                'theme_id' => '1', 'slug' => 'store-b', 'created_by' => self::MERCHANT_B,
                'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        DB::table('customers')->insert([
            'id' => 1, 'first_name' => 'Return', 'last_name' => 'Buyer',
            'email' => 'buyer@example.test', 'store_id' => self::STORE_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (new User())->flushCache();
    }

    /**
     * A delivered order whose first line is returned, plus a replacement product. Mirrors
     * `J41OrderExchangeDoorTest`'s fixture, including the GATE F ledger row the paid-amount bound
     * reads; a second, unreturned line keeps the return partial.
     *
     * @return array{0: Order, 1: Product, 2: Product}
     */
    private function deliveredOrderWithAReturnedLine(int $storeId): array
    {
        $returned = $this->makeProduct($storeId, 100, 7);
        $other = $this->makeProduct($storeId, 50, 7);
        $replacement = $this->makeProduct($storeId, 130, 5);

        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . uniqid('', false), 'order_date' => now(),
            'customer_id' => 1,
            'product_json' => json_encode([
                [
                    'product_id' => $returned->id, 'variant_id' => 0, 'qty' => 2,
                    'final_price' => 200, 'name' => 'Returned line', 'return' => 1,
                ],
                [
                    'product_id' => $other->id, 'variant_id' => 0, 'qty' => 1,
                    'final_price' => 50, 'name' => 'Untouched line',
                ],
            ]),
            'product_id' => $returned->id . ',' . $other->id,
            'final_price' => 280, 'product_price' => 250, 'delivery_price' => 20,
            'tax_price' => 10, 'coupon_price' => 0, 'payment_type' => 'stripe',
            'payment_status' => 'Paid', 'delivered_status' => 1, 'store_id' => $storeId,
        ]);
        $order->save();

        $this->assertTrue(
            \Illuminate\Support\Facades\Schema::hasTable('store_order_financials'),
            'the GATE F ledger table is missing, so the paid-amount bound the entitlement engine '
            . 'reads cannot be written and the figures would measure the orders.final_price fallback.'
        );

        $walletId = DB::table('store_wallets')->where('store_id', $storeId)->value('id')
            ?? DB::table('store_wallets')->insertGetId([
                'store_id' => $storeId, 'currency_code' => 'USD',
                'created_at' => now(), 'updated_at' => now(),
            ]);

        DB::table('store_order_financials')->updateOrInsert(['order_id' => $order->id], [
            'store_id' => $storeId, 'wallet_id' => $walletId,
            'paid_amount' => 280, 'customer_total' => 280,
            'payment_status' => 'paid', 'currency_code' => 'USD', 'updated_at' => now(),
        ]);

        return [$order, $returned, $replacement];
    }

    private function makeProduct(int $storeId, $price, int $stock): Product
    {
        $product = new Product();
        $product->forceFill([
            'name' => 'Product ' . uniqid('', false), 'track_stock' => 1,
            'stock_order_status' => 'not_allow', 'price' => $price, 'product_stock' => $stock,
            'variant_product' => 0, 'store_id' => $storeId, 'created_by' => self::MERCHANT_A,
        ]);
        $product->save();

        return $product;
    }
}
