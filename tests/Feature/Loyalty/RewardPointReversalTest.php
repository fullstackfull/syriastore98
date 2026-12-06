<?php

namespace Tests\Feature\Loyalty;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Support\Loyalty\LoyaltyAttribution;
use App\Support\Loyalty\LoyaltyBalance;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Loyalty\RewardPointReversal;
use App\Support\Metrics\LoyaltyPointActivity;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use App\Support\Orders\FulfilmentStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `MKT-006` — «عكس المكافآت عند الإلغاء والاسترداد». THE REWARD-POINT HALF.
 * =================================================================================================
 *
 * The defect this closes, as the requirement's own row recorded it: *"the module contains no
 * cancel, refund or reversal handling at all, so a shopper keeps the points for an order that was
 * cancelled or refunded and can spend them on the next one."*
 *
 * -------------------------------------------------------------------------------------------------
 * THE SUBSTRATE IS INSTALLED BY THIS FIXTURE AND THAT IS THE POINT OF THE PREMISE CASE
 * -------------------------------------------------------------------------------------------------
 *
 * `reward_club_points` and `customers.total_club_point` are declared by VENDORED migrations, so
 * neither is in this application's schema (`GAP-191`). A test that simply drove the reversal
 * against the stock schema would pass while measuring nothing — every path returns on
 * `RewardPointReversal::available()`. So `test_the_premise_*` asserts the absence first, which is
 * what makes the rest of this file a measurement of the reversal rather than of the refusal.
 *
 * Nothing here adds a migration: the columns are created inside the test's own transaction, which
 * is also the honest shape, because applying a vendored table to this application is a persistent
 * migration and therefore the owner's.
 *
 * -------------------------------------------------------------------------------------------------
 * WHERE THE ASSERTIONS READ FROM
 * -------------------------------------------------------------------------------------------------
 *
 * The balance is read RAW, through `DB::table('customers')`. `Customer` is `Cachable` and is one of
 * the eleven models whose `StoreScope` really filters, so an Eloquent read answers against whatever
 * tenant happens to be resolved and may serve a pre-write instance — CLAUDE.md records three
 * measured false readings of exactly that shape, and "the points are gone" is precisely the
 * assertion that would pass whether or not the fix works.
 */
final class RewardPointReversalTest extends TestCase
{
    use RefreshDatabase;

    private const AWARD = 40.0;

    private const TABLE_MIGRATION =
        'packages/workdo/RewardClubPoint/src/database/migrations/'
        . '2024_04_17_103908_create_reward_club_points_table.php';

    private const COLUMN_MIGRATION =
        'packages/workdo/RewardClubPoint/src/database/migrations/'
        . '2024_04_17_105551_add_column_reward_club_point_to_customers_table.php';

    /**
     * The vendored substrate, built to match the vendored migrations rather than to suit the test.
     *
     * Both files are asserted to exist and to still declare what this fixture copies. A fixture
     * that drifted from the real migration would test a table production does not have, which is
     * the one way a Feature test here can be confidently wrong about a money path.
     */
    private function giveThisSchemaTheVendoredSubstrate(): void
    {
        $table = base_path(self::TABLE_MIGRATION);
        $column = base_path(self::COLUMN_MIGRATION);

        $this->assertFileExists($table, 'premise: the vendored table migration is still there.');
        $this->assertFileExists($column, 'premise: the vendored column migration is still there.');
        $this->assertStringContainsString("Schema::create('reward_club_points'", (string) file_get_contents($table),
            'premise: and that file still declares the award log this reversal reads.');
        $this->assertStringContainsString('total_club_point', (string) file_get_contents($column),
            'premise: and that file still declares the balance column this reversal debits.');

        if (! Schema::hasColumn('customers', LoyaltyBalance::COLUMN)) {
            Schema::table('customers', function ($t): void {
                $t->float(LoyaltyBalance::COLUMN, 15, 2)->default(0);
            });
        }

        if (! Schema::hasTable('reward_club_points')) {
            Schema::create('reward_club_points', function ($t): void {
                $t->id();
                $t->unsignedBigInteger('customer_id')->nullable();
                $t->unsignedBigInteger('order_id')->nullable();
                $t->string('product_id')->default(0);
                $t->float('points', 15, 2)->default(0);
                $t->float('used_points', 15, 2)->default(0);
                $t->float('reward_price', 15, 2)->default(0);
                $t->unsignedBigInteger('store_id')->nullable()->index();
                $t->timestamps();
            });
        }
    }

    private function customerWithPoints(int $storeId, float $balance, string $email): Customer
    {
        $customer = Customer::forceCreate([
            'first_name' => 'Reversal', 'last_name' => 'Fixture',
            'email' => $email, 'store_id' => $storeId, 'status' => 1,
        ]);

        /*
         * RAW, AND THEN THE MODEL CACHE IS FLUSHED. Seeding through the model would fire
         * `CustomerLoyaltyPointObserver` and put a fixture movement in the very log the cases below
         * count rows in; the flush is what stops the raw write leaving a stale instance behind,
         * which CLAUDE.md measures as surviving for the rest of the test under `CACHE_STORE=array`.
         */
        DB::table('customers')->where('id', $customer->id)->update([LoyaltyBalance::COLUMN => $balance]);
        (new Customer)->flushCache();

        return $customer->fresh();
    }

    private function orderFor(Customer $customer, int $storeId, int $state = FulfilmentStateMachine::STATE_DELIVERED): Order
    {
        return Order::create([
            'product_order_id' => 'MKT6-' . strtoupper(bin2hex(random_bytes(4))),
            'order_date' => now()->subDay(),
            'customer_id' => $customer->id,
            'product_json' => json_encode([]),
            'product_price' => 200, 'coupon_price' => 0, 'delivery_price' => 0, 'tax_price' => 0,
            'final_price' => 200,
            'payment_type' => 'cod', 'payment_status' => 'Paid',
            'delivered_status' => $state,
            'store_id' => $storeId,
            'created_by' => 1,
        ]);
    }

    /** What the vendored listener records when it awards points for an order. */
    private function awardRow(Order $order, Customer $customer, float $points = self::AWARD): void
    {
        DB::table('reward_club_points')->insert([
            'customer_id' => $customer->id,
            'order_id' => $order->id,
            'product_id' => '0',
            'points' => $points,
            'used_points' => 0,
            'reward_price' => 0,
            'store_id' => $order->store_id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function balanceOf(Customer $customer): ?float
    {
        $value = DB::table('customers')->where('id', $customer->id)->value(LoyaltyBalance::COLUMN);

        return $value === null ? null : (float) $value;
    }

    /** @return list<object> */
    private function ledgerRows(int $storeId, int $customerId): array
    {
        return DB::table('loyalty_point_transactions')
            ->where('store_id', $storeId)
            ->where('customer_id', $customerId)
            ->orderBy('id')
            ->get()
            ->all();
    }

    private function auditRows(string $action, int $orderId): array
    {
        return AuditLog::query()
            ->where('action', $action)
            ->where('subject_type', Order::class)
            ->where('subject_id', $orderId)
            ->orderBy('id')
            ->get()
            ->all();
    }

    public function test_the_premise_that_this_application_has_neither_half_of_the_substrate(): void
    {
        $this->assertFalse(Schema::hasTable('reward_club_points'),
            'premise: the vendored award log is in this schema, so the fixture below is not what '
            . 'installs it and the absent-substrate case is measuring nothing.');
        $this->assertFalse(Schema::hasColumn('customers', LoyaltyBalance::COLUMN),
            'premise: the vendored balance column is in this schema.');
        $this->assertFalse(RewardPointReversal::available(),
            'premise: the reversal reports itself available without its substrate, so every case '
            . 'below would be driving the refusal rather than the reversal.');

        $this->giveThisSchemaTheVendoredSubstrate();

        $this->assertTrue(RewardPointReversal::available(),
            'the fixture installed both halves and the reversal still reports itself unavailable.');
    }

    public function test_a_cancelled_order_takes_its_reward_points_back(): void
    {
        $this->giveThisSchemaTheVendoredSubstrate();

        $customer = $this->customerWithPoints(1, 100.0, 'cancel-' . uniqid() . '@example.test');
        $order = $this->orderFor($customer, 1);
        $this->awardRow($order, $customer);

        $this->assertSame(100.0, $this->balanceOf($customer), 'premise: the seeded balance.');

        $recovered = RewardPointReversal::reverseFor($order->fresh(), 'cancelled');

        $this->assertSame(self::AWARD, $recovered,
            'the reversal did not take back the points the award log records for this order.');
        $this->assertSame(60.0, $this->balanceOf($customer),
            'the shopper still holds points for an order that was cancelled, which is the whole of '
            . 'MKT-006.');

        $reversed = $this->auditRows(RewardPointReversal::REVERSED, (int) $order->id);
        $this->assertCount(1, $reversed, 'the reversal left no audit record.');
        $this->assertSame([], $this->auditRows(RewardPointReversal::SHORTFALL, (int) $order->id),
            'a shortfall was recorded for a balance that covered the whole award.');
    }

    public function test_the_ledger_row_says_why_the_balance_fell(): void
    {
        $this->giveThisSchemaTheVendoredSubstrate();

        $customer = $this->customerWithPoints(1, 100.0, 'ledger-' . uniqid() . '@example.test');
        $order = $this->orderFor($customer, 1);
        $this->awardRow($order, $customer);

        RewardPointReversal::reverseFor($order->fresh(), 'cancelled');

        $rows = $this->ledgerRows(1, (int) $customer->id);

        $this->assertCount(1, $rows,
            'the movement produced ' . count($rows) . ' ledger rows. One writer means one row: a '
            . 'second would double-count the debit in the table a reconciliation sums.');

        $row = $rows[0];

        $this->assertSame(-self::AWARD, (float) $row->points_delta, 'the movement is not the award, negated.');
        $this->assertSame(100.0, (float) $row->balance_before, 'the row does not carry the balance observed before.');
        $this->assertSame(60.0, (float) $row->balance_after, 'the row does not carry the balance observed after.');
        $this->assertSame((int) $order->id, (int) $row->order_id,
            'the row does not name the order, so nothing connects the debit to the cancellation.');
        $this->assertNotNull($row->reason,
            'the ledger row carries no reason, so a reversal and a redemption are the same row: a '
            . 'negative movement attributed to an order.');
        $this->assertStringContainsString('cancelled', (string) $row->reason,
            'the reason does not name the cause.');
        $this->assertStringContainsString(RewardPointReversal::SOURCE, (string) $row->reason,
            'the reason does not name the writer.');
    }

    public function test_a_shopper_who_already_spent_the_points_is_clamped_at_zero_and_the_shortfall_is_recorded(): void
    {
        $this->giveThisSchemaTheVendoredSubstrate();

        /* Below the award: the shopper spent most of it before the order was cancelled. */
        $customer = $this->customerWithPoints(1, 15.0, 'clamp-' . uniqid() . '@example.test');
        $order = $this->orderFor($customer, 1);
        $this->awardRow($order, $customer);

        $recovered = RewardPointReversal::reverseFor($order->fresh(), 'cancelled');

        $this->assertSame(15.0, $recovered, 'the reversal took back more or less than the balance held.');
        $this->assertSame(0.0, $this->balanceOf($customer),
            'the balance is not clamped at zero. A negative loyalty balance is points the shopper '
            . 'does not owe, and RewardPointDiscount would price from it.');

        $shortfall = $this->auditRows(RewardPointReversal::SHORTFALL, (int) $order->id);

        $this->assertCount(1, $shortfall,
            'the clamp forgave ' . (self::AWARD - 15.0) . ' points and recorded nothing, which is '
            . 'the objection to clamping: the leak became an absence instead of a number.');

        /* `AuditLog` casts `new_values` to an array, so it arrives decoded. */
        $details = (array) $shortfall[0]->new_values;

        $this->assertSame(25.0, (float) ($details['forgiven'] ?? -1),
            'the shortfall row does not state what could not be taken back.');
        $this->assertSame(self::AWARD, (float) ($details['awarded'] ?? -1),
            'the shortfall row does not state what was awarded.');
        $this->assertSame(15.0, (float) ($details['recovered'] ?? -1),
            'the shortfall row does not state what was recovered.');
    }

    public function test_a_cancellation_and_a_refund_reverse_once(): void
    {
        $this->giveThisSchemaTheVendoredSubstrate();

        $customer = $this->customerWithPoints(1, 100.0, 'once-' . uniqid() . '@example.test');
        $order = $this->orderFor($customer, 1);
        $this->awardRow($order, $customer);

        RewardPointReversal::reverseFor($order->fresh(), 'cancelled');
        $second = RewardPointReversal::reverseForOrderId((int) $order->id, 'refunded', 1);

        $this->assertSame(0.0, $second,
            'the second trigger debited the shopper again. Both of these fire for one order in this '
            . 'product, so a miss here takes the points twice.');
        $this->assertSame(60.0, $this->balanceOf($customer),
            'the balance moved twice for one award.');
        $this->assertCount(1, $this->auditRows(RewardPointReversal::REVERSED, (int) $order->id),
            'two settlement rows for one order.');
    }

    public function test_a_claim_naming_another_store_reverses_nothing(): void
    {
        $this->giveThisSchemaTheVendoredSubstrate();

        $customer = $this->customerWithPoints(1, 100.0, 'tenant-' . uniqid() . '@example.test');
        $order = $this->orderFor($customer, 1);
        $this->awardRow($order, $customer);

        $recovered = RewardPointReversal::reverseForOrderId((int) $order->id, 'refunded', 7);

        $this->assertSame(0.0, $recovered,
            'a caller aimed this reversal at a store the order does not belong to and got a debit. '
            . 'order_refunds.order_id has no foreign key, so a refund row filed under one store can '
            . 'name another store order.');
        $this->assertSame(100.0, $this->balanceOf($customer),
            'another store claim moved this store customer balance.');
        $this->assertSame([], $this->auditRows(RewardPointReversal::REVERSED, (int) $order->id));
    }

    public function test_an_order_with_no_award_leaves_the_balance_alone_and_writes_no_marker(): void
    {
        $this->giveThisSchemaTheVendoredSubstrate();

        $customer = $this->customerWithPoints(1, 100.0, 'noaward-' . uniqid() . '@example.test');
        $order = $this->orderFor($customer, 1);

        $this->assertSame(0.0, RewardPointReversal::reverseFor($order->fresh(), 'cancelled'));
        $this->assertSame(100.0, $this->balanceOf($customer),
            'points were taken off a shopper for an order that was never awarded any.');
        $this->assertSame([], $this->auditRows(RewardPointReversal::REVERSED, (int) $order->id),
            'an idempotence marker was written for a reversal that reversed nothing, so a later '
            . 'trigger that CAN see the award would be refused.');
        $this->assertSame([], $this->ledgerRows(1, (int) $customer->id));
    }

    /**
     * A STORE WITHOUT THE MODULE, AND THE ASSERTION THAT MATTERS IS `assertNothingReported()`.
     *
     * A MUTATION IS WHY, and it is the project's own rule about guards in series. Deleting
     * {@see RewardPointReversal::available()} SURVIVED the first version of this case: with no
     * `reward_club_points` table the very next statement throws, the public entry point catches and
     * reports it, and the three assertions below -- nothing returned, no audit row, no ledger row --
     * all still hold. So the case could not tell *"a store without the module is refused on the
     * first line"* from *"it threw on every cancellation and the exception was swallowed"*, which
     * are opposite facts: the second fills a production log with reports for every normal
     * cancellation in every store that has never installed the module, which is most of them.
     *
     * Faking the reporter is what separates them. The refusal is now observable, so the capability
     * check is a control rather than one of two layers each covering for the other.
     */
    public function test_without_the_substrate_it_refuses_quietly_rather_than_throwing(): void
    {
        \Illuminate\Support\Facades\Exceptions::fake();

        /* Deliberately no fixture: this is a store that has never installed the vendored module. */
        $customer = Customer::forceCreate([
            'first_name' => 'No', 'last_name' => 'Module',
            'email' => 'nomodule-' . uniqid() . '@example.test', 'store_id' => 1, 'status' => 1,
        ]);
        $order = $this->orderFor($customer, 1);

        $this->assertSame(0.0, RewardPointReversal::reverseFor($order->fresh(), 'cancelled'));
        $this->assertSame(0.0, RewardPointReversal::reverseForOrderId((int) $order->id, 'refunded', 1));
        $this->assertSame([], $this->auditRows(RewardPointReversal::REVERSED, (int) $order->id));
        $this->assertSame([], $this->ledgerRows(1, (int) $customer->id));

        \Illuminate\Support\Facades\Exceptions::assertNothingReported();
    }

    /**
     * THE TRIGGER, NOT THE SERVICE — because a service nothing calls reverses nothing.
     *
     * CLAUDE.md's own record of this class of defect: a mechanism built and wired to no surface is
     * how `MetricCaveat` carried sentences no merchant could read. The cases above drive
     * `RewardPointReversal` directly; this one moves an ORDER and asserts the points followed.
     */
    public function test_moving_an_order_to_cancelled_reverses_through_the_observer(): void
    {
        $this->giveThisSchemaTheVendoredSubstrate();

        $customer = $this->customerWithPoints(1, 100.0, 'observer-' . uniqid() . '@example.test');
        $order = $this->orderFor($customer, 1);
        $this->awardRow($order, $customer);

        $order->delivered_status = FulfilmentStateMachine::STATE_CANCELLED;
        $order->save();

        $this->assertSame(60.0, $this->balanceOf($customer),
            'the order was cancelled through the model and the points stayed. The service is '
            . 'correct and nothing calls it, which reverses no reward for any shopper.');
        $this->assertCount(1, $this->auditRows(RewardPointReversal::REVERSED, (int) $order->id));
    }

    /**
     * AND THE REFUND LIMB, WHICH THE ORDER OBSERVER CANNOT SEE.
     *
     * `OrderRefundObserver`'s own docblock measures `delivered_status` as occurring ZERO times in
     * `OrderRefundController`: a refund settles without any fulfilment state moving, so the
     * cancellation limb above is blind to it.
     */
    public function test_a_settled_refund_reverses_through_its_own_observer(): void
    {
        $this->giveThisSchemaTheVendoredSubstrate();

        $customer = $this->customerWithPoints(1, 100.0, 'refund-' . uniqid() . '@example.test');
        $order = $this->orderFor($customer, 1);
        $this->awardRow($order, $customer);

        $refund = OrderRefund::forceCreate([
            'order_id' => $order->id,
            'store_id' => 1,
            'refund_status' => 'Processing',
            'refund_reason' => 'measured',
            'refund_amount' => 25,
        ]);

        $refund->refund_status = 'Refunded';
        $refund->save();

        $this->assertSame(60.0, $this->balanceOf($customer),
            'the refund settled and the shopper kept the points for it.');
        $this->assertCount(1, $this->auditRows(RewardPointReversal::REVERSED, (int) $order->id));
    }

    /**
     * `MKT-006` / §17.4 — A REVERSAL IS NOT A SPEND, AND THE PANEL ACCOUNTS FOR IT.
     *
     * THIS CASE IS A DEFECT THIS SLICE WOULD OTHERWISE HAVE SHIPPED, which is why it is here rather
     * than in the metric's own file. `LoyaltyPointActivity` publishes *"Times points were spent"*
     * off `kind = redeem`, and a reversal is a negative movement attributed to an order — exactly
     * the shape the observer labels `redeem` from the delta alone. So the first working version of
     * this reversal raised a merchant's "points spent" count every time an order was cancelled.
     *
     * The fix was a fifth kind and a seventh figure, not a relabelling: with `reverse` excluded from
     * all three existing classifications, a cancelled order would otherwise move `movements` and
     * `netMovement` with nothing on the screen accounting for it, which is the `ANA-007` shape.
     */
    public function test_a_reversal_is_reported_as_a_reversal_and_not_as_a_spend(): void
    {
        $this->giveThisSchemaTheVendoredSubstrate();

        $customer = $this->customerWithPoints(1, 100.0, 'figure-' . uniqid() . '@example.test');
        $order = $this->orderFor($customer, 1);
        $this->awardRow($order, $customer);

        RewardPointReversal::reverseFor($order->fresh(), 'cancelled');

        $figures = (new LoyaltyPointActivity())->for(
            MetricScope::store(1),
            MetricWindow::between(now()->subDays(7), now()),
        );

        $this->assertSame(1, $figures->movements(), 'premise: the reversal is in the log at all.');
        $this->assertSame(0, $figures->spendMovements(),
            'the reversal was counted as a spend, so cancelling an order now raises a merchant '
            . '"times points were spent" figure. Nothing was spent.');
        $this->assertSame(0, $figures->unexplainedMovements(),
            'the reversal was counted as a change with no recorded cause. The cause is recorded.');
        $this->assertSame(1, $figures->reversalMovements(),
            'the reversal is in none of the classified counts, so the panel shows a movement that '
            . 'nothing on the screen accounts for.');
        $this->assertSame(self::AWARD, $figures->pointsTakenBack(),
            'the points taken back are not reported as a positive quantity.');
        $this->assertSame(-self::AWARD, $figures->netMovement(),
            'the net movement does not include the reversal.');
    }

    /**
     * THE KIND HINT IS CHECKED AGAINST THE OBSERVED SIGN, WHICH IS WHAT KEEPS THE INVARIANT.
     *
     * The ledger's rule is that the kind comes from the delta the observer SAW, never from what a
     * writer claims — `redemption_claimed` is a separate column for exactly that reason. The hint
     * `MKT-006` adds would break that rule if it were obeyed blindly, so it is accepted only when
     * its sign agrees: a writer can say which kind of decrease this is and cannot say that a
     * decrease was an increase.
     */
    public function test_a_kind_hint_that_disagrees_with_the_movement_is_discarded(): void
    {
        $this->giveThisSchemaTheVendoredSubstrate();

        $customer = $this->customerWithPoints(1, 100.0, 'hint-' . uniqid() . '@example.test');

        app(LoyaltyAttribution::class)->attribute(
            customerId: (int) $customer->id,
            orderId: null,
            redemptionClaimed: false,
            source: 'a-lying-writer',
            reason: 'claims an award while taking points away',
            kind: LoyaltyLedger::EARN,
        );

        $customer->setAttribute(LoyaltyBalance::COLUMN, 90.0);
        $customer->save();

        $rows = $this->ledgerRows(1, (int) $customer->id);

        $this->assertCount(1, $rows, 'premise: the movement was observed at all.');
        $this->assertSame(LoyaltyLedger::REDEEM, $rows[0]->kind,
            'a writer claimed an award for a movement that took points away and the ledger wrote '
            . 'it down. The kind must come from the observed sign.');
    }

    /**
     * The movement is big enough to be a movement, which is what keeps the ledger usable.
     *
     * `LoyaltyLedger::record()` THROWS on a zero movement, and this reversal runs inside an order
     * write where a throw would roll a merchant's status change back. An award below the epsilon
     * must therefore be skipped before it reaches the ledger, not refused by it.
     */
    public function test_an_award_too_small_to_be_a_movement_is_skipped_rather_than_thrown(): void
    {
        $this->giveThisSchemaTheVendoredSubstrate();

        $customer = $this->customerWithPoints(1, 100.0, 'epsilon-' . uniqid() . '@example.test');
        $order = $this->orderFor($customer, 1);
        $this->awardRow($order, $customer, LoyaltyLedger::EPSILON / 2);

        $this->assertSame(0.0, RewardPointReversal::reverseFor($order->fresh(), 'cancelled'));
        $this->assertSame(100.0, $this->balanceOf($customer));
        $this->assertSame([], $this->ledgerRows(1, (int) $customer->id));
    }
}
