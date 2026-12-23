<?php

namespace Tests\Contract;

use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 (Amendment 04) — THE api/v1 CUSTOMER CONTRACT the White-Label Flutter app
 * (`mobile/white-label`) parses, field by field.
 * =================================================================================================
 *
 * A client reads these keys through helpers that do not throw on a missing one, so a
 * server-side rename yields a null/empty rather than an error and the shopper sees a blank screen.
 * This file makes such a rename redden CI instead, and doubles as the precise spec the Flutter data
 * layer binds to (AB-10 cross-repo contract).
 *
 * WHAT IS PINNED (the shapes, not the values):
 *   - config (public): api_version, store.{id,name,slug}, currency.{code,name}, base_url/image_url/payment_url.
 *   - auth/login: token, token_type='Bearer', customer.{id,first_name,last_name,name,email,mobile}.
 *   - session: authenticated, customer.{id,name,email}, store_id.
 *   - catalogue list: products[] rows {id,name,slug,price,sale_price,final_price,cover_image_url,
 *     average_rating,stock_status}, pagination.{total,per_page,current_page,last_page}.
 *   - product detail: product.{...list row...,description,variants,images,pricing_note}.
 *   - orders: data[] rows and the paginator, one order's document with `summary` and its lines, cancel.
 *   - every refusal is 200 {status:0} with data.code, NEVER 401 (the Flutter forced-logout signal).
 */
class CustomerApiV1ContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private string $slug;
    private int $storeId;
    private int $ownerId;
    private Customer $customer;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        [$m, $store] = $this->makeTenant();
        $this->slug = $store->slug;
        $this->storeId = (int) $store->id;
        $this->ownerId = (int) $m->id;

        $this->customer = Customer::create(['first_name' => 'Sam', 'last_name' => 'Shopper', 'email' => 'sam-contract@example.test', 'password' => bcrypt('secret123'), 'store_id' => $this->storeId, 'mobile' => '0999111222']);

        $p = new Product(['name' => 'Aspirin', 'slug' => 'aspirin-' . $this->storeId, 'price' => 10, 'sale_price' => 8,
            'status' => 1, 'product_type' => null, 'category_id' => null, 'store_id' => $this->storeId,
            'product_stock' => 50, 'stock_status' => 'in_stock', 'average_rating' => 4, 'track_stock' => 0,
            'variant_product' => 0, 'trending' => 0, 'description' => 'desc']);
        $p->created_by = $this->ownerId;
        $p->save();
        $this->productId = (int) $p->id;
    }

    private function bearer(object $o)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $o->createToken('t')->plainTextToken);
    }

    private function url(string $path): string
    {
        return '/api/v1/' . $this->slug . '/' . $path;
    }

    public function test_config_envelope(): void
    {
        $this->getJson($this->url('config'))
            ->assertOk()->assertJsonPath('status', 1)
            ->assertJsonStructure(['status', 'message', 'data' => [
                'api_version', 'store' => ['id', 'name', 'slug'], 'currency' => ['code', 'name'],
                'base_url', 'image_url', 'payment_url',
            ]]);
    }

    public function test_login_and_session_envelope(): void
    {
        $login = $this->postJson($this->url('auth/login'), ['email' => 'sam-contract@example.test', 'password' => 'secret123']);
        $login->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonStructure(['data' => ['token', 'token_type', 'customer' => ['id', 'first_name', 'last_name', 'name', 'email', 'mobile']]]);

        $token = $login->json('data.token');
        $this->withHeader('Authorization', 'Bearer ' . $token)->getJson($this->url('session'))
            ->assertOk()->assertJsonPath('status', 1)
            ->assertJsonStructure(['data' => ['authenticated', 'customer' => ['id', 'name', 'email'], 'store_id']]);
    }

    public function test_catalogue_list_and_detail_envelope(): void
    {
        $this->getJson($this->url('products'))
            ->assertOk()->assertJsonPath('status', 1)
            ->assertJsonStructure(['data' => [
                'products' => [['id', 'name', 'slug', 'price', 'sale_price', 'final_price', 'cover_image_url', 'average_rating', 'stock_status']],
                'pagination' => ['total', 'per_page', 'current_page', 'last_page'],
            ]]);

        $this->getJson($this->url('products/' . $this->productId))
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.product.pricing_note', 'display_only_authoritative_at_checkout')
            ->assertJsonStructure(['data' => ['product' => ['id', 'name', 'price', 'sale_price', 'final_price', 'description', 'variants', 'images']]]);
    }

    public function test_product_detail_by_slug_envelope(): void
    {
        // GAP-V1-05: the by-slug detail door pins the SAME product shape as by-id.
        $this->getJson($this->url('products/by-slug/aspirin-' . $this->storeId))
            ->assertOk()->assertJsonPath('status', 1)
            ->assertJsonPath('data.product.pricing_note', 'display_only_authoritative_at_checkout')
            ->assertJsonPath('data.product.name', 'Aspirin')
            ->assertJsonStructure(['data' => ['product' => ['id', 'name', 'slug', 'price', 'sale_price', 'final_price', 'description', 'variants', 'images']]]);

        // A slug from no product is a 200 refusal with data.code, never 401.
        $this->getJson($this->url('products/by-slug/no-such-product'))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'not_found');
    }

    public function test_geo_lookup_envelopes(): void
    {
        // GAP-V1-03: address-form picker reads. Shapes pinned: {id,name} + parent ids.
        $country = \App\Models\Country::create(['name' => 'Syria']);
        $state = \App\Models\State::create(['name' => 'Damascus Governorate', 'country_id' => $country->id]);
        \App\Models\City::create(['name' => 'Damascus City', 'state_id' => $state->id, 'country_id' => $country->id]);

        $this->getJson($this->url('geo/countries'))
            ->assertOk()->assertJsonPath('status', 1)
            ->assertJsonStructure(['status', 'message', 'data' => ['countries' => [['id', 'name']]]]);

        $this->getJson($this->url('geo/states?country_id=' . $country->id))
            ->assertOk()->assertJsonPath('status', 1)
            ->assertJsonStructure(['data' => ['states' => [['id', 'name', 'country_id']]]]);

        $this->getJson($this->url('geo/cities?state_id=' . $state->id))
            ->assertOk()->assertJsonPath('status', 1)
            ->assertJsonStructure(['data' => ['cities' => [['id', 'name', 'state_id', 'country_id']]]]);
    }

    public function test_order_envelopes(): void
    {
        $order = $this->makeOrder(\App\Models\Store::find($this->storeId), ['customer_id' => $this->customer->id]);
        \Illuminate\Support\Facades\DB::table('orders')->where('id', $order->id)->update([
            'delivered_status' => 0, 'is_guest' => 0, 'payment_type' => 'cod',
            'product_json' => json_encode([['product_id' => $this->productId, 'qty' => 1, 'variant_id' => 0, 'name' => 'Aspirin',
                'image' => '', 'orignal_price' => 8, 'final_price' => 8, 'total_orignal_price' => 8]]),
        ]);

        $this->bearer($this->customer)->getJson($this->url('orders?status=ongoing'))
            ->assertOk()->assertJsonPath('status', 1)
            ->assertJsonStructure(['data' => ['data' => [[
                'id', 'product_order_id', 'date', 'amount', 'delivered_status', 'return_status', 'payment_type', 'payment_status', 'items_count',
            ]], 'total', 'per_page', 'current_page', 'last_page']]);

        $this->postJson($this->url('orders/detail'), ['order_id' => $order->id])
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.summary.can_cancel', true)
            ->assertJsonStructure(['data' => [
                'summary' => ['placed_at', 'payment_type', 'subtotal', 'coupon_discount', 'shipping', 'tax', 'total', 'can_cancel',
                    'dates' => ['confirmed', 'picked', 'shipped', 'delivered', 'canceled', 'returned']],
                'product' => [['product_id', 'name', 'qty', 'final_price', 'slug']],
            ]]);

        $this->postJson($this->url('orders/cancel'), ['order_id' => $order->id])->assertOk()->assertJsonPath('status', 1);
        $this->postJson($this->url('orders/cancel'), ['order_id' => $order->id])->assertOk()->assertJsonPath('status', 0);
    }

    public function test_every_refusal_is_200_with_a_code_never_401(): void
    {
        // A merchant token on an authenticated customer endpoint: forbidden, 200, data.code, not 401.
        $r = $this->bearer(User::find($this->ownerId))->getJson($this->url('session'));
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'forbidden');
        $this->assertNotSame(401, $r->status());

        // An unknown slug fails closed with store_not_found, 200, not 401.
        $u = $this->getJson('/api/v1/no-such-slug/config');
        $u->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'store_not_found');
        $this->assertNotSame(401, $u->status());
    }
}
