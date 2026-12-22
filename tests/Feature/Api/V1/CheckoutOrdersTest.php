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

    private function setOrder(int $id, array $values): void
    {
        \Illuminate\Support\Facades\DB::table('orders')->where('id', $id)->update($values);
    }

    private function newProduct(): int
    {
        return (int) \App\Models\Product::forceCreate([
            'name' => 'Lamp', 'slug' => 'lamp', 'product_stock' => 5, 'track_stock' => 0,
            'variant_product' => 0, 'store_id' => $this->storeAId, 'created_by' => $this->ownerA,
        ])->id;
    }

    private function deliveredStatus(int $id): int
    {
        return (int) \Illuminate\Support\Facades\DB::table('orders')->where('id', $id)->value('delivered_status');
    }

    public function test_a_shopper_cancels_their_own_pending_order_and_the_goods_go_back(): void
    {
        $product = $this->newProduct();
        $id = $this->newOrderRow($this->alice->id, 'ORD-ALICE-C');
        $this->setOrder($id, ['product_json' => json_encode([['product_id' => $product, 'qty' => 2, 'variant_id' => 0]])]);

        $this->bearer($this->alice)->postJson($this->url('orders/cancel'), ['order_id' => $id])
            ->assertOk()->assertJsonPath('status', 1);
        $this->assertSame(2, $this->deliveredStatus($id));
        $stock = fn () => (int) \Illuminate\Support\Facades\DB::table('products')->where('id', $product)->value('product_stock');
        $this->assertSame(7, $stock());

        // Asked twice, it is refused and restores nothing more.
        $this->postJson($this->url('orders/cancel'), ['order_id' => $id])->assertOk()->assertJsonPath('status', 0);
        $this->assertSame(7, $stock());
    }

    public function test_the_cancel_door_can_only_cancel(): void
    {
        $id = $this->newOrderRow($this->alice->id, 'ORD-ALICE-W');

        $this->bearer($this->alice)->postJson($this->url('orders/cancel'), ['order_id' => $id, 'order_status' => 'delivered'])->assertOk();
        $this->assertSame(2, $this->deliveredStatus($id));
    }

    public function test_what_a_shopper_may_not_cancel(): void
    {
        $bobs = $this->newOrderRow($this->bob->id, 'ORD-BOB-C');
        $shipped = $this->newOrderRow($this->alice->id, 'ORD-ALICE-S');
        $this->setOrder($shipped, ['delivered_status' => 6]);
        // Nobody was signed in to place it; the shared e-mail alone does not make it hers to change.
        $guest = $this->newOrderRow($this->alice->id, 'ORD-ALICE-G');
        $this->setOrder($guest, ['is_guest' => 1]);

        $this->bearer($this->alice);
        foreach ([$bobs => 0, $shipped => 6, $guest => 0] as $id => $before) {
            $r = $this->postJson($this->url('orders/cancel'), ['order_id' => $id])->assertOk()->assertJsonPath('status', 0);
            $this->assertStringNotContainsString('ORD-BOB-C', $r->getContent());
            $this->assertSame($before, $this->deliveredStatus($id));
        }
        foreach ([[$bobs], ['id' => 1], '1 or 1', -1, null] as $odd) {
            foreach (['orders/cancel', 'orders/detail'] as $door) {
                $this->postJson($this->url($door), ['order_id' => $odd])->assertOk()->assertJsonPath('status', 0);
            }
        }
    }

    public function test_an_order_opens_with_its_recorded_figures_and_dates(): void
    {
        $product = $this->newProduct();
        $id = $this->newOrderRow($this->alice->id, 'ORD-ALICE-D');
        $this->setOrder($id, [
            'product_price' => 120, 'coupon_price' => 10, 'delivery_price' => 5, 'tax_price' => 3, 'final_price' => 118,
            'delivered_status' => 6, 'shipped_date' => '2026-12-20',
            'product_json' => json_encode([['product_id' => $product, 'name' => 'Lamp', 'qty' => 2, 'orignal_price' => 60, 'final_price' => 120], ['product_id' => 999999, 'name' => 'Gone', 'qty' => 1]]),
        ]);

        $r = $this->bearer($this->alice)->postJson($this->url('orders/detail'), ['order_id' => $id])
            ->assertOk()->assertJsonPath('status', 1)
            ->assertJsonPath('data.summary.customer_id', $this->alice->id)
            ->assertJsonPath('data.summary.can_cancel', false)
            ->assertJsonPath('data.summary.dates.shipped', '2026-12-20')
            ->assertJsonPath('data.product.0.name', 'Lamp')
            ->assertJsonPath('data.product.0.slug', 'lamp')
            ->assertJsonPath('data.product.1.slug', null);
        foreach (['subtotal' => 120, 'coupon_discount' => 10, 'shipping' => 5, 'tax' => 3, 'total' => 118] as $key => $value) {
            $this->assertEqualsWithDelta($value, $r->json('data.summary.' . $key), 0.001, $key);
        }
    }

    public function test_history_is_newest_first_and_each_tab_holds_its_own_orders(): void
    {
        $ids = [];
        foreach ([0, 1, 2, 3, 4, 5, 6] as $status) {
            $ids[$status] = $this->newOrderRow($this->alice->id, 'ORD-S' . $status);
            $this->setOrder($ids[$status], ['delivered_status' => $status]);
        }
        $this->bearer($this->alice);
        $tab = fn (string $query) => array_column($this->getJson($this->url('orders' . $query))->assertOk()->json('data.data'), 'id');

        $this->assertSame(array_reverse(array_values($ids)), $tab(''));
        $this->setOrder($ids[1], ['product_json' => json_encode([['product_id' => 1], ['product_id' => 2]])]);
        $this->getJson($this->url('orders?status=delivered'))->assertJsonPath('data.data.0.items_count', 2);
        $this->assertSame([$ids[1]], $tab('?status=delivered'));
        $this->assertSame([$ids[3], $ids[2]], $tab('?status=canceled'));
        $this->assertSame([$ids[6], $ids[5], $ids[4], $ids[0]], $tab('?status=ongoing'));
    }
}
