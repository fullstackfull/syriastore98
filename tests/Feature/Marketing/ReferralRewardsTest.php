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

    /** An order as the writer reads it: a plain object with the four fields it names. */
    private function order(int $storeId, float $finalPrice): object
    {
        $id = ++$this->nextOrderId;

        DB::table('orders')->insert([
            'id' => $id,
            'store_id' => $storeId,
            'product_order_id' => $id,
            'final_price' => $finalPrice,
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
     * DEFECT 2 — "HAS THIS BUYER ALREADY EARNED?" WAS ALSO CROSS-TENANT, AND WAS THE WRONG QUESTION.
     *
     * The vendored writer asked whether this BUYER had ever produced a transaction at all, with no
     * store predicate, on a table that is NOT in `scoped_models`. So the first referred order a
     * shopper ever placed was the only one rewarded — and whether it was rewarded at all depended on
     * which tenant happened to hold a row with the same `customers.id`.
     */
    public function test_a_second_referred_order_by_the_same_buyer_is_rewarded(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);

        $this->assertSame(10.0, ReferralRewards::grantFor($this->order(self::STORE, 100.0), $buyer));
        $this->assertSame(
            20.0,
            ReferralRewards::grantFor($this->order(self::STORE, 200.0), $buyer),
            "the buyer's SECOND referred order paid nothing. The guard is per ORDER, not per buyer: "
            . 'a referral programme that pays once per referred shopper for ever is a different '
            . 'policy from the one the schema records, and nobody chose it.'
        );

        $this->assertSame(30.0, $this->balanceOf($referrer));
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

    /** AN ORDER WHOSE STORE DISAGREES WITH THE BUYER'S REWARDS NOBODY, rather than picking a side. */
    public function test_an_order_from_another_store_rewards_nobody(): void
    {
        $this->rule(self::STORE, percentage: 10);
        $this->rule(self::OTHER_STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);

        $this->assertSame(
            0.0,
            ReferralRewards::grantFor($this->order(self::OTHER_STORE, 250.0), $buyer),
            "an order belonging to another store credited this store's referrer"
        );

        $this->assertSame(0.0, $this->balanceOf($referrer));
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
     * FOUND BY REVIEWING THIS CLASS AGAINST THE PROJECT'S AUTHORIZATION CHECKLIST, not by a
     * failure. `reverseFor()` is public and takes an object; its only caller today passes the real
     * model, so the values cannot differ — but the method DEBITS A PERSON'S BALANCE, and "its only
     * caller today" is a premise rather than a control. The store is therefore re-read from the
     * stored `orders` row, which a caller cannot choose.
     *
     * THE FIXTURE AIMS AT A REAL COMMISSION IN ANOTHER STORE, so the case can fail: store B has an
     * earned commission, and the object claims store B while naming store A's order.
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
            25.0,
            ReferralRewards::reverseFor($forged, 'cancelled'),
            'premise: the reversal did not act at all, so the assertion below cannot tell a '
            . 'predicate from a refusal'
        );

        $this->assertSame(
            0.0,
            $this->balanceOf($foreignReferrer),
            'the reversal acted on the store the OBJECT named rather than the store the ORDER ROW '
            . 'belongs to. Here that is harmless because the row and the object name the same '
            . 'order; what the re-read guarantees is that the store cannot be chosen by the caller.'
        );

        $this->assertSame(0, (int) DB::table('affiliate_transactions')->where('order_id', $ownOrder->id)->count());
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
     * A REVERSAL LARGER THAN THE BALANCE CLAMPS AT ZERO AND THE SHORTFALL IS RECORDED.
     *
     * The balance is reduced between the grant and the reversal, which is what a payout does. The
     * recorded shortfall is the evidence `J310` needs: without it a clamped reversal and a complete
     * one are the same row and nobody can tell what the policy gap has cost.
     */
    public function test_a_reversal_larger_than_the_balance_clamps_and_records_the_shortfall(): void
    {
        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        $this->assertSame(25.0, ReferralRewards::grantFor($order, $buyer));

        // The referrer has been paid 20 of the 25.
        Customer::withoutGlobalScopes()->whereKey($referrer->id)->update(['commission_amount' => 5.0]);

        $this->assertSame(
            5.0,
            ReferralRewards::reverseFor($order, 'refunded'),
            'the reversal took back more than the referrer had, so the balance went negative with '
            . 'no policy authorising it'
        );

        $this->assertSame(0.0, $this->balanceOf($referrer));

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

    /** AND WITH THE POLICY SWITCHED ON, the whole amount comes back and there is no shortfall. */
    public function test_with_negative_balances_allowed_the_whole_amount_is_reversed(): void
    {
        config(['referrals.allow_negative_balance' => true]);

        $this->rule(self::STORE, percentage: 10);

        $referrer = $this->customer(self::STORE, code: 111111);
        $buyer = $this->customer(self::STORE, code: 222222, usedCode: 111111);
        $order = $this->order(self::STORE, 250.0);

        ReferralRewards::grantFor($order, $buyer);
        Customer::withoutGlobalScopes()->whereKey($referrer->id)->update(['commission_amount' => 5.0]);

        $this->assertSame(
            25.0,
            ReferralRewards::reverseFor($order, 'refunded'),
            'with the policy on, the whole granted amount must come back'
        );

        $this->assertSame(-20.0, $this->balanceOf($referrer), 'the balance did not go negative');

        $this->assertFalse(
            AuditLog::query()->where('action', ReferralRewards::SHORTFALL)->exists(),
            'nothing was short, so no shortfall should be recorded'
        );
    }

    /** A REFERRER WHO IS GONE STILL LEAVES A RECORD, rather than a silent zero. */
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
