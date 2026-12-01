<?php

namespace Tests\Feature\Ui;

use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\OrderFulfilment;
use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ORD-008` — A HUMAN CAN REALLY REACH THE PICKING AND PACKING WORKFLOW, AND REALLY USE IT.
 *
 * `Ord008FulfilmentStageScreenTest` drives the card's markup with explicit data and
 * `Ord008FulfilmentStageDoorTest` drives the handler. NEITHER proves the two meet: the first could
 * pass against a partial no screen includes, and the second against a route no button posts to.
 * That is the F237 shape this repository keeps re-finding, and the owner's own standard is blunt
 * about it — *"Backend code, an unreachable screen, or a passing isolated test is not complete
 * product delivery."*
 *
 * So this file renders the REAL order detail screen through its REAL route, as a merchant, and then
 * posts to the door through the REAL route and renders the screen again. If the controller stops
 * passing the view data, if the include is removed, if the route is renamed, or if the whole
 * journey breaks anywhere between them, this fails — and nothing else in the suite would.
 */
class Ord008FulfilmentStageReachabilityTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        /*
         * BOTH PERMISSIONS, AND THE REASON IS THAT THEY GATE DIFFERENT THINGS. `order_view()` gates
         * on `Show Order` through `mayUseOrderScreen()`, so without it the page is a 302 and every
         * "the control is absent" assertion would pass for free; the CONTROLS are gated on
         * `Manage Order` through `OrderPolicy::updateStatus`. The screen test below removes the
         * second one on purpose, which is the only way to tell "the view asks" from "the view does
         * not draw it anyway".
         */
        $this->grantPermission(User::find($this->merchant->id), 'Show Order');
        $this->grantPermission(User::find($this->merchant->id), 'Manage Order');
        $this->merchant = User::find($this->merchant->id);
    }

    public function test_the_order_screen_draws_the_stage_and_its_first_control(): void
    {
        $order = $this->order(FulfilmentStateMachine::STATE_CONFIRMED);

        $body = $this->openOrderScreen($order);

        $this->assertStringContainsString('id="ss-fulfilment-card"', $body);
        $this->assertStringContainsString('data-ss-fulfilment-stage="picked"', $body);
        $this->assertStringContainsString(
            'Picking and packing are recorded here. They do not change the order status.',
            $body
        );
        $this->assertStringNotContainsString(
            'data-ss-fulfilment-stage="packed"',
            $body,
            'packing is offered before picking, which the door then refuses'
        );
    }

    public function test_the_whole_journey_works_through_the_real_routes(): void
    {
        $order = $this->order(FulfilmentStateMachine::STATE_CONFIRMED);

        /* PICK — through the route a button on that screen posts to. */
        $picked = $this->actingAs($this->merchant)->post(route('order.fulfilment.stage'), [
            'id' => $order->id,
            'stage' => FulfilmentStage::PICKED,
        ]);

        $this->assertSame(200, $picked->getStatusCode());
        $this->assertSame('success', $picked->json('status'));

        /* And the screen now shows the next step and the undo, which is the loop closed. */
        $body = $this->openOrderScreen($order);
        $this->assertStringContainsString('data-ss-fulfilment-stage="packed"', $body);
        $this->assertStringContainsString('data-ss-fulfilment-stage="not_started"', $body);

        /* PACK. */
        $packed = $this->actingAs($this->merchant)->post(route('order.fulfilment.stage'), [
            'id' => $order->id,
            'stage' => FulfilmentStage::PACKED,
        ]);

        $this->assertSame(200, $packed->getStatusCode());
        $this->assertSame(
            FulfilmentStage::PACKED,
            app(OrderFulfilment::class)->stageFor($this->store->id, $order->id)
        );

        $this->assertSame(
            FulfilmentStateMachine::STATE_CONFIRMED,
            (int) DB::table('orders')->where('id', $order->id)->value('delivered_status'),
            'TWO stage changes through the real HTTP routes and the order status has not moved. '
            . 'Read from the raw table because `Order` is `Cachable`.'
        );
    }

    public function test_an_illegal_step_through_the_real_route_is_refused_with_its_sentence(): void
    {
        /*
         * OVER HTTP AS WELL AS BY DIRECT CALL. The direct-call cases exist because a handler check
         * behind an `abort()`ing middleware is invisible to an HTTP test; this one exists for the
         * opposite reason — a middleware could be refusing the POST outright, and then the 422 the
         * direct call measures would never be what a merchant sees.
         */
        $order = $this->order(FulfilmentStateMachine::STATE_CONFIRMED);

        $response = $this->actingAs($this->merchant)->post(route('order.fulfilment.stage'), [
            'id' => $order->id,
            'stage' => FulfilmentStage::PACKED,
        ]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(FulfilmentStage::MESSAGE_NOT_ADJACENT, $response->json('message'));
    }

    public function test_another_stores_order_is_refused_over_http_too(): void
    {
        /*
         * THE CROSS-TENANT ATTEMPT ON THE REAL ROUTE. `Order::find()` inside the handler has no
         * tenant predicate — `Order` is not in `config/tenancy.php`'s `scoped_models` — so the
         * policy is the only control, and this drives it through the stack a browser uses.
         */
        $otherMerchant = $this->makeMerchant();
        $otherStore = $this->makeStore($otherMerchant, ['default_language' => 'en']);

        $foreignOrder = $this->makeOrder($otherStore, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'product_json' => json_encode([[
                'product_id' => 1, 'name' => 'Foreign line', 'qty' => 1,
                'price' => 10, 'orignal_price' => 10, 'final_price' => 10,
            ]]),
        ]);

        $response = $this->actingAs($this->merchant)->post(route('order.fulfilment.stage'), [
            'id' => $foreignOrder->id,
            'stage' => FulfilmentStage::PICKED,
        ]);

        $this->assertSame(
            403,
            $response->getStatusCode(),
            'a merchant of another store moved this order\'s fulfilment stage over HTTP'
        );
        $this->assertSame(
            0,
            DB::table(OrderFulfilment::TABLE)->count(),
            'and nothing was written'
        );
    }

    public function test_a_merchant_without_manage_order_sees_the_stage_and_no_control(): void
    {
        /*
         * THE AFFORDANCE IS NOT THE CONTROL, over the real stack. This principal holds `Show
         * Order` and NOT `Manage Order`, so the screen must render — a packer needs to see where
         * the parcel is — with nothing clickable, and the door must refuse them.
         */
        $packer = $this->makeMerchant();
        $packerStore = $this->makeStore($packer, ['default_language' => 'en']);
        $packer->current_store = $packerStore->id;
        $packer->save();
        $this->grantPermission(User::find($packer->id), 'Show Order');
        $packer = User::find($packer->id);

        $this->assertFalse($packer->isAbleTo('Manage Order'), 'the premise: no Manage Order');

        $order = $this->makeOrder($packerStore, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'product_json' => json_encode([[
                'product_id' => 1, 'name' => 'Line', 'qty' => 1,
                'price' => 10, 'orignal_price' => 10, 'final_price' => 10,
            ]]),
        ]);

        $response = $this->actingAs($packer)->get(route('order.view', Crypt::encrypt($order->id)));

        $this->assertSame(200, $response->getStatusCode(), 'the screen did not render at all');

        $body = (string) $response->getContent();

        $this->assertStringContainsString('id="ss-fulfilment-card"', $body, 'the card is absent');
        $this->assertStringNotContainsString('data-ss-fulfilment-stage=', $body);

        $this->assertSame(
            403,
            $this->actingAs($packer)->post(route('order.fulfilment.stage'), [
                'id' => $order->id,
                'stage' => FulfilmentStage::PICKED,
            ])->getStatusCode()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    private function order($deliveredStatus): Order
    {
        return $this->makeOrder($this->store, [
            'delivered_status' => $deliveredStatus,
            'payment_status' => 'Paid',
            'product_json' => json_encode([[
                'product_id' => 1,
                'name' => 'Lamp as recorded at checkout',
                'qty' => 1,
                'quantity' => 1,
                'price' => 10,
                'orignal_price' => 10,
                'final_price' => 10,
                'variant_id' => null,
                'variant_name' => null,
            ]]),
        ]);
    }

    private function openOrderScreen(Order $order): string
    {
        $response = $this->actingAs($this->merchant)
            ->get(route('order.view', Crypt::encrypt($order->id)));

        /*
         * THE PREMISE. CLAUDE.md records that a screen which 302s or 500s satisfies every
         * "the control is absent" assertion exactly as well as a working one does.
         */
        $this->assertSame(
            200,
            $response->getStatusCode(),
            'the order screen did not render, so nothing asserted about it means anything'
        );

        $body = (string) $response->getContent();

        $this->assertStringContainsString(
            'Lamp as recorded at checkout',
            $body,
            'the screen rendered no line items, so it is not the page a merchant sees'
        );

        return $body;
    }
}
