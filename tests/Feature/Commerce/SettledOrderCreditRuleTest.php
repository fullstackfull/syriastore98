<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\HomeController;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\OrderFinancialService;
use App\Services\SettledOrderRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * J20 / `GAP-257` — MAY A SETTLED ORDER'S `Paid` CREDIT THE MERCHANT, AND HOW MUCH.
 * =================================================================================================
 *
 * OWNER DECISION, 2026-11-29, verbatim: **"Terminal for credit, pay what it is now worth."**
 *
 * Three things follow, and they are three separate behaviours rather than one:
 *
 *   1. **TERMINAL FOR THE CREDIT DIRECTION.** A cancelled or returned order does not credit the
 *      merchant's wallet, whatever the financial row happens to say. `SettledOrderPaymentCreditTest`
 *      drives the four cases through the real panel route and holds the figures; this file holds the
 *      RULE — the predicate, both of its readers, and the fact that the refusal lives where BOTH
 *      callers of `markFinancialAsPaid()` inherit it.
 *
 *   2. **A LATE PAYMENT STAYS RECORDABLE, ROUTED THROUGH THE FINANCE SURFACE RATHER THAN REFUSED AT
 *      THE DOOR.** Nothing refuses: `order_payment_status` still writes `orders.payment_status`,
 *      still answers success, and still leaves the audit line naming the actor and both values. What
 *      is withheld is the WALLET CREDIT, and the deliberate route to it already exists and is a
 *      different door — `StoreFinanceController::addBalance()`, gated on `Add Finance Balance`,
 *      validating an explicit `amount` and REQUIRING a `description`. That is the same argument
 *      `markFinancialAsPaid()`'s existing terminal-row guard records, so this is that rule widened,
 *      not a new one.
 *
 *   3. **PAY WHAT IT IS NOW WORTH.** The credit was the financial row's `customer_total` — the
 *      order's ORIGINAL total, snapshotted at creation and deliberately never moved — while
 *      `orders.final_price` is what the order is worth now. Measured on `GAP-257`: a 90.00 line
 *      returned out of a 100.00 order left `final_price` 10.00 and `customer_total` 100.00, and the
 *      credit was 100.00. The figure is now `orders.final_price`.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THE PREDICATE IS ONE COPY WITH THREE READERS
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The ruling says to widen the audit predicate to `delivered_status = 3 OR return_price > 0` in
 * **BOTH** copies, because *"editing one copy of a two-copy rule is this codebase's own recorded
 * defect class."* Two copies edited in step are still two copies. `SettledOrderRule::isSettled()`
 * is the ONE copy; the two audit sites and the credit guard all read it, and
 * `test_both_audit_copies_read_the_shared_predicate` asserts that neither handler has grown a
 * literal list of its own again.
 *
 * `return_price > 0` IS THE HALF THAT MATTERED. `Order::product_return()` does NOT move
 * `delivered_status` — it stays 1 — so a LINE-level return was outside both doors' traces while
 * being exactly the shape that credited the wrong figure. The order-level `3` comes from a
 * different door, `Order::order_status_change()`'s `return` arm, which leaves `final_price` alone.
 * Two different things are called a return, and the predicate now covers both.
 *
 * @see \App\Services\SettledOrderRule
 * @see \App\Services\OrderFinancialService::markFinancialAsPaid()
 * @see \Tests\Feature\Commerce\SettledOrderPaymentCreditTest
 */
class SettledOrderCreditRuleTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['store_wallets', 'store_order_financials', 'store_wallet_transactions'] as $table) {
            $this->assertTrue(Schema::hasTable($table),
                $table . ' is absent, so every assertion in this file would be vacuous.');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | THE RULE — one copy, and its whole truth table
    |--------------------------------------------------------------------------
    */

    public function test_the_predicate_covers_cancelled_returned_and_a_line_level_return(): void
    {
        $this->assertTrue(SettledOrderRule::isSettled(HomeController::ORDER_STATUS_CANCEL, 0),
            'cancelled (2) is settled for the credit direction');
        $this->assertTrue(SettledOrderRule::isSettled(HomeController::ORDER_STATUS_RETURN, 0),
            'returned at the ORDER level (3) is settled');
        $this->assertTrue(SettledOrderRule::isSettled(HomeController::ORDER_STATUS_DELIVERED, 90.00),
            'AND THE HALF THE RULING ADDED: a LINE-level return leaves delivered_status at 1 and '
            . 'writes return_price, and that is exactly the shape that credited the wrong figure');
        $this->assertTrue(SettledOrderRule::isSettled(0, 0.01),
            'any positive return_price is a return, however small');
    }

    public function test_the_predicate_does_not_catch_a_live_order(): void
    {
        $this->assertFalse(SettledOrderRule::isSettled(HomeController::ORDER_STATUS_PENDING, 0),
            'THE CONTROL: without this the rule could be satisfied by a predicate that is simply '
            . 'always true, and every "no credit" assertion in the sibling file would pass for a '
            . 'wallet that never moves at all');
        $this->assertFalse(SettledOrderRule::isSettled(HomeController::ORDER_STATUS_DELIVERED, 0),
            'a DELIVERED order with nothing returned is the ordinary case and must still credit');
        $this->assertFalse(SettledOrderRule::isSettled(HomeController::ORDER_STATUS_SHIPPED, null),
            'a NULL return_price is not a return');
        $this->assertFalse(SettledOrderRule::isSettled(null, null),
            'and an order that says nothing about either is not settled -- a missing row must not '
            . 'silently withhold a legitimate credit');
    }

    public function test_the_predicate_reads_neither_column_as_a_string_claim(): void
    {
        $this->assertTrue(SettledOrderRule::isSettled('3', '0'),
            'both columns arrive from a raw DB read, where an engine may hand back strings');
        $this->assertTrue(SettledOrderRule::isSettled('1', '90.00'));
        $this->assertFalse(SettledOrderRule::isSettled('', ''),
            'an EMPTY delivered_status is not status 0 and not a settled one either: `(int) ""` is '
            . '0, so a naive cast would answer about a status the row does not carry');
        $this->assertFalse(SettledOrderRule::isSettled(1, 'not a number'),
            'an unreadable return_price is not a positive one');
        $this->assertFalse(SettledOrderRule::isSettled(1, -5.00),
            'and a NEGATIVE return_price is not a return -- GAP-261 records that such rows exist');
    }

    public function test_the_premise_that_makes_the_integer_cast_safe_is_asserted(): void
    {
        $this->assertNotContains(
            HomeController::ORDER_STATUS_PENDING,
            SettledOrderRule::SETTLED_DELIVERED_STATUSES,
            'THE PREMISE THAT HOLDS THE WHOLE PREDICATE UP. `isSettled()` casts '
            . '`delivered_status` with `(int)`, and `(int) null` and `(int) \'\'` are both 0 -- so '
            . 'an order whose status cannot be read is read as PENDING. That is harmless only '
            . 'while 0 is not a settled status. Add ORDER_STATUS_PENDING to this list and every '
            . 'unreadable order becomes settled at a stroke, withholding credits silently and '
            . 'logging a settled-order warning on each one. This is the only thing that would say '
            . 'so: an `is_numeric()` guard stood in the method and no test could distinguish it, '
            . 'because an integer column cannot hold a non-numeric string whose prefix is 2 or 3.'
        );
        $this->assertSame(
            [HomeController::ORDER_STATUS_CANCEL, HomeController::ORDER_STATUS_RETURN],
            SettledOrderRule::SETTLED_DELIVERED_STATUSES,
            'and the list is exactly cancelled and returned -- the two the ruling names'
        );
    }

    public function test_both_audit_copies_read_the_shared_predicate(): void
    {
        $doors = [
            'app/Http/Controllers/OrderController.php',
            'app/Http/Controllers/Api/DashboardController.php',
        ];

        foreach ($doors as $door) {
            $source = $this->sourceWithoutComments(base_path($door));

            $this->assertStringContainsString(
                'SettledOrderRule::isSettled(',
                $source,
                $door . ' no longer reads the shared settled-order predicate. The ruling widened it '
                . 'in BOTH copies precisely because editing one copy of a two-copy rule is this '
                . 'codebase\'s own recorded defect class -- so there is now ONE copy and this '
                . 'asserts both doors still read it.'
            );

            $this->assertStringNotContainsString(
                "in_array((int) \$order->delivered_status, [2, 3], true)",
                $source,
                $door . ' has grown its own literal list of settled statuses again. That list was '
                . 'the two-copy rule, and it does not cover a LINE-level return (delivered_status '
                . 'stays 1, return_price moves), which is the shape that credits the wrong figure.'
            );
        }

        /* AND THE CREDIT GUARD IS THE THIRD READER, in the service both callers go through. */
        $service = $this->sourceWithoutComments(base_path('app/Services/OrderFinancialService.php'));

        $this->assertStringContainsString(
            'SettledOrderRule::isSettled(',
            $service,
            'the credit refusal no longer reads the shared predicate, so the audit trace and the '
            . 'money rule can now disagree about what "settled" means'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | THE FIGURE — "pay what it is now worth"
    |--------------------------------------------------------------------------
    */

    public function test_the_credit_is_the_orders_current_worth_and_not_the_original_snapshot(): void
    {
        [$merchant, $store, $order] = $this->merchantWithOrder();

        /* The order is marked down to 60.00 WITHOUT becoming settled, so this case measures the
           FIGURE and nothing else. The financial row still holds the original 100.00. */
        $this->setFinalPrice($order, 60.00);

        $this->assertEquals(100.00, $this->customerTotal($order),
            'PREMISE: the financial row keeps the ORIGINAL total -- the deliberate historical '
            . 'snapshot. If it moved too, this case would be comparing two equal numbers.');

        $this->postPaidThroughThePanel($merchant, $order);

        $this->assertEquals(60.00, $this->walletBalance($store),
            'J20: "pay what it is now worth". The credit is orders.final_price, not the financial '
            . 'row\'s customer_total.');
        $this->assertEquals(60.00, $this->creditedAmount($order),
            'and the ledger entry records the figure that actually entered the wallet');
        $this->assertEquals(60.00, $this->paidAmount($order),
            'and so does the financial row\'s paid_amount, which is what '
            . 'OrderEntitlementReversal::amountToReverse() falls back to when no transaction row '
            . 'exists -- so the reversal can never take back more than was credited');
        $this->assertEquals(100.00, $this->customerTotal($order),
            'while customer_total is STILL the original: this decision changes what is paid, not '
            . 'the historical record of what was ordered');
    }

    public function test_a_negative_current_worth_credits_nothing_rather_than_debiting(): void
    {
        [$merchant, $store, $order] = $this->merchantWithOrder();

        /*
         * DEFENSIVE, AND SAID SO RATHER THAN DRESSED UP AS REACHABLE. `GAP-261` records that a
         * coupon exceeding the returned total can drive `orders.final_price` NEGATIVE -- but every
         * route that does so also writes `return_price`, which makes the order settled and refuses
         * the credit before the figure is read at all. What this case protects is the arithmetic:
         * a negative figure written into a transaction whose `direction` is `credit` would DEBIT
         * the wallet while the ledger said money came in.
         */
        $this->setFinalPrice($order, -50.00);

        $this->postPaidThroughThePanel($merchant, $order);

        $this->assertEquals(0.00, $this->walletBalance($store),
            'a negative current worth must floor at zero, never reverse the direction of a credit');
        $this->assertGreaterThanOrEqual(0.0, $this->creditedAmount($order) ?? 0.0,
            'and no `credit` row may carry a negative amount');
    }

    public function test_a_financial_row_cannot_outlive_its_order_so_the_unreadable_branch_is_defensive(): void
    {
        [, , $order] = $this->merchantWithOrder();

        $this->assertSame(1, (int) DB::table('store_order_financials')->where('order_id', $order->id)->count(),
            'premise: the order has a financial row');

        DB::table('orders')->where('id', $order->id)->delete();

        $this->assertSame(
            0,
            (int) DB::table('store_order_financials')->where('order_id', $order->id)->count(),
            'MEASURED, AND IT REFUTED THIS CASE\'S FIRST PREMISE. The first draft of this test '
            . 'asserted that a financial row outlives its deleted order, which would have made the '
            . 'guard\'s unreadable-order branch an ordinary workflow. It does not: '
            . '`fk_order_financial_order` is `cascadeOnDelete()`, so deleting an order takes its '
            . 'financial row with it and `markFinancialAsPaid()` finds nothing at all. The branch '
            . 'is therefore DEFENSIVE, which is the honest description, and the case below drives '
            . 'the only shape that reaches it.'
        );
    }

    public function test_an_order_the_guard_cannot_read_credits_the_snapshot_rather_than_refusing(): void
    {
        [, $store, $order] = $this->merchantWithOrder();

        $financialId = (int) DB::table('store_order_financials')
            ->where('order_id', $order->id)->value('id');

        /*
         * THE ONLY SHAPE THAT REACHES THE BRANCH, and it is a DISAGREEMENT rather than a workflow:
         * the order and its financial row naming different stores. The guard's read is scoped to
         * the FINANCIAL ROW's store -- as this repository's rule for a raw statement requires,
         * since no global scope can see one -- so a disagreement makes the order unreadable while
         * the row itself still resolves. Nothing in the product writes this; `createForOrder()`
         * takes the store from the order.
         *
         * THE ORDER IS MOVED, NOT THE FINANCIAL ROW, and that was measured rather than chosen:
         * `store_order_financials.store_id` carries `fk_order_financial_store`, so repointing the
         * row at a store that does not exist is refused by the engine -- *"FOREIGN KEY constraint
         * failed"* -- and repointing it at a REAL second store would also move the wallet the row
         * names, which is a different fixture. Moving the order keeps the financial row, its store
         * and its wallet consistent, so what this case changes is exactly one thing.
         */
        $elsewhere = $this->makeStore($this->makeMerchant());

        $moved = Order::withoutGlobalScopes()->findOrFail($order->id);
        $moved->store_id = $elsewhere->id;
        $moved->save();

        $warnings = [];
        Log::listen(function ($message) use (&$warnings) {
            if ($message->level === 'warning') {
                $warnings[] = $message->message;
            }
        });

        app(OrderFinancialService::class)->markFinancialAsPaid($financialId);

        $this->assertEquals(100.00, $this->walletBalance($store),
            'FAIL-OPEN, AND CHOSEN RATHER THAN INHERITED: this guard WITHHOLDS a merchant\'s '
            . 'money, so refusing on the strength of a row it cannot read would deny a legitimate '
            . 'credit on missing data. With no order to read, the credit is the historical '
            . 'snapshot -- exactly the pre-J20 behaviour.');
        $this->assertSame(1, $this->creditCount($order));
        $this->assertContains(
            'Crediting a financial record whose order row could not be read; the historical total was used.',
            $warnings,
            'and it is not silent: a credit taken off the snapshot because the order was '
            . 'unreadable must be reconstructible'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | WHERE THE REFUSAL LIVES — both callers, not just the door
    |--------------------------------------------------------------------------
    */

    public function test_the_refusal_is_inside_the_wallet_moving_method_so_both_callers_inherit_it(): void
    {
        [, $store, $order] = $this->merchantWithOrder();

        $this->setDeliveredStatus($order, HomeController::ORDER_STATUS_CANCEL);

        $financialId = (int) DB::table('store_order_financials')
            ->where('order_id', $order->id)->value('id');

        $this->assertSame('unpaid', $this->financialStatus($order),
            'PREMISE: the financial row is NOT terminal, so the existing P4-F124 guard has nothing '
            . 'to see and this case is measuring the new rule rather than the old one');

        $warnings = [];
        Log::listen(function ($message) use (&$warnings) {
            if ($message->level === 'warning') {
                $warnings[] = $message->message;
            }
        });

        /*
         * CALLED DIRECTLY, which is the point. `markFinancialAsPaid()` has TWO callers --
         * `syncFromOrder()` (the panel and app doors) and `StoreFinanceController` (the finance
         * surface's payment-status select) -- and GAP-257's own record is that putting this control
         * in a caller left it "one caller deep" while the other caller was the finance surface.
         * Driving the method itself is the only way to assert that both inherit the refusal.
         */
        app(OrderFinancialService::class)->markFinancialAsPaid($financialId);

        $this->assertEquals(0.00, $this->walletBalance($store),
            'a cancelled order credits nothing THROUGH THE METHOD ITSELF, so the finance surface '
            . 'inherits the refusal rather than needing a second copy of it');
        $this->assertSame(0, $this->creditCount($order));
        $this->assertSame('unpaid', $this->financialStatus($order),
            'and the row is left alone rather than being written `paid` for a credit that never '
            . 'happened -- a row reading paid with no money in the wallet would make the later '
            . 'unpaid path DEBIT a credit that was never made');

        $this->assertContains(
            'Refused to credit a settled order; its goods were cancelled or returned.',
            $warnings,
            'and a refused credit is reconstructible: silence would leave a merchant\'s missing '
            . 'credit with no trace of why'
        );
    }

    public function test_the_door_still_records_the_late_payment_and_does_not_refuse(): void
    {
        [$merchant, $store, $order] = $this->merchantWithOrder();

        $this->setDeliveredStatus($order, HomeController::ORDER_STATUS_RETURN);

        $response = $this->postPaidThroughThePanel($merchant, $order);

        $response->assertOk();
        $this->assertSame('success', json_decode($response->getContent(), true)['status'] ?? null,
            'THE OPPOSITE ERROR, WHICH IS ALREADY ON RECORD: refusing at the door is the '
            . 'regression the settled-order echo fix exists to close, because a genuine late '
            . 'payment on a settled order has to stay recordable.');

        $this->assertSame('Paid', (string) DB::table('orders')->where('id', $order->id)->value('payment_status'),
            'the payment IS recorded on the order -- what is withheld is the merchant\'s '
            . 'entitlement, not the record of the money');
        $this->assertEquals(0.00, $this->walletBalance($store),
            'and the wallet is not credited: the deliberate route to that is '
            . 'StoreFinanceController::addBalance(), which needs an explicit amount and a reason');
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture — the shapes SettledOrderPaymentCreditTest uses, for the same reasons
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store, 2: Order} */
    private function merchantWithOrder(array $orderOverrides = []): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, ['default_language' => 'en']);
        $merchant->current_store = $store->id;
        $merchant->save();
        $this->grantPermission(User::find($merchant->id), 'Manage Order');

        $order = $this->makeOrder($store, array_merge([
            'delivered_status' => HomeController::ORDER_STATUS_PENDING,
            'payment_status' => 'Unpaid',
            // `J57` -- NOT `cod`. An unevidenced cash-on-delivery settlement no longer credits the
            // wallet (`CodSettlementRule`, read inside `markFinancialAsPaid()`), and this file's
            // subject is the SETTLED-ORDER rule, not COD. Leaving the fixture on `cod` would make
            // every "no credit" case here pass for the wrong reason -- the two readings could not
            // disagree -- which is the ninth way a test passes for the wrong reason.
            'payment_type' => 'stripe',
            'final_price' => 100.00,
            'product_price' => 100.00,
            'product_json' => '[]',
            'return_status' => 0,
            'return_price' => 0,
        ], $orderOverrides));

        return [User::find($merchant->id), $store, $order];
    }

    private function walletBalance(Store $store): float
    {
        return (float) DB::table('store_wallets')->where('store_id', $store->id)->value('available_balance');
    }

    private function financialStatus(Order $order): ?string
    {
        $value = DB::table('store_order_financials')->where('order_id', $order->id)->value('payment_status');

        return $value === null ? null : (string) $value;
    }

    private function customerTotal(Order $order): float
    {
        return (float) DB::table('store_order_financials')->where('order_id', $order->id)->value('customer_total');
    }

    private function paidAmount(Order $order): float
    {
        return (float) DB::table('store_order_financials')->where('order_id', $order->id)->value('paid_amount');
    }

    private function creditedAmount(Order $order): ?float
    {
        $value = DB::table('store_wallet_transactions')
            ->where('reference_type', 'order')->where('reference_id', $order->id)
            ->where('type', 'order_paid')->where('direction', 'credit')
            ->orderByDesc('id')->value('amount');

        return $value === null ? null : (float) $value;
    }

    private function creditCount(Order $order): int
    {
        return (int) DB::table('store_wallet_transactions')
            ->where('reference_type', 'order')->where('reference_id', $order->id)
            ->where('type', 'order_paid')->where('direction', 'credit')
            ->count();
    }

    /** Move a column without touching `payment_status`, so the observer stays asleep. */
    private function setDeliveredStatus(Order $order, int $status): void
    {
        $fresh = Order::withoutGlobalScopes()->findOrFail($order->id);
        $fresh->delivered_status = $status;
        $fresh->save();
    }

    /** Through the model, so the `Cachable` read path is flushed. */
    private function setFinalPrice(Order $order, float $price): void
    {
        $fresh = Order::withoutGlobalScopes()->findOrFail($order->id);
        $fresh->final_price = $price;
        $fresh->save();
    }

    private function postPaidThroughThePanel(User $merchant, Order $order)
    {
        return $this->actingAs($merchant)->post(route('order.payment.status'), [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ]);
    }
}
