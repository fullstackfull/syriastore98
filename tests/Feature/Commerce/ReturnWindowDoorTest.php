<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\ReturnWindowPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE RETURN WINDOW AT THE SHOPPER'S OWN DOOR.  OWNER DECISION 10.  `P04-RET-02`.
 * =================================================================================================
 *
 * `ReturnWindowPolicyTest` drives the policy; this file drives the only place it is ENFORCED:
 * `POST /{slug}/order-refund-request/{id}` -> `AccountProfileController::order_refund_request()`,
 * the one handler that turns a shopper's request into an `order_refunds` row.
 *
 * WHY A SEPARATE FILE AND NOT MORE CASES IN THE POLICY ONE. The policy answers a question; the door
 * ENFORCES it, and CLAUDE.md records four ways a unit-level answer and a live route disagree —
 * a precondition that refuses first (this handler has three rules above the gate), a validator, a
 * missing route, and a handler that catches its own failure and answers 200. Each case here asserts
 * the refusal AND that the `order_refunds` table is unchanged AND that the order's money is
 * untouched, because the handler rewrites `product_json`, `product_price` and `final_price` inside
 * a transaction when it accepts.
 *
 * EVERY NEGATIVE CASE HAS A POSITIVE CONTROL IN THE SAME SHAPE. Without one, "no refund row was
 * written" is satisfied by the three rules above the gate, by a 404 on the route, and by a
 * validator — so each refusal case is paired with a request that differs in exactly the one field
 * the case is about and that must SUCCEED.
 */
final class ReturnWindowDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const PROTECTED_REASON = 'The Product Was Damaged Upon Arrival.';

    private const DISCRETIONARY_REASON = 'The Product is No Longer Needed.';

    private User $merchant;

    private Store $store;

    private Customer $shopper;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        [$this->merchant, $this->store] = $this->makeTenant();

        $this->shopper = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'ret02-' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $this->store->id, 'status' => 1,
            'billable_id' => $this->store->created_by, 'billable_type' => User::class,
        ]);
    }

    /** One line: product 777, qty 4, 400 of 440. The shape `StorefrontOrderRefundOwnershipTest` uses. */
    private function order(string $deliveredOn, array $overrides = []): Order
    {
        return $this->makeOrder($this->store, array_merge([
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'customer_id' => $this->shopper->id,
            'is_guest' => 0,
            'order_date' => '2026-01-01 09:00:00',
            'delivered_status' => 1,
            'delivery_date' => $deliveredOn,
            'product_price' => 400, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 440,
            'product_json' => json_encode([
                ['product_id' => 777, 'name' => 'Widget', 'variant_id' => 0, 'qty' => 4, 'final_price' => 400],
            ]),
        ], $overrides));
    }

    private function requestRefund(Order $order, string $reason)
    {
        return $this->actingAs($this->shopper, 'customers')
            ->post('/' . $this->store->slug . '/order-refund-request/' . $order->id, [
                'order_id' => $order->id,
                'product_refund_id' => [777],
                'quantity' => [3],
                'return_price' => [300],
                'product_sub_total' => 300,
                'refund_reason' => $reason,
                'custom_refund_reason' => '-',
            ]);
    }

    private function refundRowsFor(Order $order): int
    {
        return DB::table('order_refunds')->where('order_id', $order->id)->count();
    }

    /** Read raw: `Order` is `Cachable`, and the handler rewrites three money columns. */
    private function moneyOf(Order $order): array
    {
        $row = (array) DB::table('orders')->where('id', $order->id)->first();

        return ['final_price' => (float) $row['final_price'], 'product_json' => $row['product_json']];
    }

    private function assertTheRouteExists($response): void
    {
        $this->assertNotSame(404, $response->getStatusCode(), sprintf(
            'the refund-request route answered 404, so every "no row was written" assertion in this '
            . 'file would hold for the wrong reason. Driven: POST /%s/order-refund-request/{id}.',
            $this->store->slug
        ));
    }

    // =============================================================================================
    //  THE WINDOW BINDS A DISCRETIONARY RETURN
    // =============================================================================================

    #[Test]
    public function test_a_discretionary_return_is_refused_once_the_window_has_closed(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());
        $before = $this->moneyOf($order);

        $this->assertSame(ReturnWindowPolicy::STATE_CLOSED,
            ReturnWindowPolicy::forOrder($order->fresh())['state'],
            'premise: the fixture must have a closed window.');

        $response = $this->requestRefund($order, self::DISCRETIONARY_REASON);
        $this->assertTheRouteExists($response);

        $response->assertSessionHas('error');
        $this->assertStringContainsString('return window', strtolower((string) session('error')), sprintf(
            'the request was refused, but with %s -- a message from one of the three rules ABOVE the '
            . 'window gate, which would make this case pass without the gate existing at all.',
            var_export(session('error'), true)
        ));

        $this->assertSame(0, $this->refundRowsFor($order),
            'a refund row was written for an order whose return window had closed.');
        $this->assertSame($before, $this->moneyOf($order),
            'the order\'s money was rewritten by a request the window refused. The handler reduces '
            . '`final_price` and rewrites `product_json` inside its transaction when it accepts.');
    }

    /**
     * THE POSITIVE CONTROL FOR THE SAME FIXTURE. Identical order, identical request, one field
     * different: a statutory reason. It must SUCCEED, or the case above proves only that the
     * handler refuses this fixture for some other reason.
     */
    #[Test]
    public function test_the_same_closed_window_order_accepts_a_statutory_reason(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());

        $response = $this->requestRefund($order, self::PROTECTED_REASON);
        $this->assertTheRouteExists($response);

        $this->assertSame(1, $this->refundRowsFor($order), sprintf(
            'a return for goods DAMAGED ON ARRIVAL was refused on an order 60 days past its window '
            . '(flash: %s). Decision 10: "Do not use the setting to remove mandatory rights '
            . 'relating to defective, incorrect or otherwise protected goods."',
            var_export(session('error'), true)
        ));
        $this->assertSame(self::PROTECTED_REASON,
            DB::table('order_refunds')->where('order_id', $order->id)->value('refund_reason'),
            'the refund row does not carry the reason that admitted it.');
    }

    /** And inside the window a discretionary return is accepted, which is the ordinary case. */
    #[Test]
    public function test_a_discretionary_return_inside_the_window_is_accepted(): void
    {
        $order = $this->order(now()->subDays(3)->toDateString());

        $this->assertSame(ReturnWindowPolicy::STATE_OPEN,
            ReturnWindowPolicy::forOrder($order->fresh())['state'], 'premise: the window is open.');

        $response = $this->requestRefund($order, self::DISCRETIONARY_REASON);
        $this->assertTheRouteExists($response);

        $this->assertSame(1, $this->refundRowsFor($order), sprintf(
            'an ordinary return three days after delivery, inside a fourteen-day window, was '
            . 'refused (flash: %s). This is the case the whole feature must not break.',
            var_export(session('error'), true)
        ));
    }

    // =============================================================================================
    //  THE TWO PROHIBITIONS, THROUGH THE LIVE DOOR
    // =============================================================================================

    /**
     * "NO RETROSPECTIVE DENIAL OF EXISTING LEGITIMATE RETURN RIGHTS."
     *
     * The shape of every order placed before this change: delivered, stamped, no recorded policy.
     * Before the feature there was no window at all, so such an order was returnable indefinitely.
     */
    #[Test]
    public function test_an_order_with_no_recorded_policy_is_accepted_however_old(): void
    {
        $order = $this->order('2019-01-01');
        DB::table(ReturnWindowPolicy::TABLE)->where('order_id', $order->id)->delete();

        $this->assertSame(ReturnWindowPolicy::STATE_NOT_RECORDED,
            ReturnWindowPolicy::forOrder($order->fresh())['state'], 'premise.');

        $response = $this->requestRefund($order, self::DISCRETIONARY_REASON);
        $this->assertTheRouteExists($response);

        $this->assertSame(1, $this->refundRowsFor($order), sprintf(
            'an order delivered in 2019, with no recorded return policy, was refused a return '
            . '(flash: %s). Enforcing a window on an order that never had one withdraws a right '
            . 'the shopper already held.', var_export(session('error'), true)
        ));
    }

    /** "DO NOT INVENT A DELIVERY DATE FOR HISTORICAL ORDERS WHERE EVIDENCE IS MISSING." */
    #[Test]
    public function test_a_delivered_order_with_no_recorded_delivery_date_is_accepted(): void
    {
        $order = $this->order('2019-01-01', ['delivery_date' => null, 'order_date' => '2019-01-01 09:00:00']);

        $this->assertSame(ReturnWindowPolicy::STATE_DELIVERY_DATE_NOT_RECORDED,
            ReturnWindowPolicy::forOrder($order->fresh())['state'], 'premise.');

        $response = $this->requestRefund($order, self::DISCRETIONARY_REASON);
        $this->assertTheRouteExists($response);

        $this->assertSame(1, $this->refundRowsFor($order), sprintf(
            'an order whose delivery date is not recorded was refused a return (flash: %s). The '
            . 'accessor removed at 14f514dcf fell back to `order_date` for exactly this case; '
            . 'Decision 10 forbids inventing a date, and a window with no start has no end.',
            var_export(session('error'), true)
        ));
    }

    // =============================================================================================
    //  AND THE RECORDED RETURN DATE IS UNTOUCHED
    // =============================================================================================

    /**
     * Decision 10: *"Preserve the true recorded `return_date`."* `14f514dcf` is the defect that
     * clause guards against, so this asserts the window writes nothing to that column and shadows
     * nothing on it.
     */
    #[Test]
    public function test_the_window_writes_nothing_to_the_recorded_return_date(): void
    {
        $order = $this->order(now()->subDays(3)->toDateString());

        DB::table('orders')->where('id', $order->id)->update(['return_date' => '2026-11-20']);
        (new Order)->flushCache();

        $this->requestRefund($order, self::DISCRETIONARY_REASON);

        $this->assertSame('2026-11-20',
            (string) DB::table('orders')->where('id', $order->id)->value('return_date'),
            'the window changed `orders.return_date`. It is the record of when a return HAPPENED '
            . 'and the window is a statement about when one MAY happen; nothing here may write it.');

        $this->assertSame('2026-11-20', (string) Order::find($order->id)->return_date,
            'the stamped return date is no longer readable through the model -- the exact shape of '
            . 'the accessor defect at 14f514dcf.');
        $this->assertNotContains('return_date', (new Order)->getAppends(),
            '`return_date` is back in $appends.');
    }
}
