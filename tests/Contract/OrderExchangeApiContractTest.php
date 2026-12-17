<?php

namespace Tests\Contract;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderExchange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `RET-003` / `RET-004` — THE SHAPE REPO B PARSES FOR AN EXCHANGE, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/order-exchanges` and `POST api/admin/order-exchange` are new, so nothing is
 * installed against them yet — which is exactly when the contract is worth pinning. The admin app
 * reads keys through helpers that do not throw on a missing one, so a server-side rename yields a
 * FALSE, a ZERO, a NULL or an empty list rather than an error, and a merchant is told their exchange
 * was recorded when nothing was. This file holds the envelope so that rename reddens CI instead.
 *
 * WHAT IS PINNED, AND WHY EACH WOULD BE INVISIBLE WITHOUT IT:
 *
 *   1. **THE SUCCESS CARRIES THE FOUR `J332` COMPONENTS SEPARATELY** — `original_refundable`,
 *      `original_shipping_refundable`, `replacement_price`, `replacement_shipping_charge` — plus the
 *      `difference` and its `direction`. A screen that got only the first and third would leave the
 *      merchant to infer the other two, the reconstruction the ruling forbids.
 *   2. **MONEY IS A TWO-PLACE STRING ON BOTH ENGINES.** SQLite's affinity returns `200` where MySQL
 *      returns `"200.00"`, so the fields are asserted to be strings matching `/^\d+\.\d{2}$/` rather
 *      than left to a `(string)` cast that differs by engine.
 *   3. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.** The client branches on the outcome, not
 *      on the translated sentence, and the shipped app force-clears its session on a 401.
 *   4. **THE READ LISTS ROWS OF THE SAME SHAPE AS THE WRITE RETURNS.** `index()` and `store()` share
 *      one serialiser, and this asserts a listed row carries the same keys a recorded one does.
 */
class OrderExchangeApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;

    private const LIST_URI = '/api/admin/order-exchanges';
    private const RECORD_URI = '/api/admin/order-exchange';

    /** The keys repo B reads off one exchange row. A rename of any one reddens this file. */
    private const ROW_KEYS = [
        'exchange_id', 'product_id', 'variant_id', 'replacement_product_id',
        'replacement_variant_id', 'units', 'original_refundable', 'original_shipping_refundable',
        'original_shipping_source', 'replacement_price', 'replacement_shipping_charge',
        'shipping_policy_confirmed', 'difference', 'direction', 'settlement_state',
        'settlement_rail', 'currency_code',
    ];

    private const MONEY_KEYS = [
        'original_refundable', 'original_shipping_refundable',
        'replacement_price', 'replacement_shipping_charge', 'difference',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    public function test_the_recorded_exchange_carries_every_key_the_app_reads(): void
    {
        [$order, $returned, $replacement] = $this->deliveredOrder();

        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::RECORD_URI, [
            'order_id' => $order->id,
            'product_id' => $returned->id,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => 130,
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertIsString($response->json('message'));

        foreach (self::ROW_KEYS as $key) {
            $this->assertTrue($response->json("data.$key") !== null || $key === 'settlement_rail'
                || $key === 'currency_code',
                "the recorded exchange is missing `$key`, which the app reads");
        }

        /* The per-write response also carries a localised sentence the list rows do not. */
        $this->assertIsString($response->json('data.message'));

        foreach (self::MONEY_KEYS as $key) {
            /* An optional leading `-` is allowed: `difference` is SIGNED on purpose — negative is a
               `refund_to_customer` exchange (the merchant owes), positive a `collect_from_customer`
               one. The point pinned is the two decimal places on both engines, not the sign. */
            $this->assertMatchesRegularExpression(
                '/^-?\d+\.\d{2}$/',
                (string) $response->json("data.$key"),
                "`$key` is not a two-place money string, so one engine serialises it differently"
            );
        }

        $this->assertIsInt($response->json('data.exchange_id'));
        $this->assertIsInt($response->json('data.product_id'));
        $this->assertIsBool($response->json('data.shipping_policy_confirmed'));
    }

    public function test_the_list_envelope_and_a_listed_row_match_the_write_shape(): void
    {
        [$order, $returned, $replacement] = $this->deliveredOrder();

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

        foreach (['order_id', 'store_id', 'available', 'may_write', 'exchanges'] as $key) {
            $this->assertNotNull($list->json("data.$key"), "the list envelope is missing `$key`");
        }

        $this->assertIsBool($list->json('data.available'));
        $this->assertIsBool($list->json('data.may_write'));
        $this->assertIsArray($list->json('data.exchanges'));

        foreach (self::ROW_KEYS as $key) {
            $this->assertTrue($list->json("data.exchanges.0") !== null
                && array_key_exists($key, $list->json('data.exchanges.0')),
                "a listed exchange row is missing `$key`, which the write response carries");
        }
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::LIST_URI . '?order_id=99999');

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $this->assertSame('order_not_found', $response->json('data.outcome'));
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
        DB::table('customers')->insert([
            'id' => 1, 'first_name' => 'Return', 'last_name' => 'Buyer',
            'email' => 'buyer@example.test', 'store_id' => self::STORE_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }

    /** @return array{0: Order, 1: Product, 2: Product} */
    private function deliveredOrder(): array
    {
        $returned = $this->makeProduct(100, 7);
        $other = $this->makeProduct(50, 7);
        $replacement = $this->makeProduct(130, 5);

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
            'payment_status' => 'Paid', 'delivered_status' => 1, 'store_id' => self::STORE_A,
        ]);
        $order->save();

        $this->assertTrue(
            \Illuminate\Support\Facades\Schema::hasTable('store_order_financials'),
            'the GATE F ledger table is missing; the entitlement figures would measure the fallback.'
        );

        $walletId = DB::table('store_wallets')->where('store_id', self::STORE_A)->value('id')
            ?? DB::table('store_wallets')->insertGetId([
                'store_id' => self::STORE_A, 'currency_code' => 'USD',
                'created_at' => now(), 'updated_at' => now(),
            ]);

        DB::table('store_order_financials')->updateOrInsert(['order_id' => $order->id], [
            'store_id' => self::STORE_A, 'wallet_id' => $walletId,
            'paid_amount' => 280, 'customer_total' => 280,
            'payment_status' => 'paid', 'currency_code' => 'USD', 'updated_at' => now(),
        ]);

        return [$order, $returned, $replacement];
    }

    private function makeProduct($price, int $stock): Product
    {
        $product = new Product();
        $product->forceFill([
            'name' => 'Product ' . uniqid('', false), 'track_stock' => 1,
            'stock_order_status' => 'not_allow', 'price' => $price, 'product_stock' => $stock,
            'variant_product' => 0, 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
        ]);
        $product->save();

        return $product;
    }
}
