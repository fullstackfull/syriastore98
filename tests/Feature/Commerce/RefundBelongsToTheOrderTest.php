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

    /**
     * THE PREMISE CENSUSES' OWN WINDOW IS BOUNDED BY THE METHOD, NOT BY A CHARACTER COUNT.
     *
     * `methodBody()` read `substr($source, $at, 6000)`. Measured on this controller with comments
     * stripped, that window is wrong for every method the two premises above read, in BOTH
     * directions at once:
     *
     *   - `CancelRefundStatus` is 4,580 characters, so the window OVERRUNS its closing brace by
     *     1,420 and covers `restorationPlan()` as well. A premise that "this method derives its
     *     order from the refund" would then be satisfied by a DIFFERENT method's code -- the same
     *     failure as a census satisfied by prose about the thing it measures, which CLAUDE.md
     *     records eight times.
     *   - `RefundStock` is 9,604 characters and `RefundAmonut` 9,325, so the window TRUNCATES them
     *     by 3,604 and 3,325. Anything a premise needs to see in the back half of the door that
     *     writes the money figure is invisible to it.
     *
     * NEITHER IS A FALSE PASS TODAY -- measured: the 1,420-character spill happens to carry no
     * occurrence of the anchor string -- and that is exactly why this case exists. The helper is
     * right by luck, about a controller this branch is actively growing; `show()` alone gained 286
     * lines in this slice, and `show()`'s own window already overruns by 1,102 into
     * `updateStatus()`. The window has to be the method's own braces, or a premise stops covering
     * what it names without anything saying so. Same instrument and same reason as
     * `RefundSettlementCarriesTheTaxTest::methodBodyByBraces()`.
     *
     * BOTH DIRECTIONS ARE ASSERTED, because a fix for one is not a fix for the other: a window
     * widened to 12,000 characters stops truncating and overruns further.
     */
    public function test_premise_the_method_window_is_bounded_by_the_method(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/OrderRefundController.php');

        /* The overrun direction: a method's body stops at its own closing brace. */
        $cancel = $this->methodBody($source, 'CancelRefundStatus');

        $this->assertStringNotContainsString('function restorationPlan(', $cancel,
            'the window for CancelRefundStatus() runs past its closing brace and into the next '
            . 'method, so the premise above can be satisfied by code that is not in the method it '
            . 'names. Bound the window by braces, not by a character count.');

        $this->assertSame('}', substr(rtrim($cancel), -1),
            'a method body ends with its own closing brace; anything else means the window was '
            . 'cut or extended arbitrarily');

        /* The truncation direction: the whole body is covered, including the back half. */
        $stock = $this->methodBody($source, 'RefundStock');

        $this->assertStringContainsString('markRefundedLinesRestored(', $stock,
            'RefundStock() is over 9,000 characters and this call sits beyond the 6,000th, so a '
            . 'fixed window silently stops covering the end of the method -- including the restock '
            . 'accounting. A premise that cannot see the code it is about proves nothing.');

        $this->assertStringContainsString('findRefundInCurrentStore(', $this->methodBody($source, 'RefundAmonut'),
            'and the same for RefundAmonut(), the door that writes the money figure');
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

    /**
     * AND A REAL REFUND ROW FROM ANOTHER STORE IS REFUSED AT THE SETTLEMENT DOOR.
     *
     * RECORDED BY THE INDEPENDENT REVIEW AS A COVERAGE OBSERVATION, NOT A DEFECT: the two cases
     * above post a real refund id belonging to a different ORDER IN THE SAME STORE, and an absent
     * id; neither posts a real id from another STORE.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * THE FIXTURE IS THE WHOLE CASE, AND THE OBVIOUS VERSION OF IT PROVES NOTHING
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * The obvious fixture -- another store's refund against another store's order -- was written
     * first and MUTATION-REFUTED. Removing the tenant predicate from `findRefundInCurrentStore()`
     * left it passing; so did removing the predicate AND `OrderRefund`'s `StoreScope` together.
     * The refusal was never the tenant control at all: `GAP-390`'s mismatch guard
     * (`$order_refund->order_id !== $order->id`) fires first and answers the SAME sentence by
     * design, so that case was a second copy of
     * {@see test_a_refund_cannot_be_settled_against_a_different_order()} wearing a cross-tenant
     * label. Measured, not reasoned: both mutations SURVIVED.
     *
     * SO THE REFUND ROW HERE CLAIMS THIS STORE'S ORDER. `order_refunds.store_id` is store B while
     * `order_refunds.order_id` is store A's order -- which is the row an attacker would need, and
     * which the id space allows because `orders` and `order_refunds` are shared tables with global
     * autoincrements. The mismatch guard is then SATISFIED (asserted below as a premise, because
     * an unsatisfied one would silently restore the useless version of this case) and the only
     * thing left to refuse the request is tenancy.
     *
     * TWO CONTROLS STAND BEHIND THAT REFUSAL AND THE MUTATION RUN SAYS SO: the explicit
     * `where('store_id', $storeId)` in `findRefundInCurrentStore()`, and `OrderRefund`'s
     * `StoreScope` -- `OrderRefund` is one of the eleven models `config/tenancy.php` really scopes.
     * Dropping EITHER alone is caught by the other, so only dropping BOTH is caught here, which is
     * recorded rather than hidden: the explicit predicate matters because `null_tenant => 'open'`
     * means the scope adds no predicate for a principal that resolves no tenant.
     *
     * THE WRITE ASSERTIONS ARE NOT DECORATION. If the predicate were ever dropped, this request
     * would not merely be admitted, it would SETTLE: store B's refund is `Accept`ed, store A's
     * order is PAID and worth 5,000.00, so the ceiling accommodates the posted amount. A refusal
     * that still wrote the row is the worse of the two outcomes, so the row is read back raw.
     *
     * KEYED ON THE REASON, like every refusal in this class, and 404 with the same sentence as an
     * absent id on purpose -- see the class docblock on the existence oracle.
     */
    public function test_another_stores_real_refund_row_is_refused_at_the_settlement_door(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRefund();
        [, $otherStore] = $this->merchantWhoMayRefund();

        $this->assertNotSame((int) $store->id, (int) $otherStore->id,
            'PREMISE: the two stores must really be different, or this case is the same-store one.');

        $mine = $this->orderWorth($store, 5000.0);

        /* Store B's refund row, claiming store A's order. */
        $theirRefund = (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $mine->id, 'refund_status' => 'Accept', 'refund_reason' => 'Other',
            'product_refund_id' => json_encode([[
                'product_refund_id' => 0, 'return_price' => 'P', 'quantity' => 1,
            ]]),
            'refund_amount' => 0, 'store_id' => $otherStore->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $before = $this->rowOf($theirRefund);

        $this->assertSame((int) $mine->id, (int) $before->order_id,
            'PREMISE: the refund must claim the ROUTE order, or GAP-390\'s mismatch guard answers '
            . 'this request and the tenant predicate is never reached -- the exact way the first '
            . 'version of this case passed for the wrong reason.');
        $this->assertSame((int) $otherStore->id, (int) $before->store_id,
            'PREMISE: and it must belong to the OTHER store, or there is nothing cross-tenant here.');

        $this->actingAs($merchant->fresh(), 'web');
        $response = (new OrderRefundController())->RefundAmonut(
            Request::create('/refund-amount/' . $mine->id, 'POST', [
                'refundId' => $theirRefund, 'refund_amount' => '5000',
            ]),
            $mine->id
        );

        $this->assertStringContainsString(self::MISMATCH_REFUSAL, (string) $response->getContent(),
            'the settlement door accepted store ' . $otherStore->id . "'s refund row " . $theirRefund
            . ' from a caller in store ' . $store->id . ', and the GAP-390 guard cannot have been '
            . 'what refused it. Response: ' . $response->getContent());

        $after = $this->rowOf($theirRefund);

        $this->assertSame((string) $before->refund_status, (string) $after->refund_status,
            "another store's refund changed status on a refused request");
        $this->assertSame((float) $before->refund_amount, (float) $after->refund_amount,
            "another store's refund amount was written on a refused request");

        /* And the caller's own order was not settled against it either. */
        $order = DB::table('orders')->where('id', $mine->id)->first();

        $this->assertSame(5000.0, (float) $order->final_price,
            "the caller's order total moved on a refused request, so the settlement ran before the "
            . 'refusal');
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

    /**
     * A method's body, delimited by BRACE MATCHING rather than by a character count.
     *
     * This read `substr($source, $at, 6000)`, which on this controller overruns
     * `CancelRefundStatus()` by 1,420 characters into `restorationPlan()` and truncates
     * `RefundStock()` and `RefundAmonut()` by 3,604 and 3,325. Pinned in both directions by
     * {@see test_premise_the_method_window_is_bounded_by_the_method()}, which is what stops the
     * window drifting back to a constant.
     */
    private function methodBody(string $source, string $method): string
    {
        $at = strpos($source, 'function ' . $method . '(');
        $this->assertNotFalse($at, "PREMISE: {$method}() was not found in the controller at all.");

        $open = strpos($source, '{', $at);
        $this->assertNotFalse($open, "PREMISE: {$method}() has no opening brace, so it cannot be bounded.");

        $depth = 0;
        $length = strlen($source);

        for ($i = $open; $i < $length; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;

                if ($depth === 0) {
                    return substr($source, $at, $i - $at + 1);
                }
            }
        }

        $this->fail("PREMISE: {$method}()'s braces do not balance, so no window over it is "
            . 'trustworthy. Read the file rather than widening a window.');
    }
}
