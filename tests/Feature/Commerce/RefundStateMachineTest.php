<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * THE REFUND STATE MACHINE.
 *
 * THE DEFECTS. None of the four refund mutators looked at a refund's CURRENT
 * state before writing the next one; each simply assigned. Three independently
 * reachable consequences, every one of them from replaying a single
 * authenticated POST:
 *
 *  1. CancelRefundStatus() does not only set a status. It ADDS the refunded
 *     quantities back onto the order's product_json and then recomputes
 *     product_price and final_price from the result. Replayed, it ran that
 *     restore a second time, so qty, product_price and final_price all GREW,
 *     without bound. An order total inflating on request.
 *
 *  2. updateRefundStatus() wrote 'Accept' from any state, so a 'Refunded'
 *     request could be moved back to 'Accept' -- un-refunding a payout in the
 *     records -- and a 'Cancel'led one could be revived.
 *
 *  3. RefundAmonut() wrote 'Refunded' from any state, so a REJECTED request
 *     could still be paid out, and a paid one paid twice. It also took
 *     refund_amount raw from the request with no ceiling of any kind.
 *
 *  4. RefundStock() restored inventory with a read-modify-write
 *     (`$final_stock = $product->product_stock + $quantity; ... ->save()`) --
 *     the same lost update ProductStockService exists to remove -- and ran
 *     against any state at all, including 'Processing' (before the merchant had
 *     accepted anything) and 'Cancel' (whose quantities CancelRefundStatus had
 *     already put back on the order, so the goods were counted twice).
 *
 * The state vocabulary is NOT invented by this suite. 'Processing' is what a
 * request is created in (AccountProfileController:967); 'Accept', 'Cancel' and
 * 'Refunded' are the three the mutators write and that OrderRefundDataTable:51
 * already branches on.
 *
 * WHAT IS PROVEN HERE. The real controller methods are driven, as a super admin,
 * against real rows in the in-memory database. Responses, stored states, stored
 * amounts and the order's own totals are read back from the tables.
 *
 * WHAT IS NOT PROVEN. No HTTP routing, middleware or permission seeding is
 * exercised: the super-admin limb of canManageRefunds() is used so the suite
 * does not depend on a seeded permission row. Authorization itself is covered by
 * the Security suite, which is a different agent's file.
 */
class RefundStateMachineTest extends TestCase
{
    private function controller(): OrderRefundController
    {
        return new OrderRefundController();
    }

    private function request(array $params): Request
    {
        return Request::create('/', 'POST', $params);
    }

    // -----------------------------------------------------------------
    // The transition table itself.
    // -----------------------------------------------------------------

    /**
     * The table encodes that BOTH terminal states are terminal because reaching
     * them had an irreversible side effect: 'Refunded' moved money, 'Cancel'
     * rewrote the order's totals.
     */
    public function test_the_transition_table_makes_both_terminal_states_terminal(): void
    {
        $t = OrderRefundController::LEGAL_TRANSITIONS;

        $this->assertSame([], $t[OrderRefundController::STATE_REFUNDED],
            'nothing may follow a payout');
        $this->assertSame([], $t[OrderRefundController::STATE_CANCEL],
            'nothing may follow a cancellation, which already restored the order');

        $this->assertContains(OrderRefundController::STATE_ACCEPT,
            $t[OrderRefundController::STATE_PROCESSING]);
        $this->assertContains(OrderRefundController::STATE_CANCEL,
            $t[OrderRefundController::STATE_PROCESSING]);
        $this->assertContains(OrderRefundController::STATE_REFUNDED,
            $t[OrderRefundController::STATE_ACCEPT]);
    }

    /**
     * THE VOCABULARY IS THE APPLICATION'S, NOT THIS SUITE'S.
     *
     * Every state in the transition table must be one production code actually
     * writes, and the initial state must be the one a refund request is created
     * in. Asserted against the real source so the table cannot drift from the
     * application, and so the claim "'Pending' is not a refund state" is backed
     * by a measurement rather than by a grep I ran once.
     *
     * The evidence: AccountProfileController::order_refund_request() creates a
     * request with 'Processing'; OrderRefundDataTable:51 branches on it. A repository-wide
     * search for refund_status literals in app/, resources/, packages/ and
     * themes/ yields exactly Processing, Accept, Cancel and Refunded -- and
     * notably NOT 'Pending'. tests/Feature/Security/OrderRefundAuthorizationTest
     * builds fixtures with 'Pending' (lines 249, 288, 344), which is a state the
     * application never creates; that file belongs to another agent and is
     * reported rather than edited.
     */
    public function test_the_state_vocabulary_is_the_one_production_code_writes(): void
    {
        $creator = file_get_contents(base_path('app/Http/Controllers/AccountProfileController.php'));

        $this->assertStringContainsString(
            "refund_status     = 'Processing'",
            $creator,
            'the initial state must be the one the refund request creator writes'
        );

        $this->assertSame('Processing', OrderRefundController::STATE_PROCESSING);

        // 'Pending' must NOT be in the vocabulary: adding it to satisfy a test
        // fixture would be inventing a state the application does not have.
        $states = array_keys(OrderRefundController::LEGAL_TRANSITIONS);

        $this->assertNotContains('Pending', $states,
            'Pending is not a refund state anywhere in production code');

        $this->assertSame(
            ['Processing', 'Accept', 'Refunded', 'Cancel'],
            $states,
            'the table must hold exactly the four states production code writes'
        );
    }

    /**
     * An UNRECOGNISED current state is refused, not waved through. The column is
     * a plain `string` with no database constraint
     * (2024_02_07_071800_create_order_refunds_table.php:18), so a row can hold
     * anything, and "I do not know what state this is" is not a licence to move
     * money.
     */
    public function test_an_unrecognised_current_state_is_refused(): void
    {
        $guard = new \ReflectionMethod(OrderRefundController::class, 'illegalTransition');

        $refund = (object) ['id' => 1, 'refund_status' => 'Weird'];

        $refusal = $guard->invokeArgs($this->controller(), [$refund, 'Accept']);

        $this->assertIsArray($refusal, 'an unknown state must not be transitionable');
        $this->assertSame(422, $refusal['status']);
    }

    /** A no-op transition is refused: for Cancel that replay inflated the order. */
    public function test_a_transition_to_the_same_state_is_refused(): void
    {
        $guard = new \ReflectionMethod(OrderRefundController::class, 'illegalTransition');

        $refund = (object) ['id' => 1, 'refund_status' => 'Cancel'];

        $this->assertIsArray($guard->invokeArgs($this->controller(), [$refund, 'Cancel']));
    }

    // -----------------------------------------------------------------
    // updateRefundStatus
    // -----------------------------------------------------------------

    /** Processing -> Accept is the legal happy path and still works. */
    public function test_a_processing_request_can_be_accepted(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        $refundId = $this->makeRefund('Processing');

        $response = $this->controller()->updateRefundStatus($this->request(['refund_id' => $refundId]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Accept', $this->statusOf($refundId));

        $this->dropRefundSchema();
    }

    /** A paid-out refund cannot be moved back to Accept. */
    public function test_a_refunded_request_cannot_be_moved_back_to_accept(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        $refundId = $this->makeRefund('Refunded');

        $response = $this->controller()->updateRefundStatus($this->request(['refund_id' => $refundId]));

        $this->assertSame(422, $response->getStatusCode(),
            'un-refunding a payout in the records must be refused');
        $this->assertSame('Refunded', $this->statusOf($refundId),
            'and the stored state must be unchanged');

        $this->dropRefundSchema();
    }

    /** A rejected refund cannot be silently revived. */
    public function test_a_cancelled_request_cannot_be_accepted(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        $refundId = $this->makeRefund('Cancel');

        $response = $this->controller()->updateRefundStatus($this->request(['refund_id' => $refundId]));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Cancel', $this->statusOf($refundId));

        $this->dropRefundSchema();
    }

    // -----------------------------------------------------------------
    // CancelRefundStatus -- THE MONEY TEST.
    // -----------------------------------------------------------------

    /**
     * THE CENTRAL REGRESSION. Cancelling restores the refunded quantity to the
     * order once. Replaying the POST must NOT restore it again.
     *
     * Before the guard, the second call ran the restore loop a second time:
     * qty, product_price and final_price all grew. This asserts the order's
     * persisted totals are byte-for-byte unchanged by the replay.
     */
    public function test_cancelling_twice_cannot_inflate_the_order_total(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        // One line, qty 2, 100.00 for the pair. One unit was requested back.
        $orderId = $this->makeOrder([
            'product_json' => json_encode([
                ['product_id' => 7, 'qty' => 2, 'final_price' => 100.0],
            ]),
            'product_price' => 100.0,
            'delivery_price' => 10.0,
            'tax_price' => 5.0,
            'coupon_price' => 0.0,
            'final_price' => 115.0,
        ]);

        $refundId = $this->makeRefund('Accept', [
            'order_id' => $orderId,
            'product_refund_id' => json_encode([
                ['product_refund_id' => 7, 'quantity' => 1],
            ]),
        ]);

        // First cancellation: legal, and it restores the order.
        $first = $this->controller()->CancelRefundStatus($this->request(['refund_id' => $refundId]));
        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame('Cancel', $this->statusOf($refundId));

        $afterFirst = $this->orderRow($orderId);

        // The restore did happen -- this test is not passing because nothing ran.
        $this->assertGreaterThan(100.0, (float) $afterFirst->product_price,
            'the first cancellation must actually restore the refunded quantity');

        // THE REPLAY. Same POST, again.
        $second = $this->controller()->CancelRefundStatus($this->request(['refund_id' => $refundId]));

        $this->assertSame(422, $second->getStatusCode(),
            'a second cancellation must be refused');

        $afterSecond = $this->orderRow($orderId);

        $this->assertSame(
            (float) $afterFirst->product_price,
            (float) $afterSecond->product_price,
            'the replay must not add the refunded quantity a second time'
        );
        $this->assertSame(
            (float) $afterFirst->final_price,
            (float) $afterSecond->final_price,
            'and must not inflate the order total'
        );
        $this->assertSame(
            $afterFirst->product_json,
            $afterSecond->product_json,
            'nor grow the stored line quantities'
        );

        $this->dropRefundSchema();
    }

    /** Unparseable refund JSON is refused rather than walked as null. */
    public function test_unparseable_refund_product_data_is_refused(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        $orderId = $this->makeOrder(['product_json' => 'not json']);
        $refundId = $this->makeRefund('Accept', [
            'order_id' => $orderId,
            'product_refund_id' => 'not json',
        ]);

        $response = $this->controller()->CancelRefundStatus($this->request(['refund_id' => $refundId]));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Accept', $this->statusOf($refundId), 'nothing was changed');

        $this->dropRefundSchema();
    }

    // -----------------------------------------------------------------
    // RefundStock
    // -----------------------------------------------------------------

    /**
     * Stock may only come back once the return is agreed. With no check at all
     * this ran against a 'Processing' request -- before the merchant had
     * accepted anything -- so a customer could have their goods restocked by
     * merely asking.
     */
    public function test_stock_is_not_restored_for_a_request_that_is_not_yet_accepted(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        $productId = $this->makeProduct(['product_stock' => 5]);
        $refundId = $this->makeRefund('Processing', [
            'product_refund_id' => json_encode([
                ['product_refund_id' => $productId, 'quantity' => 3],
            ]),
        ]);

        $response = $this->controller()->RefundStock($this->request(['refundId' => $refundId]));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(5, $this->stockOf($productId),
            'no inventory may be created for a refund nobody has accepted');

        $this->dropRefundSchema();
    }

    /** A cancelled refund does not restock either: the order already took it back. */
    public function test_stock_is_not_restored_for_a_cancelled_request(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        $productId = $this->makeProduct(['product_stock' => 5]);
        $refundId = $this->makeRefund('Cancel', [
            'product_refund_id' => json_encode([
                ['product_refund_id' => $productId, 'quantity' => 3],
            ]),
        ]);

        $this->assertSame(422,
            $this->controller()->RefundStock($this->request(['refundId' => $refundId]))->getStatusCode());
        $this->assertSame(5, $this->stockOf($productId));

        $this->dropRefundSchema();
    }

    /** An accepted refund does restock, through the atomic writer. */
    public function test_an_accepted_refund_restores_stock(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();
        $this->allowsRestock();

        $productId = $this->makeProduct(['product_stock' => 5]);

        /*
         * The refund is anchored to a real ORDER. It always was in production --
         * AccountProfileController.php:965 sets `$order_refund->order_id = $id`,
         * and the real migration puts a FOREIGN KEY on that column with
         * ON DELETE CASCADE, so a refund whose order is missing cannot exist --
         * but this fixture used to leave order_id null, which the nullable
         * column allowed. RefundStock() now resolves the order (it needs
         * `product_json` to tell which VARIANT was returned, and an order to
         * anchor the idempotency marker to), so the fixture has to reflect what
         * the data model actually guarantees. The ASSERTIONS are unchanged: an
         * accepted refund still restocks, and still answers 200.
         */
        $orderId = $this->makeOrder([
            'product_json' => json_encode([
                ['product_id' => $productId, 'variant_id' => 0, 'qty' => 3],
            ]),
        ]);

        $refundId = $this->makeRefund('Accept', [
            'order_id' => $orderId,
            'product_refund_id' => json_encode([
                ['product_refund_id' => $productId, 'quantity' => 3],
            ]),
        ]);

        $response = $this->controller()->RefundStock($this->request(['refundId' => $refundId]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(8, $this->stockOf($productId), 'the returned units come back');

        $this->dropRefundSchema();
    }

    /**
     * A refund quantity is read out of a free-text JSON column, so it is neither
     * typed nor validated. A NEGATIVE value would have SUBTRACTED stock through
     * a restore endpoint.
     */
    public function test_a_negative_or_unusable_refund_quantity_cannot_subtract_stock(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();
        $this->allowsRestock();

        $productId = $this->makeProduct(['product_stock' => 5]);

        // Anchored to a real order -- see the note in
        // test_an_accepted_refund_restores_stock().
        $orderId = $this->makeOrder([
            'product_json' => json_encode([
                ['product_id' => $productId, 'variant_id' => 0, 'qty' => 3],
            ]),
        ]);

        $refundId = $this->makeRefund('Accept', [
            'order_id' => $orderId,
            'product_refund_id' => json_encode([
                ['product_refund_id' => $productId, 'quantity' => -4],
                ['product_refund_id' => $productId, 'quantity' => 'lots'],
                ['product_refund_id' => $productId, 'quantity' => 0],
            ]),
        ]);

        $this->assertSame(200,
            $this->controller()->RefundStock($this->request(['refundId' => $refundId]))->getStatusCode());

        $this->assertSame(5, $this->stockOf($productId),
            'a restore endpoint must never reduce stock, and must not coerce junk to a number');

        $this->dropRefundSchema();
    }

    /**
     * The read-modify-write is gone. Asserted structurally because a lost update
     * needs real concurrency to observe, which a single-connection in-memory
     * sqlite test cannot produce -- and that limit is stated rather than a
     * concurrency claim being implied.
     */
    public function test_the_restock_path_no_longer_reads_modifies_and_writes_stock(): void
    {
        $source = $this->executableSourceOf(OrderRefundController::class, 'RefundStock');

        $this->assertStringNotContainsString('$product->product_stock = ', $source,
            'restoring stock must not read-modify-write; that is the lost update');
        $this->assertStringNotContainsString('$variantProduct->stock = ', $source);

        $this->assertStringContainsString('restoreProductStock', $source,
            'it must go through the atomic writer in ProductStockService');
        $this->assertStringContainsString('restoreVariantStock', $source);
    }

    // -----------------------------------------------------------------
    // RefundAmonut -- the amount ceiling and the honest status.
    // -----------------------------------------------------------------

    /**
     * A refund larger than the order is capped at the order's own persisted
     * total, which is the authoritative figure. The request value is never
     * authoritative.
     */
    public function test_a_refund_larger_than_the_order_is_capped_at_the_order_total(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        // COD, so the honest status is a real 'Refunded' (the merchant hands
        // cash back by hand) and this test is about the AMOUNT only.
        $orderId = $this->makeOrder(['final_price' => 115.0, 'payment_type' => 'cod']);
        $refundId = $this->makeRefund('Accept', ['order_id' => $orderId]);

        $response = $this->controller()->RefundAmonut(
            $this->request(['refundId' => $refundId, 'refund_amount' => '99999']),
            $orderId
        );

        $this->assertSame(200, $response->getStatusCode());

        $this->assertSame(115.0, (float) $this->refundRow($refundId)->refund_amount,
            'the stored amount must be the order total, not the requested one');

        $body = json_decode($response->getContent(), true);
        $this->assertTrue($body['capped'], 'and the merchant must be told it was capped');

        $this->dropRefundSchema();
    }

    /**
     * A SIGNED request is refused rather than silently reinterpreted. The
     * controller's own normalisation is `preg_replace('/[^0-9.]/', '', ...)`,
     * which STRIPS the minus sign, so '-500' became a positive refund of 500.
     */
    public function test_a_signed_refund_amount_is_refused(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        $orderId = $this->makeOrder(['final_price' => 115.0, 'payment_type' => 'cod']);
        $refundId = $this->makeRefund('Accept', ['order_id' => $orderId]);

        $response = $this->controller()->RefundAmonut(
            $this->request(['refundId' => $refundId, 'refund_amount' => '-500']),
            $orderId
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Accept', $this->statusOf($refundId), 'nothing was recorded');

        $this->dropRefundSchema();
    }

    /**
     * THE HONEST STATUS. For an ONLINE gateway there is no refund driver
     * anywhere in this platform, so calling this endpoint moves no money.
     * Recording 'Refunded' would assert a settlement that did not happen, so
     * 'Accept' -- approved, not settled -- is stored instead, and the merchant
     * is told so.
     *
     * This is App\Services\RefundIntegrityService, which existed with full tests
     * and NO production caller until it was wired here.
     */
    public function test_an_online_gateway_refund_is_not_recorded_as_settled(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        $orderId = $this->makeOrder(['final_price' => 115.0, 'payment_type' => 'paymera']);
        $refundId = $this->makeRefund('Accept', ['order_id' => $orderId]);

        $response = $this->controller()->RefundAmonut(
            $this->request(['refundId' => $refundId, 'refund_amount' => '50']),
            $orderId
        );

        $this->assertSame(200, $response->getStatusCode());

        $body = json_decode($response->getContent(), true);

        $this->assertSame('Accept', $body['status'],
            'no gateway refund driver exists, so this must not claim a settlement');
        $this->assertStringContainsString('not been returned', $body['message'],
            'and the merchant must be told the money has not gone back');

        // The amount is still recorded, so the merchant's figure is not lost.
        $this->assertSame(50.0, (float) $this->refundRow($refundId)->refund_amount);
        $this->assertSame('Accept', $this->statusOf($refundId));

        $this->dropRefundSchema();
    }

    /** An OFFLINE payment is settled by hand, so 'Refunded' stays true. */
    public function test_an_offline_payment_is_still_recorded_as_refunded(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        $orderId = $this->makeOrder(['final_price' => 115.0, 'payment_type' => 'bank_transfer']);
        $refundId = $this->makeRefund('Accept', ['order_id' => $orderId]);

        $response = $this->controller()->RefundAmonut(
            $this->request(['refundId' => $refundId, 'refund_amount' => '60']),
            $orderId
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Refunded', $this->statusOf($refundId),
            'the merchant hands the cash back themselves, so Refunded is accurate');

        $this->dropRefundSchema();
    }

    // =========================================================================================
    //  OWNER DECISION D3 -- THE FINANCIAL ADJUSTMENT, NOW THAT THE REQUEST NO LONGER MAKES IT
    // =========================================================================================

    /**
     * THE OTHER HALF OF P1-ORD-11, and without it the change is a deletion rather than a move.
     *
     * The storefront refund request used to write `final_price` and `product_price` the moment a
     * shopper submitted. D3 forbids that -- "never overwrite original order totals", "adjust only
     * on reliable execution" -- so it stopped. These two tests are what prove the adjustment still
     * HAPPENS, at the point D3 names.
     *
     * `bank_transfer` is an offline type, so `RefundIntegrityService::resolveRefundStatus()` returns
     * `Refunded`: the merchant hands the cash back themselves, out of band, and that IS reliable
     * execution. The order's totals are then recomputed from its own lines -- 300 of 500 returned
     * leaves 200, plus 20 delivery and 20 tax = 240.
     */
    public function test_a_settled_refund_adjusts_the_orders_totals_from_its_own_lines(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        $orderId = $this->makeOrder([
            'payment_type' => 'bank_transfer',
            'product_price' => 500.0, 'delivery_price' => 20.0, 'tax_price' => 20.0,
            'coupon_price' => 0.0, 'final_price' => 540.0,
            // what the storefront request leaves behind: the line reduced, the counter written,
            // the TOTALS still the originals above
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 1, 'final_price' => 200, 'refunded_qty' => 3, 'refunded_value' => 300],
            ]),
        ]);
        $refundId = $this->makeRefund('Accept', ['order_id' => $orderId]);

        $before = DB::table('orders')->where('id', $orderId)->first();
        $this->assertSame(540.0, (float) $before->final_price,
            'premise: the request did NOT adjust the totals, which is the state D3 produces');

        $response = $this->controller()->RefundAmonut(
            $this->request(['refundId' => $refundId, 'refund_amount' => '300']),
            $orderId
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Refunded', $this->statusOf($refundId), 'premise: this is the settled path');

        $after = DB::table('orders')->where('id', $orderId)->first();
        $this->assertSame(200.0, (float) $after->product_price,
            'the settled refund did not adjust product_price, so the request stopped writing it and '
            . 'nothing writes it at all -- the totals never move');
        $this->assertSame(240.0, (float) $after->final_price,
            'the settled refund did not adjust final_price (200 lines + 20 delivery + 20 tax)');

        $this->dropRefundSchema();
    }

    /**
     * AND AN UNSETTLED ONE LEAVES THEM ALONE, which is the half that makes the rule a rule.
     *
     * `paymera` is an online gateway and there is no gateway refund driver anywhere in this
     * platform, so `resolveRefundStatus()` returns `Accept` -- approved, not settled. No money has
     * moved, so no adjustment may be recorded. This is the same principle D2 states for payments:
     * no verified settlement, no paid ledger entry.
     */
    public function test_an_approved_but_unsettled_refund_leaves_the_orders_totals_whole(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        $orderId = $this->makeOrder([
            'payment_type' => 'paymera',
            'product_price' => 500.0, 'delivery_price' => 20.0, 'tax_price' => 20.0,
            'coupon_price' => 0.0, 'final_price' => 540.0,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 1, 'final_price' => 200, 'refunded_qty' => 3, 'refunded_value' => 300],
            ]),
        ]);
        $refundId = $this->makeRefund('Accept', ['order_id' => $orderId]);

        $response = $this->controller()->RefundAmonut(
            $this->request(['refundId' => $refundId, 'refund_amount' => '300']),
            $orderId
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Accept', $this->statusOf($refundId),
            'premise: no gateway refund driver exists, so this must stay approved-not-settled');

        $after = DB::table('orders')->where('id', $orderId)->first();
        $this->assertSame(500.0, (float) $after->product_price,
            'an UNSETTLED refund adjusted the order: money that never moved was recorded as returned');
        $this->assertSame(540.0, (float) $after->final_price,
            'an UNSETTLED refund adjusted final_price');

        $this->dropRefundSchema();
    }

    /**
     * THE NEGATIVE TOTAL THIS TASK MEASURED, now floored.
     *
     * A FIXED coupon is not prorated when lines are refunded, so a coupon larger than the remaining
     * line total drove the order's own total below zero -- measured on this task: coupon 450, lines
     * 500, every unit returned -> final_price -410. The floor stops a negative total being
     * recorded.
     *
     * PRORATING the coupon is a different question and is NOT done here: it changes what the
     * merchant is owed and what a wallet is credited, which is a revenue-reporting decision rather
     * than a bug fix. Recorded as remaining on the task.
     */
    public function test_a_fixed_coupon_cannot_drive_the_adjusted_total_below_zero(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        $orderId = $this->makeOrder([
            'payment_type' => 'bank_transfer',
            'product_price' => 500.0, 'delivery_price' => 20.0, 'tax_price' => 20.0,
            'coupon_price' => 450.0, 'final_price' => 90.0,
            // every unit returned: the line is empty and worth nothing
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 0, 'final_price' => 0, 'refunded_qty' => 4, 'refunded_value' => 500],
            ]),
        ]);
        $refundId = $this->makeRefund('Accept', ['order_id' => $orderId]);

        $this->controller()->RefundAmonut(
            $this->request(['refundId' => $refundId, 'refund_amount' => '90']),
            $orderId
        );

        $after = DB::table('orders')->where('id', $orderId)->first();
        $this->assertSame(0.0, (float) $after->final_price,
            'the adjusted total went NEGATIVE: 0 lines + 20 + 20 - 450 = -410, recorded as the '
            . "order's own total");
        $this->assertSame(0.0, (float) $after->product_price);

        $this->dropRefundSchema();
    }

    /** A paid-out refund cannot be paid out twice. */
    public function test_an_already_refunded_request_cannot_be_paid_again(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        $orderId = $this->makeOrder(['final_price' => 115.0, 'payment_type' => 'cod']);
        $refundId = $this->makeRefund('Refunded', [
            'order_id' => $orderId, 'refund_amount' => 115.0,
        ]);

        $response = $this->controller()->RefundAmonut(
            $this->request(['refundId' => $refundId, 'refund_amount' => '115']),
            $orderId
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(115.0, (float) $this->refundRow($refundId)->refund_amount,
            'the recorded payout must not change');

        $this->dropRefundSchema();
    }

    /** A REJECTED refund cannot be paid out at all. */
    public function test_a_cancelled_request_cannot_be_paid_out(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();

        $orderId = $this->makeOrder(['final_price' => 115.0, 'payment_type' => 'cod']);
        $refundId = $this->makeRefund('Cancel', ['order_id' => $orderId]);

        $response = $this->controller()->RefundAmonut(
            $this->request(['refundId' => $refundId, 'refund_amount' => '115']),
            $orderId
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0.0, (float) $this->refundRow($refundId)->refund_amount,
            'a rejected refund must never be paid');

        $this->dropRefundSchema();
    }

    /**
     * P4-F084 — ACCEPT -> REFUNDSTOCK -> CANCEL DOUBLE-COUNTS THE RETURNED UNITS, AND NOTHING IN
     * THIS SUITE HAD EVER MEASURED IT.
     * ---------------------------------------------------------------------------------------------
     *
     * `GAP-140` closed `P4-F083` — the refund door now participates in the `LINE_STOCK_RESTORED`
     * protocol — and recorded that **`P4-F084`'s own half is still open**: *"`Accept` ->
     * `RefundStock` -> `Cancel` still restores the order's `qty` while the stock credit stands; the
     * new stamp closes the knock-on double credit for a FULL refund but not a partial one, and not
     * the order/stock mismatch itself."*
     *
     * `RefundStock()` credits inventory and refuses its own replay. `CancelRefundStatus()` does not
     * only set a status: it **adds the refunded quantities back onto the order's `product_json`**
     * and recomputes `product_price` and `final_price` from the result. Neither consults the other,
     * so running them in that order leaves the units counted in BOTH places: credited to stock as
     * returned, and restored onto the order as never returned.
     *
     * THIS CASE PINS THE PRESENT BEHAVIOUR WITH ITS FIGURES AND DOES NOT REPAIR IT. The repair is
     * in `OrderRefundController` — either a refusal on cancel once the stock has come back, or a
     * compensating debit — and that file is the refund money path, which is reserved. Escalated
     * rather than guessed at, and `RefundStockCrossDoorTest`'s own header records the same
     * boundary. What this adds is that the defect is now MEASURED in the suite instead of described
     * in a findings document: the day somebody fixes it, this case fails and says what to do.
     *
     * THE INVARIANT IS STATED AS WELL AS THE FIGURES, because it is what any legitimate fix must
     * satisfy and it is the thing a figure-only pin cannot express: **units still recorded as sold
     * on the order, plus units credited back to stock, must equal the pre-refund total.** It holds
     * before the sequence and is broken after it, by exactly the credited quantity.
     *
     * TWO TRAPS THE FINDINGS DOCUMENT NAMES, AND BOTH ARE LIVE HERE. The two endpoints read
     * DIFFERENT request keys — `RefundStock` takes `refundId`, `CancelRefundStatus` takes
     * `refund_id` — so one spelling for both makes a call miss its argument and the case passes
     * for the wrong reason. And every read-back goes through `DB::table()`: `Order` and `Product`
     * are both `Cachable`, and under `CACHE_STORE=array` a cached row outlives the write for the
     * rest of the test.
     *
     * INVERT THIS CASE WHEN THE DEFECT IS FIXED. Do not delete it: the invariant assertion is the
     * part worth keeping, and it is written so that either legitimate fix satisfies it.
     */
    public function test_a_refund_whose_stock_came_back_is_still_restored_onto_the_order(): void
    {
        $this->createRefundSchema();
        $this->asSuperAdmin();
        $this->allowsRestock();

        $productId = $this->makeProduct(['product_stock' => 95]);

        /* The post-refund-request shape: the line's own qty has already been reduced by the two
           units requested back, and `refunded_qty` records them. */
        $orderId = $this->makeOrder([
            'product_json' => json_encode([[
                'product_id' => $productId,
                'variant_id' => 0,
                'qty' => 3,
                'refunded_qty' => 2,
                'refunded_value' => 200,
                'final_price' => 300,
            ]]),
            'product_price' => 300.0,
            'final_price' => 300.0,
        ]);

        $refundId = $this->makeRefund('Accept', [
            'order_id' => $orderId,
            'product_refund_id' => json_encode([
                ['product_refund_id' => $productId, 'quantity' => 2],
            ]),
        ]);

        $unitsOnOrderBefore = 3;
        $this->assertSame(95, $this->stockOf($productId),
            'premise: the fixture stock is what this case computes from');

        /* Door 1: the stock credit. `refundId`, which is the key THIS endpoint reads. */
        $restock = $this->controller()->RefundStock($this->request(['refundId' => $refundId]));

        $this->assertSame(200, $restock->getStatusCode(),
            'premise: the restock must succeed, or the sequence under test never happened');
        $this->assertSame(97, $this->stockOf($productId),
            'premise: the two returned units must reach stock, or nothing is double-counted');

        /* THE INVARIANT HOLDS HERE: 3 units still on the order + 2 credited back = the 5 sold. */
        $this->assertSame(
            5,
            $unitsOnOrderBefore + ($this->stockOf($productId) - 95),
            'premise: before the cancel, the units are accounted for exactly once'
        );

        /* Door 2: the cancel. `refund_id`, which is the key THIS endpoint reads. */
        $cancel = $this->controller()->CancelRefundStatus($this->request(['refund_id' => $refundId]));

        $this->assertSame(200, (int) $cancel->getStatusCode(),
            'PINNED, NOT ENDORSED: a cancel after the stock has already come back is accepted '
            . 'today. If this is now 422 the P4-F084 refusal has been implemented: invert this '
            . 'case rather than deleting it.');

        $order = $this->orderRow($orderId);
        $line = json_decode((string) $order->product_json, true)[0];

        $this->assertSame(5, (int) $line['qty'],
            'PINNED: the cancel put the two units back on the order line (3 -> 5) although they '
            . 'had already been credited to stock');
        $this->assertSame(0, (int) ($line['refunded_qty'] ?? 0),
            'PINNED: and cleared the record that they had ever been returned, so nothing on the '
            . 'order remembers the credit');
        $this->assertSame(500.0, (float) $order->final_price,
            'PINNED: the order total was recomputed from the restored line (300.00 -> 500.00)');
        $this->assertSame(97, $this->stockOf($productId),
            'PINNED: the stock credit was NOT reversed, which is the other half of the mismatch');

        /* THE INVARIANT, BROKEN, and this is the assertion a fix must satisfy either way:
           a refusal leaves 3 + 2 = 5, and a compensating debit leaves 5 + 0 = 5. */
        $this->assertSame(
            7,
            (int) $line['qty'] + ($this->stockOf($productId) - 95),
            'P4-F084, MEASURED: 5 units are recorded sold on the order while 2 are credited back '
            . 'to inventory as returned — 7 units accounted for where 5 were sold. Either '
            . 'legitimate fix (refuse the cancel, or debit the stock with it) brings this back to '
            . '5, and THAT is the assertion to keep when this case is inverted.'
        );

        $this->dropRefundSchema();
    }

    // -----------------------------------------------------------------
    // Fixture.
    // -----------------------------------------------------------------

    /**
     * A method's EXECUTABLE source, with comments removed.
     *
     * Plain source matching is not good enough for a structural assertion in
     * this codebase, in both directions: an explanatory comment that quotes the
     * defect it replaced will satisfy a "must contain" check, and -- the case
     * that actually bit here -- a comment that quotes the OLD read-modify-write
     * will fail a "must not contain" check even though no code does it any more.
     * Stripping comments makes these assertions mean what they say: that the
     * CODE does or does not do the thing.
     */
    private function executableSourceOf(string $class, string $method): string
    {
        $m = new \ReflectionMethod($class, $method);

        $source = implode('', array_slice(
            file($m->getFileName()),
            $m->getStartLine() - 1,
            $m->getEndLine() - $m->getStartLine() + 1
        ));

        $code = '';

        foreach (token_get_all('<?php ' . $source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }

                $code .= $token[1];

                continue;
            }

            $code .= $token;
        }

        return $code;
    }

    /**
     * GAP-140 / P4-F086: store 1 -- this suite's only tenant, the one `asSuperAdmin()` points
     * `current_store` at -- restocks from refund requests. The two cases that expect a CREDIT need
     * it; the ones that expect a refusal must not have it, or they would stop telling the state
     * machine's 422 from the policy's 403. The gate's own legs belong to
     * `RefundPolicyEnforcementTest`.
     */
    private function allowsRestock(): void
    {
        DB::table('order_refund_settings')->insert([
            'name' => 'manage_stock', 'is_active' => 1,
            'user_id' => 1, 'store_id' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function asSuperAdmin(): void
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'operator',
            'email' => 'operator@example.test',
            'password' => bcrypt('x'),
            // 'super admin' is UserPolicy::PLATFORM_ADMIN, which is the limb
            // canManageRefunds() uses so this suite does not depend on a seeded
            // permission row. getCurrentStore() also reads current_store.
            'type' => 'super admin',
            'current_store' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs(User::findOrFail($id));
    }

    private function createRefundSchema(): void
    {
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        $this->dropRefundSchema();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('type')->nullable();
            $table->unsignedBigInteger('current_store')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        /*
         * GAP-140 / P4-F086. `RefundStock()` reads the store's `manage_stock` refund setting, so
         * this hand-built schema needs the table the real application has -- mirroring
         * database/migrations/2024_02_07_090422 minus the foreign key, as the tables around it do.
         *
         * MEASURED: without it the read raised `no such table: order_refund_settings`. The gate
         * now fails CLOSED on that rather than throwing, which turned the error into a 403 -- a
         * refusal for the wrong reason, which is worse, because the two cases that expect a CREDIT
         * would have looked like policy refusals. `allowsRestock()` supplies the row; the cases
         * that expect the state machine's 422 deliberately do not call it.
         */
        Schema::create('order_refund_settings', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->integer('is_active')->default(0);
            $table->unsignedBigInteger('store_id')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('product_order_id')->nullable();
            $table->longText('product_json')->nullable();
            $table->float('product_price')->default(0);
            $table->float('delivery_price')->default(0);
            $table->float('tax_price')->default(0);
            $table->float('coupon_price')->default(0);
            $table->float('final_price')->default(0);
            $table->string('payment_type')->nullable();
            $table->string('payment_status')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->timestamps();
        });

        Schema::create('order_refunds', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('refund_status');
            $table->longText('refund_reason')->nullable();
            $table->longText('product_refund_id')->nullable();
            $table->float('refund_amount')->default(0);
            $table->unsignedBigInteger('store_id')->nullable();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('product_stock')->default(0);
            $table->string('stock_order_status')->nullable();
            $table->boolean('variant_product')->default(0);
            $table->unsignedBigInteger('store_id')->nullable();
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->integer('stock')->default(0);
            $table->unsignedBigInteger('store_id')->nullable();
            $table->timestamps();
        });

        /*
         * ADDED in the stabilization phase. RefundStock() now writes a durable
         * idempotency marker here, because replaying it used to add stock again
         * every time and `order_refunds` has no column to record a restock. See
         * OrderRefundController::STOCK_RESTORED_NOTE_TYPE and
         * tests/Feature/Commerce/RefundStockIdempotencyTest.php.
         */
        /*
         * P4-F127 -- THE FINANCIAL TABLES ARE PART OF THIS HANDLER'S CONTRACT NOW.
         *
         * `RefundAmonut()` reverses the merchant's entitlement on the 'Refunded' transition, inside
         * its own transaction, and DELIBERATELY lets a ledger failure roll the refund back: if the
         * reversal cannot be recorded, a refund must not be recorded as completed either, or the
         * merchant keeps the credit while the system claims the money went back -- the exact defect
         * F127 fixes, made silent.
         *
         * So a schema without these tables is not a lighter fixture, it is a DIFFERENT contract:
         * four cases here answered HTTP 500 because `store_order_financials` did not exist.
         *
         * THESE THREE COME FROM THE REAL MIGRATIONS, NOT FROM A BLUEPRINT WRITTEN HERE, and the
         * first draft of this fixture got that wrong. Hand-writing them passed locally and broke
         * `GateFCoverageLedgerTest`, which forbids a test creating a GATE F money table.
         *
         * MEASURED, so the reason is not overstated: the hand-written blueprint did reproduce all
         * 10 `store_wallets` and 19 `store_order_financials` columns and both unique constraints.
         * What it did NOT carry was the four named secondary indexes
         * (`idx_store_wallet_store_id`, `idx_order_financial_store`, `..._wallet`,
         * `..._payment_status`) and production's index NAMES -- Laravel would have auto-named the
         * uniques `store_wallets_store_id_unique` rather than `uq_store_wallet_store_id`. On SQLite
         * none of that changes a result today.
         *
         * The real argument is the one the ratchet makes: a money schema typed by hand in a test
         * can drift from production and nothing would notice, because the fixture would keep
         * agreeing with itself. The migrations are derived from `GateFProductionSchema`, which is
         * a verbatim copy of the structure read from a restored production dump, and
         * `GateFMigrationParityTest` holds the two together.
         *
         * Safe to run here: each `up()` creates the table when absent, which it is -- the teardown
         * drops all three -- and only calls `GateFSchemaGuard::assertCompatible()` when it is not.
         */
        foreach ([
            '2026_11_02_000100_create_store_wallets_table.php',
            '2026_11_02_000400_create_store_order_financials_table.php',
            '2026_11_02_000200_create_store_wallet_transactions_table.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }

        Schema::create('order_notes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('notes')->nullable();
            $table->string('note_type')->nullable();
            $table->string('status')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->timestamps();
        });
    }

    private function dropRefundSchema(): void
    {
        foreach (['store_wallet_transactions', 'store_order_financials', 'store_wallets', 'order_notes', 'product_variants', 'products', 'order_refund_settings', 'order_refunds', 'orders', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function makeOrder(array $attributes = [])
    {
        return DB::table('orders')->insertGetId(array_merge([
            'product_order_id' => 'ORD-1',
            'product_json' => json_encode([]),
            'product_price' => 0.0, 'delivery_price' => 0.0, 'tax_price' => 0.0,
            'coupon_price' => 0.0, 'final_price' => 0.0,
            'payment_type' => 'cod', 'payment_status' => 'Paid',
            'store_id' => 1, 'created_at' => now(), 'updated_at' => now(),
        ], $attributes));
    }

    private function makeRefund(string $status, array $attributes = [])
    {
        return DB::table('order_refunds')->insertGetId(array_merge([
            'order_id' => null,
            'refund_status' => $status,
            'refund_reason' => 'Other',
            'product_refund_id' => json_encode([]),
            'refund_amount' => 0.0,
            'store_id' => 1, 'created_at' => now(), 'updated_at' => now(),
        ], $attributes));
    }

    private function makeProduct(array $attributes = [])
    {
        return DB::table('products')->insertGetId(array_merge([
            'name' => 'fixture', 'product_stock' => 0, 'stock_order_status' => null,
            'variant_product' => 0, 'store_id' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ], $attributes));
    }

    /* Read back from the TABLE, never the model: these models use the Cachable
     * trait and a cached read would not prove what was persisted. */

    private function statusOf($refundId): string
    {
        return (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status');
    }

    private function refundRow($refundId)
    {
        return DB::table('order_refunds')->where('id', $refundId)->first();
    }

    private function orderRow($orderId)
    {
        return DB::table('orders')->where('id', $orderId)->first();
    }

    private function stockOf($productId): int
    {
        return (int) DB::table('products')->where('id', $productId)->value('product_stock');
    }

    protected function tearDown(): void
    {
        $this->dropRefundSchema();

        parent::tearDown();
    }
}
