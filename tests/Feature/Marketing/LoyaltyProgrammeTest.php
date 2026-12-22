<?php

namespace Tests\Feature\Marketing;

use App\Models\Setting;
use App\Support\Loyalty\LoyaltyBalance;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Loyalty\LoyaltyProgramme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `MKT-005` — «نقاط ولاء». THE FIRST-PARTY LOYALTY PROGRAMME: RULES, BALANCE, EARN, REVERSE, REDEEM.
 * =================================================================================================
 *
 * {@see LoyaltyLedger} shipped as *an observer of record, not an authority*, and its own docblock
 * reports option (a) as an owner decision. The consequence that reasoning did not name is what this
 * file is about: on a platform where the vendored `RewardClubPoint` module is not installed — which
 * is this one, measured by `test_premise_...` below — **nothing earned points and nothing spent
 * them**, so the log recorded movements that could never occur.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ONE-AUTHORITY INVARIANT IS THE FIRST THING ASSERTED, IN BOTH DIRECTIONS
 * -------------------------------------------------------------------------------------------------
 *
 * The drift the ledger's author refused was two writers over one money-adjacent balance.
 * {@see LoyaltyProgramme} does not take that risk: it never touches `customers.total_club_point`, it
 * derives its balance from its own rows by `source`, and it refuses to operate at all where that
 * column exists. `test_the_programme_stands_down_where_the_vendored_balance_exists` drives the
 * column into existence and measures the refusal, which is the only way to prove the invariant
 * rather than assert the state the suite happens to be in.
 *
 * -------------------------------------------------------------------------------------------------
 * AND EVERY FIGURE IS A MONEY FIGURE
 * -------------------------------------------------------------------------------------------------
 *
 * Points are money the moment they are redeemed, so the cases below are written the way the
 * referral money cases are: exact amounts rather than "greater than zero", the reversal clamp driven
 * from both sides, and the redemption's debit and its coupon asserted as one transaction. A
 * redemption that wrote a coupon without its debit is free money; one that wrote the debit without
 * the coupon destroys a shopper's points.
 */
final class LoyaltyProgrammeTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = 8841;

    private const OTHER_STORE = 8842;

    private const SHOPPER = 551;

    private const OTHER_SHOPPER = 552;

    private int $nextOrderId = 8800;

    private function rules(int $storeId, array $overrides = []): LoyaltyProgramme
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
            $storeId,
            1,
            (bool) $values['enabled'],
            (float) $values['pointsPerUnit'],
            (float) $values['pointValue'],
            (int) $values['minRedeemPoints'],
            (int) $values['maxOrderSharePercent'],
            (int) $values['couponDays'],
        );
    }

    private function order(): int
    {
        return ++$this->nextOrderId;
    }

    /** A raw read of the ledger, because an assertion about a log must not go through a reader. */
    private function rows(int $storeId, int $customerId): array
    {
        return DB::table('loyalty_point_transactions')
            ->where('store_id', $storeId)
            ->where('customer_id', $customerId)
            ->orderBy('id')
            ->get()
            ->all();
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Premises
     * ---------------------------------------------------------------------------------------------
     */

    public function test_premise_the_ledger_exists_and_the_vendored_balance_does_not(): void
    {
        $this->assertTrue(Schema::hasTable('loyalty_point_transactions'),
            'the log is absent, so every movement below is a silent no-op and this file measures nothing');

        $this->assertFalse(LoyaltyBalance::available(),
            'the vendored balance column EXISTS in this suite, so the programme stands down and '
            . 'every case below passes vacuously. That is the premise, not a detail.');

        $this->assertTrue(LoyaltyProgramme::substrateAvailable());
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The one-authority invariant
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_programme_stands_down_where_the_vendored_balance_exists(): void
    {
        /*
         * THE COLUMN IS CREATED FOR THIS CASE, which is the only honest way to measure the
         * invariant: asserting it from a database that has never had the column proves nothing about
         * what happens when it does. The vendored migration adds exactly this.
         */
        $this->rules(self::STORE);

        Schema::table('customers', function ($table): void {
            $table->float('total_club_point', 15, 2)->default(0)->nullable();
        });

        $this->assertTrue(LoyaltyBalance::available(), 'the column was not created, so this case is void');
        $this->assertFalse(LoyaltyProgramme::substrateAvailable());

        $programme = LoyaltyProgramme::forStore(self::STORE);

        $this->assertTrue($programme->enabled, 'the merchant\'s saved toggle is unchanged; only the behaviour stands down');
        $this->assertFalse($programme->rewardsAnything(),
            'with the vendored module installed the first-party programme must reward nobody -- two '
            . 'writers over one balance is the drift the ledger was built to refuse');

        $this->assertSame(0.0, LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 500.0));
        $this->assertSame([], $this->rows(self::STORE, self::SHOPPER),
            'not one row may be written while the other authority is in place');
        $this->assertSame(0.0, LoyaltyProgramme::balanceFor(self::STORE, self::SHOPPER));
        $this->assertNull($programme->redeemFor(self::SHOPPER));
        $this->assertSame([], LoyaltyProgramme::historyFor(self::STORE, self::SHOPPER));

        Schema::table('customers', function ($table): void {
            $table->dropColumn('total_club_point');
        });
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The rules
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_shipped_state_rewards_nobody(): void
    {
        $programme = LoyaltyProgramme::forStore(self::STORE);

        $this->assertFalse($programme->enabled);
        $this->assertFalse($programme->rewardsAnything(),
            'policy decision 1: the programme ships off, because a default earn rate would be this '
            . 'project inventing a monetary reward policy');

        $this->assertSame(0.0, LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 1000.0));
        $this->assertSame([], $this->rows(self::STORE, self::SHOPPER));
    }

    public function test_the_defaults_are_the_forms_and_not_the_products(): void
    {
        /*
         * THE DISTINCTION THAT MAKES POLICY DECISION 1 TRUE. The defaults are real values -- a
         * merchant opening the form sees 1 point per unit pre-filled -- and they pay nothing,
         * because `rewardsAnything()` also requires the toggle.
         */
        $programme = LoyaltyProgramme::forStore(self::STORE);

        $this->assertSame(LoyaltyProgramme::DEFAULT_POINTS_PER_UNIT, $programme->pointsPerUnit);
        $this->assertSame(LoyaltyProgramme::DEFAULT_POINT_VALUE, $programme->pointValue);
        $this->assertSame(LoyaltyProgramme::DEFAULT_MIN_REDEEM, $programme->minRedeemPoints);
        $this->assertSame(LoyaltyProgramme::DEFAULT_MAX_ORDER_SHARE, $programme->maxOrderSharePercent);
        $this->assertSame(LoyaltyProgramme::DEFAULT_COUPON_DAYS, $programme->couponDays);
        $this->assertFalse($programme->rewardsAnything());
    }

    public function test_a_programme_that_earns_nothing_or_is_worth_nothing_rewards_nobody(): void
    {
        $this->rules(self::STORE, ['pointsPerUnit' => 0.0]);
        $this->assertFalse(LoyaltyProgramme::forStore(self::STORE)->rewardsAnything());

        $this->rules(self::STORE, ['pointsPerUnit' => 1.0, 'pointValue' => 0.0]);
        $this->assertFalse(LoyaltyProgramme::forStore(self::STORE)->rewardsAnything(),
            'points worth nothing are not a reward, however many a shopper collects');
    }

    public function test_the_rules_are_per_store(): void
    {
        $this->rules(self::STORE, ['pointsPerUnit' => 2.0]);

        $this->assertTrue(LoyaltyProgramme::forStore(self::STORE)->rewardsAnything());
        $this->assertFalse(LoyaltyProgramme::forStore(self::OTHER_STORE)->rewardsAnything(),
            'one merchant switching their programme on must not switch on another merchant\'s');
        $this->assertSame(2.0, LoyaltyProgramme::forStore(self::STORE)->pointsPerUnit);
        $this->assertSame(LoyaltyProgramme::DEFAULT_POINTS_PER_UNIT, LoyaltyProgramme::forStore(self::OTHER_STORE)->pointsPerUnit);
    }

    /** @dataProvider hostileSettings */
    public function test_a_setting_written_outside_the_form_is_clamped_on_read(string $name, string $value, string $property, $expected): void
    {
        /*
         * THE VALIDATOR IS NOT THE ONLY GUARD, AND IT CANNOT BE. A `settings` row can be written by
         * a console command, a seeder, or a merchant's own earlier version of this form; the clamp
         * on READ is what makes a hostile or stale value harmless at the point it is used.
         */
        Setting::putForStore($name, $value, self::STORE, 1);

        $programme = LoyaltyProgramme::forStore(self::STORE);

        $this->assertSame($expected, $programme->{$property});
    }

    public static function hostileSettings(): array
    {
        return [
            'a negative rate' => [LoyaltyProgramme::SETTING_POINTS_PER_UNIT, '-50', 'pointsPerUnit', 0.0],
            'an absurd rate' => [LoyaltyProgramme::SETTING_POINTS_PER_UNIT, '999999', 'pointsPerUnit', LoyaltyProgramme::MAX_POINTS_PER_UNIT],
            'a word' => [LoyaltyProgramme::SETTING_POINTS_PER_UNIT, 'lots', 'pointsPerUnit', LoyaltyProgramme::DEFAULT_POINTS_PER_UNIT],
            'an absurd point value' => [LoyaltyProgramme::SETTING_POINT_VALUE, '1e9', 'pointValue', LoyaltyProgramme::MAX_POINT_VALUE],
            'a zero minimum' => [LoyaltyProgramme::SETTING_MIN_REDEEM, '0', 'minRedeemPoints', 1],
            'a share over one hundred' => [LoyaltyProgramme::SETTING_MAX_ORDER_SHARE, '400', 'maxOrderSharePercent', 100],
            'a zero share' => [LoyaltyProgramme::SETTING_MAX_ORDER_SHARE, '0', 'maxOrderSharePercent', 1],
            'negative validity' => [LoyaltyProgramme::SETTING_COUPON_DAYS, '-1', 'couponDays', 1],
        ];
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Earning
     * ---------------------------------------------------------------------------------------------
     */

    public function test_an_order_earns_the_configured_rate_exactly(): void
    {
        $this->rules(self::STORE, ['pointsPerUnit' => 1.5]);

        $this->assertSame(374.99, LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 249.99),
            '1.5 points per unit on 249.99 is 374.985, i.e. 374.99 at the ledger column\'s two places');

        $this->assertSame(374.99, LoyaltyProgramme::balanceFor(self::STORE, self::SHOPPER));
    }

    public function test_the_movement_records_the_balance_either_side_of_it(): void
    {
        /*
         * «سجل حركات». The ledger's own reasoning: a log of bare deltas cannot answer a dispute from
         * one row. These are the FIRST-PARTY running balance, which is what `source` distinguishes.
         */
        $this->rules(self::STORE);

        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 100.0);
        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 50.0);

        $rows = $this->rows(self::STORE, self::SHOPPER);

        $this->assertCount(2, $rows);
        $this->assertSame(0.0, (float) $rows[0]->balance_before);
        $this->assertSame(100.0, (float) $rows[0]->balance_after);
        $this->assertSame(100.0, (float) $rows[1]->balance_before);
        $this->assertSame(150.0, (float) $rows[1]->balance_after);
        $this->assertSame(LoyaltyProgramme::SOURCE, $rows[0]->source);
        $this->assertSame(LoyaltyLedger::EARN, $rows[0]->kind);
    }

    public function test_one_order_earns_exactly_once_however_often_it_is_rewritten(): void
    {
        $this->rules(self::STORE);
        $orderId = $this->order();

        $this->assertSame(200.0, LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $orderId, 200.0));

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(0.0, LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $orderId, 200.0),
                'policy decision 3: `payment_status` is written from dozens of sites and a merchant '
                . 'can move an order out of and back into a paid state');
        }

        $this->assertSame(200.0, LoyaltyProgramme::balanceFor(self::STORE, self::SHOPPER));
        $this->assertCount(1, $this->rows(self::STORE, self::SHOPPER));
    }

    public function test_an_order_too_small_to_earn_a_point_writes_no_row(): void
    {
        /*
         * A ZERO MOVEMENT IS REFUSED BY THE LEDGER ITSELF, which would mean an exception from inside
         * a payment confirmation. The caller must not get that far: 0.001 of a point is not a
         * movement and is not recorded as one.
         */
        $this->rules(self::STORE, ['pointsPerUnit' => 0.001]);

        $this->assertSame(0.0, LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 1.0));
        $this->assertSame([], $this->rows(self::STORE, self::SHOPPER));
    }

    public function test_one_stores_points_are_not_another_stores(): void
    {
        $this->rules(self::STORE);
        $this->rules(self::OTHER_STORE);

        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 100.0);
        LoyaltyProgramme::earnForOrder(self::OTHER_STORE, self::SHOPPER, $this->order(), 900.0);

        $this->assertSame(100.0, LoyaltyProgramme::balanceFor(self::STORE, self::SHOPPER),
            'the same customer id exists in both stores in a shared database, and this model is in '
            . 'no `scoped_models` entry, so nothing narrows it but the written predicate');
        $this->assertSame(900.0, LoyaltyProgramme::balanceFor(self::OTHER_STORE, self::SHOPPER));
        $this->assertSame(0.0, LoyaltyProgramme::balanceFor(self::STORE, self::OTHER_SHOPPER));
    }

    public function test_the_vendored_observers_rows_are_not_counted_as_this_programmes(): void
    {
        /*
         * `source` IS LOAD-BEARING AND NOT DESCRIPTIVE. A `customer-observer` row describes the
         * VENDORED balance; summing both would invent a third figure that is neither balance. The
         * two kinds cannot coexist in one database by the invariant above, so this is defence in
         * depth -- and it is the assertion that makes the `source` predicate non-removable.
         */
        $this->rules(self::STORE);

        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 100.0);

        LoyaltyLedger::record(
            storeId: self::STORE,
            customerId: self::SHOPPER,
            kind: LoyaltyLedger::EARN,
            delta: 5000.0,
            balanceBefore: null,
            balanceAfter: null,
            source: \App\Observers\CustomerLoyaltyPointObserver::SOURCE,
        );

        $this->assertSame(100.0, LoyaltyProgramme::balanceFor(self::STORE, self::SHOPPER));
        $this->assertCount(1, LoyaltyProgramme::historyFor(self::STORE, self::SHOPPER));
        $this->assertSame(100.0, LoyaltyProgramme::summaryFor(self::STORE)['earned']);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Reversing
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_reversal_takes_back_what_the_order_earned(): void
    {
        $this->rules(self::STORE);
        $orderId = $this->order();

        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $orderId, 300.0);

        $this->assertSame(300.0, LoyaltyProgramme::reverseForOrder(self::STORE, self::SHOPPER, $orderId, 'cancelled'));
        $this->assertSame(0.0, LoyaltyProgramme::balanceFor(self::STORE, self::SHOPPER));

        $rows = $this->rows(self::STORE, self::SHOPPER);

        $this->assertCount(2, $rows, 'append-only: a reversal writes a compensating row and never edits history');
        $this->assertSame(LoyaltyLedger::ADJUST, $rows[1]->kind);
        $this->assertSame(-300.0, (float) $rows[1]->points_delta);
    }

    public function test_a_reversal_is_clamped_at_the_balance_and_records_the_shortfall(): void
    {
        /*
         * POLICY DECISION 5, DRIVEN FROM BOTH SIDES. A shopper who earned 120 and spent 100 cannot
         * be driven to -80: a negative balance is a debt this product has no mechanism to collect.
         */
        $this->rules(self::STORE, ['minRedeemPoints' => 10]);
        $orderId = $this->order();

        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $orderId, 120.0);

        $code = LoyaltyProgramme::forStore(self::STORE)->redeemFor(self::SHOPPER);
        $this->assertNotNull($code);
        $this->assertSame(0.0, LoyaltyProgramme::balanceFor(self::STORE, self::SHOPPER));

        // Earn 20 more on a different order, so there is something -- but not enough -- to take.
        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 20.0);

        $this->assertSame(20.0, LoyaltyProgramme::reverseForOrder(self::STORE, self::SHOPPER, $orderId, 'cancelled'),
            'only the 20 that remain may be taken');

        $this->assertSame(0.0, LoyaltyProgramme::balanceFor(self::STORE, self::SHOPPER));

        $rows = $this->rows(self::STORE, self::SHOPPER);
        $reversal = end($rows);

        $this->assertStringContainsString('short by 100', (string) $reversal->reason,
            'the shortfall must be recorded, or a merchant reading the log cannot tell a clamped '
            . 'reversal from a smaller order');
    }

    public function test_a_reversal_happens_once(): void
    {
        $this->rules(self::STORE);
        $orderId = $this->order();

        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $orderId, 100.0);
        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 500.0);

        $this->assertSame(100.0, LoyaltyProgramme::reverseForOrder(self::STORE, self::SHOPPER, $orderId, 'cancelled'));

        for ($i = 0; $i < 4; $i++) {
            $this->assertSame(0.0, LoyaltyProgramme::reverseForOrder(self::STORE, self::SHOPPER, $orderId, 'cancelled'),
                'a cancellation is written from several screens and an API; a second debit for one '
                . 'order would take a shopper\'s points twice');
        }

        $this->assertSame(500.0, LoyaltyProgramme::balanceFor(self::STORE, self::SHOPPER));
    }

    public function test_an_order_that_never_earned_is_not_reversed(): void
    {
        $this->rules(self::STORE);

        $this->assertSame(0.0, LoyaltyProgramme::reverseForOrder(self::STORE, self::SHOPPER, $this->order(), 'cancelled'));
        $this->assertSame([], $this->rows(self::STORE, self::SHOPPER));
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Redeeming
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_balance_below_the_merchants_floor_cannot_be_redeemed(): void
    {
        $this->rules(self::STORE, ['minRedeemPoints' => 500]);

        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 499.0);

        $programme = LoyaltyProgramme::forStore(self::STORE);
        $quote = $programme->quoteFor(self::SHOPPER);

        $this->assertFalse($quote['can_redeem']);
        $this->assertSame('below_minimum', $quote['reason']);
        $this->assertNull($programme->redeemFor(self::SHOPPER));

        $this->assertSame(0, DB::table('coupons')->where('store_id', self::STORE)->count());
        $this->assertSame(499.0, LoyaltyProgramme::balanceFor(self::STORE, self::SHOPPER),
            'a refused redemption must leave the balance untouched');
    }

    public function test_redeeming_debits_the_whole_balance_and_issues_one_coupon(): void
    {
        $this->rules(self::STORE, ['minRedeemPoints' => 100, 'pointValue' => 0.05, 'maxOrderSharePercent' => 25, 'couponDays' => 30]);

        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 400.0);

        $programme = LoyaltyProgramme::forStore(self::STORE);
        $code = $programme->redeemFor(self::SHOPPER);

        $this->assertNotNull($code);
        $this->assertStringStartsWith('LP-', $code);

        $this->assertSame(0.0, LoyaltyProgramme::balanceFor(self::STORE, self::SHOPPER));

        $coupon = DB::table('coupons')->where('store_id', self::STORE)->where('coupon_code', $code)->first();

        $this->assertNotNull($coupon, 'the debit happened and no coupon exists: a shopper\'s points were destroyed');
        $this->assertSame('flat', $coupon->coupon_type);
        $this->assertSame(20.0, (float) $coupon->discount_amount, '400 points at 0.05 is 20.00');
        $this->assertSame(1, (int) $coupon->coupon_limit, 'single use');
        $this->assertSame(1, (int) $coupon->coupon_limit_user);
        $this->assertSame(1, (int) $coupon->status);

        /*
         * THE SHARE RULE, STRUCTURALLY AND NOT IN THE PRICING PATH. 20.00 at a 25% ceiling means a
         * basket of at least 80 -- which the existing checkout enforces without one line of pricing
         * code changing. That is policy decision 4's whole argument, measured.
         */
        $this->assertSame(80, (int) $coupon->minimum_spend);

        $this->assertSame(
            now()->addDays(30)->toDateString(),
            \Illuminate\Support\Carbon::parse($coupon->coupon_expiry_date)->toDateString()
        );
    }

    public function test_the_minimum_basket_is_rounded_up_so_the_share_can_never_be_exceeded(): void
    {
        /*
         * `coupons.minimum_spend` IS AN `integer`. Rounding DOWN would let the configured share be
         * exceeded by up to one unit on every redemption, which is a money leak that no screen shows.
         * 333 points at 0.01 is 3.33; at a 50% ceiling the exact bound is 6.66, so the stored bound
         * must be 7 and not 6.
         */
        $this->rules(self::STORE, ['minRedeemPoints' => 1, 'pointValue' => 0.01, 'maxOrderSharePercent' => 50]);

        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 333.0);

        $code = LoyaltyProgramme::forStore(self::STORE)->redeemFor(self::SHOPPER);
        $coupon = DB::table('coupons')->where('coupon_code', $code)->first();

        $this->assertSame(3.33, (float) $coupon->discount_amount);
        $this->assertSame(7, (int) $coupon->minimum_spend);
    }

    public function test_the_redemption_is_recorded_as_a_redemption_and_names_its_code(): void
    {
        $this->rules(self::STORE, ['minRedeemPoints' => 1]);

        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 100.0);

        $code = LoyaltyProgramme::forStore(self::STORE)->redeemFor(self::SHOPPER);

        $rows = $this->rows(self::STORE, self::SHOPPER);
        $redemption = end($rows);

        $this->assertSame(LoyaltyLedger::REDEEM, $redemption->kind);
        $this->assertSame(-100.0, (float) $redemption->points_delta);
        $this->assertSame(0.0, (float) $redemption->balance_after);
        $this->assertStringContainsString((string) $code, (string) $redemption->reason,
            'a shopper disputing a redemption has to be able to find the code it became');
    }

    public function test_redeeming_twice_in_a_row_spends_the_balance_once(): void
    {
        $this->rules(self::STORE, ['minRedeemPoints' => 1]);

        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 100.0);

        $programme = LoyaltyProgramme::forStore(self::STORE);

        $this->assertNotNull($programme->redeemFor(self::SHOPPER));
        $this->assertNull($programme->redeemFor(self::SHOPPER), 'the second press has nothing to spend');

        $this->assertSame(1, DB::table('coupons')->where('store_id', self::STORE)->count());
        $this->assertSame(0.0, LoyaltyProgramme::balanceFor(self::STORE, self::SHOPPER));
    }

    /** Two presses at once: this one has seen the full balance when the other one spends it. */
    public function test_points_that_another_press_spent_meanwhile_are_not_spent_again(): void
    {
        $this->rules(self::STORE, ['minRedeemPoints' => 1]);
        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 100.0);
        $programme = LoyaltyProgramme::forStore(self::STORE);
        $theirs = null;

        DB::connection()->beforeStartingTransaction(function () use ($programme, &$theirs): void {
            if ($theirs === null) {
                $theirs = ''; // their press starts a transaction as well
                $theirs = $programme->redeemFor(self::SHOPPER);
            }
        });

        $this->assertNull($programme->redeemFor(self::SHOPPER));
        $this->assertNotEmpty($theirs, 'premise: the other press got its coupon');
        $this->assertSame([$theirs], DB::table('coupons')->where('store_id', self::STORE)->pluck('coupon_code')->all());
        $this->assertSame(0.0, LoyaltyProgramme::balanceFor(self::STORE, self::SHOPPER));
    }

    public function test_a_redemption_code_is_long_random_and_from_a_readable_alphabet(): void
    {
        /*
         * THE CODE IS A BEARER INSTRUMENT -- policy decision 4's stated residual -- so its entropy is
         * the mitigation. 12 characters from a 31-letter alphabet is about 59 bits, and the alphabet
         * excludes 0/O and 1/I/L so a shopper can read it to somebody.
         */
        $this->rules(self::STORE, ['minRedeemPoints' => 1]);

        $codes = [];

        for ($i = 0; $i < 5; $i++) {
            LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 100.0);
            $code = LoyaltyProgramme::forStore(self::STORE)->redeemFor(self::SHOPPER);

            $this->assertNotNull($code);
            $this->assertSame(15, strlen($code), 'LP- plus twelve characters');
            $this->assertMatchesRegularExpression('/^LP-[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{12}$/', $code);

            $codes[] = $code;
        }

        $this->assertCount(5, array_unique($codes), 'two redemptions produced the same code');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The merchant's figures
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_summary_adds_up_and_belongs_to_one_store(): void
    {
        $this->rules(self::STORE, ['minRedeemPoints' => 1]);
        $this->rules(self::OTHER_STORE, ['minRedeemPoints' => 1]);

        $cancelled = $this->order();

        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 500.0);
        LoyaltyProgramme::earnForOrder(self::STORE, self::OTHER_SHOPPER, $cancelled, 300.0);
        LoyaltyProgramme::earnForOrder(self::OTHER_STORE, self::SHOPPER, $this->order(), 9999.0);

        LoyaltyProgramme::forStore(self::STORE)->redeemFor(self::SHOPPER);
        LoyaltyProgramme::reverseForOrder(self::STORE, self::OTHER_SHOPPER, $cancelled, 'cancelled');

        $summary = LoyaltyProgramme::summaryFor(self::STORE);

        $this->assertSame(2, $summary['members']);
        $this->assertSame(800.0, $summary['earned']);
        $this->assertSame(500.0, $summary['redeemed']);
        $this->assertSame(300.0, $summary['reversed']);
        $this->assertSame(0.0, $summary['outstanding'], '800 earned, 500 spent, 300 taken back');
        $this->assertSame(1, $summary['redemptions']);

        $this->assertSame(9999.0, LoyaltyProgramme::summaryFor(self::OTHER_STORE)['earned'],
            'the other store\'s figures are its own');
    }

    public function test_the_outstanding_value_follows_the_current_rule(): void
    {
        $this->rules(self::STORE, ['pointValue' => 0.01]);

        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 1000.0);

        $this->assertSame(10.0, LoyaltyProgramme::summaryFor(self::STORE)['outstanding_value']);

        /*
         * AND LOWERING WHAT A POINT IS WORTH LOWERS IT IMMEDIATELY, which is the honest consequence
         * of converting points to money only at the moment they are spent. The guide article says
         * so in those words; this is the assertion behind that sentence.
         */
        $this->rules(self::STORE, ['pointValue' => 0.005]);

        $summary = LoyaltyProgramme::summaryFor(self::STORE);

        $this->assertSame(1000.0, $summary['outstanding'], 'points already earned are unchanged');
        $this->assertSame(5.0, $summary['outstanding_value']);
    }

    /**
     * A MOVEMENT THAT WAS NOT WRITTEN IS NOT REPORTED AS ONE — both directions, both kinds.
     *
     * `LoyaltyLedger::observe()` is the ledger's "never throw" door: it swallows a failed write,
     * reports it and answers `null`. Both of these methods used to return their intended figure
     * regardless -- and for this programme THE LEDGER IS THE BALANCE, since `balanceFor()` sums the
     * rows, so a swallowed write means nothing happened while the caller was handed a number.
     *
     * FOUND WHILE DRIVING THE REFUND REVERSAL'S FAILURE PATH, not by a failing test: no caller
     * reads either return value today (`OrderObserver` ignores both, measured), which is precisely
     * why it was worth correcting before one does. A merchant screen reporting "250 points awarded"
     * against a table with no such row is a figure nobody can reconcile.
     *
     * THE WRITE IS BROKEN BY RENAMING THE LEDGER'S `reason` COLUMN, which leaves
     * `LoyaltyLedger::available()` true -- it asks `Schema::hasTable` -- so the methods run in full
     * and the INSERT is what fails. The column is renamed back before the assertions so a failure
     * here cannot leave the schema broken for whatever runs next in the process.
     */
    public function test_a_movement_that_could_not_be_written_is_not_reported_as_one(): void
    {
        $this->rules(self::STORE);

        $earnOrder = $this->order();
        $reverseOrder = $this->order();

        $this->assertSame(
            100.0,
            LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $reverseOrder, 100.0),
            'PREMISE FAILED: the control earn did not happen, so the reversal below has nothing to '
            . 'take back and would answer 0.0 whatever this change did.'
        );

        DB::statement('ALTER TABLE loyalty_point_transactions RENAME COLUMN reason TO reason_broken');

        try {
            $earned = LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $earnOrder, 250.0);
            $reversed = LoyaltyProgramme::reverseForOrder(
                self::STORE,
                self::SHOPPER,
                $reverseOrder,
                'cancelled'
            );
        } finally {
            DB::statement('ALTER TABLE loyalty_point_transactions RENAME COLUMN reason_broken TO reason');
        }

        $this->assertSame(
            0.0,
            $earned,
            'an earn whose ledger row was not written must report nothing earned: the row IS the '
            . 'balance, so the shopper has no points and the caller was told they had 250.'
        );

        $this->assertSame(
            0.0,
            $reversed,
            'a reversal whose ledger row was not written must report nothing taken back: the '
            . 'points are still on the balance.'
        );

        $this->assertSame(
            100.0,
            LoyaltyProgramme::balanceFor(self::STORE, self::SHOPPER),
            'the balance must be exactly the one movement that really was written — neither the '
            . 'earn that failed nor the reversal that failed may have moved it.'
        );

        $this->assertCount(
            1,
            $this->rows(self::STORE, self::SHOPPER),
            'the table must hold the control movement alone.'
        );
    }

    public function test_an_absent_store_answers_nothing_rather_than_the_whole_platform(): void
    {
        $this->rules(self::STORE);
        LoyaltyProgramme::earnForOrder(self::STORE, self::SHOPPER, $this->order(), 100.0);

        foreach ([0, -1] as $storeId) {
            $this->assertFalse(LoyaltyProgramme::forStore($storeId)->rewardsAnything());
            $this->assertSame(0.0, LoyaltyProgramme::balanceFor($storeId, self::SHOPPER));
            $this->assertSame([], LoyaltyProgramme::historyFor($storeId, self::SHOPPER));
            $this->assertSame(0, LoyaltyProgramme::summaryFor($storeId)['members']);
            $this->assertSame(0.0, LoyaltyProgramme::earnForOrder($storeId, self::SHOPPER, $this->order(), 100.0));
        }
    }
}
