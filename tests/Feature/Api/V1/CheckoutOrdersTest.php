<?php

namespace Tests\Feature\Api\V1;

use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 (Amendment 04) — Stream A, A9 (checkout/COD) + A10 (orders).
 *
 * These delegate to the existing order engine (place_order) and the
 * ownership-guarded order reads (order_list customer+store scoped; order_detail
 * via resolveViewableOrder with a generic not-found). The tests prove the
 * security boundaries hold on the v1 surface: a non-customer cannot checkout,
 * order history is scoped to the authenticated customer, and one customer cannot
 * read another's order by id. A successful COD placement end-to-end exercises the
 * engine itself, which the storefront suite already covers; here the engine is
 * reused unchanged.
 */
final class CheckoutOrdersTest extends SecurityTestCase
{
    use RefreshDatabase;

    private string $slugA;
    private int $storeAId;
    private int $ownerA;
    private Customer $alice;
    private Customer $bob;

    protected function setUp(): void
    {
        parent::setUp();
        [$mA, $storeA] = $this->makeTenant();
        $this->slugA = $storeA->slug;
        $this->storeAId = (int) $storeA->id;
        $this->ownerA = (int) $mA->id;

        $this->alice = Customer::create(['first_name' => 'Alice', 'last_name' => 'A', 'email' => 'alice-ord@example.test', 'password' => bcrypt('secret'), 'store_id' => $this->storeAId]);
        $this->bob = Customer::create(['first_name' => 'Bob', 'last_name' => 'B', 'email' => 'bob-ord@example.test', 'password' => bcrypt('secret'), 'store_id' => $this->storeAId]);
    }

    private function newOrderRow(int $customerId, string $publicId): int
    {
        $o = new Order();
        $o->customer_id = $customerId;
        $o->store_id = $this->storeAId;
        $o->created_by = $this->ownerA;
        $o->product_order_id = $publicId;
        $o->final_price = 100;
        $o->order_date = now()->toDateString();
        $o->delivered_status = 0;
        $o->return_status = 0;
        $o->reward_points = 0;
        $o->payment_type = 'COD';
        $o->save();
        return (int) $o->id;
    }

    private function bearer(object $o)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $o->createToken('auth_token')->plainTextToken);
    }

    private function url(string $path): string
    {
        return '/api/v1/' . $this->slugA . '/' . $path;
    }

    public function test_a_merchant_cannot_checkout(): void
    {
        // First authenticated call → no lingering customers-guard login.
        $this->bearer(User::find($this->ownerA))->postJson($this->url('checkout'), [])
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'forbidden');
    }

    public function test_order_history_is_scoped_to_the_authenticated_customer(): void
    {
        $aliceOrder = $this->newOrderRow($this->alice->id, 'ORD-ALICE-1');
        $this->newOrderRow($this->bob->id, 'ORD-BOB-1');

        $r = $this->bearer($this->alice)->getJson($this->url('orders'))->assertOk()->assertJsonPath('status', 1);
        $body = $r->getContent();
        $this->assertStringContainsString('ORD-ALICE-1', $body);
        $this->assertStringNotContainsString('ORD-BOB-1', $body, "alice's order history leaked bob's order");
    }

    public function test_a_customer_cannot_read_another_customers_order(): void
    {
        $bobOrder = $this->newOrderRow($this->bob->id, 'ORD-BOB-2');

        // Alice asks for Bob's order id → generic not-found (resolveViewableOrder fails closed).
        $r = $this->bearer($this->alice)->postJson($this->url('orders/detail'), ['order_id' => $bobOrder]);
        $r->assertOk()->assertJsonPath('status', 0);
        $this->assertStringNotContainsString('ORD-BOB-2', $r->getContent());
        $this->assertNotSame(401, $r->status());
    }
}
