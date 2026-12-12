<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\Commerce\BackorderPromises;
use App\Support\Commerce\SaleAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-006` CLAUSE (i) + (iii) — THE PROMISED DATE IS WIRED FROM THE STORE SETTING TO THE ORDER
 * RECORD, AND A LINE WITH NO PROMISE RENDERS CLEAN.
 * =================================================================================================
 *
 *     INV-006  الطلب المسبق الاختياري والصريح.     optional and EXPLICIT pre-order
 *
 * The date is STORED per store+product by {@see BackorderPromises}. This file is the END-TO-END
 * proof of the wiring:
 *
 *   storage  →  the availability decider ({@see SaleAvailability})  →  the two cart readers  →
 *   `orders.product_json` (written verbatim by `place_order()`)  →  the merchant order screen and
 *   the packing document.
 *
 * So a packer and a customer-service agent read the date the store committed to AT THE SALE, frozen
 * at purchase — not today's, which may have moved and which a historical order never recorded.
 *
 * CLAUSE (iii): a line with no promise, and an order placed before this feature, carry no date and
 * must render exactly as before — no marker, no error, and no claim about a date nobody recorded.
 */
class Inv006PromisedDateReachesTheOrderRecordTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const PROMISE_MARKER = 'data-ss-line-backorder-promise';

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->merchant, $this->store] = $this->makeTenant();

        foreach (['Show Order', 'Manage Order'] as $permission) {
            $this->grantPermission(User::find($this->merchant->id), $permission);
        }

        $this->merchant = User::find($this->merchant->id);

        Setting::forceCreate([
            'name' => 'stock_management', 'value' => 'on',
            'store_id' => $this->store->id, 'created_by' => $this->store->created_by,
        ]);
    }

    // =============================================================================================
    // (1) THE PREMISE — a real checkout of a promised backorder records the date
    // =============================================================================================

    public function test_a_placed_backorder_order_records_the_promised_date(): void
    {
        $shelf = $this->product('Lamp on the shelf', 5, 'not_allow');
        $backordered = $this->product('Lamp to order', 0, 'notify_customer');

        $date = date('Y-m-d', strtotime('+28 days'));
        $this->assertSame('', BackorderPromises::rememberPromise(
            $this->store->id, $backordered->id, $date, $this->store->created_by
        ), 'premise: the store promise was refused.');

        $order = $this->placeOrderFor([$shelf, $backordered]);

        $lines = collect(json_decode(
            (string) DB::table('orders')->where('id', $order->id)->value('product_json'),
            true
        ))->keyBy('product_id');

        $this->assertSame(
            $date,
            $lines[$backordered->id][SaleAvailability::PROMISED_KEY] ?? null,
            'INV-006 (i): the placed order does not carry the promised date on the backorder line, so '
            . 'nothing downstream can show the packer when it is expected.'
        );
        $this->assertArrayNotHasKey(
            SaleAvailability::PROMISED_KEY,
            $lines[$shelf->id],
            'the on-shelf line carried a promised date.'
        );
    }

    // =============================================================================================
    // (2) THE MERCHANT ORDER SCREEN
    // =============================================================================================

    public function test_the_order_screen_shows_the_promised_date_on_the_dated_line_only(): void
    {
        $date = date('Y-m-d', strtotime('+14 days'));

        $order = $this->orderWithLines([
            ['product_id' => 11, 'name' => 'Promised lamp', 'availability' => SaleAvailability::BACKORDER,
                SaleAvailability::PROMISED_KEY => $date],
            ['product_id' => 22, 'name' => 'Undated lamp', 'availability' => SaleAvailability::BACKORDER],
            ['product_id' => 33, 'name' => 'Shelf lamp', 'availability' => SaleAvailability::IN_STOCK,
                SaleAvailability::PROMISED_KEY => $date],
        ]);

        $html = $this->orderScreen($order);

        $this->assertStringContainsString($date, $html,
            'INV-006 (i): the order screen does not print the promised date.');
        // Exactly one promise marker on the item table + at most the packing slip: the undated
        // backorder and the (ignored) shelf line must not produce one.
        $this->assertSame(1, substr_count($this->itemsTable($html), self::PROMISE_MARKER),
            'exactly one of the three lines carries a promised date on the order items table.');
    }

    public function test_an_undated_backorder_line_is_marked_but_shows_no_date_and_does_not_error(): void
    {
        $order = $this->orderWithLines([
            ['product_id' => 22, 'name' => 'Undated lamp', 'availability' => SaleAvailability::BACKORDER],
        ]);

        $html = $this->orderScreen($order);

        $this->assertStringContainsString('data-ss-line-backorder', $html,
            'premise: the backorder badge itself must still render.');
        $this->assertStringNotContainsString(self::PROMISE_MARKER, $html,
            'INV-006 (iii): a backorder with no recorded date drew a promise line.');
    }

    public function test_a_legacy_line_with_no_keys_shows_no_promise_and_does_not_error(): void
    {
        $order = $this->orderWithLines([
            ['product_id' => 11, 'name' => 'Ordered before this existed'],
        ]);

        $html = $this->orderScreen($order);

        $this->assertStringContainsString('Ordered before this existed', $html, 'the premise');
        $this->assertStringNotContainsString(self::PROMISE_MARKER, $html,
            'a legacy line showed a promised date, which the record never held.');
    }

    // =============================================================================================
    // (3) THE PACKING / PICKING DOCUMENT
    // =============================================================================================

    public function test_the_packing_slip_shows_the_promised_date_for_the_backorder_line(): void
    {
        $date = date('Y-m-d', strtotime('+7 days'));

        $order = $this->orderWithLines([
            ['product_id' => 11, 'name' => 'Promised lamp', 'availability' => SaleAvailability::BACKORDER,
                SaleAvailability::PROMISED_KEY => $date],
        ]);

        $html = $this->orderScreen($order);
        $slip = strstr($html, 'id="ss-packing-slip"');
        $this->assertNotFalse($slip, 'premise: the packing slip must be on the page.');
        $slip = (string) strstr($slip, '</table>', true);

        $this->assertStringContainsString(self::PROMISE_MARKER, $slip,
            'INV-006 (i): the packing slip does not tell the packer when the backorder is expected.');
        $this->assertStringContainsString($date, $slip);
    }

    // =============================================================================================
    // (4) BILINGUAL
    // =============================================================================================

    public function test_the_promised_date_sentence_renders_in_both_languages(): void
    {
        $date = date('Y-m-d', strtotime('+18 days'));

        $order = $this->orderWithLines([
            ['product_id' => 11, 'name' => 'Promised lamp', 'availability' => SaleAvailability::BACKORDER,
                SaleAvailability::PROMISED_KEY => $date],
        ]);

        foreach (['en' => 'Expected to arrive around', 'ar' => 'من المتوقع وصوله'] as $language => $expected) {
            $this->merchant->language = $language;
            $this->merchant->save();

            $html = $this->orderScreen($order);

            $this->assertStringContainsString($expected, $html, $language . ': the promise sentence');
            $this->assertStringContainsString($date, $html, $language . ': the date');
        }
    }

    // =============================================================================================

    private function product(string $name, int $stock, string $backorder): Product
    {
        return Product::withoutEvents(fn () => Product::forceCreate([
            'name' => $name, 'slug' => 'p-' . uniqid(),
            'price' => 100.00, 'sale_price' => 100.00,
            'product_stock' => $stock, 'track_stock' => 1, 'variant_product' => 0,
            'stock_order_status' => $backorder,
            'status' => 1, 'trending' => 0, 'stock_status' => 'in_stock',
            'store_id' => $this->store->id, 'created_by' => $this->store->created_by,
        ]));
    }

    /** @param  list<Product>  $products */
    private function placeOrderFor(array $products): Order
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'Inv', 'last_name' => 'Six',
            'email' => 'inv006p-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $this->store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        foreach ($products as $product) {
            Cart::forceCreate([
                'customer_id' => $shopper->id, 'product_id' => $product->id, 'variant_id' => 0,
                'qty' => 1, 'price' => 100.00, 'store_id' => $this->store->id,
            ]);
        }

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $shopper->createToken('t')->plainTextToken,
        ])->postJson('/api/' . $this->store->slug . '/place-order', [
            'customer_id' => $shopper->id,
            'payment_type' => 'cod',
            'billing_info' => [
                'firstname' => 'Inv', 'lastname' => 'Six', 'email' => 'inv006@example.test',
                'billing_user_telephone' => '555111222',
                'billing_address' => 'Street', 'billing_postecode' => '11111',
                'billing_country' => 101, 'billing_state' => 1,
                'billing_city' => 1, 'billing_company_name' => '',
                'delivery_address' => 'Street', 'delivery_postcode' => '11111',
                'delivery_country' => 101, 'delivery_state' => 1, 'delivery_city' => 1,
            ],
        ]);

        $this->assertSame(1, (int) $response->json('status'),
            'premise: the checkout was refused — ' . (string) $response->json('data.message'));

        $order = Order::where('store_id', $this->store->id)->latest('id')->first();
        $this->assertNotNull($order, 'premise: no order row was written.');

        return $order;
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function orderWithLines(array $lines): Order
    {
        $lines = array_map(static fn (array $l) => $l + [
            'variant_id' => 0, 'variant_name' => '', 'qty' => 1, 'quantity' => 1,
            'price' => 100, 'orignal_price' => 100, 'final_price' => 100,
        ], $lines);

        return $this->makeOrder($this->store, [
            'product_json' => json_encode($lines),
            'product_id' => implode(',', array_column($lines, 'product_id')),
        ]);
    }

    private function orderScreen(Order $order): string
    {
        $response = $this->actingAs($this->merchant)
            ->get(route('order.view', Crypt::encrypt($order->id)));

        $this->assertSame(200, $response->getStatusCode(),
            'the order screen did not render, so no assertion about its contents means anything.');

        return (string) $response->getContent();
    }

    /** The order items table alone, so the packing slip's own marker is not counted twice. */
    private function itemsTable(string $html): string
    {
        $table = strstr($html, 'Items from Order', false);
        $this->assertNotFalse($table, 'premise: the order items table must be on the page.');

        return (string) strstr((string) $table, '</table>', true);
    }
}
