<?php

namespace Tests\Feature\Marketing;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Support\Referrals\ReferralRewards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `MKT-005` / `MKT-006` / `J37` — REFERRAL REWARDS, AND THE FOUR DEFECTS NOBODY COULD SEE.
 * =================================================================================================
 *
 * The owner refused an indefinite referral deferral: *"Complete the original approved referral and
 * loyalty scope using the existing architecture. **Recover approved reward rules first.** Do not
 * invent monetary reward policies. Prepare necessary development/test migrations and verification
 * without executing production changes."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS FILE COULD NOT HAVE EXISTED YESTERDAY, WHICH IS THE WHOLE POINT OF `J37`'s MIGRATIONS
 * -------------------------------------------------------------------------------------------------
 *
 * The referral substrate is vendored: three tables and three `customers` columns whose only
 * migrations live in `packages/workdo/ProductAffiliate`. `GAP-191` measured it — *"host migrations
 * NONE, vendored for all four"* — so every test that drove the referral path failed on a missing
 * table rather than on the behaviour, and the code was **unverifiable in either direction**. That is
 * the argument I made for leaving referrals unbuilt, and the owner refused it. With the host
 * migrations prepared, the path became measurable, and it was wrong in four ways — all four on a
 * money path, all four cross-tenant or arithmetic, none of them visible before.
 *
 * `test_the_premise_the_substrate_is_present` asserts the premise, because every case below passes
 * vacuously against an absent table: `available()` would answer false and every amount would be
 * `0.0` whatever the logic did. That is failure mode 3 in the project skill's list.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE REWARD RULE IS THE MERCHANT'S, SO THE SHIPPED STATE REWARDS NOBODY
 * -------------------------------------------------------------------------------------------------
 *
 * Recovered from the plan first: `MKT-005` is «نقاط ولاء وVIP وإحالات مع سجل حركات» and `MKT-006` is
 * «عكس المكافآت عند الإلغاء والاسترداد» — and there is **no percentage, threshold, tier or currency
 * amount anywhere in either recovered text**. So the percentage comes from the merchant's own
 * `affiliate_settings` row, `is_enable` defaults to `0`, and
 * `test_nothing_is_rewarded_until_a_merchant_configures_a_rule` pins the inert shipped state.
 */
final class ReferralRewardsTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = 5521;

    private const OTHER_STORE = 5522;

    private int $nextOrderId = 9000;

    /**
     * THROUGH ELOQUENT, AND THE FIRST VERSION OF THIS HELPER USED `DB::table()->insertGetId()` AND
     * PRODUCED A FALSE FAILURE — which is worth recording, because it is the exact hazard the code
     * under test is written to avoid, arriving in the fixture that tests it.
     *
     * `Customer` is `Cachable`. The cross-tenant case queries `referrerFor()` BEFORE its control
     * fixture exists, so the caching package memoises the empty answer; a raw insert afterwards never
     * reaches the model layer, so the control's own referrer stayed invisible and the control read
     * **0.0 against a correct fix**. CLAUDE.md records three measured false readings of this shape
     * and this was a fourth. `forceCreate()` is an Eloquent write and flushes.
     *
     * `forceCreate` RATHER THAN `create`, because these fixtures set columns outside `$fillable`.
     */
    private function customer(int $storeId, int $code = 0, int $usedCode = 0, float $balance = 0.0): Customer
    {
        return Customer::withoutGlobalScopes()->forceCreate([
            'email' => 'c' . uniqid('', true) . '@example.com',
            'password' => 'x',
            'store_id' => $storeId,
            'created_by' => 1,
            'affiliate_code' => $code,
            'used_affiliate_code' => $usedCode,
            'commission_amount' => $balance,
        ]);
    }

    /**
     * An order as the writer reads it.
     *
     * THE ORIGINAL REASONING, KEPT VERBATIM BECAUSE THE PREMISE IT RESTED ON WAS WRONG:
     *
     *   > *"An order as the writer reads it: a plain object with the four fields it names."*
     *
     * WHAT WAS WRONG WITH IT, 2026-12-02. It named four fields, and the FIFTH one decides whether
     * any money is earned: `payment_status`. Every order this helper wrote carried none at all —
     * a shape the product writes nowhere, since `PaymentController::getProductStatus()` and all 62
     * other writers of that column always set it — so the whole file measured the referral
     * arithmetic against an order whose payment state was *unreadable*, and could not have told a
     * settled order from a cash-on-delivery one. That is how an earn path with **no payment
     * predicate at all** passed 30 cases: a defect the fixture was structurally unable to express.
     * `ReferralCheckoutPaymentPredicateTest` measures it on the real door instead.
     *
     * SO THE DEFAULT IS NOW `Paid`, which is what every case below means by "an order": these
     * cases are about the arithmetic, the tenancy and the reversal, and an unsettled order earns
     * nothing whatever the arithmetic says. The payment predicate itself is pinned by
     * {@see self::test_an_unsettled_order_earns_nothing_however_good_the_rule} here and driven end
     * to end over HTTP in the checkout file; `$paymentStatus` is a parameter so a case can ask for
     * the other reading rather than needing a second helper.
     */
    private function order(int $storeId, float $finalPrice, string $paymentStatus = 'Paid'): object
    {
        $id = ++$this->nextOrderId;

        DB::table('orders')->insert([
            'id' => $id,
            'store_id' => $storeId,
            'product_order_id' => $id,
            'final_price' => $finalPrice,
            'payment_status' => $paymentStatus,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('orders')->where('id', $id)->first();
    }

    private function rule(int $storeId, int $percentage, int $enabled = 1, int $minimumPayout = 0): void
    {
        DB::table('affiliate_settings')->insert([
            'percentage' => $percentage,
            'minimum_threshold_amount' => $minimumPayout,
            'is_enable' => $enabled,
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function balanceOf(Customer $customer): float
    {
        return (float) DB::table('customers')->where('id', $customer->id)->value('commission_amount');
    }

    /**
     * A PAYOUT THE MERCHANT HAS APPROVED, WRITTEN THE WAY THE PRODUCT WRITES ONE.
     *
     * `ProductAffiliateController::requestedAmountStore()` raises the request with `status = 1` and
     * `requestedAmount()` writes `2` on its accept arm and `0` on either rejection arm — those four
     * columns and nothing else. In particular **it does not touch `customers.commission_amount`**,
     * which is the whole of `GAP-1141`: the gross counter is never reduced by a payout, so a
     * fixture that reduced it was modelling a state the product cannot produce.
     *
     * RAW, deliberately: `transaction_orders` is a vendored table with no first-party model and is
     * not `Cachable`, so a raw write is exact here — the hazard that applies to `Customer` and
     * `AddOnManager` does not apply to it.
     */
    private function approvedPayout(Customer $referrer, float $amount, int $status = 2, ?int $store = null): void
    {
        DB::table('transaction_orders')->insert([
            'req_amount' => $amount,
            'req_user_id' => $referrer->id,
            'status' => $status,
            'date' => now()->toDateString(),
            'store_id' => $store ?? self::STORE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /*
     * =============================================================================================
     * THE PREMISE
     * =============================================================================================
     */

    /**
     * THE SUBSTRATE `J37` AUTHORISED IS REALLY THERE. Without this every case below is vacuous.
     *
     * All six pieces, separately, because `GAP-191` measured them separately and a partially
     * migrated environment is the one that would pass a single check and fail a write.
     */
    public function test_the_premise_the_substrate_is_present(): void
    {
        foreach (['affiliate_settings', 'affiliate_transactions', 'transaction_orders'] as $table) {
            $this->assertTrue(
                Schema::hasTable($table),
                "the [{$table}] table is absent, so every case in this file would pass against a "
                . 'referral path that never ran. `J37` authorised the development and test '
                . 'migrations precisely so this premise could hold.'
            );
        }

        foreach (['affiliate_code', 'used_affiliate_code', 'commission_amount'] as $column) {
            $this->assertTrue(Schema::hasColumn('customers', $column), "customers.{$column} is absent");
        }

        $this->assertTrue(ReferralRewards::available());
    }

    /*
     * =============================================================================================
     * THE REWARD RULE IS THE MERCHANT'S
     * =============================================================================================
     */

    /** NOTHING IS REWARDED UNTIL A MERCHANT CONFIGURES A RULE — the shipped state. */
    public function test_nothing_is_rewarded_until_a_merchant_configures_a_rule(): void
    {
        $this->assertNull(
            ReferralRewards::rewardRule(self::STORE),
            'a store with no `affiliate_settings` row has a reward rule. `J37` forbids inventing a '
            . 'monetary reward policy and the recovered plan contains no percentage anywhere.'
        );

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);

        $this->assertSame(
            0.0,
            ReferralRewards::grantFor($this->order(self::STORE, 100.0), $buyer),
            'a commission was granted with no rule configured'
        );

        $this->assertSame(0.0, $this->balanceOf($referrer));
        $this->assertSame(0, (int) DB::table('affiliate_transactions')->count());
    }

    /** A DISABLED RULE IS NO RULE, which is the vendored default (`is_enable => 0`). */
    public function test_a_disabled_rule_is_no_rule(): void
    {
        $this->rule(self::STORE, percentage: 10, enabled: 0);

        $this->assertNull(ReferralRewards::rewardRule(self::STORE));
    }

    /**
     * A ZERO OR NEGATIVE PERCENTAGE IS NO RULE.
     *
     * Zero per cent would write a log row and credit nothing, which looks to a referrer exactly like
     * the programme being broken; a negative percentage would DEBIT them for introducing a customer.
     */
    public function test_a_zero_or_negative_percentage_is_no_rule(): void
    {
        foreach ([0, -5] as $percentage) {
            DB::table('affiliate_settings')->truncate();
            $this->rule(self::STORE, percentage: $percentage);

            $this->assertNull(
                ReferralRewards::rewardRule(self::STORE),
                'a percentage of ' . $percentage . ' was accepted as a reward rule'
            );
        }
    }

    /** AND A REAL RULE IS READ BACK, so the refusals above are not "always refuses". */
    public function test_a_configured_rule_is_read_back(): void
    {
        $this->rule(self::STORE, percentage: 10, minimumPayout: 50);

        $this->assertSame(
            ['percentage' => 10.0, 'minimum_payout' => 50.0],
            ReferralRewards::rewardRule(self::STORE)
        );
    }

    /** ANOTHER STORE'S RULE IS NOT THIS STORE'S. */
    public function test_another_stores_rule_does_not_apply(): void
    {
        $this->rule(self::OTHER_STORE, percentage: 10);

        $this->assertNull(ReferralRewards::rewardRule(self::STORE));
    }

    /*
     * =============================================================================================
     * `MKT-005` — THE EARN PATH, AND THE FOUR DEFECTS
     * =============================================================================================
     */

    /** THE HAPPY PATH, so every refusal below is measured against a path that really works. */
    public function test_a_referred_order_credits_the_referrer(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);

        $amount = ReferralRewards::grantFor($this->order(self::STORE, 250.0), $buyer);

        $this->assertSame(25.0, $amount, 'ten per cent of 250 is 25');
        $this->assertSame(25.0, $this->balanceOf($referrer));

        $this->assertSame(
            1,
            (int) DB::table('affiliate_transactions')->where('store_id', self::STORE)->count(),
            '`MKT-005` requires a transaction log and no row was written'
        );

        $this->assertTrue(
            AuditLog::query()->where('action', ReferralRewards::GRANTED)->exists(),
            'the grant left no first-party trail, so a reversal has nothing to be idempotent on'
        );
    }

    /**
     * DEFECT 1 — THE REFERRER WAS MATCHED ACROSS TENANTS.
     *
     * The vendored writer did `Customer::where('affiliate_code', $code)->first()`. `Customer` IS in
     * `config/tenancy.php`'s `scoped_models`, which is exactly why it looked safe: on a storefront
     * request the default guard is `web` with nobody in it, so `StoreScope::resolveTenant()` resolves
     * no tenant and `null_tenant => 'open'` adds no predicate at all. Another merchant's shopper
     * holding the same six-digit code was credited.
     *
     * THE FIXTURE GIVES THE SAME CODE TO BOTH STORES, which is the only arrangement that can tell
     * the two readings apart.
     */
    public function test_a_referrer_in_another_store_is_never_credited(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $foreignReferrer = $this->customer(self::OTHER_STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);

        $amount = ReferralRewards::grantFor($this->order(self::STORE, 250.0), $buyer);

        $this->assertSame(
            0.0,
            $amount,
            "a referral code belonging to ANOTHER store's shopper was honoured, so one merchant's "
            . "order paid another merchant's customer"
        );

        $this->assertSame(
            0.0,
            $this->balanceOf($foreignReferrer),
            "the foreign customer's balance moved, which is a cross-tenant money write"
        );

        // AND THE CONTROL: the same code in the RIGHT store is honoured, so the refusal above is
        // not "this fixture never rewards anybody".
        $ownReferrer = $this->customer(self::STORE, code: 111111);
        $secondBuyer = $this->customer(self::STORE, code: 333333, usedCode: 111111);

        $this->assertSame(25.0, ReferralRewards::grantFor($this->order(self::STORE, 250.0), $secondBuyer));
        $this->assertSame(25.0, $this->balanceOf($ownReferrer));
    }

    /**
     * DEFECT 2 — "HAS THIS BUYER ALREADY EARNED?" WAS ALSO CROSS-TENANT.
     *
     * The vendored writer asked whether this BUYER had ever produced a transaction at all, with no
     * store predicate, on a table that is NOT in `scoped_models`. So whether a shopper's referred
     * order was rewarded depended on which tenant happened to hold a row with the same
     * `customers.id`.
     *
     * **THIS CASE NOW PINS THE TENANCY HALF ONLY, which is the half that was a defect.** Its
     * original form also asserted that a SECOND order by the same buyer is rewarded, and that half
     * is a monetary POLICY rather than a defect fix — the owner question `J380`. It moved to
     * {@see self::test_a_second_referred_order_by_the_same_buyer_is_not_rewarded_again}, which
     * carries the original reasoning verbatim and the reason it was withdrawn. What is asserted
     * here is that a row in ANOTHER store naming the same buyer id neither blocks nor admits this
     * store's reward — which is what the store predicate buys, whatever the frequency policy turns
     * out to be.
     */
    public function test_another_tenants_row_for_the_same_buyer_id_does_not_decide_this_reward(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);

        /*
         * A log row in the OTHER store whose `company_id` is this buyer's id. The vendored question
         * -- "has this buyer ever earned?" -- would have found it and refused this store's reward.
         * `affiliate_transactions` is in no `scoped_models` entry, so no scope touches it.
         */
        DB::table('affiliate_transactions')->insert([
            'company_id' => $buyer->id,
            'order_id' => 424242,
            'product_order_id' => 424242,
            'final_price' => 999.0,
            'commission' => 10,
            'affiliate_code' => 111111,
            'store_id' => self::OTHER_STORE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            10.0,
            ReferralRewards::grantFor($this->order(self::STORE, 100.0), $buyer),
            "another tenant's log row naming the same `customers.id` decided this store's reward. "
            . '`affiliate_transactions` is in no global scope and `company_id` is a bare integer, '
            . 'so the question has to state the store.'
        );

        $this->assertSame(10.0, $this->balanceOf($referrer));
    }

    /** AND THE SAME ORDER IS REWARDED ONCE, however many times confirmation runs. */
    public function test_the_same_order_is_rewarded_once(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 100.0);

        $this->assertSame(10.0, ReferralRewards::grantFor($order, $buyer));
        $this->assertSame(
            0.0,
            ReferralRewards::grantFor($order, $buyer),
            'the same order paid a commission twice. Seven call sites reach this path and a gateway '
            . 'return can arrive more than once.'
        );

        $this->assertSame(10.0, $this->balanceOf($referrer));
        $this->assertSame(1, (int) DB::table('affiliate_transactions')->count());
    }

    /**
     * AND THE SAME ORDER IS REWARDED ONCE **WHEN THE FREQUENCY ALLOWS A SECOND ORDER**, which is
     * the only reading in which the per-order guard can fail at all.
     *
     * ADDED BECAUSE A MUTATION SURVIVED — and because of *which* mutation. Deleting the
     * `$already` guard entirely passed the case above, and for a reason CLAUDE.md's own trap list
     * names: *"a check that can never disagree with the one before it is a trap, not depth: it
     * cannot fail a test."* At the shipped frequency of ONE, `$rewardedAlready >= 1` refuses the
     * replay whether or not `$already` exists, so the two questions are indistinguishable and the
     * case above measures the `J380` limb rather than the idempotence guard it names.
     *
     * THE TWO SEPARATE AT A FREQUENCY OF TWO, which is a configuration the owner's own `J380`
     * options include and `test_the_owners_other_answers_are_reachable_by_configuration` already
     * drives: the buyer's SECOND ORDER is then payable, so only a PER-ORDER question can refuse a
     * replay of the FIRST one. Without it, one gateway return arriving twice pays the commission
     * twice and writes two log rows for one order — and seven call sites reach that path.
     */
    public function test_the_same_order_is_rewarded_once_even_when_the_frequency_allows_a_second(): void
    {
        $this->rule(self::STORE, percentage: 10);

        /* `J380`'s "first N orders" reading, N = 2, so a second ORDER would legitimately pay. */
        config(['referrals.rewarded_orders_per_referred_customer' => 2]);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 100.0);

        $this->assertSame(10.0, ReferralRewards::grantFor($order, $buyer));

        $this->assertSame(
            0.0,
            ReferralRewards::grantFor($order, $buyer),
            'the same order paid a commission twice. The frequency limb cannot refuse this — the '
            . 'buyer is allowed a second ORDER — so the per-(store, order) `$already` predicate is '
            . 'the only thing standing between one gateway return arriving twice and two payments '
            . 'for one order.'
        );

        $this->assertSame(10.0, $this->balanceOf($referrer));

        $this->assertSame(
            1,
            (int) DB::table('affiliate_transactions')->where('order_id', $order->id)->count(),
            'and `MKT-005`s «سجل حركات» still records ONE row per rewarded order'
        );
    }

    /**
     * DEFECT 2, THE OTHER HALF: ANOTHER STORE'S LOG ROW MUST NOT BLOCK THIS STORE'S REWARD.
     *
     * ADDED BECAUSE A MUTATION SURVIVED. Dropping the store predicate from the "already rewarded"
     * question passed every case, because every fixture had one store and globally unique order ids.
     * The realistic shape is the one driven here: `affiliate_transactions` is in NO global scope and
     * its `order_id` is a bare integer, so another tenant's row carrying the same number is exactly
     * what a predicate-less question finds.
     *
     * THE ROW IS INSERTED DIRECTLY rather than earned, so the case does not depend on the other
     * store having a working referral programme -- which would make it a test of two things.
     */
    public function test_another_stores_log_row_does_not_block_this_reward(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        DB::table('affiliate_transactions')->insert([
            'company_id' => 1,
            'order_id' => $order->id,
            'product_order_id' => 1,
            'final_price' => 999.0,
            'commission' => 50,
            'affiliate_code' => 999999,
            'store_id' => self::OTHER_STORE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            25.0,
            ReferralRewards::grantFor($order, $buyer),
            "another store's referral log row blocked this store's commission. `affiliate_transactions` "
            . 'is in no global scope and `order_id` is a bare integer, so the question has to state '
            . 'the store.'
        );

        $this->assertSame(25.0, $this->balanceOf($referrer));
    }

    /**
     * AN ORDER THAT IS ALREADY CANCELLED OR RETURNED EARNS NOTHING, EVEN WHEN IT IS MARKED PAID.
     *
     * FOUND BY APPLYING THE PROJECT'S OWN AUTHORIZATION REVIEW TO THE PAYMENT-PREDICATE FIX RATHER
     * THAN BY A FAILURE, which is why it is written down. Moving the grant onto the
     * `payment_status` transition creates a case that did not exist before: ONE save can move both
     * columns, and `OrderObserver::updated()` reverses first and then grants — so a save that
     * writes `payment_status = Paid` together with `delivered_status = 2` reversed nothing (nothing
     * had been granted yet) and then **credited a commission on a cancelled order**. The old code
     * could not do this, because it granted at creation.
     *
     * THE GUARD IS THE PROJECT'S OWN SHARED PREDICATE and not a new rule: `SettledOrderRule` is
     * the single copy of *"have this order's goods been cancelled or returned?"*, and
     * `OrderFinancialService::markFinancialAsPaid()` already refuses the MERCHANT's wallet credit
     * on exactly that answer. Refusing the referrer's commission on the same answer is the same
     * decision applied to the same event, which is what `ARCH-002`'s *"no parallel accounting
     * system"* means in practice.
     *
     * IT COVERS BOTH READINGS OF "RETURNED", because `SettledOrderRule` does: `delivered_status`
     * in {2, 3} AND `return_price > 0`, which is the LINE-level return that leaves
     * `delivered_status` at 1 and is the one that actually moves the money.
     */
    public function test_an_order_that_is_already_settled_earns_nothing_even_when_marked_paid(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $cases = [
            'cancelled' => ['delivered_status' => \App\Support\Orders\FulfilmentStateMachine::STATE_CANCELLED],
            'order-level return' => ['delivered_status' => \App\Support\Orders\FulfilmentStateMachine::STATE_RETURN],
            'line-level return' => ['delivered_status' => 1, 'return_price' => 90.0],
        ];

        $i = 0;

        foreach ($cases as $what => $columns) {
            $i++;
            $referrer = $this->customer(self::STORE, code: 500000 + $i);
            $buyer = $this->customer(self::STORE, code: 600000 + $i, usedCode: 500000 + $i);
            $row = $this->order(self::STORE, 250.0, 'Pending');

            DB::table('orders')->where('id', $row->id)->update($columns + ['customer_id' => $buyer->id]);

            /*
             * ONE SAVE, BOTH COLUMNS — which is the shape that produced the defect. `Order` is
             * `Cachable`, so the model is re-read after the raw column write above.
             */
            $order = \App\Models\Order::query()->whereKey($row->id)->first();
            $order->payment_status = 'Paid';
            $order->save();

            $this->assertSame(
                0.0,
                $this->balanceOf($referrer),
                sprintf(
                    'a referral commission was credited on an order that was already %s. '
                    . '`SettledOrderRule::isSettled()` is the predicate '
                    . '`OrderFinancialService::markFinancialAsPaid()` already refuses the '
                    . "MERCHANT's own credit on, and the referrer's commission is the same "
                    . 'decision about the same event.',
                    $what
                )
            );
        }

        $this->assertSame(
            0,
            (int) DB::table('affiliate_transactions')->count(),
            'and no log row claims a commission on a settled order'
        );
    }

    /**
     * AND THE CONTROL: an order that is NOT settled still earns when it is marked Paid.
     *
     * Without this the case above passes against a guard that refuses every grant on the observer
     * path — which would silently restore the defect `GAP-1140` closed, from the other side.
     */
    public function test_an_unsettled_order_marked_paid_still_earns(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $row = $this->order(self::STORE, 250.0, 'Pending');

        DB::table('orders')->where('id', $row->id)->update([
            'customer_id' => $buyer->id,
            'delivered_status' => 1,
            'return_price' => 0,
        ]);

        $order = \App\Models\Order::query()->whereKey($row->id)->first();
        $order->payment_status = 'Paid';
        $order->save();

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            'a DELIVERED, unreturned, newly paid order earned nothing, so the settled-order guard '
            . 'is refusing everything rather than refusing a settled order'
        );
    }

    /*
     * =============================================================================================
     * HOW OFTEN DOES ONE REFERRAL PAY? — `J380`, UNRESOLVED, SHIPPED NARROW
     * =============================================================================================
     */

    /**
     * ONE REWARD PER REFERRED SHOPPER, which is the vendored frequency and the SHIPPED posture.
     *
     * THE ORIGINAL CASE ASSERTED THE OPPOSITE, and its reasoning is kept verbatim because the
     * change is a policy decision rather than a defect fix:
     *
     *   > *"A SECOND ORDER BY THE SAME BUYER IS REWARDED, which is the per-order reading the
     *   > schema records. The vendored writer asked whether this BUYER had ever earned anything at
     *   > all, so the first referred order a shopper ever placed was the only one rewarded."*
     *
     * WHY IT CHANGED. The per-order LOG is what the schema records, and that half stands. **How
     * often a referral PAYS is a monetary policy with an unbounded cost difference** — once per
     * referred shopper versus a percentage of every order they ever place, for ever, since
     * `used_affiliate_code` is permanent and nothing clears it. `J37` says *"Do not invent monetary
     * reward policies"*, and the recovered plan contains no frequency, cap, window or tier. An
     * independent review called this the largest money consequence in the change.
     *
     * SO IT IS ESCALATED AS `J380` AND THE NARROWER POSTURE SHIPS MEANWHILE — stated plainly here
     * because shipping the narrower one is ALSO a choice. It restores the frequency the product has
     * always had, with `J37`'s tenancy and arithmetic fixes kept, so it invents nothing; and the two
     * errors are not symmetric, because paying too rarely can be corrected while paying too often
     * is money already gone and `J310` exists precisely because the reversal often cannot retrieve
     * it. The full measurement, the four options with their cost shapes and the implementation cost
     * of each are in `docs/development/phase-5/PHASE-05-J380-REFERRAL-REWARD-FREQUENCY.md`.
     */
    public function test_a_second_referred_order_by_the_same_buyer_is_not_rewarded_again(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);

        $this->assertSame(
            25.0,
            ReferralRewards::grantFor($this->order(self::STORE, 250.0), $buyer),
            'premise: the first referred order earned nothing, so the refusal below cannot be told '
            . 'from a programme that pays nobody'
        );

        $this->assertSame(
            0.0,
            ReferralRewards::grantFor($this->order(self::STORE, 400.0), $buyer),
            'the referrer was paid a percentage of a SECOND order by the same shopper. How often a '
            . 'referral pays is the owner question `J380`; the shipped posture is once per referred '
            . 'shopper, which is what the product has always done.'
        );

        $this->assertSame(25.0, $this->balanceOf($referrer));

        $this->assertSame(
            1,
            (int) DB::table('affiliate_transactions')->where('store_id', self::STORE)->count(),
            'and exactly one log row, so `MKT-005`s «سجل حركات» still records one row per rewarded order'
        );
    }

    /** THE POLICY SHIPS UNSET, and unset means once. */
    public function test_the_reward_frequency_policy_ships_unset(): void
    {
        $this->assertNull(
            config('referrals.rewarded_orders_per_referred_customer'),
            'a reward frequency is configured in the shipped configuration. `J37` forbids inventing '
            . 'a monetary reward policy and the recovered plan contains no frequency at all, so the '
            . 'shipped value must be unset.'
        );

        $this->assertSame(1, ReferralRewards::rewardedOrdersPerReferredCustomer());
    }

    /**
     * AND THE OWNER'S OTHER ANSWERS ARE A CONFIGURATION CHANGE, NOT A SLICE — which is the claim
     * `J380`'s cost table makes, so it is asserted rather than promised.
     */
    public function test_the_owners_other_answers_are_reachable_by_configuration(): void
    {
        $this->rule(self::STORE, percentage: 10);

        // Option "the first N orders", N = 2.
        config(['referrals.rewarded_orders_per_referred_customer' => 2]);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);

        $this->assertSame(25.0, ReferralRewards::grantFor($this->order(self::STORE, 250.0), $buyer));
        $this->assertSame(25.0, ReferralRewards::grantFor($this->order(self::STORE, 250.0), $buyer));
        $this->assertSame(0.0, ReferralRewards::grantFor($this->order(self::STORE, 250.0), $buyer), 'the third order was rewarded under a limit of two');
        $this->assertSame(50.0, $this->balanceOf($referrer));

        // Option "every order for ever" — the posture that shipped before this change.
        config(['referrals.rewarded_orders_per_referred_customer' => PHP_INT_MAX]);

        $other = $this->customer(self::STORE, code: 333333);
        $buyer2 = $this->customer(self::STORE, code: 444444, usedCode: 333333);

        foreach ([1, 2, 3] as $ignored) {
            $this->assertSame(25.0, ReferralRewards::grantFor($this->order(self::STORE, 250.0), $buyer2));
        }

        $this->assertSame(75.0, $this->balanceOf($other), 'the unlimited reading is not reachable by configuration');
    }

    /** A ZERO OR NEGATIVE LIMIT IS REFUSED RATHER THAN READ AS "never". */
    public function test_a_zero_or_negative_frequency_is_refused_rather_than_read_as_never(): void
    {
        foreach ([0, -1, '0', 'nonsense', ''] as $value) {
            config(['referrals.rewarded_orders_per_referred_customer' => $value]);

            $this->assertSame(
                1,
                ReferralRewards::rewardedOrdersPerReferredCustomer(),
                sprintf(
                    'a frequency of %s was read as a limit. Zero would write no log row and credit '
                    . 'nothing, which looks to a referrer exactly like the programme being broken '
                    . '-- the same reasoning `rewardRule()` applies to a zero percentage.',
                    var_export($value, true)
                )
            );
        }
    }

    /**
     * `D-06` — AN UNSETTLED ORDER EARNS NOTHING, HOWEVER GOOD THE REWARD RULE IS.
     *
     * A FIFTH DEFECT, found by an independent review and measured over HTTP on the real web
     * checkout door (`ReferralCheckoutPaymentPredicateTest`): nothing in the earn path read
     * `payment_status`, so a cash-on-delivery order — which owner decision `D-06` records
     * `Pending` at creation precisely so that nothing is credited before cash arrives — paid a
     * referrer a percentage of money that had not arrived and need never arrive. Every other
     * premise here is satisfied: the rule is enabled, the stores agree, the code is somebody
     * else's, the order is worth 250.00.
     *
     * DRIVEN THROUGH BOTH SPELLINGS THE PRODUCT WRITES for "not settled", plus the unreadable
     * value, because `orders.payment_status` is free text and a word nobody taught the predicate
     * must not pay.
     */
    public function test_an_unsettled_order_earns_nothing_however_good_the_rule(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);

        foreach (['Pending', 'Unpaid', '', 'Authorized', 'refunded'] as $status) {
            $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);

            $this->assertSame(
                0.0,
                ReferralRewards::grantFor($this->order(self::STORE, 250.0, $status), $buyer),
                sprintf(
                    'an order whose payment_status is "%s" paid a referral commission. `D-06`: '
                    . 'nothing is credited before the money arrives.',
                    $status
                )
            );
        }

        $this->assertSame(0.0, $this->balanceOf($referrer));
        $this->assertSame(0, (int) DB::table('affiliate_transactions')->count());
    }

    /**
     * AND THE CONTROL, so the case above cannot pass against a predicate that refuses everything.
     *
     * Every spelling of "settled" this codebase really writes to the column, taken from the same
     * four arms `OrderFinancialService::normalizePaymentStatus()` maps to `'paid'`. `'succeeded'`
     * is the one that matters most: `PaymentStatusNormalizationTest` records that it was missing
     * from the normaliser for twenty gateways, so a predicate that only knew `'Paid'` would have
     * silently withheld the commission for nearly every gateway in the catalogue.
     */
    public function test_every_settled_spelling_the_product_writes_earns_the_commission(): void
    {
        $this->rule(self::STORE, percentage: 10);

        foreach (['Paid', 'paid', 'success', 'succeeded', 'Succeeded', 'completed'] as $i => $status) {
            $referrer = $this->customer(self::STORE, code: 300000 + $i);
            $buyer = $this->customer(self::STORE, code: 400000 + $i, usedCode: 300000 + $i);

            $this->assertSame(
                25.0,
                ReferralRewards::grantFor($this->order(self::STORE, 250.0, $status), $buyer),
                sprintf(
                    'an order whose payment_status is "%s" earned nothing. That spelling IS a '
                    . 'settled order in this codebase -- `OrderFinancialService` credits the '
                    . 'merchant wallet for it -- so withholding the commission would be the '
                    . 'payment predicate deleting the reward rather than deferring it.',
                    $status
                )
            );

            $this->assertSame(25.0, $this->balanceOf($referrer));
        }
    }

    /** DEFECT 4 — A SHOPPER COULD REFER THEMSELVES, which is a discount nobody approved. */
    public function test_a_shopper_cannot_refer_themselves(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $buyer = $this->customer(self::STORE, code: 111111, usedCode: 111111);

        $this->assertSame(
            0.0,
            ReferralRewards::grantFor($this->order(self::STORE, 250.0), $buyer),
            'a shopper who arrived with their OWN referral code was paid a percentage of their own '
            . 'order'
        );

        $this->assertSame(0.0, $this->balanceOf($buyer));
    }

    /** A buyer with no referral code earns nobody anything, and writes no log row. */
    public function test_a_buyer_with_no_code_rewards_nobody(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 0);

        $this->assertSame(0.0, ReferralRewards::grantFor($this->order(self::STORE, 250.0), $buyer));
        $this->assertSame(0, (int) DB::table('affiliate_transactions')->count());
    }

    /**
     * AN ORDER WHOSE STORE DISAGREES WITH THE BUYER'S REWARDS NOBODY, rather than picking a side.
     *
     * THE SECOND REFERRER IS WHAT MAKES THIS CASE MEASURE WHAT IT NAMES, and it was added after the
     * mutation that drops the buyer/order store comparison SURVIVED — a mutation that had never
     * been measured at all, because its anchor had been stale since the group was written.
     *
     * With only ONE store holding the code, `referrerFor()`'s own store predicate refuses second
     * and the comparison above it can be deleted without changing any answer: two checks that
     * cannot disagree, which CLAUDE.md names as a trap rather than as depth. The shape that
     * separates them is a referrer holding the SAME SIX DIGITS in the OTHER store — which needs no
     * privilege, since `affiliate_code` carries no unique index and the vendored backfill rolls
     * `rand(100000, 999999)` with only a cross-tenant existence check. Without the comparison, a
     * buyer of this store placing an order in that one credits THAT store's holder of the code.
     */
    public function test_an_order_from_another_store_rewards_nobody(): void
    {
        $this->rule(self::STORE, percentage: 10);
        $this->rule(self::OTHER_STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);

        /* The same six digits in the other store, which is a collision and not a privilege. */
        $foreignHolder = $this->customer(self::OTHER_STORE, code: 111111);

        $this->assertSame(
            0.0,
            ReferralRewards::grantFor($this->order(self::OTHER_STORE, 250.0), $buyer),
            "an order belonging to another store credited this store's referrer"
        );

        $this->assertSame(0.0, $this->balanceOf($referrer));

        $this->assertSame(
            0.0,
            $this->balanceOf($foreignHolder),
            'the order was priced in the OTHER store, so dropping the buyer/order comparison '
            . "resolved that store's holder of the code and credited them for an order placed by a "
            . 'shopper of this one. The buyer and the order must belong to one store, because a '
            . 'referral is a relationship between two shoppers of one store.'
        );

        $this->assertSame(
            0,
            (int) DB::table('affiliate_transactions')->count(),
            'and no log row records a commission across the boundary'
        );
    }

    /** A code nobody holds rewards nobody, and leaves no half-written state. */
    public function test_an_unknown_code_rewards_nobody(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 999999);

        $this->assertSame(0.0, ReferralRewards::grantFor($this->order(self::STORE, 250.0), $buyer));
        $this->assertSame(0, (int) DB::table('affiliate_transactions')->count());
    }

    /*
     * =============================================================================================
     * `MKT-006` — «عكس المكافآت عند الإلغاء والاسترداد»
     * =============================================================================================
     */

    /** THE REVERSAL TAKES BACK WHAT WAS GRANTED, and the amount is recomputed from the log. */
    public function test_a_cancellation_reverses_the_commission(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        $this->assertSame(25.0, ReferralRewards::grantFor($order, $buyer), 'premise: nothing was granted');

        $this->assertSame(25.0, ReferralRewards::reverseFor($order, 'cancelled'));
        $this->assertSame(0.0, $this->balanceOf($referrer));

        $this->assertTrue(
            AuditLog::query()->where('action', ReferralRewards::REVERSED)->exists(),
            '`MKT-006` reversed a reward and left no trail'
        );
    }

    /**
     * THE LOG ROW SURVIVES THE REVERSAL — `MKT-005` requires a transaction log.
     *
     * A log that erases its own entries when they are undone cannot answer what happened, and the
     * vendored module's own screens read that table.
     */
    public function test_the_reversal_does_not_delete_the_log_row(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        ReferralRewards::grantFor($order, $buyer);
        ReferralRewards::reverseFor($order, 'refunded');

        $this->assertSame(
            1,
            (int) DB::table('affiliate_transactions')->where('order_id', $order->id)->count(),
            'the reversal deleted the log row, so «سجل حركات» cannot say the commission ever existed'
        );
    }

    /** IT IS IDEMPOTENT: a cancellation followed by a refund takes the commission back ONCE. */
    public function test_a_cancellation_and_a_refund_reverse_once(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        ReferralRewards::grantFor($order, $buyer);

        $this->assertSame(25.0, ReferralRewards::reverseFor($order, 'cancelled'));
        $this->assertSame(
            0.0,
            ReferralRewards::reverseFor($order, 'refunded'),
            'the commission was taken back twice. Both events fire in this codebase for one order, '
            . "so the referrer would end up owing money they never had."
        );

        $this->assertSame(0.0, $this->balanceOf($referrer));

        /*
         * THE TRAIL IS WHAT ACTUALLY PROVES THIS, AND THE FIRST VERSION OF THIS CASE DID NOT ASSERT
         * IT -- a mutation deleting the idempotence check SURVIVED. The reason is worth keeping:
         * with the policy unset the CLAMP masks the missing guard. A second reversal finds a zero
         * balance, recovers `min(25, 0) = 0`, and returns `0.0` -- so the return value and the
         * balance are both satisfied while the guard is gone. What a predicate-less second pass
         * DOES do is write a second trail entry and a bogus SHORTFALL of the whole commission,
         * which would read as money the platform had failed to recover when in fact it had.
         */
        $this->assertSame(
            1,
            AuditLog::query()
                ->where('action', ReferralRewards::REVERSED)
                ->where('subject_id', $order->id)
                ->count(),
            'the reversal ran twice. The clamp hides it in the balance, so the trail is the only '
            . 'thing that can see it.'
        );

        $this->assertFalse(
            AuditLog::query()->where('action', ReferralRewards::SHORTFALL)->exists(),
            'a second reversal recorded a shortfall for a commission that was fully recovered the '
            . 'first time, which reads as money the platform failed to recover'
        );
    }

    /**
     * AND WITH THE POLICY ON, A MISSING IDEMPOTENCE WOULD DOUBLE-DEBIT — the clamp no longer hides it.
     *
     * The companion to the case above: with `allow_negative_balance` set there is no clamp, so the
     * balance itself becomes the evidence. Both are kept because they fail for different reasons,
     * and the mutation group drives each.
     */
    public function test_with_negative_balances_allowed_a_double_reversal_does_not_double_debit(): void
    {
        config(['referrals.allow_negative_balance' => true]);

        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        ReferralRewards::grantFor($order, $buyer);

        $this->assertSame(25.0, ReferralRewards::reverseFor($order, 'cancelled'));
        $this->assertSame(0.0, ReferralRewards::reverseFor($order, 'refunded'));

        $this->assertSame(
            0.0,
            $this->balanceOf($referrer),
            'the commission was debited twice, so the referrer owes 25 they were never paid'
        );
    }

    /** Reversing an order that never earned anything does nothing and records nothing. */
    public function test_reversing_an_unrewarded_order_does_nothing(): void
    {
        $order = $this->order(self::STORE, 250.0);

        $this->assertSame(0.0, ReferralRewards::reverseFor($order, 'cancelled'));
        $this->assertFalse(AuditLog::query()->where('action', ReferralRewards::REVERSED)->exists());
    }

    /**
     * A FORGED `store_id` ON THE OBJECT PASSED IN CANNOT AIM THE REVERSAL AT ANOTHER TENANT.
     *
     * THE ORIGINAL REASONING, KEPT VERBATIM, BECAUSE IT WAS TRUE AND THE ASSERTIONS UNDER IT WERE
     * NOT THE ONES IT DESCRIBES:
     *
     *   > *"FOUND BY REVIEWING THIS CLASS AGAINST THE PROJECT'S AUTHORIZATION CHECKLIST, not by a
     *   > failure. `reverseFor()` is public and takes an object; its only caller today passes the
     *   > real model, so the values cannot differ — but the method DEBITS A PERSON'S BALANCE, and
     *   > "its only caller today" is a premise rather than a control. The store is therefore
     *   > re-read from the stored `orders` row, which a caller cannot choose."*
     *   >
     *   > *"THE FIXTURE AIMS AT A REAL COMMISSION IN ANOTHER STORE, so the case can fail: store B
     *   > has an earned commission, and the object claims store B while naming store A's order."*
     *
     * WHAT WAS WRONG, caught by an independent review. **The case asserted the opposite of what its
     * name claims.** It granted 25.00 to a referrer in store B, handed `reverseFor()` an object
     * naming store B's ORDER with store A's `store_id`, and then asserted 25.00 recovered and the
     * foreign referrer's balance at 0.00 — i.e. that the foreign tenant's commission **was**
     * reversed. Its own third assertion message admitted it (*"Here that is harmless because the
     * row and the object name the same order"*). The case was not vacuous — it killed its mutant —
     * but a reader skimming the suite concluded that cross-tenant aiming was refused, and it was
     * not: the re-read made the pair SELF-CONSISTENT, which is a different property.
     *
     * SO THE CLAIM IS NOW TRUE RATHER THAN THE NAME CORRECTED. A `store_id` on the object that
     * DISAGREES with the order row's is refused outright, so aiming the reversal at another tenant
     * by saying so returns 0.00 and leaves that tenant's referrer untouched — which is what the
     * name always promised. The honest limit is stated in `reverse()`'s own docblock: this is an
     * internal service with no principal, so it is a consistency refusal and not an authorization
     * check, and a caller that claims NO store is not refused for it.
     */
    public function test_a_forged_store_on_the_passed_order_cannot_reverse_another_tenants_commission(): void
    {
        $this->rule(self::OTHER_STORE, percentage: 10);

        $foreignReferrer = $this->customer(self::OTHER_STORE, code: 111111);
        $foreignBuyer = $this->customer(self::OTHER_STORE, code: 222222, usedCode: 111111);
        $foreignOrder = $this->order(self::OTHER_STORE, 250.0);

        $this->assertSame(
            25.0,
            ReferralRewards::grantFor($foreignOrder, $foreignBuyer),
            'premise: the other store earned no commission, so there is nothing to steal'
        );

        // An order in THIS store, handed over with the other store's id on it.
        $ownOrder = $this->order(self::STORE, 10.0);

        $forged = (object) [
            'id' => $foreignOrder->id,
            'store_id' => self::STORE,
        ];

        $this->assertSame(
            0.0,
            ReferralRewards::reverseFor($forged, 'cancelled'),
            "a caller naming another tenant's order with its own store_id reversed that tenant's "
            . 'commission. The object and the order row disagree about the store, which means '
            . 'something upstream has crossed a tenant, and this method DEBITS A PERSON\'S '
            . 'BALANCE.'
        );

        $this->assertSame(
            25.0,
            $this->balanceOf($foreignReferrer),
            "the foreign tenant's referrer was debited by a caller that chose the store"
        );

        $this->assertFalse(
            AuditLog::query()->where('action', ReferralRewards::REVERSED)->exists(),
            'and a refused reversal must leave no reversal record, or the trail claims a debit '
            . 'that did not happen'
        );

        $this->assertSame(0, (int) DB::table('affiliate_transactions')->where('order_id', $ownOrder->id)->count());
    }

    /**
     * AND THE CONTROL, so the refusal above is not "refuse every reversal".
     *
     * The same object, with the store it really belongs to, still reverses. Without this the case
     * above passes against a method that returns 0.00 unconditionally — which would silently
     * disable `MKT-006` altogether.
     */
    public function test_a_truthful_store_on_the_passed_object_still_reverses(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        ReferralRewards::grantFor($order, $buyer);

        $truthful = (object) ['id' => $order->id, 'store_id' => self::STORE];

        $this->assertSame(25.0, ReferralRewards::reverseFor($truthful, 'cancelled'));
        $this->assertSame(0.0, $this->balanceOf($referrer));
    }

    /**
     * A CALLER THAT CLAIMS NO STORE AT ALL IS NOT REFUSED FOR IT, and that is the deliberate shape.
     *
     * `reverseForOrderId()` exists for `OrderRefundObserver`, whose row names its order by a bare
     * integer. Asserting nothing about the store is not the same as asserting a wrong one: the
     * store is then taken entirely from the order row, which is the original guarantee.
     */
    public function test_a_reversal_by_order_id_alone_takes_the_store_from_the_order_row(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        ReferralRewards::grantFor($order, $buyer);

        $this->assertSame(25.0, ReferralRewards::reverseForOrderId((int) $order->id, 'refunded'));
        $this->assertSame(0.0, $this->balanceOf($referrer));
    }

    /** AND A WRONG STORE PASSED TO THAT ENTRY POINT IS REFUSED THE SAME WAY. */
    public function test_a_reversal_by_order_id_with_a_foreign_store_is_refused(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        ReferralRewards::grantFor($order, $buyer);

        $this->assertSame(
            0.0,
            ReferralRewards::reverseForOrderId((int) $order->id, 'refunded', self::OTHER_STORE),
            'a caller naming the wrong store for a real order still reversed it'
        );

        $this->assertSame(25.0, $this->balanceOf($referrer));
    }

    /*
     * =============================================================================================
     * THE ONE MONETARY QUESTION THE PLAN DOES NOT ANSWER — `J310`
     * =============================================================================================
     */

    /** THE POLICY SHIPS UNSET and the conservative reading is the clamp. */
    public function test_the_negative_balance_policy_ships_unset(): void
    {
        $this->assertNull(
            config('referrals.allow_negative_balance'),
            'a negative-balance policy is configured in the shipped configuration. `J37` forbids '
            . 'inventing a monetary reward policy and the recovered plan does not answer this.'
        );

        $this->assertFalse(ReferralRewards::negativeBalanceAllowed());
    }

    /**
     * A REVERSAL LARGER THAN WHAT THE REFERRER IS STILL OWED CLAMPS, AND THE SHORTFALL IS RECORDED.
     *
     * THE ORIGINAL REASONING, KEPT VERBATIM BECAUSE ITS PREMISE WAS A STATE THE PRODUCT CANNOT
     * PRODUCE:
     *
     *   > *"The balance is reduced between the grant and the reversal, which is what a payout does.
     *   > The recorded shortfall is the evidence `J310` needs: without it a clamped reversal and a
     *   > complete one are the same row and nobody can tell what the policy gap has cost."*
     *
     * WHAT WAS WRONG WITH IT, found by an independent review and then measured. **A payout does NOT
     * reduce that balance.** Censused across the whole repository: `customers.commission_amount` is
     * written by exactly two statements, both in `ReferralRewards::credit()`. The vendored payout
     * approval (`ProductAffiliateController::requestedAmount()`) sets `transaction_orders.status =
     * 2` and *nothing else*; it and `requestedAmountSent()` and the module's own payout screen all
     * compute the referrer's real entitlement as `commission_amount − Σ(req_amount WHERE status =
     * 2)` at DISPLAY time. So the old fixture's
     * `Customer::...->update(['commission_amount' => 5.0])` simulated a write no code performs, and
     * the consequences ran both ways:
     *
     *   - the clamp **could not fire in production** for the case it was written for. A referrer
     *     paid in full still showed the full gross balance, so the reversal "recovered" the whole
     *     commission and wrote **no** shortfall row — which is precisely the `J310` scenario, so
     *     that ledger would have read *zero shortfall while the money was gone*;
     *   - and the conservative reading was protecting a gross counter rather than the number that
     *     represents money owed, which DOES go negative.
     *
     * SO THE PREMISE IS NOW THE PRODUCT'S OWN: the payout is approved the way the merchant approves
     * one, by the `transaction_orders` row the vendored controller writes, and the clamp is
     * measured against `commission_amount − paid out`. `transaction_orders.status = 2` is not a
     * guess either — it is the value `requestedAmount()` writes on accept and the one all three
     * vendored readers sum on.
     *
     * MEASURED, same fixture, before and after the fix: 20.00 of the 25.00 already paid out →
     * before, recovered **25.00**, balance **0.00**, shortfall row **absent**; after, recovered
     * **5.00**, balance **20.00** (the gross counter keeps what has left), shortfall row **20.00**.
     */
    public function test_a_reversal_larger_than_the_balance_clamps_and_records_the_shortfall(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        $this->assertSame(25.0, ReferralRewards::grantFor($order, $buyer));

        // The referrer has been paid 20 of the 25, the way the merchant pays one.
        $this->approvedPayout($referrer, 20.0);

        $this->assertSame(
            5.0,
            ReferralRewards::reverseFor($order, 'refunded'),
            'the reversal took back more than the referrer was still owed, so their NET '
            . 'entitlement went negative with no policy authorising it. `commission_amount` is a '
            . 'gross counter that payouts never reduce: clamping against it clamps against a '
            . 'number that is not money owed.'
        );

        $this->assertSame(
            20.0,
            $this->balanceOf($referrer),
            'the gross counter was debited below what has already been paid out, which drives the '
            . 'entitlement the merchant screen prints negative and makes a further payout request '
            . 'impossible for ever'
        );

        $shortfall = AuditLog::query()
            ->where('action', ReferralRewards::SHORTFALL)
            ->where('subject_id', $order->id)
            ->first();

        $this->assertNotNull(
            $shortfall,
            'the un-recoverable 20.00 was forgiven in silence. `J37` forbids inventing a monetary '
            . 'policy, so the gap has to be written down rather than decided by a `min()`.'
        );

        /*
         * `new_values` is cast to an array on the model; it is NOT a JSON string here.
         *
         * AND THE FIGURES ARE COMPARED AS NUMBERS AND NOT AS TYPED VALUES, which is a fact about the
         * COLUMN and not laxness: `json_encode(20.0)` is `20`, so a whole amount round-trips through
         * a JSON column as an integer whatever PHP put in. An `assertSame(20.0, ...)` here fails
         * against a correct reversal, which is a test asserting the storage format rather than the
         * money.
         */
        $values = (array) $shortfall->new_values;

        $this->assertSame(20.0, (float) ($values['shortfall'] ?? null), 'the recorded shortfall is wrong');
        $this->assertSame(25.0, (float) ($values['granted'] ?? null));
        $this->assertSame(5.0, (float) ($values['recovered'] ?? null));
    }

    /**
     * `J310` ITSELF, WHICH THE OLD FIXTURE COULD NOT REACH: THE REFERRER HAS BEEN PAID IN FULL.
     *
     * This is the scenario the shortfall action exists to count, and the one the shipped code got
     * silently wrong. Before the fix the gross counter still read 25.00, so `min()` found the whole
     * commission "available", recovered it, and wrote **no shortfall row at all** — so the ledger
     * `J310` is to be decided on would have reported a shortfall of zero while 25.00 had already
     * left the platform. The debit also drove the referrer's printed entitlement to −25.00.
     */
    public function test_a_referrer_paid_in_full_records_the_whole_commission_as_a_shortfall(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        $this->assertSame(25.0, ReferralRewards::grantFor($order, $buyer));

        $this->approvedPayout($referrer, 25.0);

        $this->assertSame(
            0.0,
            ReferralRewards::reverseFor($order, 'refunded'),
            'the money had already been paid out, so there was nothing left to recover -- and the '
            . 'reversal reported that it had recovered all of it'
        );

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            'the gross counter was debited for money that had already left, so the entitlement '
            . 'the payout screen prints is now -25.00'
        );

        $shortfall = AuditLog::query()
            ->where('action', ReferralRewards::SHORTFALL)
            ->where('subject_id', $order->id)
            ->first();

        $this->assertNotNull(
            $shortfall,
            'THE `J310` LEDGER READ ZERO WHILE THE MONEY WAS GONE. The shortfall action is, by its '
            . "own docblock, the sole evidence behind that owner question: \"without it, a clamped "
            . 'reversal and a complete one are the same row and nobody can tell how much money the '
            . 'policy gap has already cost".'
        );

        $values = (array) $shortfall->new_values;

        // Compared as numbers: see the note in the clamp case on `json_encode(25.0)`.
        $this->assertSame(25.0, (float) ($values['shortfall'] ?? null));
        $this->assertSame(0.0, (float) ($values['recovered'] ?? null));
        $this->assertSame(25.0, (float) ($values['paid_out'] ?? null), 'the record does not say how much had left');
    }

    /**
     * A PENDING OR REJECTED PAYOUT REQUEST IS NOT MONEY THAT HAS LEFT.
     *
     * The vocabulary is the vendored controller's and is measured rather than assumed:
     * `requestedAmountStore()` raises a request with `status = 1`, `requestedAmount()` writes `0`
     * on both of its rejection arms and `2` on accept, and `requestCancel()` DELETES the row. All
     * three vendored readers sum on `status = 2` alone, so the first-party reader does too — a
     * wider reading would clamp a legitimate reversal against money nobody has been paid, which is
     * the opposite error and just as much a money defect.
     */
    public function test_a_payout_that_was_only_requested_or_rejected_does_not_clamp_the_reversal(): void
    {
        $this->rule(self::STORE, percentage: 10);

        foreach ([0 => 'rejected', 1 => 'requested'] as $status => $what) {
            $referrer = $this->customer(self::STORE, code: 111100 + $status);
            $buyer = $this->customer(self::STORE, code: 222200 + $status, usedCode: 111100 + $status);
            $order = $this->order(self::STORE, 250.0);

            ReferralRewards::grantFor($order, $buyer);
            $this->approvedPayout($referrer, 25.0, $status);

            $this->assertSame(
                25.0,
                ReferralRewards::reverseFor($order, 'refunded'),
                sprintf(
                    'a payout request that was only %s clamped the reversal, so a reward that '
                    . 'could have been taken back was written off as a shortfall instead',
                    $what
                )
            );

            $this->assertSame(0.0, $this->balanceOf($referrer));
        }

        $this->assertFalse(
            AuditLog::query()->where('action', ReferralRewards::SHORTFALL)->exists(),
            'nothing was short, so no shortfall should be recorded'
        );
    }

    /** ANOTHER STORE'S PAYOUT TO THE SAME CUSTOMER ID DOES NOT CLAMP THIS STORE'S REVERSAL. */
    public function test_another_stores_payout_does_not_clamp_this_stores_reversal(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        ReferralRewards::grantFor($order, $buyer);

        // The same `req_user_id`, in the other tenant. `transaction_orders` is in no global scope.
        $this->approvedPayout($referrer, 25.0, store: self::OTHER_STORE);

        $this->assertSame(
            25.0,
            ReferralRewards::reverseFor($order, 'refunded'),
            "another tenant's payout row clamped this store's reversal. `transaction_orders` is in "
            . 'no `scoped_models` entry and `req_user_id` is a bare integer, so the question has '
            . 'to state the store.'
        );
    }

    /** AND WITH THE POLICY SWITCHED ON, the whole amount comes back and there is no shortfall. */
    public function test_with_negative_balances_allowed_the_whole_amount_is_reversed(): void
    {
        config(['referrals.allow_negative_balance' => true]);

        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        ReferralRewards::grantFor($order, $buyer);
        $this->approvedPayout($referrer, 20.0);

        $this->assertSame(
            25.0,
            ReferralRewards::reverseFor($order, 'refunded'),
            'with the policy on, the whole granted amount must come back'
        );

        $this->assertSame(0.0, $this->balanceOf($referrer), 'the gross counter did not move by the whole amount');

        $this->assertFalse(
            AuditLog::query()->where('action', ReferralRewards::SHORTFALL)->exists(),
            'nothing was short, so no shortfall should be recorded'
        );
    }

    /**
     * A REFERRER WHO IS GONE STILL LEAVES A RECORD, rather than a silent zero.
     *
     * THE PREMISE WAS A DELETE THE PRODUCT NEVER PERFORMS, and the original line is kept verbatim
     * because the correction is the point:
     *
     *   > `DB::table('customers')->where('id', $referrer->id)->delete();`
     *
     * That is a HARD delete. `Customer` uses `SoftDeletes` and `CustomerController::destroy()` is
     * `$customer->delete()`, flashed to the merchant as *"Customer archived successfully."* — so
     * the realistic "the referrer is gone" case is an ARCHIVE, and the archive case took the
     * MONEY branch rather than this one (see
     * {@see self::test_an_archived_referrer_is_not_a_referrer}). The hard-delete fixture therefore
     * tested a row state the product cannot produce, and left the one it can produce unmeasured.
     *
     * It is kept as a case — a row CAN go missing, by a direct database action or a future cascade,
     * and the shortfall record must still happen — but it is no longer the only reading, and the
     * archive is driven separately through the product's own verb.
     */
    public function test_a_missing_referrer_records_the_whole_amount_as_a_shortfall(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        ReferralRewards::grantFor($order, $buyer);

        DB::table('customers')->where('id', $referrer->id)->delete();

        $this->assertSame(0.0, ReferralRewards::reverseFor($order, 'refunded'));

        $shortfall = AuditLog::query()
            ->where('action', ReferralRewards::SHORTFALL)
            ->where('subject_id', $order->id)
            ->first();

        $this->assertNotNull(
            $shortfall,
            'a reward was granted, could not be taken back, and left no trace of either fact'
        );

        $values = (array) $shortfall->new_values;

        // Compared as a number: see the note in the clamp case on `json_encode(25.0)`.
        $this->assertSame(25.0, (float) ($values['shortfall'] ?? null));
    }

    /**
     * THE NO-REFERRER BRANCH IS IDEMPOTENT TOO, so a second settlement does not duplicate the
     * shortfall.
     *
     * THE DEFECT, found by an independent review. `reverse()` wrote a `SHORTFALL` row and returned
     * **without** a `REVERSED` row — and the idempotence check reads the `REVERSED` trail. Both
     * events fire in this codebase (a cancellation and then a refund of the same order, which
     * `test_a_cancellation_and_a_refund_reverse_once` exists for), so the method re-ran and wrote a
     * SECOND shortfall for the same commission. The ledger `J310` is to be decided on would then
     * over-state the policy gap by a whole commission per extra settlement.
     */
    public function test_a_second_settlement_does_not_duplicate_the_no_referrer_shortfall(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        ReferralRewards::grantFor($order, $buyer);

        DB::table('customers')->where('id', $referrer->id)->delete();

        ReferralRewards::reverseFor($order, 'cancelled');
        ReferralRewards::reverseFor($order, 'refunded');

        $this->assertSame(
            1,
            AuditLog::query()
                ->where('action', ReferralRewards::SHORTFALL)
                ->where('subject_id', $order->id)
                ->count(),
            'a second settlement of the same order wrote a second shortfall row for one commission, '
            . 'so the `J310` ledger over-states the policy gap by a whole commission per extra '
            . 'event. A cancellation followed by a refund is a real sequence here.'
        );
    }

    /**
     * THE DEBIT LANDS ON THE REFERRER WHO WAS ACTUALLY PAID, NOT ON WHOEVER HOLDS THE CODE NOW.
     *
     * THE SHARPER HALF OF THE SAME REVIEW FINDING. `affiliate_transactions` records the BUYER
     * (`company_id`) and the CODE (`affiliate_code`), and nothing anywhere on that row names the
     * credited referrer — that identity lived only in the `audit_logs` trail, which `reverse()` did
     * not read. So the referrer was re-resolved from the code at reversal time, and if the code had
     * changed hands the debit landed on **someone who was never paid**, while the person who was
     * paid kept the money.
     *
     * There is no unique index on `affiliate_code` and the vendored backfill rolls
     * `rand(100000, 999999)`, so a code changing hands needs no privilege — a collision or a
     * re-issue after an archive is enough. Constructed directly here, because the hand-over is the
     * premise and not the finding.
     *
     * THE FIX READS THE IDENTITY BACK FROM THE `GRANTED` TRAIL rather than adding a column, which
     * would diverge from the vendored schema (`GAP-962`'s reasoning, one column along).
     */
    public function test_the_reversal_debits_the_referrer_who_was_paid_not_the_current_code_holder(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $paid = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        $this->assertSame(25.0, ReferralRewards::grantFor($order, $buyer), 'premise: nothing was granted');
        $this->assertSame(25.0, $this->balanceOf($paid), 'premise: the wrong person was credited');

        /*
         * The code changes hands. Eloquent, because `Customer` is `Cachable` and a raw write would
         * leave every later model read serving the pre-write row -- the hazard CLAUDE.md measures.
         */
        Customer::withoutGlobalScope(\App\Scopes\StoreScope::class)
            ->whereKey($paid->id)
            ->update(['affiliate_code' => 999999]);

        $newHolder = $this->customer(self::STORE, code: 111111, balance: 40.0);

        $this->assertSame(
            25.0,
            ReferralRewards::reverseFor($order, 'refunded'),
            'the reversal did not act, so the assertions below cannot tell a refusal from a '
            . 'correctly aimed debit'
        );

        $this->assertSame(
            40.0,
            $this->balanceOf($newHolder),
            "the debit landed on the person who happens to hold the code NOW and was never paid "
            . 'for this order. Their own earnings were taken to pay for somebody else\'s refund.'
        );

        $this->assertSame(
            0.0,
            $this->balanceOf($paid),
            'and the person who WAS paid kept the commission'
        );
    }

    /*
     * =============================================================================================
     * AN ARCHIVED SHOPPER IS NOT A REFERRER — `withoutGlobalScopes()` DROPPED SOFT-DELETE TOO
     * =============================================================================================
     */

    /**
     * ARCHIVING A SHOPPER STOPS THEIR CODE EARNING.
     *
     * THE DEFECT, found by an independent review. `referrerFor()` and `credit()` both used
     * `Customer::withoutGlobalScopes()`, and `Customer` carries TWO global scopes: `StoreScope` AND
     * `SoftDeletingScope`. Their docblock argues ONLY for dropping the store scope (*"`StoreScope::
     * resolveTenant()` reads the DEFAULT guard... so no tenant resolves and `null_tenant => 'open'`
     * adds no predicate at all"*) — dropping soft-delete was **collateral**, and it is money:
     *
     *   - `commission_amount` kept accruing on a row the vendored shopper screen can never show,
     *     for a person who cannot log in to claim it;
     *   - and the reversal debited that archived row.
     *
     * THE FIX IS ONE TOKEN: `withoutGlobalScope(StoreScope::class)`, which states the store and
     * keeps soft-delete. The archive is driven through the product's own verb — `$customer->delete()`
     * — not through a raw `deleted_at` write, because what the merchant's screen does is the
     * question.
     */
    public function test_an_archived_referrer_is_not_a_referrer(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);

        // The merchant's own action: `CustomerController::destroy()` is `$customer->delete()`,
        // flashed as "Customer archived successfully."
        $referrer->delete();

        $this->assertNotNull(
            DB::table('customers')->where('id', $referrer->id)->value('deleted_at'),
            'PREMISE FAILED: the archive did not set `deleted_at`, so this case is not about soft '
            . 'deletion at all.'
        );

        $this->assertSame(
            0.0,
            ReferralRewards::grantFor($this->order(self::STORE, 250.0), $buyer),
            'an ARCHIVED shopper earned a commission. The merchant archived them, the vendored '
            . 'payout screen can never show the balance and the person cannot log in to claim it, '
            . 'so the money accrues on a row nobody can see or reach.'
        );

        $this->assertSame(0.0, $this->balanceOf($referrer));

        $this->assertSame(
            0,
            (int) DB::table('affiliate_transactions')->count(),
            'and no log row claims a commission for an archived referrer'
        );
    }

    /** AND THE REVERSAL DOES NOT DEBIT AN ARCHIVED ROW — it records the shortfall instead. */
    public function test_archiving_the_referrer_after_the_grant_records_a_shortfall_rather_than_debiting_them(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        $this->assertSame(25.0, ReferralRewards::grantFor($order, $buyer), 'premise: nothing was granted');

        $referrer->delete();

        $this->assertSame(
            0.0,
            ReferralRewards::reverseFor($order, 'refunded'),
            'the reversal debited an archived customer'
        );

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            'the archived row was debited. It is not a row the product can show or pay, so moving '
            . 'money on it is a write nobody can audit from any screen.'
        );

        $this->assertTrue(
            AuditLog::query()
                ->where('action', ReferralRewards::SHORTFALL)
                ->where('subject_id', $order->id)
                ->exists(),
            'a commission could not be taken back and nothing recorded that fact'
        );
    }

    /**
     * AND THE SECONDARY HALF: AN ARCHIVED CUSTOMER'S CODE CAN BE RE-ISSUED, AND THE LIVE HOLDER
     * MUST BE THE ONE WHO EARNS.
     *
     * The code generators ask `Customer::where('affiliate_code', $code)->exists()`, which DOES carry
     * `SoftDeletingScope` — so an archived customer's code is invisible to them and can be handed to
     * a live shopper. `referrerFor()`'s `orderBy('id')` then preferred the ARCHIVED row (it is
     * older), and the live holder earned nothing at all. Needs an RNG collision in the product; here
     * it is constructed directly, because the collision is the premise and not the finding.
     */
    public function test_a_live_holder_of_a_reissued_code_earns_rather_than_the_archived_one(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $archived = $this->customer(self::STORE, code: 111111);
        $archived->delete();

        // The same six digits, re-issued to a live shopper. The generator cannot see the archived row.
        $live = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);

        $this->assertSame(25.0, ReferralRewards::grantFor($this->order(self::STORE, 250.0), $buyer));

        $this->assertSame(
            25.0,
            $this->balanceOf($live),
            'the commission went to the ARCHIVED holder of the re-issued code rather than to the '
            . 'live one, because `orderBy(\'id\')` prefers the older row and the archived row was '
            . 'visible to the lookup'
        );

        $this->assertSame(0.0, $this->balanceOf($archived));
    }

    /** AN ARCHIVED BUYER EARNS THEIR REFERRER NOTHING EITHER, on the observer path. */
    public function test_an_archived_buyer_is_not_a_buyer_on_the_payment_transition(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);

        $row = $this->order(self::STORE, 250.0, 'Pending');
        DB::table('orders')->where('id', $row->id)->update(['customer_id' => $buyer->id]);

        $buyer->delete();

        $order = \App\Models\Order::query()->findOrFail($row->id);
        $order->payment_status = 'Paid';
        $order->save();

        $this->assertSame(
            0.0,
            $this->balanceOf($referrer),
            'an archived shopper\'s order settled and still paid a referral commission. The '
            . 'observer resolves the buyer from `orders.customer_id`, and that lookup must keep '
            . 'soft-delete for the same reason the referrer lookup does.'
        );
    }

    /*
     * =============================================================================================
     * `MKT-006` REACHES A REAL STATUS CHANGE — the wiring, not just the mechanism
     * =============================================================================================
     */

    /**
     * CANCELLING AN ORDER THROUGH THE MODEL REVERSES THE COMMISSION.
     *
     * The mechanism tests above call `reverseFor()` directly, which proves the arithmetic and proves
     * nothing about whether anything ever calls it — the shape the project skill names as a
     * mechanism *"written, tested and complete while nothing in production called it... a safety net
     * rolled up in the cupboard"*. This drives the ORDER, through Eloquent, so the observer is the
     * thing under test.
     *
     * `Order` IS `Cachable` AND IS NOT IN `scoped_models`, so the order is re-read raw as a premise
     * rather than trusted from the model instance.
     */
    public function test_cancelling_an_order_reverses_the_commission(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $row = $this->order(self::STORE, 250.0);

        $this->assertSame(25.0, ReferralRewards::grantFor($row, $buyer), 'premise: nothing was granted');

        $order = \App\Models\Order::query()->findOrFail($row->id);
        $order->delivered_status = \App\Support\Orders\FulfilmentStateMachine::STATE_CANCELLED;
        $order->save();

        $this->assertSame(
            0.0,
            $this->balanceOf($referrer),
            'cancelling the order left the commission on the referrer\'s balance. `MKT-006` is '
            . '«عكس المكافآت عند الإلغاء والاسترداد» and the mechanism is reached from nowhere.'
        );

        $this->assertTrue(AuditLog::query()->where('action', ReferralRewards::REVERSED)->exists());
    }

    /** A RETURN REVERSES IT TOO — the plan names both halves, and both are terminal states. */
    public function test_a_returned_order_reverses_the_commission(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $row = $this->order(self::STORE, 250.0);

        ReferralRewards::grantFor($row, $buyer);

        $order = \App\Models\Order::query()->findOrFail($row->id);
        $order->delivered_status = \App\Support\Orders\FulfilmentStateMachine::STATE_RETURN;
        $order->save();

        $this->assertSame(0.0, $this->balanceOf($referrer));
    }

    /**
     * AND A NON-TERMINAL STATUS CHANGE DOES NOT, which is the half that stops the observer being
     * "reverse on every save".
     *
     * Shipping an order is a status change and is not a cancellation; a reversal there would take a
     * commission back from a referrer whose referral completed perfectly.
     */
    public function test_shipping_an_order_does_not_reverse_the_commission(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $row = $this->order(self::STORE, 250.0);

        ReferralRewards::grantFor($row, $buyer);

        $order = \App\Models\Order::query()->findOrFail($row->id);
        $order->delivered_status = \App\Support\Orders\FulfilmentStateMachine::STATE_SHIPPED;
        $order->save();

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            'a non-terminal status change took the commission back'
        );

        $this->assertFalse(AuditLog::query()->where('action', ReferralRewards::REVERSED)->exists());
    }

    /**
     * AND A SAVE THAT DOES NOT TOUCH THE STATUS DOES NOTHING AT ALL.
     *
     * The observer runs on every order update in the application, so "it only acts on a transition"
     * has to be true of an unrelated write as well — otherwise the reversal's own idempotence is
     * the only thing standing between a referrer and an arbitrary number of debits.
     */
    public function test_an_unrelated_order_save_does_not_reverse_the_commission(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $row = $this->order(self::STORE, 250.0);

        ReferralRewards::grantFor($row, $buyer);

        $order = \App\Models\Order::query()->findOrFail($row->id);
        $order->product_order_id = (int) $row->product_order_id + 1;
        $order->save();

        $this->assertSame(25.0, $this->balanceOf($referrer));
    }

    /*
     * =============================================================================================
     * THE CACHE, WHICH IS WHY THE MONEY COLUMN IS WRITTEN THROUGH ELOQUENT
     * =============================================================================================
     */

    /**
     * AN ELOQUENT READ AFTER THE CREDIT SEES THE NEW BALANCE.
     *
     * `Customer` is `Cachable` and CLAUDE.md measures both directions: `Model::query()->increment()`
     * flushes, `DB::table()->increment()` does not and leaves Eloquent reads — route-model binding
     * included — serving the pre-write row for the rest of the process under `CACHE_STORE=array`.
     * A raw write here would show a referrer the balance they had before their commission.
     *
     * THE CACHE IS WARMED FIRST, which is the half that makes this a real test: an Eloquent read
     * BEFORE the write is what puts the stale row in the cache, and without it the read afterwards
     * is a cache miss and passes whichever writer was used.
     */
    public function test_an_eloquent_read_sees_the_credited_balance(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);

        // Warm the cache with the pre-write row.
        $this->assertSame(
            0.0,
            (float) Customer::withoutGlobalScopes()->findOrFail($referrer->id)->commission_amount,
            'premise: the balance was not zero before the credit'
        );

        ReferralRewards::grantFor($this->order(self::STORE, 250.0), $buyer);

        $this->assertSame(
            25.0,
            (float) Customer::withoutGlobalScopes()->findOrFail($referrer->id)->commission_amount,
            'an Eloquent read after the credit served the PRE-WRITE balance. The money column must '
            . 'be written through Eloquent, which flushes the model cache; `DB::table()` does not.'
        );

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            'premise: the raw table disagrees with the Eloquent read, so the assertion above is '
            . 'measuring the wrong thing'
        );
    }
}
