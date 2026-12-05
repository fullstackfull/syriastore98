<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderController;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderExchange;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `RET-003` / `RET-004` — THE DOOR THAT RECORDS AN EXCHANGE.
 *
 * `OrderController::order_exchange()` is the production caller of `App\Services\OrderExchange`.
 * Without it the service would be the **`F237` shape this repository keeps re-finding** — a
 * mechanism recorded as DONE whose production callers never existed, so a control that read as
 * working was inert for every real order. `ReturnConditionInspectionDoorTest` exists for the same
 * reason beside the same service's sibling, and this file is deliberately its twin.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * DRIVEN THROUGH THE HANDLER, NOT THE ROUTE, AND THAT IS NOT A SHORTCUT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CLAUDE.md: *a handler-level check behind an `abort()`ing middleware is invisible to an HTTP test*
 * — the middleware answers 403 and the handler is never reached, so the route returns 403 whether or
 * not the handler checks anything. `PlanController::planDisable` ADMITTED a `Customer` typed
 * `super admin` behind a gate whose HTTP tests were green (`GAP-307`). The authorisation here is
 * `$this->authorize('updateStatus', $order)` **inside** the handler — and again inside the service —
 * so the handler is what these cases call.
 *
 * **EVERY REFUSAL IS KEYED ON ITS REASON**, not on a status: an `AuthorizationException` (only the
 * policy raises it) is a different fact from a 404 (only the missing row) and from a 422 carrying a
 * named `state` (only the service). A 422 alone would be satisfied by any of five refusals, and the
 * state is what distinguishes *"not delivered"* from *"no quoted price"* — opposite instructions to
 * a merchant.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * A REAL MERCHANT FOR THE OWNERSHIP CASE, AND THE OPERATOR SEPARATELY
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `OrderPolicy::allow()` tests `isPlatformAdmin` FIRST and returns true, so a `super admin`
 * principal short-circuits the gate before it asks about ownership — a suite that drove only the
 * operator would prove nothing about `sameStore()`. Both merchants hold `Manage Order` through the
 * shared global `admin` role that `Utility::addNewData()` really seeds, so the cross-store refusal
 * is the OWNERSHIP limb and not the permission limb.
 */
class J41OrderExchangeDoorTest extends TestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const STORE_B = 22;

    private const MERCHANT_A = 7;
    private const MERCHANT_B = 8;
    private const OPERATOR = 9;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    protected function tearDown(): void
    {
        Auth::logout();
        Cache::flush();

        parent::tearDown();
    }

    // ══════════════════════════════════════════════════════════════════════════ THE HAPPY PATH

    public function test_the_owning_merchant_records_an_exchange_and_is_told_the_figures(): void
    {
        $this->actAs(self::MERCHANT_A);
        [$order, $returned, $replacement] = $this->deliveredOrderWithAReturnedLine(self::STORE_A);

        $response = $this->callDoor($order, $returned->id, $replacement->id, '130.00');

        $this->assertSame(200, $response->status());

        $body = $response->getData(true);

        $this->assertSame('success', $body['status']);
        $this->assertSame(OrderExchange::EXCHANGED, $body['state']);

        /*
         * THE FIGURES ARE IN THE RESPONSE. A merchant told only "saved" would have to go and find
         * out later who owes whom, and the difference plus its direction is the whole commercial
         * content of an exchange. The order's line is 200.00 and the ledger records 200.00 paid, so
         * a 130.00 replacement leaves the merchant owing 70.00.
         */
        $this->assertSame('200.00', $body['original_refundable']);
        $this->assertSame('130.00', $body['replacement_price']);
        $this->assertSame('-70.00', $body['difference']);
        $this->assertSame(OrderExchange::DIRECTION_REFUND, $body['direction']);

        $this->assertSame(
            1,
            DB::table(OrderExchange::TABLE)->where('original_order_id', $order->id)->count(),
            'the door reported success and recorded nothing'
        );
    }

    /**
     * THE PLATFORM OPERATOR IS ADMITTED, AND THEY ARE ADMITTED **FIRST**.
     *
     * There is no super-admin bypass in this application: operator status is a string comparison on
     * `users.type` and Laratrust's `permissions_as_gates` is false, so `isAbleTo()` ALONE REFUSES
     * THE PLATFORM OPERATOR. An operator-last ordering would lock them out of the support workflow
     * entirely, which `OrderPolicy::allow()`'s own comment records happening once already.
     */
    public function test_the_platform_operator_is_admitted(): void
    {
        $this->actAs(self::OPERATOR);
        [$order, $returned, $replacement] = $this->deliveredOrderWithAReturnedLine(self::STORE_A);

        $this->assertSame(200, $this->callDoor($order, $returned->id, $replacement->id, '130.00')->status());
    }

    // ══════════════════════════════════════════════════════════════════════════ THE REFUSALS

    /**
     * ANOTHER STORE'S MERCHANT IS REFUSED BY THE POLICY, AND THE REFUSAL IS THE POLICY'S.
     *
     * `AuthorizationException` is raised by `$this->authorize()` and by nothing else in this
     * handler, so catching that specific type is what makes this the ownership limb rather than any
     * other 403-shaped outcome. Both merchants hold `Manage Order`, so the permission limb passes
     * for both and only `sameStore()` can refuse.
     */
    public function test_another_stores_merchant_is_refused_by_the_policy(): void
    {
        $this->actAs(self::MERCHANT_A);
        [$order, $returned, $replacement] = $this->deliveredOrderWithAReturnedLine(self::STORE_A);

        $this->actAs(self::MERCHANT_B);

        $this->assertTrue(
            User::withoutGlobalScopes()->find(self::MERCHANT_B)->isAbleTo('Manage Order'),
            'premise: merchant B must HOLD the permission, or this case measures the permission limb'
        );

        try {
            $this->callDoor($order, $returned->id, $replacement->id, '130.00');
            $this->fail('another store\'s merchant recorded an exchange against this order');
        } catch (AuthorizationException $theOwnershipLimbRefused) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(
            0,
            DB::table(OrderExchange::TABLE)->count(),
            'the refusal must write nothing'
        );
    }

    /**
     * A MISSING ORDER IS A 404 AND NOT A 403.
     *
     * CLAUDE.md: *a gateless handler's own "not found" branch is also a 302, so a 302 from a missing
     * row and a 302 from a gate are the same status and opposite facts.* Here the two are
     * deliberately different codes, and this case is what keeps them that way — a 403 here would
     * mean the policy had been handed a null order.
     */
    public function test_a_missing_order_is_not_found_rather_than_forbidden(): void
    {
        $this->actAs(self::MERCHANT_A);

        $request = Request::create('/order-exchange', 'POST', [
            'id' => 999999, 'product_id' => 1, 'replacement_product_id' => 1,
            'replacement_price' => '10.00',
        ]);
        $request->setLaravelSession(app('session.store'));

        $this->assertSame(404, (new OrderController())->order_exchange($request)->status());
    }

    /** Each named refusal reaches the merchant as a 422 with its state and a sentence. */
    public function test_each_refusal_names_its_state_and_carries_a_worded_message(): void
    {
        $this->actAs(self::MERCHANT_A);
        [$order, $returned, $replacement] = $this->deliveredOrderWithAReturnedLine(self::STORE_A);

        /* No quoted price. */
        $noPrice = $this->callDoor($order, $returned->id, $replacement->id, null);

        $this->assertSame(422, $noPrice->status());
        $this->assertSame(OrderExchange::REFUSED_NO_QUOTED_PRICE, $noPrice->getData(true)['state']);
        $this->assertStringContainsString(
            'price of the replacement',
            $noPrice->getData(true)['message'],
            'the merchant must be told what to do, not given the storage key'
        );

        /* A line nobody returned. */
        $notReturned = $this->callDoor($order, 777001, $replacement->id, '130.00');

        $this->assertSame(422, $notReturned->status());
        $this->assertSame(
            OrderExchange::REFUSED_LINE_NOT_ON_ORDER,
            $notReturned->getData(true)['state'],
            'a product the order does not carry and a line nobody returned are different facts and '
            . 'must not collapse into one message'
        );

        /* An order that has not arrived. */
        Order::withoutGlobalScopes()->whereKey($order->id)->update(['delivered_status' => 0]);
        (new Order())->flushCache();
        $undelivered = $this->callDoor(
            Order::withoutGlobalScopes()->find($order->id),
            $returned->id,
            $replacement->id,
            '130.00'
        );

        $this->assertSame(OrderExchange::REFUSED_NOT_DELIVERED, $undelivered->getData(true)['state']);
        $this->assertSame(
            0,
            (int) DB::table('orders')->where('id', $order->id)->value('delivered_status'),
            'and the door must not have moved the order to delivered to make the exchange possible'
        );
    }

    /**
     * EVERY REFUSAL STATE THE SERVICE CAN RETURN HAS A WORDED MESSAGE.
     *
     * `exchangeRefusalMessage()` is a `match` with no `default`, so an unworded state raises
     * `UnhandledMatchError` — a 500 on a money path. This case enumerates the service's own
     * `REFUSED_*` constants by reflection rather than by a list somebody maintains, so a new state
     * cannot arrive without a sentence: a dangerous-spellings list is always short by the one
     * nobody thought of, and here the safe set is "the constants that exist".
     */
    public function test_every_refusal_state_the_service_can_return_has_a_sentence(): void
    {
        $reflection = new \ReflectionClass(OrderExchange::class);

        $states = [];

        foreach ($reflection->getConstants() as $name => $value) {
            if (str_starts_with($name, 'REFUSED_')) {
                $states[$name] = $value;
            }
        }

        $this->assertGreaterThanOrEqual(
            10,
            count($states),
            'the census found almost no refusal states, so the comparison below would be vacuous'
        );

        $worded = new \ReflectionMethod(OrderController::class, 'exchangeRefusalMessage');
        $worded->setAccessible(true);
        $controller = new OrderController();

        foreach ($states as $name => $state) {
            $message = $worded->invoke($controller, $state);

            $this->assertNotSame(
                $state,
                $message,
                $name . ' reaches the merchant as its storage key rather than as a sentence'
            );
            $this->assertNotSame('', trim((string) $message), $name . ' has an empty message');
        }
    }

    // ══════════════════════════════════════════════════════════════════════════ FIXTURE

    private function callDoor(Order $order, $returnedProductId, $replacementProductId, $price)
    {
        $request = Request::create('/order-exchange', 'POST', [
            'id' => $order->id,
            'product_id' => $returnedProductId,
            'variant_id' => 0,
            'replacement_product_id' => $replacementProductId,
            'replacement_variant_id' => 0,
            'replacement_price' => $price,
            'units' => 2,
            'notes' => 'swapped at the counter',
        ]);
        $request->setLaravelSession(app('session.store'));

        return (new OrderController())->order_exchange($request);
    }

    private function actAs(int $userId): void
    {
        Auth::logout();
        Auth::login(User::withoutGlobalScopes()->find($userId));
        (new User())->flushCache();
    }

    /**
     * Two merchants and one operator, plus the shared global `admin` role that really carries
     * `Manage Order`.
     *
     * The role is `store_id => null` and global, which is how `Utility::addNewData()` seeds it:
     * BOTH merchants hold it, so the cross-store case measures ownership rather than permission.
     */
    private function seedPrincipals(): void
    {
        DB::table('users')->insert([
            [
                'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::MERCHANT_B, 'name' => 'Merchant B', 'email' => 'b@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_B,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op@example.test',
                'type' => \App\Policies\UserPolicy::PLATFORM_ADMIN, 'password' => bcrypt('secret'),
                'current_store' => self::STORE_A, 'created_at' => now(), 'updated_at' => now(),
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

        /*
         * REAL `stores` ROWS. `store_wallets.store_id` carries a foreign key to `stores`, and the
         * ledger row the entitlement bound reads needs a wallet — so the two store ids this fixture
         * uses have to exist rather than being bare integers. Neither is 1, and neither equals its
         * owner's `users.id`, for the reason `PlatformUploaderDoorsTest::aStoreWhoseIdIsNobodyElses()`
         * records: `getCurrentStore()` answers the literal 1 for a principal with an empty
         * `current_store`, so a store under test that IS store 1 collapses several distinct numbers
         * into one and a wrong-tenant mutant survives.
         */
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
    }

    /**
     * A delivered order whose first line has been returned, plus a replacement product.
     *
     * A SECOND, UNRETURNED LINE keeps the return partial, which is what an exchange normally is: with
     * one line only, `RefundIntegrityService` reads the order as wholly returned and adds shipping
     * and tax to the credit — a correct answer to a different question, and it would make the
     * figures in the happy-path case above unexplainable.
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
                    'final_price' => 200, 'name' => 'Returned line',
                    /* `return => 1` with `qty` and `final_price` LEFT ALONE: that is what
                       `Order::product_return()` writes, and the predicate must READ the flag. */
                    'return' => 1,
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

        /*
         * THE PAID-AMOUNT BOUND `J39`-b REQUIRES, and the wallet is not optional.
         *
         * `store_order_financials.wallet_id` and `.store_id` are NOT NULL and `wallet_id` carries a
         * foreign key to `store_wallets`, so the ledger row needs a real wallet. This fixture
         * builds its principals with raw inserts rather than through `SecurityTestCase::makeTenant()`
         * (which provisions one), so it provisions its own. Without the ledger row the entitlement
         * engine falls back to `orders.final_price` as its bound and the figures asserted in the
         * happy-path case above would be measuring a different arm.
         *
         * THE PRESENCE OF THE TABLE IS ASSERTED, NOT BRANCHED ON. This block used to be wrapped in
         * `if (Schema::hasTable('store_order_financials'))`, written while the table had no
         * migration. GATE F closed on 2026-11-02 and
         * `database/migrations/2026_11_02_000400_create_store_order_financials_table.php` runs
         * under `RefreshDatabase`, so that condition could no longer be false -- and a dead
         * condition reads as coverage deliberately skipped: if the migration were ever reverted
         * this fixture would silently stop writing the ledger row and the entitlement figures
         * below would measure the `orders.final_price` fallback arm instead, still green.
         * Asserting presence is the shape `GateFCoverageLedgerTest::
         * test_no_test_creates_or_branches_on_a_gate_f_money_table` permits, and it turns that
         * silent change of arm into a named failure.
         */
        $this->assertTrue(
            \Illuminate\Support\Facades\Schema::hasTable('store_order_financials'),
            'the GATE F ledger table is missing, so this fixture cannot write the paid-amount '
            . 'bound `J39`-b requires and the entitlement figures below would measure the '
            . '`orders.final_price` fallback arm instead. Expected '
            . 'database/migrations/2026_11_02_000400_create_store_order_financials_table.php to '
            . 'have run.'
        );

        $walletId = DB::table('store_wallets')->where('store_id', $storeId)->value('id')
            ?? DB::table('store_wallets')->insertGetId([
                'store_id' => $storeId,
                'currency_code' => 'USD',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        DB::table('store_order_financials')->updateOrInsert(['order_id' => $order->id], [
            'store_id' => $storeId,
            'wallet_id' => $walletId,
            'paid_amount' => 280,
            'customer_total' => 280,
            'payment_status' => 'paid',
            'currency_code' => 'USD',
            'updated_at' => now(),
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
