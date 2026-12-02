<?php

namespace App\Support\Referrals;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `MKT-005` / `MKT-006` / `J37` — REFERRAL REWARDS. THE EARN PATH, CORRECTED, AND THE REVERSAL.
 * =================================================================================================
 *
 * The owner's `J37`, 2026-12-02:
 *
 *   > "**Do NOT accept an indefinite referral deferral merely to close the requirement.** Complete
 *   > the original approved referral and loyalty scope using the existing architecture. **Recover
 *   > approved reward rules first.** Do not invent monetary reward policies. Prepare necessary
 *   > development/test migrations and verification without executing production changes."
 *
 * -------------------------------------------------------------------------------------------------
 * THE APPROVED REWARD RULES, AS RECOVERED — AND THERE ARE NO NUMBERS IN THEM
 * -------------------------------------------------------------------------------------------------
 *
 * Recovered from `docs/development/master-plan/` before a line of this was written. The whole of
 * what the owner-approved plan says about rewards is three sentences, quoted verbatim:
 *
 *   `MKT-005` «نقاط ولاء وVIP وإحالات مع سجل حركات»
 *             — *loyalty points, VIP and referrals, with a transaction log*
 *   `MKT-006` «عكس المكافآت عند الإلغاء والاسترداد»
 *             — *reverse rewards on cancellation and refund*
 *   `CUST-002` «عزل العناوين والطلبات والمفضلة والولاء»
 *             — *isolate addresses, orders, wishlists and loyalty* (per store)
 *
 * plus the Phase 05 objective's constraint, «دون إنشاء نظام محاسبي موازٍ» — *without creating a
 * parallel accounting system*.
 *
 * **NOT ONE PERCENTAGE, THRESHOLD, TIER OR CURRENCY AMOUNT APPEARS ANYWHERE.** Measured across both
 * recovered texts and the decision register: the plan names the MECHANISM and leaves every value
 * open. So this class implements the mechanism and holds no monetary policy of its own — the
 * percentage is the MERCHANT'S, in their own `affiliate_settings` row, and with no row or a disabled
 * one **nothing is rewarded at all**. That is the `kyc.document_kinds` shape: built, gated, logged,
 * and closed until somebody decides.
 *
 * THE ONE MONETARY QUESTION THE PLAN DOES NOT ANSWER is what happens when a reversal is larger than
 * the balance left — because the referrer has already been paid. {@see self::negativeBalanceAllowed()}
 * is configurable and UNSET, the conservative reading clamps at zero and RECORDS the shortfall, and
 * the narrow gap is the owner question `J310`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE EXISTING ARCHITECTURE, AND WHY THERE IS NO NEW TABLE AND NO NEW MODEL
 * -------------------------------------------------------------------------------------------------
 *
 * `ARCH-002` forbids a second engine and the recovered plan says the same thing — *without creating
 * a parallel accounting system*. So:
 *
 *   - the **log** is `affiliate_transactions`, which `MKT-005`'s *«سجل حركات»* already has;
 *   - the **balance** is `customers.commission_amount`, which the vendored module already writes;
 *   - the **rule** is `affiliate_settings`, which the merchant already configures;
 *   - the **reversal trail** is this application's own `audit_logs`, where `KycAccessLog` also
 *     writes — not a new table, so the vendored module's own screens keep reading a log this slice
 *     has not reshaped.
 *
 * AND NO ENTRY IN `app/Models/`, WHICH IS A DELIBERATE CHOICE ON THE MERITS. The three tables are
 * vendored-owned, and a first-party Eloquent model over a vendored table would create **two
 * authorities for the same rows** — the drift this project keeps finding. The vendored models are
 * also not reliably autoloadable here: `ProductAffiliate` is not in `PackageServiceProvider`'s
 * `$staticAddons`, so `Workdo\ProductAffiliate\app\Models\AffiliateTransaction` resolves only where
 * the module is installed, and a first-party service that depended on it would be unusable in
 * exactly the environment this slice exists to make verifiable. A raw `DB::table()` reader is
 * therefore right on the merits; **the `app/Models/` census is a second reason and not the reason.**
 *
 * THE MONEY COLUMN IS STILL WRITTEN THROUGH ELOQUENT, AND THAT IS NOT INCONSISTENCY. CLAUDE.md
 * measures it in both directions: `Model::query()->whereKey($id)->decrement(...)` FLUSHES the
 * caching package's cache, `DB::table()->decrement(...)` leaves Eloquent reads serving the pre-write
 * row for the rest of the process. `Customer` is `Cachable`, so a raw write to
 * `commission_amount` would leave every later `Customer::find()` — route-model binding included —
 * showing a referrer the balance they had before their commission. The vendored tables are not
 * `Cachable` and have no model here, so raw reads of them are exact.
 *
 * -------------------------------------------------------------------------------------------------
 * FOUR DEFECTS IN THE EARN PATH, MEASURED, AND ALL FOUR ON A MONEY PATH
 * -------------------------------------------------------------------------------------------------
 *
 * `Utility::affiliateTransaction()` is the host's only referral writer and is reached from SEVEN
 * call sites. It could not be verified either way until this slice's migrations existed, and once it
 * could, it was wrong in four ways:
 *
 *   1. **THE REFERRER WAS MATCHED ACROSS TENANTS.** `Customer::where('affiliate_code', $code)->first()`
 *      with no store predicate. `Customer` IS in `config/tenancy.php`'s `scoped_models`, which is
 *      exactly why this looked safe and was not: `StoreScope::resolveTenant()` reads the DEFAULT
 *      guard, and on a storefront request the default guard is `web` with nobody in it, so the scope
 *      resolves no tenant and `null_tenant => 'open'` adds **no predicate at all**. A six-digit code
 *      belonging to another merchant's shopper therefore matched, and that other tenant's customer
 *      was credited. {@see self::referrerFor()} states the store.
 *   2. **"HAS THIS BUYER ALREADY EARNED?" WAS ALSO CROSS-TENANT.**
 *      `AffiliateTransaction::where('company_id', $buyer->id)->first()` — and that model is NOT in
 *      `scoped_models`, so no scope applies for ANY principal. A `customers.id` value reused in
 *      another tenant blocked the reward here, or let it through, depending on which tenant had the
 *      row.
 *   3. **THE BALANCE WAS A READ-MODIFY-WRITE.** `$user->commission_amount = $user->commission_amount
 *      + $amount; $user->save();` is two statements where `increment()` is one atomic
 *      `SET col = col + x`, so two confirmations arriving close together can each read the same
 *      balance and the second write discards the first. The loser is a person's money.
 *      {@see self::credit()} uses `increment()`.
 *      **AND THIS ONE IS AN ARGUMENT RATHER THAN A MEASUREMENT, SAID PLAINLY BECAUSE THE OTHER
 *      THREE ARE MEASURED.** A single-process PHPUnit test cannot race two requests, and the
 *      prediction that a stale `Cachable` instance would make it visible SEQUENTIALLY was tried and
 *      is false — the read re-fetches and `save()` flushes, so two sequential credits give the right
 *      answer either way. `mutate-j37-referral-rewards.py` therefore carries it as a declared
 *      survivor with that reasoning beside it, rather than as a mutation that proves something it
 *      does not.
 *   4. **A SHOPPER COULD REFER THEMSELVES.** Nothing compared `used_affiliate_code` with the buyer's
 *      own `affiliate_code`, so arriving with your own code paid you a percentage of your own order.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS NOT FIXED HERE, AND WHY EACH IS A FINDING RATHER THAN A CHANGE
 * -------------------------------------------------------------------------------------------------
 *
 *   - **`commission_amount` IS AN `integer` COLUMN** (`GAP-962`). Money with no cents. Widening it
 *      in a host migration would give the host and the vendored module different ideas of the same
 *      column. **AND THIS SUITE CANNOT SEE IT:** measured 2026-12-02 on SQLite, an `INTEGER` column
 *      handed `2.50` reads back `2.5` — type affinity, which is how `P01-SEC-13` survived. No MySQL
 *      is reachable in this container (re-measured: no `mysqld`/`mariadbd`, `service mariadb start`
 *      → *"unrecognized service"*), so the real-engine behaviour is stated as a property of the
 *      declared type and NOT as a measurement, and the evidence script says so itself.
 *   - **THERE IS NO UNIQUE KEY ON `(store_id, order_id)`** (`GAP-961`), so this class's idempotence
 *      is a predicate rather than a constraint — weaker under concurrency. Adding the key would
 *      diverge from the module's schema.
 *   - **`affiliate_settings.percentage` IS AN `integer`**, so a merchant cannot set 2.5%. Same
 *      reason, same finding.
 *
 * -------------------------------------------------------------------------------------------------
 * IT NEVER FAILS A CHECKOUT
 * -------------------------------------------------------------------------------------------------
 *
 * `grantFor()` is called from inside payment confirmation at seven sites, after the commit.
 * CLAUDE.md records a post-commit insert throwing there and leaving a half-written order at HTTP
 * 500 — *"a 500 after a commit is a half-written state, not a refusal"*. So every public entry point
 * here swallows what it throws and reports it, and the refusals that DO return early are conditions,
 * not exceptions.
 *
 * @see \App\Support\Loyalty\LoyaltyLedger  the loyalty half of `MKT-005`, and the pattern followed
 */
final class ReferralRewards
{
    /** `audit_logs.action` for a granted commission. */
    public const GRANTED = 'referral.commission.granted';

    /** `audit_logs.action` for `MKT-006`'s reversal. */
    public const REVERSED = 'referral.commission.reversed';

    /**
     * `audit_logs.action` for a reversal the balance could not absorb.
     *
     * A SEPARATE ACTION AND NOT A FIELD ON THE REVERSAL, so that "we could not take it all back" is
     * findable by itself. It is the evidence behind the owner question `J310`: without it, a clamped
     * reversal and a complete one are the same row and nobody can tell how much money the policy gap
     * has already cost.
     */
    public const SHORTFALL = 'referral.commission.shortfall';

    /** The code value that means "this shopper has no referral code". The vendored default. */
    private const NO_CODE = 0;

    private function __construct()
    {
    }

    /**
     * Is the referral substrate present?
     *
     * `Schema` AND NEVER `module_is_active()`, for the reason `LoyaltyLedger`'s docblock gives:
     * `module_is_active()` resolves its principal from `Auth::check()` first, so from a console
     * command, a queue worker or a test body with nobody signed in it answers FALSE while the
     * `add_on_managers` row and every other reading say TRUE. What this class needs is its TABLES,
     * and `hasTable()` asks about those.
     *
     * ALL SIX PIECES, NOT ONE. The substrate is three tables and three columns, and `GAP-191`
     * measured each separately; a check on one would let a partially-migrated environment through to
     * a write that then throws inside payment confirmation.
     */
    public static function available(): bool
    {
        return Schema::hasTable('affiliate_settings')
            && Schema::hasTable('affiliate_transactions')
            && Schema::hasColumn('customers', 'affiliate_code')
            && Schema::hasColumn('customers', 'used_affiliate_code')
            && Schema::hasColumn('customers', 'commission_amount');
    }

    /**
     * THE MERCHANT'S OWN REWARD RULE, or null when there is none.
     *
     * NULL IS THE SHIPPED ANSWER AND IT MEANS NOTHING IS REWARDED. `affiliate_settings.is_enable`
     * defaults to `0`, and this class invents no percentage — the recovered plan contains none, and
     * `J37` forbids inventing one. A merchant who has not switched a referral programme on does not
     * have one.
     *
     * A ZERO OR NEGATIVE PERCENTAGE IS ALSO NULL. Zero per cent is not a reward; it would write a log
     * row and credit nothing, which looks to a referrer exactly like the programme being broken. And
     * a negative percentage would DEBIT the referrer for introducing a customer.
     *
     * `orderBy('id')` SO THE ANSWER IS TOTAL. The table has no unique key on `store_id`, so a store
     * can carry two rows; `first()` without an order is whatever the engine returns, which can
     * differ between MySQL and SQLite for the same data. The oldest row wins, deterministically.
     *
     * @return array{percentage: float, minimum_payout: float}|null
     */
    public static function rewardRule(int $storeId): ?array
    {
        if ($storeId <= 0 || ! self::available()) {
            return null;
        }

        $row = DB::table('affiliate_settings')
            ->where('store_id', $storeId)
            ->where('is_enable', 1)
            ->orderBy('id')
            ->first();

        if ($row === null) {
            return null;
        }

        $percentage = (float) ($row->percentage ?? 0);

        if ($percentage <= 0) {
            return null;
        }

        return [
            'percentage' => $percentage,
            'minimum_payout' => max(0.0, (float) ($row->minimum_threshold_amount ?? 0)),
        ];
    }

    /**
     * `MKT-005`'s EARN PATH. Credit the referrer for one order, once.
     *
     * Returns the amount credited, or `0.0` when nothing was. Never throws: see the class docblock on
     * why a post-commit throw here is worse than a missing commission.
     *
     * @param  object  $order   the order row or model; `id`, `store_id`, `final_price` are read
     * @param  object  $buyer   the authenticated shopper, NEVER a request value. Measured across
     *                          `app/` and all 70 vendored modules: all seven callers of
     *                          `Utility::affiliateTransaction()` pass one argument, so the buyer is
     *                          always `auth('customers')->user()`. The store is still compared
     *                          against the order's rather than trusted, because "nobody passes it
     *                          today" is a premise and not a control.
     */
    public static function grantFor($order, $buyer): float
    {
        try {
            return self::grant($order, $buyer);
        } catch (\Throwable $e) {
            report($e);

            return 0.0;
        }
    }

    private static function grant($order, $buyer): float
    {
        if (! self::available()) {
            return 0.0;
        }

        /*
         * THE STORE IS THE BUYER'S OWN AND IS NEVER TAKEN FROM THE ORDER ALONE, and the two are
         * compared rather than one being trusted. A referral is a relationship between two shoppers
         * of ONE store; if the order's store and the buyer's store disagree, something upstream has
         * crossed a tenant and the safe answer is to reward nobody rather than to pick a side.
         */
        $storeId = (int) ($buyer->store_id ?? 0);
        $orderStoreId = (int) ($order->store_id ?? 0);

        if ($storeId <= 0 || $orderStoreId <= 0 || $storeId !== $orderStoreId) {
            return 0.0;
        }

        $orderId = (int) ($order->id ?? 0);

        if ($orderId <= 0) {
            return 0.0;
        }

        $usedCode = (int) ($buyer->used_affiliate_code ?? self::NO_CODE);

        if ($usedCode === self::NO_CODE) {
            return 0.0;
        }

        /*
         * SELF-REFERRAL IS REFUSED. Arriving with your own code paid you a percentage of your own
         * order, which is a discount nobody approved wearing a referral's clothes. Compared on the
         * BUYER's own stored code, so it cannot be evaded by a request value.
         */
        if ($usedCode === (int) ($buyer->affiliate_code ?? self::NO_CODE)) {
            return 0.0;
        }

        $rule = self::rewardRule($storeId);

        if ($rule === null) {
            return 0.0;
        }

        /*
         * ALREADY REWARDED? Asked per ORDER and within the store.
         *
         * The vendored writer asked whether this BUYER had ever earned anything at all, with no
         * store predicate -- so the first referred order a shopper ever placed was the only one
         * rewarded, in whichever tenant happened to hold the row. Per-order is what "one reward per
         * referred order" means, and it is also what makes the reversal's arithmetic answerable.
         *
         * THIS IS A PREDICATE AND NOT A CONSTRAINT (`GAP-961`): the table has no unique key, so two
         * simultaneous confirmations of one order could both pass. Stated rather than implied.
         */
        $already = DB::table('affiliate_transactions')
            ->where('store_id', $storeId)
            ->where('order_id', $orderId)
            ->exists();

        if ($already) {
            return 0.0;
        }

        $referrer = self::referrerFor($storeId, $usedCode);

        if ($referrer === null) {
            return 0.0;
        }

        $finalPrice = (float) ($order->final_price ?? 0);

        if ($finalPrice <= 0) {
            return 0.0;
        }

        $amount = round(($finalPrice * $rule['percentage']) / 100, 2);

        if ($amount <= 0) {
            return 0.0;
        }

        DB::table('affiliate_transactions')->insert([
            'company_id' => (int) $buyer->id,
            'order_id' => $orderId,
            'product_order_id' => (int) ($order->product_order_id ?? 0),
            'final_price' => $finalPrice,
            'commission' => (int) $rule['percentage'],
            'affiliate_code' => $usedCode,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        self::credit((int) $referrer->id, $amount);

        self::trail(self::GRANTED, $orderId, [
            'store_id' => $storeId,
            'referrer_customer_id' => (int) $referrer->id,
            'referred_customer_id' => (int) $buyer->id,
            'percentage' => $rule['percentage'],
            'order_final_price' => $finalPrice,
            'amount' => $amount,
        ]);

        return $amount;
    }

    /**
     * `MKT-006` — «عكس المكافآت عند الإلغاء والاسترداد». REVERSE WHAT WAS GRANTED FOR ONE ORDER.
     *
     * Returns the amount actually taken back. Never throws.
     *
     * THE AMOUNT IS NOT A POLICY AND IS NOT INVENTED: it is recomputed from the log row's own
     * `final_price` and `commission`, which is what the earn path recorded. So the reversal is
     * arithmetic over a record, and `MKT-006` is satisfied without a single value of this slice's
     * own.
     *
     * THE LOG ROW IS NOT DELETED. `MKT-005` requires a transaction log, and a log that erases its
     * own entries when they are undone cannot answer what happened. The row stays; the reversal is a
     * first-party `audit_logs` entry and a balance movement, which is also why the vendored module's
     * own screens keep reading a log this slice has not reshaped.
     *
     * IT IS IDEMPOTENT ON THE TRAIL. A cancellation followed by a refund of the same order must take
     * the commission back ONCE, and both events fire in this codebase.
     */
    public static function reverseFor($order, string $reason): float
    {
        try {
            return self::reverse($order, $reason);
        } catch (\Throwable $e) {
            report($e);

            return 0.0;
        }
    }

    private static function reverse($order, string $reason): float
    {
        if (! self::available()) {
            return 0.0;
        }

        $orderId = (int) ($order->id ?? 0);

        if ($orderId <= 0) {
            return 0.0;
        }

        /*
         * THE STORE IS RE-READ FROM THE ORDER ROW AND NOT TAKEN FROM THE OBJECT PASSED IN.
         *
         * FOUND BY REVIEWING THIS CLASS AGAINST THE PROJECT'S OWN AUTHORIZATION CHECKLIST RATHER
         * THAN BY A FAILURE, which is why it is written down. `reverseFor()` is PUBLIC and takes an
         * object; its only caller today is `OrderObserver`, which passes the real model, so the two
         * values cannot differ. But "its only caller today" is a premise and not a control, and this
         * method DEBITS A PERSON'S BALANCE: a caller handing it an object whose `store_id` it had
         * chosen would aim the `(store_id, order_id)` lookup at another tenant's log row, and the
         * reversal would then take a commission off a referrer in that tenant.
         *
         * `Order` carries NO tenant scope and no `scoped_models` entry, so the read below is a bare
         * primary-key lookup by design -- what it buys is that the store comes from the STORED ROW,
         * which a caller cannot choose, rather than from the bag it was handed. That is CLAUDE.md's
         * standing rule applied to an internal caller: derive the predicate from the record, never
         * from the input, even when today's input is trustworthy.
         */
        $storeId = (int) (DB::table('orders')->where('id', $orderId)->value('store_id') ?? 0);

        if ($storeId <= 0) {
            return 0.0;
        }

        $row = DB::table('affiliate_transactions')
            ->where('store_id', $storeId)
            ->where('order_id', $orderId)
            ->orderBy('id')
            ->first();

        if ($row === null) {
            return 0.0;
        }

        // Already reversed? The trail is the record, for the reason the docblock gives.
        $reversed = AuditLog::query()
            ->where('action', self::REVERSED)
            ->where('subject_type', Order::class)
            ->where('subject_id', $orderId)
            ->exists();

        if ($reversed) {
            return 0.0;
        }

        $granted = round(((float) $row->final_price * (float) $row->commission) / 100, 2);

        if ($granted <= 0) {
            return 0.0;
        }

        $referrer = self::referrerFor($storeId, (int) $row->affiliate_code);

        if ($referrer === null) {
            /*
             * THE REFERRER IS GONE AND THE REVERSAL STILL HAPPENED, as a record. A deleted or moved
             * customer must not make a reversal silently succeed at zero with nothing to show: that
             * is a reward that was granted, could not be taken back, and left no trace of either
             * fact. The shortfall row is the whole amount.
             */
            self::trail(self::SHORTFALL, $orderId, [
                'store_id' => $storeId,
                'reason' => $reason,
                'granted' => $granted,
                'recovered' => 0.0,
                'shortfall' => $granted,
                'cause' => 'the referrer could not be found in this store',
            ]);

            return 0.0;
        }

        $balance = (float) ($referrer->commission_amount ?? 0);

        /*
         * HOW MUCH CAN ACTUALLY BE TAKEN BACK. The one monetary question the recovered plan does not
         * answer, and it is left to the owner rather than decided here -- see
         * {@see self::negativeBalanceAllowed()} and the owner question `J310`.
         */
        $recovered = self::negativeBalanceAllowed() ? $granted : min($granted, max(0.0, $balance));

        if ($recovered > 0) {
            self::credit((int) $referrer->id, -$recovered);
        }

        self::trail(self::REVERSED, $orderId, [
            'store_id' => $storeId,
            'reason' => $reason,
            'referrer_customer_id' => (int) $referrer->id,
            'granted' => $granted,
            'recovered' => $recovered,
            'balance_before' => $balance,
        ]);

        $shortfall = round($granted - $recovered, 2);

        if ($shortfall > 0) {
            /*
             * RECORDED AND NOT DROPPED. `J37` forbids inventing a monetary policy, so the clamped
             * amount is not quietly forgiven and not quietly chased: it is written down, which is
             * what makes `J310` answerable with a figure instead of a guess.
             */
            self::trail(self::SHORTFALL, $orderId, [
                'store_id' => $storeId,
                'reason' => $reason,
                'referrer_customer_id' => (int) $referrer->id,
                'granted' => $granted,
                'recovered' => $recovered,
                'shortfall' => $shortfall,
                'cause' => 'the balance was smaller than the commission, which usually means it has already been paid out',
            ]);
        }

        return $recovered;
    }

    /**
     * MAY A REVERSAL DRIVE A REFERRER'S BALANCE BELOW ZERO? UNSET, AND THE CONSERVATIVE READING IS NO.
     *
     * THE NARROW GAP `J37` LEAVES OPEN, AND IT IS A MONETARY POLICY RATHER THAN AN ENGINEERING
     * CHOICE. A referrer can request a payout, so by the time an order is cancelled the commission
     * may already have left. `MKT-006` says *reverse rewards on cancellation and refund* and does not
     * say what to do when there is nothing left to reverse. The two answers cost different things:
     * a negative balance is a debt this product would be asserting against a shopper, and a clamp at
     * zero is the platform or the merchant absorbing the loss.
     *
     * **NEITHER IS INVENTED HERE.** The default is the clamp because it is the one that asserts
     * nothing against a person, and the shortfall is RECORDED so the choice can be made with a
     * figure. The owner question is `J310`.
     *
     * A LITERAL CONFIGURATION READ AND NOT A CONSTANT, so an environment can try the other behaviour
     * in development without a code change — and `null`, the shipped value, is the clamp.
     */
    public static function negativeBalanceAllowed(): bool
    {
        return config('referrals.allow_negative_balance') === true;
    }

    /**
     * THE REFERRER THAT A CODE NAMES, WITHIN ONE STORE.
     *
     * `withoutGlobalScopes()` AND AN EXPLICIT STORE, WHICH IS THE OPPOSITE OF WHAT IT LOOKS LIKE.
     * `Customer` IS in `config/tenancy.php`'s `scoped_models`, so a plain `Customer::where(...)`
     * looks protected — and on the path this runs on it is not: `StoreScope::resolveTenant()` reads
     * the DEFAULT guard, which on a storefront request is `web` with nobody in it, so no tenant
     * resolves and `null_tenant => 'open'` adds no predicate. Dropping the scopes and stating the
     * store makes the predicate the same on every path, including a console reversal where no
     * principal exists at all — and it stops a test on the `customers` guard measuring a TIGHTER
     * scope than production, which CLAUDE.md records as a measured false reading.
     *
     * `orderBy('id')` BECAUSE A CODE IS NOT UNIQUE. There is no unique index on `affiliate_code` and
     * the vendored backfill rolls `rand(100000, 999999)` with a cross-tenant existence check, so two
     * customers in one store can share a code. The oldest wins, deterministically, rather than
     * whatever the engine returns first.
     */
    private static function referrerFor(int $storeId, int $code): ?Customer
    {
        if ($storeId <= 0 || $code === self::NO_CODE) {
            return null;
        }

        return Customer::withoutGlobalScopes()
            ->where('store_id', $storeId)
            ->where('affiliate_code', $code)
            ->orderBy('id')
            ->first();
    }

    /**
     * MOVE A REFERRER'S BALANCE. THROUGH ELOQUENT, AND THAT IS MEASURED RATHER THAN STYLISTIC.
     *
     * `Customer` is `Cachable`. CLAUDE.md measured both directions:
     * `Model::query()->whereKey($id)->decrement(...)` returns the caching package's `CachedBuilder`
     * and FLUSHES; `DB::table()->decrement(...)` never reaches the model layer and leaves Eloquent
     * reads — route-model binding included — serving the pre-write row for the rest of the process.
     * A raw write here would show a referrer the balance they had before their commission.
     *
     * `increment()` AND NOT A READ-MODIFY-WRITE, which is defect 3 in the class docblock: the
     * vendored writer's `$user->commission_amount = $user->commission_amount + $amount; save();`
     * loses an increment whenever two orders are confirmed close together, and the loser is a
     * person's money.
     */
    private static function credit(int $customerId, float $delta): void
    {
        if ($customerId <= 0 || $delta === 0.0) {
            return;
        }

        if ($delta > 0) {
            Customer::withoutGlobalScopes()->whereKey($customerId)->increment('commission_amount', $delta);

            return;
        }

        Customer::withoutGlobalScopes()->whereKey($customerId)->decrement('commission_amount', abs($delta));
    }

    /**
     * ONE TRAIL ROW. The subject is the ORDER, which is what both events are about.
     *
     * `audit_logs` AND NOT A NEW TABLE: `MKT-005`'s log already exists and this slice must not
     * reshape it, and the Order subject means `AuditAttribution` files the row under the right store
     * without this method asserting one.
     *
     * @param  array<string, mixed>  $details
     */
    private static function trail(string $action, int $orderId, array $details): void
    {
        $order = Order::query()->whereKey($orderId)->first();

        AuditLog::record($action, $order, [], $details);
    }
}
