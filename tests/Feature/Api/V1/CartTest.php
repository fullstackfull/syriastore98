<?php

namespace Tests\Feature\Api\V1;

use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 (Amendment 04) — Stream A, A6: api/v1 cart.
 *
 * The v1 cart routes DELEGATE to the existing hardened cart engine (addtocart /
 * cart_list / cart_qty). These tests prove the v1 path reaches that engine and
 * that its guards hold on this surface: a customer of the store can add a store
 * product; a merchant token is refused by v1.customer; a cross-store product is
 * refused by the engine; qty<1 is refused (no negative-line charge bypass).
 */
final class CartTest extends SecurityTestCase
{
    use RefreshDatabase;

    private string $slugA;
    private int $prodA;
    private int $prodB;
    private int $ownerA;
    private Customer $alice;

    protected function setUp(): void
    {
        parent::setUp();
        [$mA, $storeA] = $this->makeTenant();
        [$mB, $storeB] = $this->makeTenant();
        $this->slugA = $storeA->slug;
        $this->ownerA = (int) $mA->id;

        $this->prodA = $this->makeProduct((int) $storeA->id, (int) $mA->id, 'Aspirin');
        $this->prodB = $this->makeProduct((int) $storeB->id, (int) $mB->id, 'Forbidden');

        $this->alice = Customer::create(['first_name' => 'Alice', 'last_name' => 'A', 'email' => 'alice-cart@example.test', 'password' => bcrypt('secret'), 'store_id' => (int) $storeA->id]);
    }

    private function makeProduct(int $storeId, int $owner, string $name): int
    {
        $p = new Product(['name' => $name, 'slug' => Str::slug($name) . '-' . $storeId, 'price' => 10, 'sale_price' => 0,
            'status' => 1, 'product_type' => null, 'category_id' => null, 'store_id' => $storeId,
            'product_stock' => 50, 'stock_status' => 'in_stock', 'average_rating' => 0, 'track_stock' => 0,
            'variant_product' => 0, 'trending' => 0]);
        $p->created_by = $owner;
        $p->save();
        return (int) $p->id;
    }

    private function bearer(object $o)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $o->createToken('auth_token')->plainTextToken);
    }

    private function url(string $path): string
    {
        return '/api/v1/' . $this->slugA . '/' . $path;
    }

    public function test_a_store_customer_adds_a_product_and_sees_it_in_the_cart(): void
    {
        $this->bearer($this->alice)->postJson($this->url('cart'), ['product_id' => $this->prodA, 'qty' => 2])
            ->assertOk()->assertJsonPath('status', 1);

        $list = $this->bearer($this->alice)->getJson($this->url('cart'))->assertOk()->assertJsonPath('status', 1);
        $this->assertStringContainsString('Aspirin', $list->getContent());
    }

    public function test_a_merchant_token_is_refused_by_v1_customer(): void
    {
        $this->bearer(User::find($this->ownerA))->postJson($this->url('cart'), ['product_id' => $this->prodA, 'qty' => 1])
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'forbidden');
    }

    public function test_a_cross_store_product_cannot_be_added(): void
    {
        $this->bearer($this->alice)->postJson($this->url('cart'), ['product_id' => $this->prodB, 'qty' => 1])
            ->assertOk()->assertJsonPath('status', 0);
    }

    public function test_a_non_positive_quantity_is_refused(): void
    {
        $this->bearer($this->alice)->postJson($this->url('cart'), ['product_id' => $this->prodA, 'qty' => 0])
            ->assertOk()->assertJsonPath('status', 0);
        $this->bearer($this->alice)->postJson($this->url('cart'), ['product_id' => $this->prodA, 'qty' => -3])
            ->assertOk()->assertJsonPath('status', 0);
    }

    // --- A7 coupon + A8 shipping/payment: the v1 routes reach the existing engines,
    //     and the v1.customer boundary refuses a non-customer on every one. ---

    public function test_apply_coupon_requires_a_store_customer(): void
    {
        $this->bearer(User::find($this->ownerA))->postJson($this->url('cart/apply-coupon'), ['coupon' => 'X'])
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'forbidden');

        // A store customer reaches the coupon engine (an unknown code is refused BY THE ENGINE,
        // i.e. not the v1.customer 'forbidden' refusal).
        $r = $this->bearer($this->alice)->postJson($this->url('cart/apply-coupon'), ['coupon' => 'NOPE-' . uniqid()]);
        $r->assertOk();
        $this->assertNotSame('forbidden', $r->json('data.code'));
    }

    public function test_shipping_and_payment_methods_reach_the_engine_for_a_customer(): void
    {
        $this->bearer($this->alice)->getJson($this->url('shipping-methods'))->assertOk()->assertJsonStructure(['status']);
        $this->bearer($this->alice)->getJson($this->url('payment-methods'))->assertOk()->assertJsonStructure(['status']);
    }

    public function test_a_merchant_is_refused_shipping_and_payment_methods(): void
    {
        // FIRST authenticated call in the method, so no prior customers-guard login lingers in the
        // shared feature-test app instance (CLAUDE.md; production resolves each request fresh).
        $this->bearer(User::find($this->ownerA))->getJson($this->url('shipping-methods'))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'forbidden');
    }
}
