<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\Concerns\RestoresCancelledOrderStock;
use App\Http\Controllers\OrderRefundController as Refunds;
use App\Models\DeliveryBoy;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\GatewayReference;
use App\Services\OrderExchange;
use App\Services\Payments\Refunds\StripeRefundApi;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Security\SecurityTestCase;

/**
 * TWO PEOPLE WORK ON ONE ORDER AT THE SAME MOMENT.
 *
 * Every door that moves an order or a refund request reads it, decides, and then writes. Another
 * request can land in between. Each test here lets it land exactly there and asserts what the
 * TABLE holds afterwards: goods credited once, a cancelled order still cancelled, money recorded
 * once.
 *
 * HOW THE OTHER REQUEST IS STAGED. SQLite takes one writer at a time and has no row locks, so there
 * is no real race to run here. The other request's finished result is written to the table instead,
 * either right after this request has read its own copy ({@see afterTheyRead()}) or at the last
 * moment before its transaction opens ({@see beforeTheyWrite()}). What the lock itself does between
 * two real connections is proved on a real server by
 * `tests/Support/Security/bin/verify-order-move-concurrency-on-mysql.php`.
 *
 * READ THE TABLE, NEVER THE MODEL. `Order` and `OrderRefund` are served from the model cache, and a
 * raw write is invisible to it. That is the very thing these tests use, so an assertion through
 * the model would prove nothing.
 */
class TwoRequestsOnOneOrderTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const COURIER_SECRET = 'courier-secret-for-this-test';

    private const JUST_UPDATED = 'This order was just updated. Please review it and try again.';

    private User $merchant;

    private Store $store;

    private int $product;

    private int $order;

    /** How often the other request really landed. Zero means the test staged nothing. */
    private int $landed = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $merchant = $this->makeMerchant(['deliverysyria_secret' => self::COURIER_SECRET]);
        $this->store = $this->makeStore($merchant, ['default_language' => 'en']);
        $merchant->current_store = $this->store->id;
        $merchant->language = 'en';
        $merchant->save();

        $this->grantPermission(User::find($merchant->id), 'Manage Order');
        $this->grantPermission(User::find($merchant->id), 'Manage Order Refund Request');
        $this->merchant = User::find($merchant->id);

        $this->product = (int) DB::table('products')->insertGetId([
            'name' => 'Scarf', 'slug' => 'scarf-' . $this->uniqueFixtureRef(),
            'price' => 100, 'sale_price' => 100, 'product_stock' => 7, 'track_stock' => 1, 'variant_product' => 0,
            'store_id' => $this->store->id, 'created_by' => $this->store->created_by,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // =============================================================================================
    //  CANCELLING AN ORDER
    // =============================================================================================

    public function test_two_cancels_at_once_put_the_goods_back_once(): void
    {
        $this->orderAt(0);
        $this->afterTheyRead(Order::class, fn () => $this->theyCancelled());

        $answer = $this->merchantSets('cancel');

        $this->assertStaged();
        $this->assertSame(10, $this->stock(), '3 units were sold and 3 came back; the second cancel credited them again');
        $this->assertSame(2, $this->orderStatus());
        $this->assertNotSame('success', $answer['status'] ?? null, 'the second cancel moved nothing, so it may not say it did');
    }

    public function test_a_status_judged_before_a_cancel_cannot_bring_the_order_back(): void
    {
        foreach (['confirmed', 'pickedup', 'shipped', 'delivered'] as $word) {
            $this->orderAt(2);
            $refusal = $this->merchantSets($word);
            $this->assertFalse($refusal['status'] ?? null, "premise: \"{$word}\" is refused for a cancelled order");

            $this->orderAt(0);
            $this->afterTheyRead(Order::class, fn () => $this->theyCancelled());

            $answer = $this->merchantSets($word);

            $this->assertStaged();
            $this->assertSame(2, $this->orderStatus(), "\"{$word}\" was written over a cancel whose goods are already back on the shelf");
            $this->assertSame($refusal, $answer, 'the same answer as if the cancel had been seen from the start');
        }
    }

    /** The lock is no obstacle when nobody else is there: the same door, the same order, one request. */
    public function test_a_cancel_alone_still_cancels_and_credits(): void
    {
        $this->orderAt(0);

        $answer = $this->merchantSets('cancel');

        $this->assertSame('success', $answer['status'] ?? null, json_encode($answer));
        $this->assertSame(2, $this->orderStatus());
        $this->assertSame(10, $this->stock());
        $this->assertTrue(Order::lineStockAlreadyRestored($this->lines()[0]));
    }

    /** Two doors have both cancelled, and both now ask for the goods to go back. */
    public function test_goods_that_went_back_in_between_are_not_credited_again(): void
    {
        $this->orderAt(2);
        $this->beforeTheyWrite(fn () => $this->theirGoodsCameBack());

        $order = Order::withoutGlobalScopes()->find($this->order);

        (new class {
            use RestoresCancelledOrderStock;

            public function putBack(Order $order): void
            {
                $this->restoreCancelledOrderStock($order);
            }
        })->putBack($order);

        $this->assertStaged();
        $this->assertSame(10, $this->stock());
    }

    // =============================================================================================
    //  THE SHIPPED MERCHANT APP
    // =============================================================================================

    /** Both people asked for the same thing, so the app hears yes, as it does for any repeat. */
    public function test_the_app_cancel_that_came_second_is_a_repeat_and_credits_nothing(): void
    {
        $this->orderAt(0);
        $this->afterTheyRead(Order::class, fn () => $this->theyCancelled());

        $answer = $this->appSets(2);

        $this->assertStaged();
        $this->assertTrue($answer->json('success'), (string) $answer->getContent());
        $this->assertSame(2, (int) $answer->json('data.delivered_status'));
        $this->assertSame(10, $this->stock());
        $this->assertSame(2, $this->orderStatus());
    }

    public function test_the_app_cannot_confirm_an_order_that_was_cancelled_in_between(): void
    {
        $this->orderAt(0);
        $this->afterTheyRead(Order::class, fn () => $this->theyCancelled());

        $answer = $this->appSets(4);

        $this->assertStaged();
        $this->assertFalse($answer->json('success'), (string) $answer->getContent());
        $this->assertSame(2, $this->orderStatus());
    }

    /** A change that still makes sense after the other one goes through on the second look. */
    public function test_the_app_change_is_judged_again_and_goes_through_when_it_still_fits(): void
    {
        $this->orderAt(0);
        $this->afterTheyRead(Order::class, fn () => $this->theyMovedTo(4));

        $answer = $this->appSets(6);

        $this->assertStaged();
        $this->assertTrue($answer->json('success'), (string) $answer->getContent());
        $this->assertSame(6, $this->orderStatus());
    }

    public function test_the_app_gives_up_after_the_second_collision_and_writes_nothing(): void
    {
        $this->orderAt(0);
        $this->afterTheyRead(Order::class, fn (int $time) => $this->theyMovedTo($time === 1 ? 4 : 5), 2);

        $answer = $this->appSets(6);

        $this->assertStaged(2);
        $answer->assertOk();
        $this->assertFalse($answer->json('success'));
        $this->assertSame(self::JUST_UPDATED, $answer->json('message'));
        $this->assertSame(5, $this->orderStatus(), 'the last word is the other person\'s');
        $this->assertSame(5, (int) $answer->json('data.delivered_status'), 'and the app is shown it');
    }

    public function test_the_driver_and_merchant_cancel_door_credits_once(): void
    {
        $this->orderAt(0);
        $this->afterTheyRead(Order::class, fn () => $this->theyCancelled());

        $answer = $this->app98()->postJson('/api/admin/order-cancel', ['order_id' => $this->order]);

        $this->assertStaged();
        $this->assertSame(0, (int) $answer->json('status'), (string) $answer->getContent());
        $this->assertSame(10, $this->stock());
        $this->assertSame(2, $this->orderStatus());
    }

    /** An order that was given to somebody else is no longer this driver's to cancel. */
    public function test_a_driver_cannot_cancel_an_order_that_was_given_to_somebody_else(): void
    {
        [$mine, $theirs] = array_map(function (string $name): DeliveryBoy {
            $driver = new DeliveryBoy();
            $driver->forceFill([
                'name' => $name, 'email' => $name . $this->uniqueFixtureRef() . '@example.test', 'password' => 'x', 'contact' => '1',
                'profile_image' => 'x.png', 'type' => 'deliveryboy', 'store_id' => $this->store->id, 'created_by' => $this->store->created_by,
            ])->save();

            return $driver;
        }, ['mine', 'theirs']);
        $token = $mine->createToken('auth_token')->plainTextToken;

        foreach ([true, false] as $givenAway) {
            $this->orderAt(0, ['deliveryboy_id' => $mine->id]);

            if ($givenAway) {
                $this->afterTheyRead(Order::class, fn () => DB::table('orders')->where('id', $this->order)->update(['deliveryboy_id' => $theirs->id]));
            }

            $answer = $this->withToken($token)->postJson('/api/admin/order-cancel', ['order_id' => $this->order]);

            if ($givenAway) {
                $this->assertStaged();
            }

            $this->assertSame($givenAway ? 0 : 1, (int) $answer->json('status'), (string) $answer->getContent());
            $this->assertSame($givenAway ? 0 : 2, $this->orderStatus());
            $this->assertSame($givenAway ? 7 : 10, $this->stock());
        }
    }

    // =============================================================================================
    //  THE COURIER, THE QUICK VIEW
    // =============================================================================================

    public function test_the_courier_cannot_ship_an_order_that_was_cancelled_in_between(): void
    {
        $this->orderAt(0);
        $this->afterTheyRead(Order::class, fn () => $this->theyCancelled());

        $answer = $this->courierSets(6);

        $this->assertStaged();
        $this->assertFalse($answer->json('success'), (string) $answer->getContent());
        $this->assertSame(2, $this->orderStatus());
        $this->assertSame(10, $this->stock());
    }

    public function test_the_courier_is_told_to_try_again_after_the_second_collision(): void
    {
        $this->orderAt(0);
        $this->afterTheyRead(Order::class, fn (int $time) => $this->theyMovedTo($time === 1 ? 4 : 5), 2);

        $answer = $this->courierSets(6);

        $this->assertStaged(2);
        $answer->assertStatus(409);
        $this->assertSame(self::JUST_UPDATED, $answer->json('message'));
        $this->assertSame(5, (int) $answer->json('data.status'));
        $this->assertSame(5, $this->orderStatus());
    }

    public function test_the_quick_view_cannot_deliver_an_order_that_was_cancelled_in_between(): void
    {
        $this->orderAt(0);
        $this->afterTheyRead(Order::class, fn () => $this->theyCancelled());

        $answer = $this->actingAs($this->merchant)->post(route('order.order_status_update', ['id' => $this->order]));

        $this->assertStaged();
        $answer->assertOk();
        $this->assertSame('error', $answer->json('status'), (string) $answer->getContent());
        $this->assertSame(2, $this->orderStatus());
        $this->assertNull(DB::table('orders')->where('id', $this->order)->value('delivery_date'));
    }

    // =============================================================================================
    //  RETURNS
    // =============================================================================================

    public function test_two_return_approvals_at_once_put_the_goods_back_once(): void
    {
        $this->orderAt(1, ['return_status' => 1]);
        $this->beforeTheyWrite(function () {
            $this->theirGoodsCameBack();
            DB::table('orders')->where('id', $this->order)->update(['return_status' => 2]);
        });

        $this->actingAs($this->merchant)->post(route('order.return.request'), ['id' => $this->order, 'status' => 2])->assertOk();

        $this->assertStaged();
        $this->assertSame(10, $this->stock());
        $this->assertSame(2, (int) DB::table('orders')->where('id', $this->order)->value('return_status'));
    }

    public function test_a_return_of_an_order_that_was_deleted_in_between_moves_nothing(): void
    {
        $this->orderAt(1, ['return_status' => 1]);
        $this->beforeTheyWrite(fn () => DB::table('orders')->where('id', $this->order)->delete());

        $this->actingAs($this->merchant)->post(route('order.return.request'), ['id' => $this->order, 'status' => 2])->assertOk();

        $this->assertStaged();
        $this->assertSame(7, $this->stock());
    }

    public function test_two_returns_of_one_line_at_once_put_the_goods_back_once(): void
    {
        $this->orderAt(1);
        $this->actingAs($this->merchant);
        $this->afterTheyRead(Order::class, function () {
            $this->theirGoodsCameBack(['return' => 1]);
        });

        Order::product_return(['product_id' => $this->product, 'variant_id' => 0, 'order_id' => $this->order]);

        $this->assertStaged();
        $this->assertSame(10, $this->stock());
        $this->assertSame(1, (int) ($this->lines()[0]['return'] ?? 0));
    }

    // =============================================================================================
    //  REFUND REQUESTS
    // =============================================================================================

    public function test_a_request_rejected_in_between_is_not_accepted(): void
    {
        $refund = $this->refundRequest('Processing');
        $this->afterTheyRead(OrderRefund::class, fn () => $this->theyMovedRequest($refund, 'Cancel'));

        $answer = $this->refunds('updateRefundStatus', ['refund_id' => $refund]);

        $this->assertStaged();
        $this->assertTold(409, $answer);
        $this->assertSame('Cancel', $this->requestState($refund));
    }

    /** A rejection gives the units back to the order. After a payout that would bill the customer again. */
    public function test_a_request_paid_out_in_between_is_not_rejected(): void
    {
        $refund = $this->refundRequest('Accept');
        $before = $this->money();
        $this->beforeTheyWrite(fn () => $this->theyMovedRequest($refund, 'Refunded', 100));

        $answer = $this->refunds('CancelRefundStatus', ['refund_id' => $refund, 'subtotal' => 200]);

        $this->assertStaged();
        $this->assertTold(409, $answer);
        $this->assertSame('Refunded', $this->requestState($refund));
        $this->assertSame($before, $this->money(), 'the order was billed again for goods that were refunded');
    }

    public function test_two_restocks_of_one_request_at_once_credit_the_goods_once(): void
    {
        $refund = $this->refundRequest('Accept');
        DB::table('order_refund_settings')->insert([
            'name' => 'manage_stock', 'is_active' => 1, 'user_id' => $this->store->created_by,
            'store_id' => $this->store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->beforeTheyWrite(function () use ($refund) {
            // As the door leaves it after a partial return: a note, and no mark on the line.
            DB::table('products')->where('id', $this->product)->increment('product_stock');
            DB::table('order_notes')->insert([
                'order_id' => $this->order, 'store_id' => $this->store->id,
                'note_type' => Refunds::stockRestoredNoteType($refund), 'notes' => 'Stock restored',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $answer = $this->refunds('RefundStock', ['refundId' => $refund]);

        $this->assertStaged();
        $this->assertTold(409, $answer);
        $this->assertSame(8, $this->stock(), 'one unit came back and was credited twice');
    }

    /** A guest's order names customer 0. The note that ends the restock did not accept that, and took the stock back out. */
    public function test_the_goods_of_a_guest_go_back_too(): void
    {
        $refund = $this->refundRequest('Accept');
        DB::table('order_refund_settings')->insert([
            'name' => 'manage_stock', 'is_active' => 1, 'user_id' => $this->store->created_by,
            'store_id' => $this->store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $answer = $this->refunds('RefundStock', ['refundId' => $refund]);

        $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getContent());
        $this->assertSame(8, $this->stock());
    }

    public function test_a_request_rejected_in_between_is_not_paid_out(): void
    {
        $refund = $this->refundRequest('Accept');
        $before = $this->money();
        $this->beforeTheyWrite(fn () => $this->theyMovedRequest($refund, 'Cancel'));

        $answer = $this->payOut($refund, 100);

        $this->assertStaged();
        $this->assertTold(409, $answer);
        $this->assertSame('Cancel', $this->requestState($refund));
        $this->assertSame($before, $this->money());
    }

    /**
     * The ceiling of a payout is what was paid less what was already refunded. Another request of the
     * same order that is paid out in between lowers it.
     */
    public function test_a_payout_of_another_request_in_between_stops_this_one(): void
    {
        $refund = $this->refundRequest('Accept');
        $other = $this->requestRow('Accept');
        $this->beforeTheyWrite(fn () => $this->theyMovedRequest($other, 'Refunded', 100));

        $answer = $this->payOut($refund, 100);

        $this->assertStaged();
        $this->assertTold(409, $answer);
        $this->assertSame('Accept', $this->requestState($refund), 'it can still be paid, against the ceiling that now holds');
        $this->assertSame(100.0, (float) DB::table('order_refunds')->where('order_id', $this->order)
            ->where('refund_status', 'Refunded')->sum('refund_amount'));
    }

    /** With nobody else there, the same payout is recorded. */
    public function test_a_payout_alone_is_recorded(): void
    {
        $refund = $this->refundRequest('Accept');

        $answer = $this->payOut($refund, 100);

        $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getContent());
        $this->assertSame('Refunded', $this->requestState($refund));
        $this->assertSame(100.0, (float) DB::table('order_refunds')->where('id', $refund)->value('refund_amount'));
    }

    // =============================================================================================
    //  A GATEWAY THAT PAYS WHEN IT IS ASKED
    // =============================================================================================

    /**
     * NOBODY HAD ACCEPTED THE REQUEST, AND THE MONEY WENT OUT. The gateway was asked first and the
     * state judged afterwards, so the answer was "cannot move from Processing to Refunded" over a
     * refund that had been paid and was recorded nowhere. The request could then still be rejected.
     */
    public function test_a_request_nobody_accepted_asks_no_gateway_for_money(): void
    {
        foreach (['Processing', 'Cancel', 'Refunded'] as $state) {
            $refund = $this->stripeRequest($state);
            $stripe = $this->stripe();

            $answer = $this->payOut($refund, 100);

            $this->assertSame([], $stripe->asked, "a request in {$state} was paid out by the gateway");
            $this->assertContains($answer->getStatusCode(), [409, 422], (string) $answer->getContent());
            $this->assertSame($state, $this->requestState($refund));
        }
    }

    /** Premise of the case above, and the ordinary payout: an accepted request does ask, once. */
    public function test_an_accepted_request_asks_the_gateway_once_and_is_recorded(): void
    {
        $refund = $this->stripeRequest('Accept');
        $stripe = $this->stripe();

        $answer = $this->payOut($refund, 100);

        $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getContent());
        $this->assertSame([10000], $stripe->asked);
        $this->assertSame('Refunded', $this->requestState($refund));
    }

    /**
     * MONEY THAT HAS LEFT IS WRITTEN DOWN. The request is rejected while the provider is paying. To
     * answer "try again" now would hide a payout that happened, so it is recorded all the same.
     */
    public function test_money_the_gateway_has_paid_is_recorded_whatever_else_happened(): void
    {
        $refund = $this->stripeRequest('Accept');
        $stripe = $this->stripe(fn () => $this->theyMovedRequest($refund, 'Cancel'));

        $answer = $this->payOut($refund, 100);

        $this->assertStaged();
        $this->assertSame([10000], $stripe->asked);
        $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getContent());
        $this->assertSame('Refunded', $this->requestState($refund));
        $this->assertSame(100.0, (float) DB::table('order_refunds')->where('id', $refund)->value('refund_amount'));
    }

    /** Two presses with different amounts are two refunds for the gateway, so only one may ask at a time. */
    public function test_no_gateway_is_asked_while_another_payout_of_the_order_is_under_way(): void
    {
        $refund = $this->stripeRequest('Accept');
        $stripe = $this->stripe();
        $theirs = Cache::lock('refund_payout_' . $this->order, 60);
        $this->assertTrue($theirs->get());

        $this->assertTold(409, $this->payOut($refund, 60));
        $this->assertSame([], $stripe->asked);

        $theirs->release();
        $this->assertSame(200, $this->payOut($refund, 100)->getStatusCode());
        $this->assertSame([10000], $stripe->asked);
        $this->assertTrue(Cache::lock('refund_payout_' . $this->order, 60)->get(), 'the next payout of the order is not held up');
    }

    /** The other press was read before it was finished, and is finished now. */
    public function test_no_gateway_is_asked_for_a_request_that_was_paid_out_in_between(): void
    {
        $refund = $this->stripeRequest('Accept');
        $stripe = $this->stripe();
        $this->afterTheyRead(OrderRefund::class, fn () => $this->theyMovedRequest($refund, 'Refunded', 60));

        $answer = $this->payOut($refund, 40);

        $this->assertStaged();
        $this->assertTold(409, $answer);
        $this->assertSame([], $stripe->asked);
        $this->assertTrue(Cache::lock('refund_payout_' . $this->order, 60)->get());
    }

    /** "Nothing was changed" invited a second payout of money that had already gone out. */
    public function test_a_paid_refund_that_cannot_be_recorded_says_that_the_money_has_gone_out(): void
    {
        $refund = $this->stripeRequest('Accept');
        $this->stripe();
        $log = Log::spy();
        OrderRefund::updating(fn () => throw new \RuntimeException('as planned'));

        $answer = $this->payOut($refund, 100);

        $this->assertSame(500, $answer->getStatusCode());
        $this->assertStringContainsString('Do not refund it again', $answer->getContent());
        $log->shouldHaveReceived('critical')->withArgs(fn ($message, $with) => str_contains($message, 'could not be recorded') && $with['amount'] == 100)->once();
        $this->assertSame('Accept', $this->requestState($refund));
    }

    // =============================================================================================
    //  AN EXCHANGE AND A REFUND OF THE SAME GOODS
    // =============================================================================================

    public function test_an_exchange_recorded_in_between_stops_the_refund_of_the_same_goods(): void
    {
        foreach (['updateRefundStatus' => 'accept', 'CancelRefundStatus' => 'reject'] as $door => $what) {
            $refund = $this->refundRequest('Processing');
            $before = $this->money();
            $this->beforeTheyWrite(fn () => $this->theyExchanged());

            $answer = $this->refunds($door, ['refund_id' => $refund, 'subtotal' => 200]);

            $this->assertStaged();
            $this->assertTold(409, $answer);
            $this->assertSame('Processing', $this->requestState($refund), "to {$what} it now would pay for the goods twice");
            $this->assertSame($before, $this->money());
        }
    }

    /** What came back was read from the order's lines. If they were rewritten, nothing is recorded. */
    public function test_an_exchange_judged_on_old_lines_is_not_recorded(): void
    {
        $this->orderAt(1, [], ['return' => 1]);
        $replacement = $this->replacement();
        $this->beforeTheyWrite(function () {
            $lines = $this->lines();
            $lines[0]['return'] = 0;
            DB::table('orders')->where('id', $this->order)->update(['product_json' => json_encode($lines)]);
        });

        [$state] = $this->exchange($replacement);

        $this->assertStaged();
        $this->assertSame(OrderExchange::REFUSED_WRITE_FAILED, $state);
        $this->assertSame(0, DB::table('order_exchanges')->count());
        $this->assertSame(5, (int) DB::table('products')->where('id', $replacement)->value('product_stock'));
    }

    /** With nobody else there, the same exchange is recorded and takes its goods off the shelf. */
    public function test_an_exchange_alone_is_recorded(): void
    {
        $this->orderAt(1, [], ['return' => 1]);
        $replacement = $this->replacement();

        [$state, , $reason] = $this->exchange($replacement);

        $this->assertSame(OrderExchange::EXCHANGED, $state, $reason);
        $this->assertSame(1, DB::table('order_exchanges')->count());
        $this->assertSame(4, (int) DB::table('products')->where('id', $replacement)->value('product_stock'));
    }

    // =============================================================================================
    //  STAGING
    // =============================================================================================

    /** The other request finishes right after this one has read its copy from the table. */
    private function afterTheyRead(string $model, callable $theirs, int $times = 1): void
    {
        $this->landed = 0;
        $left = $times;

        $model::retrieved(function () use (&$left, $theirs) {
            if ($left-- > 0) {
                $theirs(++$this->landed);
            }
        });
    }

    /** The other request finishes when this one has decided and its transaction is about to open. */
    private function beforeTheyWrite(callable $theirs): void
    {
        $this->landed = 0;

        DB::connection()->beforeStartingTransaction(function () use ($theirs) {
            if ($this->landed === 0) {
                $this->landed = 1;
                $theirs();
            }
        });
    }

    private function assertStaged(int $times = 1): void
    {
        $this->assertSame($times, $this->landed, 'premise: the other request never landed, so nothing was in between');
    }

    /** Somebody else's cancel, complete: the status, the goods, the stamp on the line. */
    private function theyCancelled(): void
    {
        $this->theirGoodsCameBack();
        $this->theyMovedTo(2);
    }

    private function theyMovedTo(int $status): void
    {
        DB::table('orders')->where('id', $this->order)->update(['delivered_status' => $status]);
    }

    /** @param array<string, mixed> $onTheLine */
    private function theirGoodsCameBack(array $onTheLine = [], int $units = 3): void
    {
        DB::table('products')->where('id', $this->product)->increment('product_stock', $units);

        $lines = $this->lines();
        $lines[0] = array_merge($lines[0], [Order::LINE_STOCK_RESTORED => 1], $onTheLine);
        DB::table('orders')->where('id', $this->order)->update(['product_json' => json_encode($lines)]);
    }

    private function theyMovedRequest(int $refund, string $state, float $amount = 0): void
    {
        DB::table('order_refunds')->where('id', $refund)->update(['refund_status' => $state, 'refund_amount' => $amount]);
    }

    private function theyExchanged(): void
    {
        DB::table('order_exchanges')->insert([
            'store_id' => $this->store->id, 'original_order_id' => $this->order,
            'product_id' => $this->product, 'variant_id' => 0,
            'replacement_product_id' => $this->product, 'replacement_variant_id' => 0, 'units' => 1,
            'original_refundable' => 100, 'replacement_price' => 100, 'difference' => 0,
            'direction' => OrderExchange::DIRECTION_EVEN, 'settlement_state' => OrderExchange::SETTLEMENT_NOT_REQUIRED,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // =============================================================================================
    //  THE DOORS
    // =============================================================================================

    /** @return array<string, mixed> */
    private function merchantSets(string $word): array
    {
        return (array) $this->actingAs($this->merchant)->post(
            route('order.status.change', $this->order),
            ['delivered' => $word],
            ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*']
        )->json();
    }

    private function app98(): static
    {
        return $this->withHeader('Authorization', 'Bearer ' . $this->merchant->createToken('auth_token')->plainTextToken);
    }

    private function appSets(int $status)
    {
        return $this->app98()->postJson('/api/admin/orders/update-status', [
            'product_order_id' => DB::table('orders')->where('id', $this->order)->value('product_order_id'),
            'delivered_status' => $status,
        ]);
    }

    private function courierSets(int $status)
    {
        return $this->postJson('/api/delivery-syria/orders/update-status', [
            'product_order_id' => DB::table('orders')->where('id', $this->order)->value('product_order_id'),
            'status' => $status,
        ], ['X-Platform' => 'deliverysyria', 'Authorization' => 'Bearer ' . self::COURIER_SECRET]);
    }

    private function refunds(string $door, array $input)
    {
        $this->actingAs($this->merchant, 'web');
        $request = Request::create('/', 'POST', $input);
        $request->setLaravelSession(app('session.store'));

        return (new Refunds())->{$door}($request);
    }

    private function payOut(int $refund, float $amount)
    {
        $this->actingAs($this->merchant, 'web');
        $request = Request::create('/', 'POST', [
            'refundId' => $refund, 'refund_amount' => (string) $amount, 'isTrendingChecked' => 'false',
        ]);
        $request->setLaravelSession(app('session.store'));

        return (new Refunds())->RefundAmonut($request, $this->order);
    }

    private function exchange(int $replacement): array
    {
        $this->actingAs($this->merchant, 'web');

        return OrderExchange::record(Order::withoutGlobalScopes()->find($this->order), [
            'product_id' => $this->product, 'variant_id' => 0,
            'replacement_product_id' => $replacement, 'replacement_variant_id' => 0,
            'replacement_price' => '130.00', 'units' => 1,
        ], $this->merchant);
    }

    private function assertTold(int $status, $answer): void
    {
        $this->assertSame($status, $answer->getStatusCode(), (string) $answer->getContent());
        $this->assertSame(self::JUST_UPDATED, json_decode((string) $answer->getContent(), true)['message'] ?? null);
    }

    // =============================================================================================
    //  FIXTURES AND THE TABLE
    // =============================================================================================

    /** One line of 3 scarves, already taken off the shelf. */
    private function orderAt(int $status, array $columns = [], array $onTheLine = []): void
    {
        DB::table('products')->where('id', $this->product)->update(['product_stock' => 7]);

        $this->order = $this->makeOrder($this->store, array_merge([
            'product_order_id' => 'TWO-' . strtoupper($this->uniqueFixtureRef()),
            'delivered_status' => $status,
            'return_status' => 0,
            'payment_type' => 'cod',
            'payment_status' => 'Unpaid',
            'is_guest' => 0,
            'customer_id' => 0,
            'product_id' => (string) $this->product,
            'product_price' => 300, 'delivery_price' => 0, 'tax_price' => 0, 'coupon_price' => 0, 'final_price' => 300,
            'product_json' => json_encode([array_merge([
                'product_id' => $this->product, 'variant_id' => 0, 'name' => 'Scarf',
                'qty' => 3, 'price' => 100, 'orignal_price' => 100, 'final_price' => 300, 'return' => 0,
            ], $onTheLine)]),
        ], $columns))->id;
    }

    /** A delivered, paid order whose shopper asked for one unit back: the line already holds one less. */
    private function refundRequest(string $state, array $columns = []): int
    {
        $this->orderAt(1, array_merge([
            'payment_status' => 'Paid', 'product_price' => 200, 'final_price' => 200,
        ], $columns), ['qty' => 2, 'final_price' => 200, 'refunded_qty' => 1, 'refunded_value' => 100]);

        DB::table('store_order_financials')->updateOrInsert(['order_id' => $this->order], [
            'paid_amount' => 300, 'payment_status' => 'paid',
        ]);

        return $this->requestRow($state);
    }

    private function requestRow(string $state): int
    {
        return (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $this->order, 'store_id' => $this->store->id,
            'refund_status' => $state, 'refund_reason' => 'Other',
            'product_refund_id' => json_encode([
                ['product_refund_id' => $this->product, 'return_price' => '100', 'quantity' => 1],
            ]),
            'product_refund_price' => 100, 'refund_amount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function stripeRequest(string $state): int
    {
        $refund = $this->refundRequest($state, ['payment_type' => 'stripe', 'currency_code' => 'USD']);

        Setting::updateOrCreate(
            ['name' => 'stripe_secret_key', 'store_id' => $this->store->id],
            ['value' => 'sk_test_for_this_test', 'created_by' => $this->store->created_by]
        );
        GatewayReference::recordBoundCapture(
            $this->store->id, 'stripe', 'cs_' . $this->uniqueFixtureRef(), $this->order, '300.00', GatewayReference::UNKNOWN
        );

        return $refund;
    }

    /** The provider as a recording stand-in: nothing leaves this machine. */
    private function stripe(?callable $whileItPays = null): object
    {
        $stripe = new class ($whileItPays, fn () => $this->landed = 1) implements StripeRefundApi {
            /** @var list<int> the amounts it was asked to pay, in cents */
            public array $asked = [];

            public function __construct(private $whileItPays, private $markLanded)
            {
            }

            public function capture(string $secretKey, string $checkoutSessionId): array
            {
                return ['payment_intent' => 'pi_two', 'payment_status' => 'paid', 'amount_total' => 30000, 'currency' => 'usd'];
            }

            public function refund(string $secretKey, string $paymentIntentId, int $amountInMinorUnits, string $idempotencyKey): array
            {
                $this->asked[] = $amountInMinorUnits;

                if ($this->whileItPays !== null) {
                    ($this->markLanded)();
                    ($this->whileItPays)();
                }

                return ['id' => 're_two', 'status' => 'succeeded', 'amount' => $amountInMinorUnits, 'currency' => 'usd'];
            }
        };

        $this->landed = 0;
        $this->app->instance(StripeRefundApi::class, $stripe);

        return $stripe;
    }

    private function replacement(): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => 'Other scarf', 'slug' => 'other-scarf-' . $this->uniqueFixtureRef(),
            'price' => 130, 'sale_price' => 130, 'product_stock' => 5, 'track_stock' => 1, 'variant_product' => 0,
            'store_id' => $this->store->id, 'created_by' => $this->store->created_by, 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function orderStatus(): int
    {
        return (int) DB::table('orders')->where('id', $this->order)->value('delivered_status');
    }

    private function stock(): int
    {
        return (int) DB::table('products')->where('id', $this->product)->value('product_stock');
    }

    /** @return array<int, array<string, mixed>> */
    private function lines(): array
    {
        return json_decode((string) DB::table('orders')->where('id', $this->order)->value('product_json'), true);
    }

    /** @return array<string, mixed> what the order says the customer owes */
    private function money(): array
    {
        return (array) DB::table('orders')->where('id', $this->order)
            ->first(['product_price', 'delivery_price', 'tax_price', 'coupon_price', 'final_price', 'product_json']);
    }

    private function requestState(int $refund): string
    {
        return (string) DB::table('order_refunds')->where('id', $refund)->value('refund_status');
    }
}
