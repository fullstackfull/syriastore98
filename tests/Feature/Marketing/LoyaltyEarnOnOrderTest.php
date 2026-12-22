<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Models\Order;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Loyalty\LoyaltyProgramme;
use App\Support\Orders\FulfilmentStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-005` / `MKT-006` — POINTS FOLLOW THE MONEY, THROUGH THE REAL ORDER OBSERVER.
 * =================================================================================================
 *
 * {@see LoyaltyProgrammeTest} asserts the arithmetic and the predicates. What it cannot see is
 * whether anything CALLS them, and the whole value of the earn path is that it fires on a real order
 * write from any of the dozens of sites that move `payment_status`. So every case here writes an
 * `Order` through Eloquent and lets `OrderObserver` run.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE OBSERVER AND NOT THE HANDLERS
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderObserver::grantReferralRewardIfPaid()`'s docblock makes the argument at length and the
 * loyalty limbs sit beside it for the same reasons: `payment_status` is written from dozens of sites
 * across `app/`, several of them in controllers over 1,300 lines, and *a control that must be
 * remembered at every branch is one that will be missed at one*.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE SETTLEMENT VOCABULARY IS SHARED RATHER THAN COPIED
 * -------------------------------------------------------------------------------------------------
 *
 * `ReferralRewards::paymentHasSettled()` already owns "did the money arrive" over a free-text column
 * whose spellings were measured once. A loyalty-specific second reading would be a vocabulary that
 * drifts, and the two programmes disagreeing about whether one order was paid is a defect no screen
 * would explain. `test_the_two_programmes_agree_about_what_paid_means` pins that agreement.
 */
final class LoyaltyEarnOnOrderTest extends SecurityTestCase
{
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    private function programme($store, array $overrides = []): LoyaltyProgramme
    {
        $values = $overrides + [
            'enabled' => true,
            'pointsPerUnit' => 1.0,
            'pointValue' => 0.01,
            'minRedeemPoints' => 100,
            'maxOrderSharePercent' => 50,
            'couponDays' => 90,
        ];

        return LoyaltyProgramme::saveFor(
            (int) $store->id,
            1,
            (bool) $values['enabled'],
            (float) $values['pointsPerUnit'],
            (float) $values['pointValue'],
            (int) $values['minRedeemPoints'],
            (int) $values['maxOrderSharePercent'],
            (int) $values['couponDays'],
        );
    }

    private function shopper($store): Customer
    {
        return Customer::withoutGlobalScopes()->forceCreate([
            'email' => 'loyal-' . uniqid('', true) . '@example.test',
            'password' => 'x',
            'store_id' => $store->id,
            'created_by' => 1,
            'status' => 1,
        ]);
    }

    private function rows($store, Customer $shopper): array
    {
        return DB::table('loyalty_point_transactions')
            ->where('store_id', $store->id)
            ->where('customer_id', $shopper->id)
            ->orderBy('id')
            ->get()
            ->all();
    }

    private function balance($store, Customer $shopper): float
    {
        return LoyaltyProgramme::balanceFor((int) $store->id, (int) $shopper->id);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Premises
     * ---------------------------------------------------------------------------------------------
     */

    public function test_premise_the_programme_can_operate_in_this_suite(): void
    {
        $this->assertTrue(LoyaltyProgramme::substrateAvailable(),
            'the ledger table is absent or the vendored balance column is present, so every case '
            . 'below is a vacuous no-op');
    }

    public function test_the_two_programmes_agree_about_what_paid_means(): void
    {
        /*
         * THE SHARED PREDICATE, ASSERTED AS SHARED. The loyalty limb calls
         * `ReferralRewards::paymentHasSettled()`; if somebody later gives loyalty its own reading,
         * this case does not break -- so the agreement is asserted on the SOURCE, naming the method,
         * with comments stripped so prose about the predicate cannot satisfy it.
         */
        $observer = $this->sourceWithoutComments('app/Observers/OrderObserver.php');

        $this->assertStringContainsString('earnLoyaltyPointsIfPaid', $observer);

        /*
         * THE WHOLE METHOD BODY IS SLICED OUT AND READ, rather than matched with one long regular
         * expression over the file. The first version of this case WAS such a regular expression,
         * and it failed against correct source for a reason that took a separate measurement to
         * find -- which is the wrong kind of test: a census whose failure does not say what is wrong
         * sends the next reader to the product rather than to the instrument. Slicing the method is
         * the same question asked in a way whose failure message names the body it read.
         */
        $body = strstr($observer, 'earnLoyaltyPointsIfPaid(Order $order): void');
        $body = is_string($body) ? substr($body, 0, 400) : '';

        $this->assertStringContainsString(
            'ReferralRewards::paymentHasSettled(',
            $body,
            'the loyalty earn limb must ask `ReferralRewards::paymentHasSettled()` and not a second '
            . 'reading of `payment_status`: two vocabularies over one free-text column drift, and '
            . 'the two programmes disagreeing about one order is a defect no screen explains. '
            . 'Read: ' . $body
        );

        $this->assertStringNotContainsString(
            "== 'Paid'",
            $body,
            'a literal comparison against one spelling of `payment_status` is the second vocabulary '
            . 'this case exists to refuse'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Earning
     * ---------------------------------------------------------------------------------------------
     */

    public function test_an_order_that_settles_earns_points(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store);
        $shopper = $this->shopper($store);

        $order = $this->makeOrder($store, [
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'final_price' => 250.00,
            'payment_status' => 'Unpaid',
        ]);

        $this->assertSame(0.0, $this->balance($store, $shopper),
            'an order that has not been paid for must earn nothing: `D-06` has COD orders start Pending');

        $order->payment_status = 'Paid';
        $order->save();

        $this->assertSame(250.0, $this->balance($store, $shopper));

        $rows = $this->rows($store, $shopper);
        $this->assertCount(1, $rows);
        $this->assertSame((int) $order->id, (int) $rows[0]->order_id,
            'the movement must name the order that caused it, or no dispute can be answered');
        $this->assertSame(LoyaltyLedger::EARN, $rows[0]->kind);
        $this->assertSame(LoyaltyProgramme::SOURCE, $rows[0]->source);
    }

    public function test_a_payment_status_change_that_is_not_a_settlement_earns_nothing(): void
    {
        /*
         * THE CASE THE FIRST VERSION OF THIS FILE WAS MISSING, FOUND BY ITS OWN MUTATION ROSTER.
         *
         * `test_an_order_that_settles_earns_points` asserts a zero balance before the `Paid` write
         * -- but the earn limb only runs from `updated()` and only when `payment_status` CHANGED, so
         * at that point it has not run at all. Deleting the settlement predicate entirely therefore
         * left that case green: the mutation `13. an unpaid order earns points` SURVIVED.
         *
         * This drives a real `payment_status` change to a spelling that is NOT a settlement, which
         * is the only shape that can tell the predicate from its absence. `D-06` makes it the common
         * one: COD orders start Pending and a merchant moves them through several states before any
         * money arrives.
         */
        [, $store] = $this->makeTenant();
        $this->programme($store);
        $shopper = $this->shopper($store);

        $order = $this->makeOrder($store, [
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'final_price' => 600.00,
            'payment_status' => 'Unpaid',
        ]);

        foreach (['Pending', 'Failed', 'Cancelled', 'Unpaid'] as $status) {
            $order->payment_status = $status;
            $order->save();

            $this->assertSame(0.0, $this->balance($store, $shopper),
                "a change of payment_status to [{$status}] credited points, so the settlement "
                . 'predicate is not being asked');
        }

        $this->assertSame([], $this->rows($store, $shopper));

        // The control: the SAME order, the SAME limb, once the money really arrives.
        $order->payment_status = 'Paid';
        $order->save();

        $this->assertSame(600.0, $this->balance($store, $shopper),
            'the refusals above came from the predicate and not from a dead limb');
    }

    public function test_points_are_earned_on_what_the_shopper_paid_and_not_on_the_price_before_discount(): void
    {
        /*
         * `final_price` AND NOT `product_price`. The vendored `AddRewardClubPointLis` earns on
         * `product_price`, i.e. before shipping, tax and any coupon -- that is its policy and it
         * keeps it. A first-party rule that says "points per unit spent" has to read the figure the
         * shopper spent, or a coupon-heavy order earns points the merchant never took money for.
         */
        [, $store] = $this->makeTenant();
        $this->programme($store);
        $shopper = $this->shopper($store);

        $order = $this->makeOrder($store, [
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'product_price' => 400.00,
            'final_price' => 100.00,
            'payment_status' => 'Unpaid',
        ]);

        $order->payment_status = 'Paid';
        $order->save();

        $this->assertSame(100.0, $this->balance($store, $shopper),
            'earning on `product_price` would have credited 400');
    }

    public function test_an_order_with_no_customer_earns_nobody(): void
    {
        /*
         * `customer_id = 0` IS EVERY UNATTRIBUTED ORDER A STORE EVER TOOK -- the guest checkout. It
         * must resolve nobody rather than crediting a customer row whose id happens to be 0.
         */
        [, $store] = $this->makeTenant();
        $this->programme($store);

        $order = $this->makeOrder($store, ['payment_status' => 'Unpaid', 'final_price' => 500.00]);
        $order->payment_status = 'Paid';
        $order->save();

        $this->assertSame(0, DB::table('loyalty_point_transactions')->where('store_id', $store->id)->count());
    }

    public function test_a_store_with_no_programme_earns_nothing(): void
    {
        [, $store] = $this->makeTenant();
        $shopper = $this->shopper($store);

        $order = $this->makeOrder($store, [
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'final_price' => 500.00,
            'payment_status' => 'Unpaid',
        ]);

        $order->payment_status = 'Paid';
        $order->save();

        $this->assertSame(0.0, $this->balance($store, $shopper));
        $this->assertSame([], $this->rows($store, $shopper),
            'the shipped state writes no row at all, so a store that never switched the programme '
            . 'on behaves exactly as it did before this slice');
    }

    public function test_a_resettled_order_earns_once(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store);
        $shopper = $this->shopper($store);

        $order = $this->makeOrder($store, [
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'final_price' => 100.00,
            'payment_status' => 'Unpaid',
        ]);

        $order->payment_status = 'Paid';
        $order->save();

        $order->payment_status = 'Paid';
        $order->delivered_status = 1;
        $order->save();

        $this->assertSame(
            1,
            collect($this->rows($store, $shopper))->where('kind', LoyaltyLedger::EARN)->count(),
            'one earn row per order, whatever else the merchant writes'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Taking them back
     * ---------------------------------------------------------------------------------------------
     */

    public function test_an_order_that_stops_being_paid_loses_its_points(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store);
        $shopper = $this->shopper($store);

        $order = $this->makeOrder($store, [
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'final_price' => 300.00,
            'payment_status' => 'Unpaid',
        ]);

        $order->payment_status = 'Paid';
        $order->save();
        $this->assertSame(300.0, $this->balance($store, $shopper));

        $order->payment_status = 'Unpaid';
        $order->save();

        $this->assertSame(0.0, $this->balance($store, $shopper));

        $rows = $this->rows($store, $shopper);
        $reversal = end($rows);

        $this->assertSame(LoyaltyLedger::ADJUST, $reversal->kind);
        $this->assertSame(-300.0, (float) $reversal->points_delta);
        $this->assertStringContainsString('no longer settled', (string) $reversal->reason);
    }

    /** @dataProvider terminalStates */
    public function test_a_cancelled_or_returned_order_loses_its_points(int $deliveredStatus, string $expectedReason): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store);
        $shopper = $this->shopper($store);

        $order = $this->makeOrder($store, [
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'final_price' => 150.00,
            'payment_status' => 'Unpaid',
        ]);

        $order->payment_status = 'Paid';
        $order->save();
        $this->assertSame(150.0, $this->balance($store, $shopper));

        $order->delivered_status = $deliveredStatus;
        $order->save();

        $this->assertSame(0.0, $this->balance($store, $shopper),
            'MKT-006: «عكس المكافآت عند الإلغاء والاسترداد» -- reverse rewards on cancellation AND refund');

        $rows = $this->rows($store, $shopper);
        $reversal = end($rows);

        $this->assertSame(LoyaltyLedger::ADJUST, $reversal->kind);
        $this->assertStringContainsString($expectedReason, (string) $reversal->reason);
    }

    public static function terminalStates(): array
    {
        /*
         * THE VOCABULARY IS READ FROM THE STATE MACHINE AND NOT RESTATED, which is the same rule the
         * referral reversal limb follows: naming the integers here would let this test and the
         * product drift apart silently. `TERMINAL` is the authority on which states mean the order
         * is over, and the limb reads exactly it -- so both of its members are driven, which is also
         * `MKT-006`'s two halves (cancellation and return).
         */
        $cases = [];

        foreach (FulfilmentStateMachine::TERMINAL as $status) {
            $cases[$status === FulfilmentStateMachine::STATE_CANCELLED ? 'cancelled' : 'returned'] = [
                $status,
                $status === FulfilmentStateMachine::STATE_CANCELLED ? 'cancelled' : 'returned',
            ];
        }

        return $cases;
    }

    /**
     * A merchant can still mark a cancelled or returned order as paid, and its shopper then got points for an
     * order that is over. Nothing took them back: the cancellation had looked for points before there were any.
     */
    #[DataProvider('terminalStates')]
    public function test_an_order_that_is_over_earns_nothing_when_it_is_marked_as_paid(int $deliveredStatus, string $word): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store);
        $shopper = $this->shopper($store);
        $values = ['customer_id' => $shopper->id, 'is_guest' => 0, 'final_price' => 150.00, 'payment_status' => 'Unpaid'];

        $order = $this->makeOrder($store, $values);
        $order->delivered_status = $deliveredStatus;
        $order->save();
        $order->payment_status = 'Paid';
        $order->save();

        $this->assertSame([], $this->rows($store, $shopper), "a {$word} order gave points");

        $this->makeOrder($store, $values)->update(['payment_status' => 'Paid']);

        $this->assertSame(150.0, $this->balance($store, $shopper), 'control: an order that goes on earns them');
    }

    /** Somebody marked the order as unpaid again while its points were being worked out. */
    public function test_an_order_that_is_unpaid_again_by_then_earns_nothing(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store);
        $shopper = $this->shopper($store);
        $order = $this->makeOrder($store, ['customer_id' => $shopper->id, 'is_guest' => 0, 'final_price' => 150.00, 'payment_status' => 'Unpaid']);
        $earned = fn (): float => LoyaltyProgramme::earnForOrder((int) $store->id, (int) $shopper->id, (int) $order->id, 150.0);

        $this->assertSame(0.0, $earned());

        DB::table('orders')->where('id', $order->id)->update(['payment_status' => 'Paid']);

        $this->assertSame(150.0, $earned(), 'control: a paid order earns them');
    }

    public function test_a_merchant_moving_an_order_forward_does_not_take_points_back(): void
    {
        /*
         * THE OTHER DIRECTION OF THE TERMINAL-STATE LIMB, and the one that would make the feature
         * hostile if it were wrong: an ordinary delivery is a `delivered_status` change too.
         */
        [, $store] = $this->makeTenant();
        $this->programme($store);
        $shopper = $this->shopper($store);

        $order = $this->makeOrder($store, [
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'final_price' => 200.00,
            'payment_status' => 'Unpaid',
        ]);

        $order->payment_status = 'Paid';
        $order->save();

        foreach ([FulfilmentStateMachine::STATE_DELIVERED, FulfilmentStateMachine::STATE_SHIPPED] as $status) {
            $state = FulfilmentStateMachine::stateOf($status);

            if ($state !== null && in_array($state, FulfilmentStateMachine::TERMINAL, true)) {
                continue;
            }

            $order->delivered_status = $status;
            $order->save();

            $this->assertSame(200.0, $this->balance($store, $shopper),
                "moving an order to delivered_status {$status} took a shopper's points away");
        }
    }

    public function test_a_shopper_who_already_spent_the_points_is_not_driven_negative(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store, ['minRedeemPoints' => 1]);
        $shopper = $this->shopper($store);

        $order = $this->makeOrder($store, [
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'final_price' => 400.00,
            'payment_status' => 'Unpaid',
        ]);

        $order->payment_status = 'Paid';
        $order->save();

        $this->assertNotNull(LoyaltyProgramme::forStore((int) $store->id)->redeemFor((int) $shopper->id));
        $this->assertSame(0.0, $this->balance($store, $shopper));

        $order->payment_status = 'Unpaid';
        $order->save();

        $this->assertSame(0.0, $this->balance($store, $shopper),
            'the clamp holds through the observer too: a negative balance is a debt with no '
            . 'mechanism to collect it');

        $this->assertGreaterThan(0, DB::table('coupons')->where('store_id', $store->id)->count(),
            'and the coupon they already took out is not retracted -- a code in a shopper\'s hand '
            . 'that stops working without warning is worse than the points loss it prevents');
    }

    public function test_one_stores_order_never_moves_another_stores_points(): void
    {
        [, $store] = $this->makeTenant();
        [, $other] = $this->makeTenant();

        $this->programme($store);
        $this->programme($other);

        $mine = $this->shopper($store);
        $theirs = $this->shopper($other);

        $order = $this->makeOrder($store, [
            'customer_id' => $mine->id,
            'is_guest' => 0,
            'final_price' => 100.00,
            'payment_status' => 'Unpaid',
        ]);

        $order->payment_status = 'Paid';
        $order->save();

        $this->assertSame(100.0, $this->balance($store, $mine));
        $this->assertSame(0.0, $this->balance($other, $mine),
            'the store comes from the order and is written into the row, so the same customer id in '
            . 'another store is untouched');
        $this->assertSame(0.0, $this->balance($other, $theirs));
    }

    public function test_a_failing_points_write_cannot_fail_an_order(): void
    {
        /*
         * THE PROPERTY THAT MATTERS MOST ON THIS PATH, and the one CLAUDE.md records a real 500 for:
         * a post-commit insert throwing inside payment confirmation left a half-written order.
         *
         * THE FAILURE IS INJECTED IN THE SETTINGS READ, AND GETTING THERE TOOK THREE TRIES -- each
         * failed one worth recording, because each is a way this case could have passed for the
         * wrong reason:
         *
         *  (a) Dropping `loyalty_point_transactions` makes `substrateAvailable()` answer false, so
         *      the limb returns before it touches anything and nothing throws. The case then
         *      measures the absent-substrate path while reading as the failure path, and the
         *      mutation that turns the guard's `report($e); return 0.0;` into `throw $e` SURVIVES.
         *  (b) Dropping only the `points_delta` COLUMN looked like the fix -- `hasTable()` stays
         *      true, so the limb runs and `balanceFor()`'s `sum('points_delta')` should fail.
         *      MEASURED, and it does not: on SQLite `Schema::hasColumn()` answers false while
         *      `DB::table(...)->sum('points_delta')` returns 0 with no error. A dropped column is
         *      NOT a usable way to simulate a present-but-wrong schema on the test engine, which
         *      is one more entry in CLAUDE.md's list of things SQLite hides.
         *  (c) A throwing LEDGER write is swallowed by `LoyaltyLedger::observe()` by design -- that
         *      is the difference between `observe()` and `record()` -- so it never reaches this
         *      guard either.
         *  (d) Dropping `settings` is the right lever -- `forStore()`'s read then really throws
         *      `no such table: settings` -- but WITHOUT THE `Cache::flush()` BELOW IT STILL DOES
         *      NOT, and the mutation survives a fourth time. `Setting` is `Cachable`, the suite
         *      runs on `CACHE_STORE=array`, and the identical query was already answered before
         *      the drop, so the cached builder hands back the pre-drop rows and never reaches the
         *      engine. CLAUDE.md's stale-read hazard, arriving inside the test that was written to
         *      inject a failure.
         *
         * So: drop `settings`, flush the cache, and `LoyaltyProgramme::forStore()` throws inside
         * the guarded region before anything is written. That is a real production shape (a reader
         * failing mid-request) and it is the one the guard exists for.
         */
        [, $store] = $this->makeTenant();
        $this->programme($store);
        $shopper = $this->shopper($store);

        $order = $this->makeOrder($store, [
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'final_price' => 100.00,
            'payment_status' => 'Unpaid',
        ]);

        \Illuminate\Support\Facades\Schema::drop('settings');
        \Illuminate\Support\Facades\Cache::flush();

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('loyalty_point_transactions'),
            'the ledger must still be THERE, or the limb returns early and this case measures nothing');

        $order->payment_status = 'Paid';
        $order->save();

        $this->assertSame('Paid', (string) Order::withoutEvents(fn () => Order::find($order->id))->payment_status,
            'a missing points row is a smaller defect than a failed payment');
    }
}
