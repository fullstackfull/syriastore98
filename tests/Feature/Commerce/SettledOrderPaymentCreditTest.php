<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\HomeController;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\OrderEntitlementReversal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * GAP-257 — A `Paid` ON A SETTLED (CANCELLED OR RETURNED) ORDER CREDITS THE STORE WALLET.
 * =================================================================================================
 *
 * WHAT THE REGISTER ROW CLAIMED, AND HOW IT WAS OBTAINED. `GAP-257` was raised by the independent
 * review of the settled-order payment fix and "traced through the code rather than inferred" — so
 * its three residual cases had never been EXECUTED. This file executes them and reads the wallet.
 *
 * THE CHAIN. `payment_status` -> `$order->save()` -> `OrderObserver::updated()` (which returns
 * early unless `wasChanged('payment_status')`) -> `OrderFinancialService::syncFromOrder()`, whose
 * P4-F124 guard returns early ONLY when the financial row is already `cancelled` or `refunded`.
 *
 * THE CASES, AND WHICH THE GUARD ACTUALLY COVERS — every row below is asserted in this file, in
 * BOTH directions, because "the guard misses it" and "the guard catches it" are different tests:
 *
 *   A  cancelled (2), reversal ran, financial row `cancelled`   -> CAUGHT, no credit
 *   B  refunded,      reversal ran, financial row `refunded`    -> CAUGHT, no credit
 *   C  RETURNED (3),  no reversal exists for a return at all    -> WAS MISSED; now CAUGHT (J20)
 *   D  cancelled (2), financial row left non-terminal           -> WAS MISSED; now CAUGHT (J20)
 *                     (a reversal that threw; or a cancellation predating P4-F124, whose
 *                      unconditional update wrote the row back to `unpaid` AFTER the debit — the
 *                      ledger then holds TWO `order_paid` credits and one debit for one order)
 *
 * THE MONEY HALF WAS PINNED HERE AS IT WAS, with figures, so the owner's decision would show up as
 * a failing test rather than as silence — and the file's own instruction was *"invert the
 * `test_*_is_not_covered_*` cases when the owner takes it; do not relax them."*
 *
 * **THE OWNER TOOK IT ON 2026-11-29, verbatim: "Terminal for credit, pay what it is now worth."**
 * Cases C, D and C' are INVERTED accordingly — same fixtures, same door, same sequences, so the
 * before and after are directly comparable — and C''s audit-line residual is inverted with them,
 * because the predicate was widened to the platform's own `delivered_status = 3 OR return_price > 0`
 * in ONE shared copy that both doors read. The RULE itself, its truth table, the figure on a
 * non-settled order and the fact that the refusal lives where BOTH callers of
 * `markFinancialAsPaid()` inherit it are driven by `SettledOrderCreditRuleTest`; this file keeps the
 * four end-to-end cases, which are the ones the register's own measurement was made of.
 *
 * WHAT THIS FILE DOES CLOSE is the register's own stated mitigation. The row says "An audit line
 * already ships (`Log::warning('Payment status changed on a settled order')` ...), so a double
 * credit is reconstructible in the meantime." MEASURED: that line exists at exactly one site,
 * `Api/DashboardController.php:1044`, and the web twin named in its own comment —
 * `OrderController::order_payment_status`, behind the same `Manage Order` ability — had no audit
 * line of any kind. So on the panel door the mitigation did not exist, and a credit on a settled
 * order left no trace naming the actor. Adding the trace moves no money and refuses nothing.
 *
 * EVERY ASSERTION READS THE RAW ROW. `Order` and `StoreWallet` are `Cachable`, the suite runs under
 * `CACHE_STORE=array`, and a model read can outlive the write that should have invalidated it.
 *
 * @see \App\Services\OrderFinancialService::syncFromOrder()
 * @see \App\Services\OrderEntitlementReversal::reverse()
 * @see \App\Http\Controllers\OrderController::order_payment_status()
 */
class SettledOrderPaymentCreditTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * ASSERTED, NOT BRANCHED ON, and deliberately NOT the `markTestSkipped` shape the older
         * ledger tests in this directory use. GATE F closed on 2026-11-02, so an absent money
         * table is no longer a condition that can be true -- `GateFCoverageLedgerTest` rules that
         * a branch on it is dead code reading as coverage skipped, and a conditional skip would
         * additionally break the suite's declared outcome set.
         */
        foreach ([
            'store_wallets' => '2026_11_02_000100_create_store_wallets_table.php',
            'store_order_financials' => '2026_11_02_000400_create_store_order_financials_table.php',
            'store_wallet_transactions' => '2026_11_02_000200_create_store_wallet_transactions_table.php',
        ] as $table => $migration) {
            $this->assertTrue(Schema::hasTable($table),
                $table . ' is absent, so every assertion in this file would be vacuous. It is '
                . 'created by database/migrations/' . $migration . '.');
        }
    }

    /**
     * A merchant holding `Manage Order`, their store with a provisioned wallet, and one order.
     *
     * The order is `stripe`/`Unpaid` by default, which is the state every case here starts from:
     * the financial row is written at `unpaid` and the wallet is untouched, so any later movement
     * is attributable to the request under test and nothing else.
     *
     * **IT WAS `cod` UNTIL `J57` (2026-12-02) AND THE CHANGE IS A STRENGTHENING, NOT A RETREAT.**
     * An unevidenced cash-on-delivery settlement no longer credits the wallet at all
     * (`CodSettlementRule`, read inside `markFinancialAsPaid()` where both its callers inherit it).
     * This file's subject is the SETTLED-ORDER rule, so on a `cod` fixture every "no credit" case
     * would have passed whether or not that rule worked -- the two readings could not disagree,
     * which is the ninth way a test passes for the wrong reason. A gateway order is the input where
     * they do, and the premise case below reads the credit LANDING, which is what makes the
     * refusals attributable.
     *
     * @return array{0: User, 1: Store, 2: Order}
     */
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

    private function creditCount(Order $order): int
    {
        return (int) DB::table('store_wallet_transactions')
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->where('type', 'order_paid')
            ->where('direction', 'credit')
            ->count();
    }

    /** Move `delivered_status` without touching `payment_status`, so the observer stays asleep. */
    private function setDeliveredStatus(Order $order, int $status): void
    {
        $fresh = Order::withoutGlobalScopes()->findOrFail($order->id);
        $fresh->delivered_status = $status;
        $fresh->save();
    }

    /** The panel door, driven as the owning merchant. */
    private function postPaidThroughThePanel(User $merchant, Order $order)
    {
        return $this->actingAs($merchant)->post(route('order.payment.status'), [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | PREMISES — without these every assertion below is vacuous
    |--------------------------------------------------------------------------
    */

    /** PREMISE: an unpaid cod order credits nothing, so a later credit is attributable. */
    public function test_premise_an_unpaid_order_credits_nothing(): void
    {
        [, $store, $order] = $this->merchantWithOrder();

        $this->assertSame('unpaid', $this->financialStatus($order),
            'the fixture did not write a financial row at unpaid, so nothing below is measuring '
            . 'the paid direction of syncFromOrder()');
        $this->assertEquals(0.00, $this->walletBalance($store),
            'the fixture already credited the wallet, so a later credit cannot be attributed');
    }

    /** PREMISE: the panel door really does move the wallet, so a refusal is distinguishable. */
    public function test_premise_the_panel_door_credits_a_live_order(): void
    {
        [$merchant, $store, $order] = $this->merchantWithOrder();

        $this->postPaidThroughThePanel($merchant, $order);

        $this->assertEquals(100.00, $this->walletBalance($store),
            'THE CONTROL: a Paid on a PENDING order must credit the merchant. Without this, every '
            . '"nothing moved" assertion below would also pass for a door that is simply broken.');
        $this->assertSame('paid', $this->financialStatus($order));
        $this->assertSame(1, $this->creditCount($order));
    }

    /*
    |--------------------------------------------------------------------------
    | THE TWO CASES THE P4-F124 GUARD DOES COVER
    |--------------------------------------------------------------------------
    */

    /** CASE A: a cancellation whose reversal ran leaves the row terminal, and the guard holds. */
    public function test_case_a_a_paid_on_a_reversed_cancellation_credits_nothing(): void
    {
        [$merchant, $store, $order] = $this->merchantWithOrder();

        app(OrderEntitlementReversal::class)
            ->reverse($order, OrderEntitlementReversal::REASON_CANCELLED, 'test');
        $this->setDeliveredStatus($order, HomeController::ORDER_STATUS_CANCEL);

        $this->assertSame('cancelled', $this->financialStatus($order),
            'the premise of this case is a TERMINAL financial row');

        $this->postPaidThroughThePanel($merchant, $order);

        $this->assertEquals(0.00, $this->walletBalance($store),
            'P4-F124 guard breached: a late Paid credited a cancelled order');
        $this->assertSame(0, $this->creditCount($order));
        $this->assertSame('cancelled', $this->financialStatus($order),
            'the cancellation record was erased by a settlement edit');
    }

    /** CASE B: the same, for a refund. */
    public function test_case_b_a_paid_on_a_reversed_refund_credits_nothing(): void
    {
        [$merchant, $store, $order] = $this->merchantWithOrder();

        app(OrderEntitlementReversal::class)
            ->reverse($order, OrderEntitlementReversal::REASON_REFUNDED, 'test');
        $this->setDeliveredStatus($order, HomeController::ORDER_STATUS_RETURN);

        $this->assertSame('refunded', $this->financialStatus($order));

        $this->postPaidThroughThePanel($merchant, $order);

        $this->assertEquals(0.00, $this->walletBalance($store),
            'P4-F124 guard breached: a late Paid credited a refunded order');
        $this->assertSame(0, $this->creditCount($order));
    }

    /*
    |--------------------------------------------------------------------------
    | THE TWO CASES IT DOES NOT — PINNED AS MEASURED, PENDING THE OWNER'S CALL
    |--------------------------------------------------------------------------
    */

    /**
     * CASE C — A RETURNED ORDER. The register calls this the most likely of the three, and it is
     * the one that needs no hand-made state at all: NOTHING calls `OrderEntitlementReversal` for a
     * return. The financial row is moved to `refunded` only by `OrderRefundController`, so a
     * returned-but-not-yet-refunded order's row sits at `unpaid` and the guard has nothing to see.
     *
     * MEASURED: wallet 0.00 -> 100.00 on an order whose goods came back.
     */
    public function test_case_c_a_paid_on_a_returned_order_now_credits_nothing(): void
    {
        [$merchant, $store, $order] = $this->merchantWithOrder();

        $this->setDeliveredStatus($order, HomeController::ORDER_STATUS_RETURN);

        $this->assertSame('unpaid', $this->financialStatus($order),
            'THE PREMISE OF THE CASE IS UNCHANGED AND IS WHAT MAKES THE INVERSION MEAN ANYTHING: '
            . 'the financial row is still NOT terminal, so the old P4-F124 guard still has '
            . 'nothing to see. What refuses now is the ORDER\'s own settled state.');

        $this->postPaidThroughThePanel($merchant, $order);

        $this->assertEquals(0.00, $this->walletBalance($store),
            'INVERTED on the owner\'s J20 ruling of 2026-11-29 -- "Terminal for credit, pay what '
            . 'it is now worth." This case measured 100.00 into the wallet of an order whose '
            . 'goods came back. Same fixture, same door, same figures: now 0.00.');
        $this->assertSame(0, $this->creditCount($order));
    }

    /**
     * CASE D — A CANCELLATION WHOSE FINANCIAL ROW IS NOT TERMINAL, which is the genuine DOUBLE
     * credit and the one P4-F124's own docblock names.
     *
     * The state is reached two ways in production and the measurement is the same for both: a
     * `reverseOrLog()` whose reversal threw (logged `critical`, status move rolled back), and a
     * cancellation predating P4-F124, whose unconditional `update(['payment_status' => ...])` wrote
     * the row back to `unpaid` AFTER the wallet had already been debited. It is built here the
     * second way, through the ledger's own writers, so the sequence is real rather than asserted:
     * credit, reverse, then the pre-P4-F124 overwrite.
     *
     * THE FIRST DRAFT OF THIS CASE READ 0.00 AND THAT WAS THE TEST'S FAULT, not a refutation.
     * `OrderObserver::updated()` returns early unless `wasChanged('payment_status')`, so posting
     * `Paid` to an order whose column ALREADY said `Paid` never reached `syncFromOrder()` at all —
     * a "nothing moved" reading from a request that did nothing. The sequence below moves the
     * column for real: Paid (credit 1) -> cancel + reverse (debit) -> row forced non-terminal ->
     * Unpaid (a no-op on an already-unpaid row) -> Paid (credit 2). This is exactly the trap
     * CLAUDE.md names as a test passing for the wrong reason, met in the wrong direction.
     *
     * MEASURED: the ledger ends holding TWO `order_paid` credits and ONE `order_cancelled` debit
     * for ONE order, and the wallet keeps 100.00 of a cancelled order's value.
     */
    public function test_case_d_a_paid_on_a_cancellation_with_a_non_terminal_row_no_longer_credits_twice(): void
    {
        [$merchant, $store, $order] = $this->merchantWithOrder(['payment_status' => 'Paid']);

        $this->assertEquals(100.00, $this->walletBalance($store),
            'the fixture did not take the first credit, so there is no second one to measure');
        $this->assertSame(1, $this->creditCount($order));

        app(OrderEntitlementReversal::class)
            ->reverse($order, OrderEntitlementReversal::REASON_CANCELLED, 'test');
        $this->setDeliveredStatus($order, HomeController::ORDER_STATUS_CANCEL);

        $this->assertEquals(0.00, $this->walletBalance($store),
            'the reversal did not debit, so the double credit below would not be a double credit');

        /*
         * THE PRE-P4-F124 STATE, written exactly as the removed code wrote it: the financial row
         * back to a non-terminal value while the debit stands. This is the state P4-F124 stopped
         * CREATING and did not repair, so it is what a live install can still hold.
         */
        DB::table('store_order_financials')
            ->where('order_id', $order->id)
            ->update(['payment_status' => 'unpaid']);

        /*
         * AND THE ORDER'S OWN COLUMN HAS TO MOVE, or the observer never wakes. A merchant
         * correcting a mistaken Paid is the ordinary way this happens.
         */
        $this->actingAs($merchant)->post(route('order.payment.status'), [
            'order_id' => $order->id,
            'payment_status' => 'Unpaid',
        ]);

        $this->assertEquals(0.00, $this->walletBalance($store),
            'the Unpaid leg moved money, so the credit measured below would not be attributable');
        $this->assertSame(1, $this->creditCount($order));

        $this->postPaidThroughThePanel($merchant, $order);

        $this->assertEquals(0.00, $this->walletBalance($store),
            'INVERTED on J20. This case measured the wallet KEEPING 100.00 of a cancelled '
            . 'order\'s value after a second credit. Same sequence, same fixture: now 0.00.');
        $this->assertSame(1, $this->creditCount($order),
            'and the ledger holds ONE order_paid credit against its one order_cancelled debit, '
            . 'where it used to hold TWO against one -- the literal "credit the merchant a second '
            . 'time" P4-F124\'s own docblock names. The FIRST credit is not retracted: it really '
            . 'happened, and the debit beside it is what reverses it.');
    }

    /**
     * CASE C', THE FIGURE: a `Paid` after a REAL return credits the PRE-RETURN total.
     * =============================================================================================
     *
     * Case C above shows the credit happening. This shows WHAT IS CREDITED, and it is a second,
     * independent arithmetic fact rather than a restatement — it was reasoned from the code when
     * `GAP-257` was widened, and reasoning is not a figure, so it is driven here.
     *
     * `createForOrder()` snapshots `customer_total` from `orders.final_price` at creation, and
     * keeps it deliberately: "السجل التاريخي يبقى بقيمته الأصلية". `Order::product_return()` then
     * writes `orders.final_price` DOWN by what came back. Nothing reconciles the two, so a later
     * `Paid` credits the ORIGINAL figure.
     *
     * MEASURED: goods 90.00 returned out of a 100.00 order — `orders.final_price` 100.00 -> 10.00,
     * `orders.return_price` 90.00 — and the `Paid` that follows credits the wallet **100.00** while
     * the order says **10.00** is owed. The merchant is credited 90.00 for goods they have back.
     *
     * THIS IS THE SAME OWNER DECISION, not a new one, and it is named on `J20` so it is not
     * discovered separately: whichever way the credit-on-a-settled-order rule goes, the figure
     * question (original total or current total) has to be answered with it.
     */
    public function test_case_c_prime_a_line_level_return_credits_nothing_and_is_now_traced(): void
    {
        [$merchant, $store, $order] = $this->merchantWithOrder();

        /* A product and a line `product_return()` can actually read and match. */
        $product = Product::forceCreate([
            'name' => 'sop-' . uniqid(), 'slug' => 'sop-' . uniqid(),
            'track_stock' => 0, 'stock_order_status' => 'not_allow',
            'price' => 90.00, 'product_stock' => 0, 'variant_product' => 0,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        $fresh = Order::withoutGlobalScopes()->findOrFail($order->id);
        $fresh->product_json = json_encode([[
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
            'final_price' => 90.00, 'return' => 0, 'store_id' => $store->id,
        ]]);
        $fresh->delivered_status = HomeController::ORDER_STATUS_DELIVERED;
        $fresh->save();

        $result = Order::product_return([
            'order_id' => $order->id, 'product_id' => $product->id, 'variant_id' => 0,
        ]);

        $this->assertSame('success', $result['status'] ?? null,
            'premise: the return was accepted, without which nothing below is about a return: '
            . ($result['message'] ?? ''));

        $raw = DB::table('orders')->where('id', $order->id)->first();

        $this->assertEquals(10.00, (float) $raw->final_price,
            'premise: the return really did write the order total down. If it did not, the '
            . 'comparison below is between two equal numbers and proves nothing.');
        $this->assertEquals(90.00, (float) $raw->return_price);

        $snapshot = (float) DB::table('store_order_financials')
            ->where('order_id', $order->id)->value('customer_total');

        $this->assertEquals(100.00, $snapshot,
            'premise: the financial row still holds the ORIGINAL total, which is the deliberate '
            . 'historical snapshot and the source of the figure credited');

        /*
         * AND THE READING THAT CORRECTED THIS CASE'S OWN PREMISE, WHICH IS A RESIDUAL OF THE FIX
         * IN THIS FILE. The first draft asserted `delivered_status` would be 3 here. It is 1.
         * `Order::product_return()` restocks a line and rewrites the money and does NOT move the
         * order's fulfilment state; `delivered_status = 3` comes from a DIFFERENT door,
         * `Order::order_status_change()`'s `return` arm (`Order.php:803-808`), which sets 3 and
         * `return_status = 1` and leaves `final_price` alone. Two different things are called a
         * return.
         *
         * SO THE AUDIT LINE DOES NOT FIRE FOR THIS SHAPE, and that is asserted below rather than
         * left to be discovered. Its predicate is `delivered_status` 2 or 3 — identical to the API
         * twin's, deliberately, because two copies of one decision pointing different ways is a
         * worse outcome than one narrow decision. A line-level return is therefore outside BOTH
         * doors' traces, while being exactly the shape that credits the wrong figure. Widening it
         * (the platform's own wider definition of returned is
         * `delivered_status = 3 OR return_price > 0`, `Api\ApiController:8240`) would mean editing
         * both copies, so it is recorded on `J20` with this figure rather than taken here.
         */
        $this->assertSame(HomeController::ORDER_STATUS_DELIVERED, (int) $raw->delivered_status,
            'PRESERVED, because it is the whole reason the predicate had to be widened rather than '
            . 'left at `delivered_status` 2 or 3: `product_return()` does NOT move the order out '
            . 'of Delivered. If this ever changes, the audit assertion below stops measuring the '
            . 'LINE-level shape and must be re-keyed.');

        $lines = [];
        Log::listen(function ($message) use (&$lines) {
            if ($message->message === 'Payment status changed on a settled order') {
                $lines[] = $message->context;
            }
        });

        $this->postPaidThroughThePanel($merchant, $order);

        $this->assertEquals(0.00, $this->walletBalance($store),
            'INVERTED on J20, AND THE RULING ANSWERED BOTH HALVES OF THIS CASE AT ONCE. It '
            . 'measured the merchant credited the PRE-RETURN 100.00 while the order said 10.00 '
            . 'was owed. "Terminal for credit" answers the DIRECTION: a returned order credits '
            . 'nothing, so 0.00. "Pay what it is now worth" answers the FIGURE, and it is what '
            . 'makes the remaining 10.00 creditable through the finance surface rather than '
            . 'through this door -- the figure half is driven on a NON-settled order by '
            . '`SettledOrderCreditRuleTest::test_the_credit_is_the_orders_current_worth_*`, '
            . 'because here the direction refuses before any figure is read.');

        $this->assertCount(1, $lines,
            'INVERTED: the audit predicate was widened to `delivered_status = 3 OR return_price '
            . '> 0` -- the platform\'s own wider definition of returned -- in ONE shared copy '
            . '(`SettledOrderRule::isSettled()`) that both doors read, so a LINE-level return is '
            . 'now inside the trace. It was outside both while being exactly the shape that '
            . 'credited the wrong figure.');
        $this->assertSame($order->id, $lines[0]['order_id'] ?? null);
        $this->assertEquals(90.00, (float) ($lines[0]['return_price'] ?? 0),
            'and the line names the return_price that brought it into scope, so an operator can '
            . 'tell a LINE-level return from an order-level one');
    }

    /*
    |--------------------------------------------------------------------------
    | THE MITIGATION — the register relies on it, and on the panel door it did not exist
    |--------------------------------------------------------------------------
    */

    /**
     * THE FIX THIS FILE CARRIES. A credit on a settled order must leave a trace naming the actor,
     * on EVERY door that can take it. The admin API has had one since the echo fix; the panel door
     * that the API's own comment names as the older and wider one had none.
     */
    public function test_the_panel_door_records_an_audit_line_for_a_settled_order(): void
    {
        /*
         * ONE LISTENER, REGISTERED ONCE, AND THAT IS NOT TIDYING. Registering it inside the loop
         * attached a SECOND listener on the second pass while the first still held a reference to
         * the same `$lines` slot, so one warning was counted twice and the case failed against a
         * correct fix. Measured on this file.
         */
        $lines = [];
        Log::listen(function ($message) use (&$lines) {
            if ($message->level === 'warning'
                && $message->message === 'Payment status changed on a settled order') {
                $lines[] = $message->context;
            }
        });

        foreach ([HomeController::ORDER_STATUS_CANCEL, HomeController::ORDER_STATUS_RETURN] as $status) {
            [$merchant, , $order] = $this->merchantWithOrder();
            $this->setDeliveredStatus($order, $status);

            $lines = [];

            $this->postPaidThroughThePanel($merchant, $order);

            $this->assertCount(1, $lines,
                'the panel door credited a settled order (delivered_status ' . $status . ') and '
                . 'left no trace of it. GAP-257\'s stated mitigation is that this line exists.');
            $this->assertSame($order->id, $lines[0]['order_id'] ?? null);
            $this->assertSame((int) $merchant->id, $lines[0]['actor_id'] ?? null,
                'an audit line that does not name the actor cannot reconstruct a double credit');
            $this->assertSame($status, $lines[0]['delivered_status'] ?? null);
            $this->assertSame('Unpaid', $lines[0]['old_payment_status'] ?? null);
            $this->assertSame('Paid', $lines[0]['new_payment_status'] ?? null);
        }
    }

    /**
     * AND IT IS NOT A LOG ON EVERY EDIT. A live order's payment status is recorded routinely; a
     * warning on each one would bury the settled-order case it exists to surface. Same predicate
     * as the API twin: a settled `delivered_status` AND an actual change of value.
     */
    public function test_the_panel_door_does_not_log_a_live_or_unchanged_edit(): void
    {
        $lines = [];
        Log::listen(function ($message) use (&$lines) {
            if ($message->message === 'Payment status changed on a settled order') {
                $lines[] = $message->context;
            }
        });

        // A live order.
        [$merchant, , $order] = $this->merchantWithOrder();
        $this->postPaidThroughThePanel($merchant, $order);
        $this->assertCount(0, $lines, 'a routine Paid on a pending order raised a warning');

        // A settled order whose payment status does not actually move.
        [$merchant2, , $settled] = $this->merchantWithOrder(['payment_status' => 'Paid']);
        $this->setDeliveredStatus($settled, HomeController::ORDER_STATUS_CANCEL);
        $this->postPaidThroughThePanel($merchant2, $settled);
        $this->assertCount(0, $lines, 'Paid -> Paid is not a change and must not raise a warning');
    }
}
