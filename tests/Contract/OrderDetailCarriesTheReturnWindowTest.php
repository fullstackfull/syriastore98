<?php

namespace Tests\Contract;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\ReturnWindowPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE RETURN WINDOW ON THE ADMIN ORDER PAYLOAD — ADDITIVE, AND NO NEW 401.  `P04-RET-02`.
 * =================================================================================================
 *
 * Owner Decision 10: *"Expose the policy consistently through the storefront, merchant interface and
 * Flutter where applicable."*
 *
 * `GET api/admin/vieworder` -> `Api\DashboardController::ViewOrder` -> `Order::order_detail()` is
 * what the shipped Flutter admin app calls for an order's detail, and `order_detail()` is ALSO what
 * the merchant's own web order screen renders. Putting the window there is what makes the two
 * consistent by construction instead of by two copies of the same arithmetic — so this test asserts
 * the wire contract that both halves depend on.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIVE KEYS, AND WHY EACH IS SAFE FOR A CLIENT THAT HAS ALREADY SHIPPED
 * -------------------------------------------------------------------------------------------------
 *
 *   `return_window_state`      one of `ReturnWindowPolicy`'s five state strings
 *   `return_window_days`       int|null
 *   `return_window_closes_on`  `Y-m-d`|null
 *   `return_window_days_left`  int|null
 *   `return_window_open`       bool
 *
 * ADDITIVE ONLY. No key is removed, no key's type changes, and the handler still answers HTTP 200
 * with the same `status` flag — asserted below rather than argued, because **the shipped Flutter app
 * forces a logout on ANY 401** (CLAUDE.md), so a new refusal on a path the app calls is a
 * user-visible regression and not a tightening.
 *
 * NULL-SAFE BY DEFAULT. Until an owner runs the migration, `ReturnWindowPolicy::available()` is
 * false and all five keys answer the "no policy recorded" shape — which is also exactly what an
 * order placed before this change answers forever. So the keys exist on every payload and never
 * carry a value a client has to interpret before it has been taught to.
 *
 * `return_window_closes_on` IS A `Y-m-d` STRING AND NOT AN ISO-8601 DATETIME, deliberately. The
 * neighbouring `delivery_date` and `return_date` keys on this same payload are `Y-m-d` — that is the
 * reason `14f514dcf` left `orders.return_date` uncast — and the app's three order models declare
 * these as `String?`. A datetime here would be a second date format on one payload.
 */
class OrderDetailCarriesTheReturnWindowTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Exactly the keys this change adds. */
    private const ADDED = [
        'return_window_state', 'return_window_days', 'return_window_closes_on',
        'return_window_days_left', 'return_window_open',
    ];

    private function orderIn($store, array $overrides = []): Order
    {
        $product = Product::forceCreate([
            'name' => 'ret02-' . uniqid(), 'slug' => 'ret02-' . uniqid(),
            'product_stock' => 10, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 100, 'sale_price' => 100, 'stock_status' => 'in_stock',
            'status' => 1, 'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        return Order::create(array_merge([
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'order_date' => now(),
            'customer_id' => 0,
            'is_guest' => 1,
            'product_json' => json_encode([[
                'product_id' => $product->id, 'name' => $product->name,
                'quantity' => 1, 'price' => 100, 'variant_id' => 0,
            ]]),
            'product_id' => (string) $product->id,
            'product_price' => 100, 'coupon_price' => 0, 'delivery_price' => 0,
            'tax_price' => 0, 'final_price' => 100,
            'payment_type' => 'cod', 'payment_status' => 'paid', 'delivered_status' => 0,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ], $overrides));
    }

    private function viewOrder($merchant, $store, Order $order)
    {
        $token = User::find($merchant->id)->createToken('auth_token')->plainTextToken;

        return $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/admin/vieworder?store_id=' . $store->id . '&order_id=' . $order->id);
    }

    /**
     * @return array{0: \App\Models\User, 1: \App\Models\Store}
     */
    private function tenantThatMayReadOrders(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Manage Order');
        $this->assertCurrencyRatesIsMigrated();

        return [$merchant, $store];
    }

    public function test_the_order_detail_payload_carries_the_window_and_still_answers_200(): void
    {
        [$merchant, $store] = $this->tenantThatMayReadOrders();

        DB::table('settings')->insert([
            'name' => ReturnWindowPolicy::SETTING_NAME, 'value' => '14',
            'store_id' => $store->id, 'created_by' => $merchant->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Setting)->flushCache();

        $order = $this->orderIn($store, [
            'delivered_status' => 1,
            'delivery_date' => now()->subDays(4)->toDateString(),
        ]);

        $response = $this->viewOrder($merchant, $store, $order);

        /*
         * NO NEW 401, AND THIS IS THE ASSERTION THAT MATTERS MOST ON THIS FILE. The shipped app
         * forces a logout on any 401, so a refusal introduced on a path it calls logs every
         * merchant out of the app.
         */
        $this->assertSame(200, $response->getStatusCode(),
            'vieworder answered ' . $response->getStatusCode() . '. The shipped Flutter admin app '
            . 'force-logs-out on any 401, so a new refusal here is a user-visible regression. Body: '
            . substr((string) $response->getContent(), 0, 300));
        $this->assertSame(1, $response->json('status'),
            'vieworder answered {status: 0}: ' . json_encode($response->json('message')));

        $payload = (array) $response->json('data');

        /* The premise: this really is the order detail payload and not something else.
           `order_id` and NOT `product_order_id`: `order_detail()` publishes the reference under
           `order_id`, prefixed with `#`. Measured by dumping the payload rather than guessed --
           the first version of this premise named a key the payload has never carried, and it
           would have failed with a message blaming the wrong thing. */
        $this->assertArrayHasKey('order_id', $payload,
            'the payload does not carry the order reference, so the keys asserted below may not be '
            . 'the order detail at all.');

        foreach (self::ADDED as $key) {
            $this->assertArrayHasKey($key, $payload, sprintf(
                'the admin order payload has no `%s`. The merchant web screen and the Flutter app '
                . 'both read `Order::order_detail()`; a key present on one and absent from the '
                . 'other is how the two come to disagree about a customer\'s entitlement.', $key
            ));
        }

        $this->assertSame(ReturnWindowPolicy::STATE_OPEN, $payload['return_window_state']);
        $this->assertSame(14, $payload['return_window_days']);
        $this->assertSame(now()->subDays(4)->addDays(14)->toDateString(), $payload['return_window_closes_on']);
        $this->assertSame(10, $payload['return_window_days_left']);
        $this->assertTrue($payload['return_window_open']);

        /* `Y-m-d`, like its two neighbours on this same payload. */
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $payload['return_window_closes_on'],
            '`return_window_closes_on` is not `Y-m-d`. `delivery_date` and `return_date` on this '
            . 'same payload are, and the app declares its order dates as `String?`; a second date '
            . 'format on one payload is a client bug waiting to be written.');
    }

    /**
     * THE PAYLOAD'S SHAPE DOES NOT MOVE WHEN THE OPERATOR RUNS THE MIGRATION.
     *
     * MEASURED, AND IT CORRECTED THIS TEST RATHER THAN THE CODE. The first version of this case
     * asserted that the five keys APPEAR once the snapshot table exists and are absent without it.
     * They are present in BOTH states -- `ReturnWindowPolicy::forOrder()` answers a complete array
     * whose values are the "no policy recorded" shape when it cannot read -- so the diff both ways
     * is empty, and that is a STRONGER property than the one I set out to assert: a client can be
     * written against this payload before the migration has been run anywhere, and running it
     * changes no key, only values the client already has to handle.
     *
     * The weaker version would have passed a payload whose keys appeared only after an operator
     * action, which is a shape no test in the suite (running on a fully migrated database) could
     * ever have seen go wrong.
     */
    public function test_the_payload_shape_does_not_change_when_the_migration_is_run(): void
    {
        [$merchant, $store] = $this->tenantThatMayReadOrders();
        $order = $this->orderIn($store);

        $withTable = array_keys((array) $this->viewOrder($merchant, $store, $order)->json('data'));

        $this->assertGreaterThan(10, count($withTable),
            'the payload yielded almost no keys, so comparing it against anything is vacuous. '
            . 'Found: ' . implode(', ', $withTable));

        foreach (self::ADDED as $key) {
            $this->assertContains($key, $withTable, "`{$key}` is missing with the table present.");
        }

        \Illuminate\Support\Facades\Schema::drop(ReturnWindowPolicy::TABLE);
        $this->assertFalse(ReturnWindowPolicy::available(), 'premise: the table is really gone.');

        $withoutTable = array_keys((array) $this->viewOrder($merchant, $store, $order)->json('data'));

        $this->assertSame($withTable, $withoutTable, sprintf(
            'the order detail payload has a DIFFERENT KEY SET with and without the snapshot table. '
            . 'Appeared: %s. Vanished: %s. The table is absent in production until an owner runs '
            . 'the migration, so a shape that depends on it is a shape no client can be written '
            . 'against -- and the suite, which runs fully migrated, would never see it.',
            json_encode(array_values(array_diff($withoutTable, $withTable))),
            json_encode(array_values(array_diff($withTable, $withoutTable)))
        ));
    }

    /**
     * WITHOUT THE TABLE THE KEYS ARE STILL THERE AND STILL NULL-SAFE — which is production today.
     *
     * Asserted separately from the shape diff above because *"the keys are present"* and *"the keys
     * carry a value a client can read"* are different claims, and the second is the one a Dart
     * decoder fails on.
     */
    public function test_with_no_snapshot_table_the_keys_report_no_recorded_policy(): void
    {
        [$merchant, $store] = $this->tenantThatMayReadOrders();
        $order = $this->orderIn($store, [
            'delivered_status' => 1,
            'delivery_date' => now()->subDays(400)->toDateString(),
        ]);

        \Illuminate\Support\Facades\Schema::drop(ReturnWindowPolicy::TABLE);

        $response = $this->viewOrder($merchant, $store, $order);

        $this->assertSame(200, $response->getStatusCode(),
            'vieworder stopped answering 200 with the snapshot table absent, which is the state of '
            . 'production until an owner runs the migration.');

        $payload = (array) $response->json('data');

        $this->assertSame(ReturnWindowPolicy::STATE_NOT_RECORDED, $payload['return_window_state']);
        $this->assertNull($payload['return_window_days']);
        $this->assertNull($payload['return_window_closes_on']);
        $this->assertNull($payload['return_window_days_left']);
        $this->assertFalse($payload['return_window_open'],
            'an order 400 days past delivery reported an OPEN window with no policy recorded. The '
            . 'app would offer a return the server will not honour.');
    }
}
