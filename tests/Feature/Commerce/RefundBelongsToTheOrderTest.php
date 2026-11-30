<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Order;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-390` — THE REFUND SETTLEMENT DOOR MUST SETTLE AGAINST ITS OWN ORDER.
 *
 * `OrderRefundController::RefundAmonut()` resolved the ORDER from the route segment and the REFUND
 * from the request body, through two independent tenant lookups, and never compared them. So the
 * refund ceiling `J39` exists to impose was computed from whichever order the caller named.
 *
 * THE EVIDENCE THAT THIS WAS AN OVERSIGHT RATHER THAN A DESIGN IS IN THE SAME FILE, TWICE, and this
 * class asserts that rather than asserting it in prose: `CancelRefundStatus()` derives its order as
 * `findOrderInCurrentStore($order_refund->order_id)` and `RefundStock()` as
 * `Order::where('id', $order_refund->order_id)`. Both take the order FROM the refund. Only
 * `RefundAmonut()` — the one that writes the money figure — took it from the caller.
 *
 * NOT CROSS-TENANT. Both lookups apply `where('store_id', getCurrentStore())`, so both rows must be
 * in the caller's own store, and `Refunded` is terminal so it is once per refund. The consequence is
 * a control bypass and a FALSE FINANCIAL RECORD inside one tenant: a settled refund whose own order
 * keeps its entitlement, and an order marked refunded against which no refund exists.
 *
 * WHY A MERCHANT AND NOT THE OPERATOR. `J39`'s own two test files drive only
 * `makePlatformAdmin()`, so they cannot see this at all. The principal here is an ordinary merchant
 * holding `Manage Order Refund Request`, which is the realistic one.
 *
 * AND WHY THE REFUSAL IS KEYED ON ITS REASON, NOT ITS STATUS. A missing row answers 404 through the
 * same helper, so a bare `assertSame(404, ...)` passes whether the guard exists or the fixture is
 * simply broken — CLAUDE.md's "a 302 from a missing row and a 302 from a gate are the same status
 * and opposite facts", in its 404 spelling. Every refusal case below therefore asserts the
 * MESSAGE, and every one is paired with a positive control on the same fixture proving the door
 * still pays out when the two ids agree.
 *
 * 404 AND NOT 403, DELIBERATELY: a 403 would distinguish "exists but is not yours" from "does not
 * exist" and make this door an existence oracle for refund ids in other stores.
 */
class RefundBelongsToTheOrderTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const MISMATCH_REFUSAL = 'Refund request not found.';

    /*
    |--------------------------------------------------------------------------
    | PREMISES — without these the cases below prove nothing
    |--------------------------------------------------------------------------
    */

    /** The other two mutators really do derive the order FROM the refund. */
    public function test_premise_the_sibling_mutators_take_the_order_from_the_refund(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/OrderRefundController.php');

        foreach (['CancelRefundStatus', 'RefundStock'] as $method) {
            $body = $this->methodBody($source, $method);

            $this->assertStringContainsString('$order_refund->order_id', $body,
                "PREMISE: {$method}() no longer derives its order from the refund, so this class's "
                . 'whole argument — that the correct shape is already in this file twice — is stale. '
                . 'Re-read the file before trusting anything below.');
        }
    }

    /** And the two ids really are independently supplied at the door under test. */
    public function test_premise_the_door_resolves_the_order_and_the_refund_independently(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/OrderRefundController.php');
        $body = $this->methodBody($source, 'RefundAmonut');

        $this->assertStringContainsString('findOrderInCurrentStore($id)', $body,
            'PREMISE: the order is no longer taken from the route segment, so the mismatch this '
            . 'class guards against may no longer be expressible. Re-read the method.');
        $this->assertStringContainsString('findRefundInCurrentStore($request->refundId)', $body,
            'PREMISE: the refund is no longer taken from the request body.');
    }

    /*
    |--------------------------------------------------------------------------
    | THE DEFECT
    |--------------------------------------------------------------------------
    */

    public function test_a_refund_cannot_be_settled_against_a_different_order(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRefund();

        $cheap = $this->orderWorth($store, 100.0);
        $rich = $this->orderWorth($store, 5000.0);
        $refundOnCheap = $this->acceptedRefundFor($cheap, $store);

        $before = $this->rowOf($refundOnCheap);

        $this->actingAs($merchant, 'web');
        $response = (new OrderRefundController())->RefundAmonut(
            Request::create('/refund-amount/' . $rich->id, 'POST', [
                'refundId' => $refundOnCheap, 'refund_amount' => '5000',
            ]),
            $rich->id
        );

        $this->assertStringContainsString(self::MISMATCH_REFUSAL, (string) $response->getContent(),
            'the door settled a refund belonging to order ' . $cheap->id . ' against order '
            . $rich->id . ', so the ceiling came from an order the caller named rather than from '
            . 'the refund’s own order. Response: ' . $response->getContent());

        $after = $this->rowOf($refundOnCheap);

        $this->assertSame((string) $before->refund_status, (string) $after->refund_status,
            'the refund status moved on a refused request');
        $this->assertSame((float) $before->refund_amount, (float) $after->refund_amount,
            'the refund amount moved on a refused request');
    }

    /** THE POSITIVE CONTROL. Without it, a door that refuses everything would pass the case above. */
    public function test_the_door_still_pays_out_when_the_refund_is_the_orders_own(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRefund();

        $order = $this->orderWorth($store, 540.0);
        $refundId = $this->acceptedRefundFor($order, $store);

        $this->actingAs($merchant, 'web');
        $response = (new OrderRefundController())->RefundAmonut(
            Request::create('/refund-amount/' . $order->id, 'POST', [
                'refundId' => $refundId, 'refund_amount' => '100',
            ]),
            $order->id
        );

        $this->assertStringNotContainsString(self::MISMATCH_REFUSAL, (string) $response->getContent(),
            'the guard refused a refund that IS the order’s own — the comparison is inverted or is '
            . 'comparing the wrong pair. Response: ' . $response->getContent());

        $row = $this->rowOf($refundId);
        $this->assertSame('Refunded', (string) $row->refund_status,
            'a legitimate settlement did not complete, so this control is not proving what it must. '
            . 'Response: ' . $response->getContent());
        $this->assertSame(100.0, (float) $row->refund_amount);
    }

    /** The refusal must not distinguish "not yours" from "does not exist". */
    public function test_a_mismatch_and_a_missing_refund_are_refused_identically(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRefund();

        $cheap = $this->orderWorth($store, 100.0);
        $rich = $this->orderWorth($store, 5000.0);
        $refundOnCheap = $this->acceptedRefundFor($cheap, $store);

        $this->actingAs($merchant, 'web');
        $mismatch = (new OrderRefundController())->RefundAmonut(
            Request::create('/', 'POST', ['refundId' => $refundOnCheap, 'refund_amount' => '5000']),
            $rich->id
        );

        $this->actingAs($merchant, 'web');
        $absent = (new OrderRefundController())->RefundAmonut(
            Request::create('/', 'POST', ['refundId' => 999999, 'refund_amount' => '5000']),
            $rich->id
        );

        $this->assertSame($absent->status(), $mismatch->status(),
            'a mismatched refund and an absent one answer different HTTP statuses, so this door is '
            . 'an existence oracle for refund ids the caller cannot otherwise see.');
        $this->assertSame((string) $absent->getContent(), (string) $mismatch->getContent(),
            'a mismatched refund and an absent one answer different BODIES, which leaks the same '
            . 'fact the status was made not to leak.');
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0:\App\Models\User,1:Store} */
    private function merchantWhoMayRefund(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    private function orderWorth(Store $store, float $total): Order
    {
        return $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'delivered_status' => 1,
            'payment_type' => 'cod',
            /* RECORDED AS PAID since the owner's `J39`-b of 2026-11-30: the refund ceiling is now
               bounded by `store_order_financials.paid_amount`, so the positive control below --
               "the door still pays out when the refund is the order's own" -- needs an order the
               customer actually paid for. `makeOrder()` defaults to `Unpaid`. */
            'payment_status' => 'Paid',
            'product_price' => $total, 'delivery_price' => 0, 'tax_price' => 0,
            'coupon_price' => 0, 'final_price' => $total,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 1, 'final_price' => $total],
            ]),
        ]);
    }

    private function acceptedRefundFor(Order $order, Store $store): int
    {
        return (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id, 'refund_status' => 'Accept', 'refund_reason' => 'Other',
            'product_refund_id' => json_encode([[
                'product_refund_id' => 0, 'return_price' => 'P', 'quantity' => 1,
            ]]),
            'refund_amount' => 0, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Raw, because `OrderRefund` IS a scoped model and a plain find() answers for whichever tenant resolved. */
    private function rowOf(int $refundId): object
    {
        return DB::table('order_refunds')->where('id', $refundId)->first();
    }

    private function methodBody(string $source, string $method): string
    {
        $at = strpos($source, 'function ' . $method . '(');
        $this->assertNotFalse($at, "PREMISE: {$method}() was not found in the controller at all.");

        return substr($source, $at, 6000);
    }
}
