<?php

namespace Tests\Feature\Marketing;

use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderRefundController;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\User;
use App\Policies\OrderPolicy;
use App\Support\Referrals\ReferralRewards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `MKT-006` — «عكس المكافآت عند الإلغاء والاسترداد». THE REFUND HALF, ON THE ROUTES THE PRODUCT USES.
 * =================================================================================================
 *
 * THE DEFECT, found by an independent review and confirmed here end to end.
 * `OrderObserver::reverseReferralRewardIfSettled()` required `wasChanged('delivered_status')`, and
 * its own docblock claimed *"`STATE_RETURN` is the refund route"*. That is true only of the shared
 * status-word writer (`Order::order_status_change()`'s `return` arm, `delivered_status = 3`), which
 * is the one the mechanism tests drive. **Neither route the product actually refunds through
 * touches that column:**
 *
 *   `OrderController::order_return_request()` — the MERCHANT'S RETURN APPROVAL. It restocks the
 *   lines through `restoreReturnedStock()` and writes `return_price = final_price` and
 *   `return_status`, inside one transaction, and never assigns `delivered_status`.
 *   `FulfilmentStateMachine::TERMINAL`'s own docblock says so: *"`return_status` still moves 1 -> 2
 *   (approved) or 1 -> 3 (rejected) through `OrderController::order_return_request()`, which does
 *   not come through here"*.
 *
 *   `OrderRefundController` — the REFUND REQUEST CHAIN reached from the storefront's
 *   `AccountProfileController::order_refund_request`. The review called this half *probable, not
 *   exhaustively verified*; it is now **certain**: `delivered_status` occurs **zero** times in that
 *   controller, measured with comments stripped by the tokenizer.
 *   {@see test_the_premise_the_refund_controller_writes_no_delivered_status} asserts it, in both
 *   directions, so the claim cannot decay into prose.
 *
 * So a shopper who returned goods and was refunded kept their referrer's commission, in every
 * route a merchant or a shopper can actually reach.
 *
 * -------------------------------------------------------------------------------------------------
 * THE HOOKS, AND WHY `return_status` RATHER THAN `return_price`
 * -------------------------------------------------------------------------------------------------
 *
 * `return_price` looks like the obvious key and is the wrong one. `Order::performProductReturn()`'s
 * own docblock records that *"`OrderController::order_return_request` writes `return_price =
 * final_price` on approve AND on reject — without reducing `final_price`"*, which this file
 * measures rather than quoting. So keying on that column would reverse a commission for a return
 * the merchant REFUSED, while the shopper keeps the goods and the merchant keeps the money.
 * `return_status = 2` is "Return" (approved) and `3` is "Return cancelled" (rejected) —
 * `Order::getDeliveredStatusStringAttribute()`'s own branch chain — so the approval is the hook and
 * the rejection is not.
 *
 * The refund chain is hooked on `OrderRefund.refund_status` becoming
 * `OrderRefundController::STATE_REFUNDED`, which is the terminal paid-out state in that
 * controller's own `LEGAL_TRANSITIONS`. It is an `$order_refund->update([...])` — a MODEL write, so
 * it fires the Eloquent event an observer sees; a builder update would not, and
 * {@see test_the_premise_the_refund_controller_writes_the_status_through_the_model} asserts which
 * one it is.
 *
 * NO FILE OF THE REFUND LANE IS TOUCHED. The fix is an observer on a first-party model plus one
 * guard in `OrderObserver`; `OrderRefundController` and `RefundIntegrityService` are read here and
 * changed nowhere, because a separate lane holds them.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS **NOT** DECIDED HERE, AND IS AN OWNER QUESTION
 * -------------------------------------------------------------------------------------------------
 *
 * A PARTIAL refund now reverses the commission IN FULL, because the log row records one commission
 * per order and `MKT-006` says *reverse rewards on cancellation and refund* with no proportion in
 * it. A pro-rata rule would be a monetary policy the recovered plan does not give, which `J37`
 * forbids inventing. It is lodged as `J381` with the measurement rather than decided.
 */
final class ReferralReversalReachesTheRefundRoutesTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const STORE = 7731;

    /** `OrderController::order_return_request()`'s own vocabulary. */
    private const RETURN_APPROVED = 2;

    private const RETURN_REJECTED = 3;

    private int $nextOrderId = 7700;

    /*
     * =============================================================================================
     * THE PREMISES — the claims about the two routes, asserted rather than quoted
     * =============================================================================================
     */

    /**
     * THE MERCHANT'S RETURN APPROVAL REALLY DOES NOT WRITE `delivered_status`.
     *
     * The whole finding rests on this. Asserted over the method's own source with comments
     * stripped, because this file's prose names the column repeatedly and a text search cannot
     * tell prose from code — CLAUDE.md records eight instances of exactly that.
     */
    public function test_the_premise_the_return_approval_writes_no_delivered_status(): void
    {
        $method = $this->methodSource(OrderController::class, 'order_return_request');

        $this->assertNotSame('', $method, 'PREMISE FAILED: the handler source could not be read.');

        $this->assertStringContainsString(
            'return_status',
            $method,
            'PREMISE FAILED: `order_return_request()` no longer writes `return_status`, so this '
            . 'file is pinning a route that has moved. Re-measure which column it writes before '
            . 're-pointing the observer.'
        );

        $this->assertStringNotContainsString(
            'delivered_status',
            $method,
            'the merchant return approval now mentions `delivered_status`. If it ASSIGNS it, the '
            . 'old observer hook reaches this route after all and this file should be re-measured; '
            . 'if it only reads it, say which and narrow this assertion. Either way somebody has '
            . 'to look, because the referral reversal is wired on the assumption that it does not.'
        );
    }

    /** AND NEITHER DOES THE REFUND CONTROLLER — the half the review could not finish. */
    public function test_the_premise_the_refund_controller_writes_no_delivered_status(): void
    {
        $source = $this->sourceWithoutComments(
            base_path('app/Http/Controllers/OrderRefundController.php')
        );

        $this->assertNotSame('', $source, 'PREMISE FAILED: the controller source could not be read.');

        $this->assertStringContainsString(
            'refund_status',
            $source,
            'PREMISE FAILED: the refund controller no longer writes `refund_status`, so the hook '
            . 'this file pins is on a column the chain has left.'
        );

        $this->assertSame(
            0,
            substr_count($source, 'delivered_status'),
            'The refund approval chain now mentions `delivered_status`. The review called this '
            . 'half "probable, not exhaustively verified" and the measurement made it certain: '
            . 'zero occurrences, so a refund paid out through `RefundAmonut()` could never have '
            . 'fired a reversal hooked on that column. If the chain has grown one, re-measure '
            . 'which hook the reversal needs.'
        );
    }

    /**
     * AND THE REFUND STATUS IS WRITTEN THROUGH THE MODEL, so an observer can see it.
     *
     * A builder update (`OrderRefund::where(...)->update()`) fires NO Eloquent event, so the hook
     * would be silently dead. The distinction is invisible at a glance and decides whether the
     * control exists.
     *
     * -------------------------------------------------------------------------------------------
     * THE FIRST FORM OF THIS PREMISE WAS SATISFIABLE BY THE WRONG WRITE, AND AN INDEPENDENT REVIEW
     * CAUGHT IT
     * -------------------------------------------------------------------------------------------
     *
     * It was `assertMatchesRegularExpression('/\$order_refund->update\(\s*\[/', $source)` over the
     * WHOLE controller — and `OrderRefundController` has **two** such writes: the `Refunded`
     * settlement inside `RefundAmonut()`, which is the one the hook needs, and
     * `CancelRefundStatus()`'s `$order_refund->update(['refund_status' => self::STATE_CANCEL])`.
     * So converting the `Refunded` write alone to a builder update would have left this premise
     * GREEN while the referral reversal went silently dead on the refund route. That is CLAUDE.md's
     * *"a whole-file search cannot say WHICH occurrence it found"* on a money path.
     *
     * TWO ASSERTIONS NOW, AND THE SECOND IS THE ONE THAT CANNOT BE FOOLED.
     *
     * 1. **THE WRITE IS IN THE METHOD THAT SETTLES**, cut out by the shared brace-matching scanner
     *    rather than searched for in the file. If that write moves to another method the premise
     *    fails and somebody re-reads which method the hook needs.
     * 2. **AND NO BUILDER WRITE ANYWHERE TOUCHES `order_refunds.refund_status`** — the ABSENCE
     *    half, which is the shape that actually protects the hook, because a model write staying
     *    put is no use if a second, builder write is added beside it. The detector is the one
     *    `ReferralCheckoutPaymentPredicateTest` already validated for `orders.payment_status`:
     *    statement-based (split on `;`, so a multi-line payload cannot hide), table-keyed, and
     *    driven against shapes it must catch and shapes it must not
     *    ({@see test_the_premise_the_builder_update_detector_can_actually_fail}) — because an
     *    absence census over a population of zero is otherwise satisfied by a detector that sees
     *    nothing at all, and that census's own first version was.
     */
    public function test_the_premise_the_refund_controller_writes_the_status_through_the_model(): void
    {
        $settlement = $this->methodSource(OrderRefundController::class, 'RefundAmonut');

        $this->assertNotSame('', $settlement, 'PREMISE FAILED: the settlement source could not be read.');

        $this->assertMatchesRegularExpression(
            '/\$order_refund->update\(\s*\[/',
            $settlement,
            'PREMISE FAILED: `RefundAmonut()` — the method that settles a refund — no longer '
            . 'writes `refund_status` with a MODEL update, so `OrderRefundObserver` cannot see the '
            . 'transition. A builder update fires no Eloquent event and the referral reversal '
            . 'would be silently dead on this route. (Searching the whole FILE for this shape is '
            . "not enough: `CancelRefundStatus()` has one too, so the file-wide form of this "
            . 'assertion stayed green with the settlement converted to a builder.)'
        );

        $offenders = $this->builderWritesToTheRefundStatus(
            $this->sourceWithoutComments(base_path('app/Http/Controllers/OrderRefundController.php'))
        );

        $this->assertSame([], $offenders, sprintf(
            "A builder update writes `order_refunds.refund_status`:\n  %s\n\n"
            . 'A builder update fires NO Eloquent event, so `OrderRefundObserver` would never see '
            . 'that transition: the refund would settle and no referral commission would ever be '
            . 'reversed for it, silently. Either route the write through a model save, or reverse '
            . 'explicitly beside it.',
            implode("\n  ", $offenders)
        ));
    }

    /**
     * THE ABSENCE DETECTOR CAN FAIL, DRIVEN BOTH WAYS.
     *
     * Without this the assertion above is an absence measured by an instrument nothing has tested,
     * which is how the `orders.payment_status` census this is modelled on passed while seeing none
     * of the shape it hunted: its first version asked whether ONE LINE held both `->update(` and
     * the column, and a builder update is written with the receiver on one line and the payload
     * keys on the next.
     */
    public function test_the_premise_the_builder_update_detector_can_actually_fail(): void
    {
        $mustCatch = [
            'raw builder, one line' => "DB::table('order_refunds')->where('id', 1)->update(['refund_status' => 'Refunded']);",
            'raw builder, payload on later lines' => "DB::table('order_refunds')
    ->where('id', \$id)
    ->update([
        'refund_status' => 'Refunded',
    ]);",
            'Eloquent mass update' => "OrderRefund::where('order_id', \$o)->update(['refund_status' => 'Refunded']);",
            'Eloquent query builder' => "OrderRefund::query()->whereKey(\$id)->update(['refund_status' => \$new]);",
        ];

        foreach ($mustCatch as $what => $source) {
            $this->assertNotSame(
                [],
                $this->builderWritesToTheRefundStatus($source),
                sprintf('the detector does not see a builder update written as "%s"', $what)
            );
        }

        $mustNotCatch = [
            'model property assignment' => "\$order_refund->refund_status = 'Refunded';\n\$order_refund->save();",
            'model instance update' => "\$order_refund->update(['refund_status' => \$targetStatus]);",
            'another table entirely' => "DB::table('orders')->where('id', 1)->update(['payment_status' => 'Paid']);",
            'a read, not a write' => "\$s = DB::table('order_refunds')->where('id', 1)->value('refund_status');",
        ];

        foreach ($mustNotCatch as $what => $source) {
            $this->assertSame(
                [],
                $this->builderWritesToTheRefundStatus($source),
                sprintf('the detector reports "%s", which is not a builder write to the column', $what)
            );
        }
    }

    /**
     * Statements that write `order_refunds.refund_status` through a BUILDER rather than a model.
     *
     * The same shape as `ReferralCheckoutPaymentPredicateTest::builderWritesToTheOrderPaymentStatus()`
     * with the table and column changed. Two copies of a scanner is a drift hazard — but the
     * alternative here is a shared trait over two different tables for two different hooks, and the
     * detector's own both-ways case lives beside each copy, so each is validated where it is used.
     *
     * @return list<string>
     */
    private function builderWritesToTheRefundStatus(string $source): array
    {
        $found = [];

        foreach (explode(';', $source) as $statement) {
            if (! str_contains($statement, 'refund_status')) {
                continue;
            }

            // A write verb, not a read.
            if (! preg_match('/->(update|updateOrInsert|upsert|increment|decrement)\s*\(/', $statement)) {
                continue;
            }

            // The table, named through a builder. A model INSTANCE names neither.
            $namesTheBuilder = preg_match('/DB::table\s*\(\s*[\'"]order_refunds[\'"]/', $statement) === 1
                || preg_match('/\bOrderRefund::(where|query|whereKey|whereIn)\b/', $statement) === 1;

            if (! $namesTheBuilder) {
                continue;
            }

            $found[] = trim(preg_replace('/\s+/', ' ', $statement));
        }

        return $found;
    }

    /** THE MERCHANT APPROVAL DOES WRITE `return_price` ON A REJECTION TOO, which is why it is not the key. */
    public function test_the_premise_a_rejected_return_still_writes_the_return_price(): void
    {
        [, , $row] = $this->aRewardedOrder();

        $this->callReturnRequest($row->id, self::RETURN_REJECTED);

        $this->assertGreaterThan(
            0.0,
            (float) DB::table('orders')->where('id', $row->id)->value('return_price'),
            'PREMISE FAILED: a REJECTED return no longer writes `return_price`, so keying the '
            . 'reversal on that column would no longer reverse a refused return -- and the '
            . 'argument for keying on `return_status` instead would need re-measuring.'
        );
    }

    /*
     * =============================================================================================
     * THE MERCHANT'S RETURN APPROVAL
     * =============================================================================================
     */

    /** AN APPROVED RETURN REVERSES THE COMMISSION. The route, not the mechanism. */
    public function test_approving_a_return_reverses_the_commission(): void
    {
        [$referrer, , $row] = $this->aRewardedOrder();

        $this->callReturnRequest($row->id, self::RETURN_APPROVED);

        $this->assertSame(
            0.0,
            $this->balanceOf($referrer),
            'the merchant approved a return, restocked the goods and refunded the order, and the '
            . "referrer kept their commission. `MKT-006` is «عكس المكافآت عند الإلغاء والاسترداد» "
            . 'and this is the route the merchant actually uses: it writes `return_status`, never '
            . '`delivered_status`, so the observer hook never saw it.'
        );

        $reversal = AuditLog::query()
            ->where('action', ReferralRewards::REVERSED)
            ->where('subject_id', $row->id)
            ->first();

        $this->assertNotNull($reversal, 'and the reversal left no record');

        $this->assertSame(
            'returned',
            (string) (((array) $reversal->new_values)['reason'] ?? ''),
            'the trail does not say what settled the order, so a reader cannot tell this reversal '
            . 'from a cancellation'
        );
    }

    /**
     * A REJECTED RETURN REVERSES NOTHING, which is the control that stops the fix being "reverse on
     * any save of this column".
     *
     * The shopper keeps the goods and the merchant keeps the money, so the referral stands.
     */
    public function test_rejecting_a_return_leaves_the_commission_alone(): void
    {
        [$referrer, , $row] = $this->aRewardedOrder();

        $this->callReturnRequest($row->id, self::RETURN_REJECTED);

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            'a REFUSED return took the commission back. The merchant declined the return, so the '
            . 'goods and the money both stayed where they were -- and `return_price` is written on '
            . 'the rejection arm as well, which is exactly why that column cannot be the key.'
        );

        $this->assertFalse(
            AuditLog::query()->where('action', ReferralRewards::REVERSED)->exists()
        );
    }

    /** APPROVING TWICE REVERSES ONCE. The merchant can replay the approval; the trail is the record. */
    public function test_approving_a_return_twice_reverses_once(): void
    {
        [$referrer, , $row] = $this->aRewardedOrder();

        $this->callReturnRequest($row->id, self::RETURN_APPROVED);
        $this->callReturnRequest($row->id, self::RETURN_APPROVED);

        $this->assertSame(0.0, $this->balanceOf($referrer));

        $this->assertSame(
            1,
            AuditLog::query()->where('action', ReferralRewards::REVERSED)->count(),
            'the commission was taken back twice, which on a referrer who had earned more than '
            . 'this one commission would be a second debit of real money'
        );
    }

    /*
     * =============================================================================================
     * THE REFUND REQUEST CHAIN
     * =============================================================================================
     */

    /**
     * A REFUND PAID OUT REVERSES THE COMMISSION.
     *
     * Driven on the MODEL write the controller performs (`$order_refund->update([...])` on the
     * `Refunded` transition) rather than through 700 lines of restoration plan, stock gates and
     * inspection verdicts — and the two premise cases above assert that the controller really
     * writes that column, through a model, and writes `delivered_status` nowhere. No file of the
     * refund lane is touched by the fix.
     */
    public function test_paying_out_a_refund_reverses_the_commission(): void
    {
        [$referrer, , $row] = $this->aRewardedOrder();

        $refund = $this->refundRequestFor($row);
        $refund->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $this->assertSame(
            0.0,
            $this->balanceOf($referrer),
            'the shopper was refunded and the referrer kept the commission. `delivered_status` '
            . 'occurs ZERO times in `OrderRefundController`, so a reversal hooked on that column '
            . 'could never fire for a refund.'
        );

        $reversal = AuditLog::query()
            ->where('action', ReferralRewards::REVERSED)
            ->where('subject_id', $row->id)
            ->first();

        $this->assertNotNull($reversal);

        $this->assertSame(
            'refunded',
            (string) (((array) $reversal->new_values)['reason'] ?? '')
        );
    }

    /**
     * A REFUND THAT IS ONLY ACCEPTED, OR CANCELLED, REVERSES NOTHING.
     *
     * `Accept` means the merchant agreed to refund and has not paid; `Cancel` means they refused.
     * Both are in `LEGAL_TRANSITIONS` and neither moves money, so neither may move a commission.
     */
    public function test_a_refund_that_is_not_paid_out_leaves_the_commission_alone(): void
    {
        /*
         * EACH LEG GETS ITS OWN PAIR OF CODES, and that is not tidiness: with the same code in
         * every iteration `referrerFor()`'s `orderBy('id')` resolves the FIRST customer holding it,
         * so every later leg credited the first leg's referrer and measured a balance that had
         * always been zero. It read as a reversal the fix had not made yet -- one red leg against
         * correct behaviour, caught because the control legs disagreed with each other.
         */
        foreach ([
            OrderRefundController::STATE_ACCEPT,
            OrderRefundController::STATE_CANCEL,
            OrderRefundController::STATE_PROCESSING,
        ] as $leg => $state) {
            [$referrer, , $row] = $this->aRewardedOrder(111110 + $leg, 222220 + $leg);

            $refund = $this->refundRequestFor($row);
            $refund->update(['refund_status' => $state]);

            $this->assertSame(
                25.0,
                $this->balanceOf($referrer),
                sprintf(
                    'a refund request at "%s" reversed the commission. No money has been paid out '
                    . 'in that state, so nothing may be taken back.',
                    $state
                )
            );
        }

        $this->assertFalse(
            AuditLog::query()->where('action', ReferralRewards::REVERSED)->exists()
        );
    }

    /** A REFUND OF ANOTHER TENANT'S ORDER CANNOT REACH THIS STORE'S REFERRER. */
    public function test_a_refund_row_naming_another_tenants_order_reverses_nothing_here(): void
    {
        [$referrer, , $row] = $this->aRewardedOrder();

        /*
         * A refund row in another store that NAMES this store's order. `OrderRefund` is in
         * `scoped_models`, but `StoreScope::resolveTenant()` reads the default guard -- the
         * operator is signed in on `web` here -- so the store is stated rather than left to it, and
         * the reversal re-reads the order's own store from the `orders` row.
         */
        $foreign = OrderRefund::withoutGlobalScopes()->forceCreate([
            'order_id' => $row->id,
            'refund_status' => OrderRefundController::STATE_ACCEPT,
            'refund_reason' => 'Other',
            'store_id' => self::STORE + 1,
        ]);

        $foreign->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            "a refund row filed under another tenant's store reversed this store's commission. The "
            . 'refund hook must compare the refund row\'s store with the order\'s own, because '
            . '`order_id` is a bare integer and `OrderRefund` resolves no tenant on this path.'
        );
    }

    /**
     * A REFUND ROW WITH NO STORE STILL REVERSES, taking the store from the order row alone.
     *
     * `order_refunds.store_id` is `nullable()` and the one writer in `app/` always sets it, so a
     * null means a row written before that line existed. The observer passes no claim for such a
     * row and the reversal falls back to the order's own store — the original guarantee. Pinned
     * because the alternative (refuse) would leave an old order's commission on a balance for
     * ever, and because a branch nothing can pin is a branch nobody can trust.
     */
    public function test_a_refund_row_with_no_store_still_reverses_from_the_orders_own_store(): void
    {
        [$referrer, , $row] = $this->aRewardedOrder();

        $storeless = OrderRefund::withoutGlobalScopes()->forceCreate([
            'order_id' => $row->id,
            'refund_status' => OrderRefundController::STATE_ACCEPT,
            'refund_reason' => 'Other',
            'store_id' => null,
        ]);

        $this->assertNull(
            DB::table('order_refunds')->where('id', $storeless->id)->value('store_id'),
            'PREMISE FAILED: the column is not nullable after all, so this degradation path cannot '
            . 'exist and the branch that handles it is dead code.'
        );

        $storeless->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $this->assertSame(
            0.0,
            $this->balanceOf($referrer),
            'a refund row with no store reversed nothing. Refusing it would leave the commission of '
            . 'every order refunded through a legacy row on a referrer balance for ever, which is a '
            . 'worse answer than a reversal with one fewer cross-check.'
        );
    }

    /*
     * =============================================================================================
     * FIXTURE
     * =============================================================================================
     */

    /**
     * A DELIVERED ORDER WITH A COMMISSION ALREADY EARNED, plus the operator signed in.
     *
     * `$referrerCode` and `$buyerCode` are parameters because a case that builds more than one
     * rewarded order needs a DIFFERENT code each time: `referrerFor()`'s `orderBy('id')` resolves
     * the oldest holder of a code, so a repeated code credits the first pair for ever.
     *
     * @return array{0: Customer, 1: Customer, 2: object}
     */
    private function aRewardedOrder(int $referrerCode = 111111, int $buyerCode = 222222): array
    {
        $this->loginPlatformOperator();

        DB::table('affiliate_settings')->insertOrIgnore([
            'percentage' => 10, 'minimum_threshold_amount' => 0, 'is_enable' => 1,
            'store_id' => self::STORE, 'created_by' => 7,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $referrer = $this->customer($referrerCode, 0);
        $buyer = $this->customer($buyerCode, $referrerCode);
        $row = $this->order(250.0);

        $this->assertSame(
            25.0,
            ReferralRewards::grantFor($row, $buyer),
            'PREMISE FAILED: no commission was granted, so every "it was taken back" assertion '
            . 'below is satisfied by a balance that was always zero.'
        );

        return [$referrer, $buyer, $row];
    }

    private function customer(int $code, int $usedCode): Customer
    {
        return Customer::withoutGlobalScopes()->forceCreate([
            'email' => 'r' . uniqid('', true) . '@example.test',
            'password' => 'x',
            'store_id' => self::STORE,
            'created_by' => 7,
            'affiliate_code' => $code,
            'used_affiliate_code' => $usedCode,
            'commission_amount' => 0,
        ]);
    }

    /**
     * A DELIVERED order, because `order_return_request()`'s own idempotence marker reads
     * `return_status` and `Order::product_return()` gates on `delivered_status == 1`. It carries no
     * `product_json`, so `restoreReturnedStock()` restocks nothing — this file is about the
     * reversal, and the stock half has its own suites.
     */
    private function order(float $finalPrice): object
    {
        $id = ++$this->nextOrderId;

        DB::table('orders')->insert([
            'id' => $id,
            'store_id' => self::STORE,
            'customer_id' => 0,
            'product_order_id' => $id,
            'final_price' => $finalPrice,
            'payment_status' => 'Paid',
            'delivered_status' => 1,
            'return_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('orders')->where('id', $id)->first();
    }

    private function refundRequestFor(object $row): OrderRefund
    {
        return OrderRefund::withoutGlobalScopes()->forceCreate([
            'order_id' => $row->id,
            'refund_status' => OrderRefundController::STATE_PROCESSING,
            'refund_reason' => 'Other',
            'store_id' => self::STORE,
        ]);
    }

    private function callReturnRequest($orderId, int $status)
    {
        $request = Request::create('/order-return-request', 'POST', [
            'id' => $orderId,
            'status' => $status,
        ]);
        $request->setLaravelSession(app('session.store'));

        return (new OrderController())->order_return_request($request);
    }

    private function balanceOf(Customer $customer): float
    {
        return (float) DB::table('customers')->where('id', $customer->id)->value('commission_amount');
    }

    /**
     * `'super admin'` so `OrderPolicy::allow()` passes through its `isPlatformAdmin` limb, which is
     * seed-independent: the `Manage Order` permission row the `isAbleTo` limb needs comes from
     * `Utility::addNewData()` and that seeder is not run here. Copied from
     * `ReturnApprovalStockTest::loginPlatformOperator()`, whose docblock carries the evidence.
     */
    private function loginPlatformOperator(): void
    {
        if (DB::table('users')->where('id', 7)->exists()) {
            return;
        }

        DB::table('users')->insert([
            'id' => 7,
            'name' => 'Operator',
            'email' => 'operator-j37@example.test',
            'type' => OrderPolicy::PLATFORM_ADMIN,
            'password' => bcrypt('not-a-real-password'),
            'current_store' => self::STORE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Auth::login(User::withoutGlobalScopes()->find(7));

        $this->assertSame(
            self::STORE,
            (int) getCurrentStore(),
            'PREMISE FAILED: the fixture must resolve to the store under test, or the handler '
            . 'refuses for a tenancy reason and every assertion here reads a refusal.'
        );
    }

    /** One method's body, comments stripped, so a docblock cannot satisfy or break the assertion. */
    private function methodSource(string $class, string $method): string
    {
        $reflection = new \ReflectionMethod($class, $method);
        $file = (string) $reflection->getFileName();

        $lines = explode("\n", $this->sourceWithoutComments($file));

        return implode("\n", array_slice(
            $lines,
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1
        ));
    }
}
