<?php

namespace Tests\Feature\Marketing;

use App\Http\Controllers\OrderRefundController;
use App\Models\Customer;
use App\Models\OrderRefund;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Loyalty\LoyaltyProgramme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `MKT-006` — «عكس المكافآت عند الإلغاء والاسترداد». THE POINTS HALF OF THE REFUND CHAIN.
 * =================================================================================================
 *
 * THE DEFECT, AND IT IS THE SAME SHAPE AS THE ONE `ReferralReversalReachesTheRefundRoutesTest`
 * CLOSED IN MONEY, ONE PROGRAMME LATER. `OrderRefundObserver` already reverses the referral
 * commission and re-assesses the verified-purchase badge when a refund settles. It did **not**
 * reverse loyalty points, and the two limbs that do live on `OrderObserver`:
 *
 *   `reverseLoyaltyPointsIfNoLongerFulfilled()` gates on `wasChanged('delivered_status')`.
 *   `reverseLoyaltyPointsIfNoLongerPaid()` runs in the limb that reads `payment_status`.
 *
 * **`OrderRefundController` writes NEITHER COLUMN.** `delivered_status` was already measured at
 * zero occurrences for the referral half; `payment_status` is zero as well, measured the same way,
 * and {@see test_premise_the_refund_chain_moves_neither_fulfilment_nor_payment_state} asserts both
 * over the tokenised source while
 * {@see test_premise_a_settled_refund_really_leaves_both_columns_where_they_were} measures the same
 * fact on the DATABASE after a real settlement, because a source census and a behaviour are
 * different claims and this file rests on both.
 *
 * So a shopper refunded in full kept the points that order earned, for ever, and could spend them
 * on the next order. The merchant paid the money back and paid the reward too.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE LIMB GOES BESIDE THE OTHER TWO AND NOT ON `OrderObserver`
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderRefundObserver::updated()` is already the one place that knows a refund has been PAID OUT
 * (`OrderRefundController::STATE_REFUNDED`, terminal in that controller's own `LEGAL_TRANSITIONS`),
 * and it already holds the two locals the other two reversals read — the order id from the refund
 * row and the row's own store. Reading the same two is the whole point:
 * {@see test_the_three_reversals_cannot_disagree_about_which_order_or_store_a_refund_is} asserts
 * that the method derives them ONCE, so the three cannot drift into reversing against different
 * orders.
 *
 * -------------------------------------------------------------------------------------------------
 * THE CUSTOMER COMES FROM THE ORDER ROW, WHICH IS WHY THERE IS A NEW ENTRY POINT
 * -------------------------------------------------------------------------------------------------
 *
 * `LoyaltyProgramme::reverseForOrder()` takes `(store, customer, order)` because `OrderObserver`
 * holds the model and all three are on it. An `order_refunds` row names its order by a bare
 * integer and knows nothing about the shopper, so the observer would have to look the customer up
 * and pass it — and a caller that CHOOSES whose balance is debited is exactly the defect an
 * independent review found in `ReferralRewards::reverseFor()` and closed by re-reading the store
 * from the stored row. `reverseForOrderId()` therefore takes the id and derives BOTH the store and
 * the customer from the `orders` row; a `$storeId` the caller knows is COMPARED and not trusted.
 * {@see test_the_shopper_whose_points_are_taken_back_cannot_be_chosen_by_the_caller} pins the
 * signature, not just the behaviour.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS **NOT** DECIDED HERE
 * -------------------------------------------------------------------------------------------------
 *
 * A PARTIAL refund takes the points back IN FULL, and that is this file following the rule the
 * refund chain already has rather than inventing a second one: `OrderRefundObserver`'s docblock
 * records that a partial refund reverses the COMMISSION in full because `MKT-006` says *reverse
 * rewards on cancellation and refund* with no proportion anywhere in it, that `J37` forbids
 * inventing a monetary proportion, and that pro-rata is lodged as the owner question `J381`. Points
 * earned on an order are one ledger entry per order for the same reason a commission is, so the
 * same answer applies and {@see test_a_partial_refund_takes_the_points_back_in_full} pins it with
 * the reason beside it. Deciding otherwise here would make the two programmes disagree about what
 * one refund means, which is worse than either answer.
 */
final class LoyaltyReversalReachesTheRefundChainTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const STORE = 8841;

    private int $nextOrderId = 8800;

    private const SCREEN = '/marketing/loyalty';

    private const PERMISSION = 'Manage Loyalty';

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * `APP_DEBUG` OFF, because the debug bar's own badges are measurable text on the page and
         * `CLAUDE.md` records a harness reporting findings that are not in the product because of
         * them. Here it would be `assertDontSee` that paid for it.
         */
        config(['app.debug' => false]);

        $this->requireTable('loyalty_point_transactions');
    }

    /*
     * =============================================================================================
     * Premises
     * =============================================================================================
     */

    public function test_premise_the_programme_can_operate_in_this_suite(): void
    {
        $this->assertTrue(
            LoyaltyProgramme::substrateAvailable(),
            'PREMISE FAILED: the ledger table is absent or the vendored balance column is present, '
            . 'so every "the points were taken back" assertion below is satisfied by a balance '
            . 'that was always zero.'
        );
    }

    /**
     * NEITHER COLUMN THE EXISTING LIMBS WATCH IS WRITTEN BY THE REFUND CHAIN.
     *
     * Measured over the tokenised source, with comments stripped, because this file's own prose
     * names both columns many times and a text search cannot tell prose from code — the trap
     * `CLAUDE.md` records eight instances of.
     */
    public function test_premise_the_refund_chain_moves_neither_fulfilment_nor_payment_state(): void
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
            'the refund chain now mentions `delivered_status`, so '
            . '`OrderObserver::reverseLoyaltyPointsIfNoLongerFulfilled()` may reach a refund after '
            . 'all and this limb could be double-counting. Re-measure before trusting either.'
        );

        $this->assertSame(
            0,
            substr_count($source, 'payment_status'),
            'the refund chain now mentions `payment_status`, so '
            . '`OrderObserver::reverseLoyaltyPointsIfNoLongerPaid()` may reach a refund after all. '
            . 'The loyalty reversal is idempotent on its own ledger row, so a second reversal '
            . 'would take nothing — but the premise this file rests on would have moved.'
        );
    }

    /** AND THE SAME CLAIM MEASURED ON THE DATABASE, after a refund that really settles. */
    public function test_premise_a_settled_refund_really_leaves_both_columns_where_they_were(): void
    {
        [, $order] = $this->anOrderThatEarnedPoints();

        $before = DB::table('orders')->where('id', $order->id)->first();

        $this->refundFor($order)->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $after = DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame(
            (int) $before->delivered_status,
            (int) $after->delivered_status,
            'a settled refund moved `delivered_status`, so the fulfilment limb on `OrderObserver` '
            . 'can see it and this file is pinning a gap that has closed elsewhere.'
        );

        $this->assertSame(
            (string) $before->payment_status,
            (string) $after->payment_status,
            'a settled refund moved `payment_status`, so the payment limb on `OrderObserver` can '
            . 'see it and this file is pinning a gap that has closed elsewhere.'
        );
    }

    /*
     * =============================================================================================
     * The rule
     * =============================================================================================
     */

    public function test_paying_out_a_refund_takes_back_the_points_that_order_earned(): void
    {
        [$shopper, $order] = $this->anOrderThatEarnedPoints();

        $this->refundFor($order)->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $this->assertSame(
            0.0,
            $this->balanceOf($shopper),
            'the shopper was refunded and kept the points. `delivered_status` and `payment_status` '
            . 'are both written ZERO times by the refund chain, so neither limb on `OrderObserver` '
            . 'can reverse for a refund that was actually paid out.'
        );

        $reversal = $this->ledgerRows($shopper, LoyaltyLedger::ADJUST);

        $this->assertCount(1, $reversal, 'the reversal must be recorded as one ledger movement.');

        $this->assertSame(
            (int) $order->id,
            (int) $reversal[0]->order_id,
            'the reversal row must name the order it undid, or no screen can explain the movement.'
        );

        $this->assertStringContainsString(
            'refund',
            strtolower((string) $reversal[0]->reason),
            'the ledger reason must say a refund caused this, because a shopper looking at a '
            . 'balance that dropped is owed the cause and the three reversal reasons on this '
            . 'programme are otherwise indistinguishable.'
        );
    }

    /**
     * A REFUND THAT IS ONLY REQUESTED, AGREED OR REFUSED TAKES NOTHING.
     *
     * `Accept` means the merchant agreed and has not paid; `Cancel` means they refused;
     * `Processing` is the request as raised. None of the three moves money, so none may move
     * points. Each leg gets its OWN order, because the reversal is keyed on the order's ledger row
     * and a shared order would make every leg after the first read an already-reversed balance.
     */
    public function test_a_refund_that_is_not_paid_out_leaves_the_points_alone(): void
    {
        foreach ([
            OrderRefundController::STATE_PROCESSING,
            OrderRefundController::STATE_ACCEPT,
            OrderRefundController::STATE_CANCEL,
        ] as $state) {
            [$shopper, $order] = $this->anOrderThatEarnedPoints();

            $this->refundFor($order)->update(['refund_status' => $state]);

            $this->assertSame(
                250.0,
                $this->balanceOf($shopper),
                sprintf(
                    'a refund request at "%s" took the points back. No money has been paid out in '
                    . 'that state, so nothing may be taken back.',
                    $state
                )
            );

            $this->assertSame(
                [],
                $this->ledgerRows($shopper, LoyaltyLedger::ADJUST),
                sprintf('a refund request at "%s" wrote a reversal row.', $state)
            );
        }
    }

    /**
     * TWO SETTLEMENTS OF THE SAME REFUND TAKE THE POINTS BACK ONCE.
     *
     * THE SHOPPER HOLDS A SECOND, UNREFUNDED ORDER'S POINTS, and that is the whole instrument
     * rather than scene-setting. With one order only, the balance is zero after the first reversal,
     * so a SECOND reversal is stopped by the clamp (`min($earned, $before)` is `0`) and writes
     * nothing -- and a mutation deleting the idempotence guard SURVIVED this case for exactly that
     * reason. Two guards that make each other untestable are not twice as safe. A shopper with
     * another order's points still on the balance leaves the clamp with room, so the idempotence
     * guard is the only thing that can stop the second debit and the case measures it.
     */
    public function test_paying_out_a_refund_twice_takes_the_points_back_once(): void
    {
        [$shopper, $order] = $this->anOrderThatEarnedPoints();

        $second = $this->anotherOrderFor($shopper);

        $this->assertSame(
            500.0,
            $this->balanceOf($shopper),
            'PREMISE FAILED: the shopper must hold a second order\'s points, or the clamp stops '
            . 'the second reversal and this case cannot see the idempotence guard at all.'
        );

        $refund = $this->refundFor($order);
        $refund->update(['refund_status' => OrderRefundController::STATE_ACCEPT]);
        $refund->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);
        $refund->update(['refund_status' => OrderRefundController::STATE_PROCESSING]);
        $refund->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $this->assertCount(
            1,
            $this->ledgerRows($shopper, LoyaltyLedger::ADJUST),
            'a refund re-settled took the points back twice, which drives a shopper negative for a '
            . 'single refund. `reverseForOrder()` finds its own ADJUST row and must do nothing.'
        );

        $this->assertSame(
            250.0,
            $this->balanceOf($shopper),
            'the second order\'s points must survive the first order\'s refund: 500 earned, 250 '
            . 'taken back once.'
        );

        $this->assertNotNull(
            DB::table('orders')->where('id', $second->id)->first(),
            'PREMISE FAILED: the second order is gone, so the balance above is not what it claims.'
        );
    }

    /**
     * A PARTIAL REFUND TAKES THE POINTS BACK IN FULL — the chain's existing rule, applied.
     *
     * The reason is in this file's class docblock: the refund chain already reverses the referral
     * commission in full for a partial refund, `MKT-006` gives no proportion, `J37` forbids
     * inventing one, and pro-rata is lodged as the owner question `J381`. What this case pins is
     * that the points follow the SAME answer, because two programmes disagreeing about what one
     * refund means is a defect no screen could explain.
     */
    public function test_a_partial_refund_takes_the_points_back_in_full(): void
    {
        [$shopper, $order] = $this->anOrderThatEarnedPoints();

        $refund = $this->refundFor($order, ['refund_amount' => 25.0]);
        $refund->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $this->assertSame(
            0.0,
            $this->balanceOf($shopper),
            'a partial refund took back only part of the points. That is a monetary proportion the '
            . 'recovered plan does not give; `J381` is the owner question and full reversal is what '
            . 'the commission on the same refund already does.'
        );
    }

    /** POINTS ALREADY SPENT ARE NOT CLAWED INTO A DEBT, and the shortfall is recorded. */
    public function test_the_reversal_is_clamped_at_what_the_shopper_still_has(): void
    {
        [$shopper, $order] = $this->anOrderThatEarnedPoints();

        LoyaltyLedger::observe(
            storeId: self::STORE,
            customerId: (int) $shopper->id,
            kind: LoyaltyLedger::REDEEM,
            delta: -200.0,
            balanceBefore: 250.0,
            balanceAfter: 50.0,
            source: LoyaltyProgramme::SOURCE,
            orderId: null,
            reason: 'spent before the refund',
        );

        $this->refundFor($order)->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $this->assertSame(
            0.0,
            $this->balanceOf($shopper),
            'the reversal must take what remains and stop there: a negative balance is a debt with '
            . 'no mechanism to collect it.'
        );

        $rows = $this->ledgerRows($shopper, LoyaltyLedger::ADJUST);

        $this->assertCount(1, $rows);

        $this->assertSame(-50.0, round((float) $rows[0]->points_delta, 2));

        $this->assertStringContainsString(
            'short by',
            (string) $rows[0]->reason,
            'the shortfall must be recorded where it can be read, or the merchant cannot tell a '
            . 'full reversal from one that could only take a fifth of the points.'
        );
    }

    /*
     * =============================================================================================
     * Tenancy, and whose balance may be touched
     * =============================================================================================
     */

    /** A REFUND ROW FILED UNDER ANOTHER TENANT CANNOT TAKE THIS STORE'S POINTS. */
    public function test_a_refund_row_naming_another_tenants_order_takes_nothing_here(): void
    {
        [$shopper, $order] = $this->anOrderThatEarnedPoints();

        $foreign = OrderRefund::withoutGlobalScopes()->forceCreate([
            'order_id' => $order->id,
            'refund_status' => OrderRefundController::STATE_ACCEPT,
            'refund_reason' => 'Other',
            'store_id' => self::STORE + 1,
        ]);

        $foreign->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $this->assertSame(
            250.0,
            $this->balanceOf($shopper),
            "a refund row filed under another tenant's store took this store's points. "
            . '`order_refunds.order_id` is a bare integer and `OrderRefund` resolves no tenant on '
            . 'a console or storefront path, so the claim must be compared with the order row.'
        );

        $this->assertSame([], $this->ledgerRows($shopper, LoyaltyLedger::ADJUST));
    }

    /**
     * A REFUND ROW WITH NO STORE STILL REVERSES, from the order's own store.
     *
     * `order_refunds.store_id` is `nullable()` and the one writer in `app/` always sets it, so a
     * null means a row older than that line. Refusing would leave the points on the balance for
     * ever, which is a worse answer than a reversal with one fewer cross-check — the same
     * degradation `OrderRefundObserver`'s docblock records for the commission.
     */
    public function test_a_refund_row_with_no_store_still_reverses_from_the_orders_own_store(): void
    {
        [$shopper, $order] = $this->anOrderThatEarnedPoints();

        $stateless = OrderRefund::withoutGlobalScopes()->forceCreate([
            'order_id' => $order->id,
            'refund_status' => OrderRefundController::STATE_ACCEPT,
            'refund_reason' => 'Other',
            'store_id' => null,
        ]);

        $stateless->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $this->assertSame(0.0, $this->balanceOf($shopper));
    }

    /**
     * THE CALLER CANNOT CHOOSE WHOSE POINTS ARE TAKEN — the signature, not only the behaviour.
     *
     * THREE ORDERS, ONE CLAIM EACH, because the three claims are not independent on one order: the
     * first reversal that succeeds empties the balance, so a later leg would read `0.0` whether it
     * was refused or had simply found nothing left. A first draft shared one order and measured
     * exactly that.
     *
     * THE `0` LEG IS NOT PADDING. A caller that passes `0` has asserted nothing, the same as `null`
     * -- and a mutation substituting the caller's figure for the order's own
     * (`$storeId ?? $ownerStoreId`) SURVIVED without this leg, because every other claim in the
     * case is either `null` or equal to the order's store, which makes the two expressions identical.
     * `0` is the one input that tells them apart, and it answers a real contract question: whether
     * a caller with no store to state must spell it `null`.
     */
    public function test_the_shopper_whose_points_are_taken_back_cannot_be_chosen_by_the_caller(): void
    {
        $parameters = array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            (new \ReflectionMethod(LoyaltyProgramme::class, 'reverseForOrderId'))->getParameters()
        );

        $this->assertSame(
            ['orderId', 'reason', 'storeId'],
            $parameters,
            'a reversal reached from a refund row must derive the shopper and the store from the '
            . 'stored order, never from the bag it was handed — `ReferralRewards::reverse()` '
            . 'records an independent review finding exactly that defect on the money path.'
        );

        [$refused, $refusedOrder] = $this->anOrderThatEarnedPoints();
        [$zero, $zeroOrder] = $this->anOrderThatEarnedPoints();
        [$silent, $silentOrder] = $this->anOrderThatEarnedPoints();

        $this->assertSame(
            0.0,
            LoyaltyProgramme::reverseForOrderId((int) $refusedOrder->id, 'refunded', self::STORE + 1),
            'a store the caller STATES must be compared with the order row and refused when the '
            . 'two disagree, not discarded: discarding it turns an attempt to aim the reversal at '
            . 'another tenant into a successful foreign debit.'
        );

        $this->assertSame(250.0, $this->balanceOf($refused));

        $this->assertSame(
            250.0,
            LoyaltyProgramme::reverseForOrderId((int) $zeroOrder->id, 'refunded', 0),
            'a caller that passes `0` has asserted no store, the same as `null`, and must not be '
            . 'refused for it — nor may the `0` be used as the store, which finds no order and '
            . 'silently reverses nothing.'
        );

        $this->assertSame(0.0, $this->balanceOf($zero));

        $this->assertSame(
            250.0,
            LoyaltyProgramme::reverseForOrderId((int) $silentOrder->id, 'refunded'),
            'a caller that asserts NO store asserts nothing and must not be refused for it.'
        );

        $this->assertSame(0.0, $this->balanceOf($silent));
    }

    /*
     * =============================================================================================
     * It cannot fail the refund, and the three limbs read one order
     * =============================================================================================
     */

    /**
     * A REFUND OF A GUEST ORDER TAKES NOTHING, because there is no balance to take it from.
     *
     * `orders.customer_id` is `0` for a guest checkout -- the shape
     * `ReferralReversalReachesTheRefundRoutesTest`'s own fixture uses -- and such an order earned
     * no points, so the reversal must return at its guard rather than aim a debit at customer `0`.
     */
    public function test_a_refund_of_a_guest_order_takes_nothing(): void
    {
        [$shopper, $order] = $this->anOrderThatEarnedPoints();

        DB::table('orders')->where('id', $order->id)->update(['customer_id' => 0]);

        $this->refundFor($order)->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $this->assertSame(
            [],
            $this->ledgerRows($shopper, LoyaltyLedger::ADJUST),
            'a refund of an order with no customer wrote a reversal. With no shopper on the order '
            . 'there is nobody to debit, and customer `0` is not a shopper.'
        );
    }

    /**
     * THE REFUND SETTLES EVEN WHEN THE LEDGER WRITE ITSELF FAILS.
     *
     * The limb runs INSIDE the refund settlement, so an exception from it would roll a shopper's
     * refund back. Letting reward bookkeeping do that would be a far worse outcome than points
     * that stayed on a balance, which is the reason every limb of this programme swallows and
     * reports -- and a `catch` nothing drives is a `catch` nobody has checked.
     *
     * DRIVEN BY BREAKING THE LEDGER'S OWN TABLE, which is the only honest way to reach it from
     * here: the guards refuse every degenerate INPUT before the write, so the failure has to come
     * from the write. Renaming `reason` leaves `LoyaltyLedger::available()` true -- it asks
     * `Schema::hasTable` -- so the limb runs in full and the insert is what fails. A half-applied
     * migration is exactly that state.
     *
     * -------------------------------------------------------------------------------------------
     * THE FIRST TWO DRIVERS FOR THIS CASE BOTH FAILED, AND ONE CORRECTED A CLAIM IN THE PRODUCT
     * -------------------------------------------------------------------------------------------
     *
     * The first deleted the `orders` row -- and the refund row went with it, so the assertion
     * failed against correct behaviour. `order_refunds` carries
     * `foreign key("order_id") references "orders"("id") on delete cascade` with `PRAGMA
     * foreign_keys` at `1`, both read off `sqlite_master` rather than inferred.
     * `OrderRefundObserver`'s docblock said `order_refunds.order_id` was *"a bare integer with no
     * foreign key"*: right about the type, wrong about the constraint, and corrected in the same
     * change as this case. **It changes nothing about the tenancy guard** -- the constraint
     * guarantees the order EXISTS and says nothing about WHICH STORE owns it, so a refund row filed
     * under one store naming another store's real order satisfies it completely, and
     * {@see test_a_refund_row_naming_another_tenants_order_takes_nothing_here} still fails without
     * the cross-check.
     *
     * The second stood the constraint down for the delete, and `PRAGMA foreign_keys = OFF` is
     * **silently ignored inside a transaction** -- which is every test under `RefreshDatabase`. So
     * `Schema::disableForeignKeyConstraints()` is not a tool this suite has, and a test that reads
     * as if it worked would be one more green assertion over an unbuilt scenario.
     */
    public function test_the_refund_still_settles_when_the_ledger_write_fails(): void
    {
        [$shopper, $order] = $this->anOrderThatEarnedPoints();

        $refund = $this->refundFor($order);

        DB::statement('ALTER TABLE loyalty_point_transactions RENAME COLUMN reason TO reason_broken');

        $this->assertTrue(
            LoyaltyLedger::available(),
            'PREMISE FAILED: the ledger now reads as unavailable, so the limb returns at its first '
            . 'guard and this case never reaches the write it claims to break.'
        );

        $refund->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $this->assertSame(
            OrderRefundController::STATE_REFUNDED,
            (string) DB::table('order_refunds')->where('id', $refund->id)->value('refund_status'),
            'the refund settlement itself must survive a failed reversal. An exception out of this '
            . 'limb rolls back a shopper\'s refund, which is the one outcome worse than a reward '
            . 'that stayed on a balance.'
        );

        DB::statement('ALTER TABLE loyalty_point_transactions RENAME COLUMN reason_broken TO reason');

        $this->assertSame(
            [],
            $this->ledgerRows($shopper, LoyaltyLedger::ADJUST),
            'the failed write must have left no partial row behind.'
        );
    }

    /**
     * AND THE REFUND SETTLES WHEN THE ORDER CANNOT BE READ AT ALL — the OTHER catch.
     *
     * TWO CATCHES, TWO CASES, DELIBERATELY. `reverseForOrderId()` reads the `orders` row and then
     * delegates to `reverseForOrder()`, which has a catch of its own -- and `LoyaltyLedger::observe()`
     * a third, around the write itself. So the case above, which breaks the ledger table, is held by
     * `observe()` and says nothing about either of the others: mutations disarming both outer
     * catches SURVIVED it. Three catches on one path is the project's standing rule arriving for
     * real -- guards that make each other untestable are not safer -- and the honest answer is a
     * case that can only be held by the one being claimed. This one makes the FIRST READ fail, so
     * the only catch between it and the refund is `reverseForOrderId()`'s.
     *
     * -------------------------------------------------------------------------------------------
     * THE FIRST DRIVER FOR THIS CASE PASSED WITHOUT BREAKING ANYTHING, AND IT CHANGED THE PRODUCT
     * -------------------------------------------------------------------------------------------
     *
     * It renamed `orders.customer_id`, and the read did not fail: Laravel's SQLite grammar quotes a
     * projected column with DOUBLE quotes and SQLite resolves an unrecognised double-quoted
     * identifier as a STRING LITERAL, so `->first(['store_id', 'customer_id'])` returned a column
     * named `"customer_id"` holding the text `customer_id` and no error at all. The case was green
     * while the scenario it described had not happened -- and MySQL would have raised an
     * unknown-column error, so the two engines disagree about whether that read throws.
     * `reverseForOrderId()` now reads the row WHOLE for exactly that reason, which is recorded in
     * its own docblock, and this case drives the one failure both engines agree on.
     */
    public function test_the_refund_still_settles_when_the_order_cannot_be_read(): void
    {
        [$shopper, $order] = $this->anOrderThatEarnedPoints();

        $refund = $this->refundFor($order);

        DB::statement('ALTER TABLE orders RENAME TO orders_unreadable');

        try {
            $this->assertFalse(
                \Illuminate\Support\Facades\Schema::hasTable('orders'),
                'PREMISE FAILED: the order table is still readable, so this case is not driving '
                . 'the failure it claims to drive.'
            );

            $refund->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);
        } finally {
            DB::statement('ALTER TABLE orders_unreadable RENAME TO orders');
        }

        $this->assertSame(
            OrderRefundController::STATE_REFUNDED,
            (string) DB::table('order_refunds')->where('id', $refund->id)->value('refund_status'),
            'the refund settlement must survive a reversal whose first read threw. An exception '
            . 'out of this limb rolls back a shopper\'s refund, which is the one outcome worse '
            . 'than a reward that stayed on a balance.'
        );

        $this->assertSame(
            [],
            $this->ledgerRows($shopper, LoyaltyLedger::ADJUST),
            'nothing may be written when the order could not be read: with no store and no shopper '
            . 'the only safe answer is none.'
        );
    }

    /**
     * THE THREE REVERSALS READ ONE ORDER ID AND ONE STORE, derived once.
     *
     * Three limbs each re-reading the refund row is three chances to disagree about which order a
     * refund is, and a disagreement there debits the wrong shopper. Asserted on the method's own
     * source with comments stripped, because the docblocks beside it name both columns repeatedly.
     */
    public function test_the_three_reversals_cannot_disagree_about_which_order_or_store_a_refund_is(): void
    {
        $body = $this->methodSource(\App\Observers\OrderRefundObserver::class, 'updated');

        $this->assertNotSame('', $body, 'PREMISE FAILED: the observer source could not be read.');

        $this->assertStringContainsString(
            'LoyaltyProgramme::reverseForOrderId(',
            $body,
            'the loyalty reversal must be called from the refund observer, which is the only place '
            . 'that knows a refund has been paid out.'
        );

        $this->assertSame(
            1,
            substr_count($body, "'order_id'"),
            'the order id must be read from the refund row ONCE and shared by all three '
            . 'reversals. A second read is a second chance to name a different order.'
        );

        $this->assertSame(
            1,
            substr_count($body, "'store_id'"),
            'the store must be read from the refund row ONCE and shared by all three reversals.'
        );
    }

    /*
     * =============================================================================================
     * What the merchant and the shopper are told
     * =============================================================================================
     */

    /**
     * THE SCREEN NAMES THE REFUND, IN BOTH LANGUAGES.
     *
     * A reversal the product performs and does not explain is a balance that drops for no stated
     * reason, and `MKT-008`'s ruling on the send path makes the general rule: a change a merchant
     * can see the effect of must be visible, in both languages, not a silently different figure.
     * Two sentences carry the causes -- the standing explanation and the reversed-points figure's
     * own caption -- and each new cause has to be added to both or the screen says one thing while
     * the ledger does another. It has happened twice: `MKT-006` added the refund, and `GAP-964`
     * added a settled exchange difference.
     *
     * THE ARABIC IS ASSERTED AS WELL AS THE ENGLISH, and not as a translation-file lookup: the
     * rendered page is what a merchant reads, and a key present in `ar.json` that no view reaches
     * is the shape `CLAUDE.md` warns about in the other direction.
     *
     * THE WHOLE SENTENCE IS ASSERTED, NOT THE WORD. A first draft looked for `refunded` and `a
     * refund` alone, and the loyalty screen is a page with a refund-adjacent vocabulary all over
     * it: a fragment assertion there is satisfied by any other sentence that happens to carry the
     * word, which is the "does this string exist anywhere" shape `CLAUDE.md` records a mutation
     * surviving. The sentences are long enough to be unambiguous and short enough to read.
     *
     * @testWith ["en", "Points are taken back automatically if the order they came from is cancelled, returned, refunded, stops being paid for, or has part of it exchanged for something cheaper.", "Points taken back after a cancellation, a return, a refund, an exchange or an unpaid order:"]
     *           ["ar", "تُسترجع النقاط تلقائياً إذا أُلغي الطلب الذي جاءت منه أو أُعيد أو استُرد ثمنه أو لم تبقَ قيمته مدفوعة أو استُبدل جزءٌ منه بشيء أرخص.", "النقاط المسترجَعة بعد إلغاءٍ أو إعادةٍ أو استرداد ثمنٍ أو استبدالٍ أو طلبٍ غير مدفوع:"]
     */
    public function test_the_loyalty_screen_names_a_refund_among_the_causes(
        string $locale,
        string $inTheExplanation,
        string $inTheFigureCaption
    ): void {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, self::PERMISSION);
        $merchant->current_store = $store->id;
        $merchant->save();
        $merchant = $merchant->fresh();

        LoyaltyProgramme::saveFor((int) $store->id, 1, true, 1.0, 0.01, 100, 50, 90);

        $response = $this->actingAs($merchant)
            ->withSession(['LANGUAGE' => $locale])
            ->get(self::SCREEN);

        $response->assertOk();

        $response->assertSee(
            $inTheExplanation,
            false
        );

        $response->assertSee($inTheFigureCaption, false);
    }

    /**
     * AND THE SHOPPER'S OWN PANEL SAYS IT TOO.
     *
     * The merchant's screen and the shopper's panel carry separate sentences about the same rule,
     * so a cause added to one and not the other leaves the two surfaces disagreeing about when
     * points go away -- and the shopper's is the one whose balance moved.
     */
    public function test_the_shoppers_panel_names_a_refund_among_the_causes(): void
    {
        $view = file_get_contents(base_path('resources/views/front_end/pages/account.blade.php'));

        $this->assertIsString($view);

        $this->assertStringContainsString(
            'Points are taken back if an order is cancelled, returned, refunded, stops being paid '
            . 'for, or if part of it is exchanged for something cheaper.',
            $view,
            'the shopper panel still lists four causes while the ledger now has five -- `GAP-964` '
            . 'added a settled exchange difference. A storefront '
            . 'page is rendered through four theme copies of its layout and the panel itself is '
            . 'reached by a customer session, so the sentence is asserted on the view source; the '
            . 'translation pair is asserted separately below.'
        );

        foreach (['en', 'ar'] as $locale) {
            $strings = json_decode(
                (string) file_get_contents(base_path('resources/lang/' . $locale . '.json')),
                true
            );

            $this->assertIsArray($strings);

            $key = 'Points are taken back if an order is cancelled, returned, refunded, stops '
                . 'being paid for, or if part of it is exchanged for something cheaper. Points '
                . 'never expire.';

            $this->assertArrayHasKey(
                $key,
                $strings,
                sprintf('the shopper sentence has no `%s.json` entry, so it renders in English '
                    . 'for an Arabic shopper.', $locale)
            );

            if ($locale === 'ar') {
                $this->assertStringContainsString(
                    'استُرد ثمنه',
                    (string) $strings[$key],
                    'the Arabic rendering must name the refund too, or an Arabic shopper is told '
                    . 'four of the five causes.'
                );
            }
        }
    }

    /*
     * =============================================================================================
     * Fixtures
     * =============================================================================================
     */

    /** @return array{0: Customer, 1: object} */
    private function anOrderThatEarnedPoints(): array
    {
        LoyaltyProgramme::saveFor(self::STORE, 1, true, 1.0, 0.01, 100, 50, 90);

        $shopper = Customer::withoutGlobalScopes()->forceCreate([
            'email' => 'refunded-' . uniqid('', true) . '@example.test',
            'password' => 'x',
            'store_id' => self::STORE,
            'created_by' => 1,
            'status' => 1,
        ]);

        $id = ++$this->nextOrderId;

        DB::table('orders')->insert([
            'id' => $id,
            'store_id' => self::STORE,
            'customer_id' => $shopper->id,
            'product_order_id' => $id,
            'final_price' => 250.0,
            'payment_status' => 'Paid',
            'delivered_status' => 1,
            'return_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            250.0,
            LoyaltyProgramme::earnForOrder(self::STORE, (int) $shopper->id, $id, 250.0),
            'PREMISE FAILED: the order earned no points, so every "they were taken back" '
            . 'assertion below is satisfied by a balance that was always zero.'
        );

        return [$shopper, DB::table('orders')->where('id', $id)->first()];
    }

    /** A SECOND, UNREFUNDED order for the same shopper, so a balance has room above zero. */
    private function anotherOrderFor(Customer $shopper): object
    {
        $id = ++$this->nextOrderId;

        DB::table('orders')->insert([
            'id' => $id,
            'store_id' => self::STORE,
            'customer_id' => $shopper->id,
            'product_order_id' => $id,
            'final_price' => 250.0,
            'payment_status' => 'Paid',
            'delivered_status' => 1,
            'return_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            250.0,
            LoyaltyProgramme::earnForOrder(self::STORE, (int) $shopper->id, $id, 250.0),
            'PREMISE FAILED: the second order earned nothing.'
        );

        return DB::table('orders')->where('id', $id)->first();
    }

    private function refundFor(object $order, array $overrides = []): OrderRefund
    {
        return OrderRefund::withoutGlobalScopes()->forceCreate($overrides + [
            'order_id' => $order->id,
            'refund_status' => OrderRefundController::STATE_PROCESSING,
            'refund_reason' => 'Other',
            'store_id' => self::STORE,
        ]);
    }

    private function balanceOf(Customer $shopper): float
    {
        return LoyaltyProgramme::balanceFor(self::STORE, (int) $shopper->id);
    }

    /** @return array<int, object> */
    private function ledgerRows(Customer $shopper, string $kind): array
    {
        return DB::table('loyalty_point_transactions')
            ->where('store_id', self::STORE)
            ->where('customer_id', $shopper->id)
            ->where('kind', $kind)
            ->orderBy('id')
            ->get()
            ->all();
    }

    /** One method's body, comments stripped, so a docblock cannot satisfy or break an assertion. */
    private function methodSource(string $class, string $method): string
    {
        $reflection = new \ReflectionMethod($class, $method);

        $lines = explode("\n", $this->sourceWithoutComments((string) $reflection->getFileName()));

        return implode("\n", array_slice(
            $lines,
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1
        ));
    }
}
