<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Checkout asks for `billing_info`, and for nothing in it. An app that leaves a field out got an error 500: once
 * after the order was saved, so that it had an order without an address, and once while the last piece of a product
 * was sold, because the shopper is then written to.
 */
class CheckoutWithIncompleteBillingTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, array|string, string}> */
    public static function billings(): array
    {
        $place = ['delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1'];

        return [
            'the address only' => ['v1/%s/checkout', $place, ''],
            'no e-mail' => ['v1/%s/checkout', ['firstname' => 'Rana'] + $place, 'Rana'],
            'as text' => ['%s/place-order', json_encode(['firstname' => 'Rana'] + $place), 'Rana'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('billings')]
    public function test_the_last_piece_can_be_bought_with_an_incomplete_address(string $path, array|string $billing, string $name): void
    {
        Mail::fake();
        [$store, $customer, $shipping, $product] = $this->basket();

        $answer = $this->withToken($customer->createToken('t')->plainTextToken)
            ->postJson('/api/' . sprintf($path, $store->slug), [
                'customer_id' => $customer->id, 'billing_info' => $billing, 'payment_type' => 'cod',
                'delivery_id' => $shipping, 'method_id' => $shipping,
            ]);

        $this->assertSame([200, 1], [$answer->status(), $answer->json('status')], mb_substr((string) $answer->getContent(), 0, 600));
        $order = DB::table('orders')->where('store_id', $store->id)->sole();
        $this->assertSame($name, (string) DB::table('order_billing_details')->where('order_id', $order->id)->sole()->first_name);
        $this->assertSame(0, (int) DB::table('products')->where('id', $product)->value('product_stock'));
    }

    /** @return array{0: \App\Models\Store, 1: Customer, 2: int, 3: int} */
    private function basket(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant->plan_id = DB::table('plans')->insertGetId(['name' => 'p', 'price' => 0, 'themes' => '[]', 'storage_limit' => '100', 'shipping_method' => 'off']);
        $merchant->save();
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert(['name' => $name, 'value' => $value, 'created_by' => $merchant->id, 'store_id' => $store->id]);
        }
        (new \App\Models\Setting)->flushCache();
        DB::table('countries')->insertOrIgnore(['id' => 101, 'name' => 'Syria']);
        DB::table('states')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101]);
        DB::table('cities')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1]);

        $customer = Customer::forceCreate([
            'first_name' => 'Rana', 'last_name' => 'S', 'email' => uniqid() . '@example.test', 'mobile' => '555100200',
            'password' => bcrypt('x'), 'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
        $product = Product::forceCreate([
            'name' => 'Soap', 'slug' => uniqid(), 'product_stock' => 1, 'track_stock' => 1, 'variant_product' => 0,
            'stock_order_status' => 'notify_customer', 'price' => 10, 'sale_price' => 10,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
        Cart::forceCreate(['customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1, 'price' => 10, 'store_id' => $store->id]);

        return [$store, $customer, DB::table('shippings')->insertGetId(['name' => 's', 'slug' => uniqid(), 'store_id' => $store->id]), $product->id];
    }
}
