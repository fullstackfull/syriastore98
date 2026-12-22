<?php

namespace App\Support\Loyalty;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\LoyaltyPointTransaction;
use App\Models\Setting;
use App\Scopes\StoreScope;
use App\Support\Database\RetriedTransaction;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Referrals\ReferralRewards;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `MKT-005` — «نقاط ولاء». THE FIRST-PARTY LOYALTY PROGRAMME: EARNING, REDEEMING, AND THE RULES A
 * MERCHANT SETS.
 * =================================================================================================
 *
 * {@see LoyaltyLedger} is the LOG and was built as *an observer of record, not an authority*: it
 * writes a row when the vendored balance moves and reads nothing to price anything. Its own docblock
 * names the consequence and reports it as an owner decision — so on this platform, where the
 * vendored `RewardClubPoint` module's column is **not installed**, nothing earned points, nothing
 * spent them, and no shopper had a balance at all. The requirement «نقاط ولاء وVIP وإحالات مع سجل
 * حركات» had a log of movements that could never occur.
 *
 * This class is the authority the log was waiting for. It earns, it redeems, it reverses, and every
 * movement is one `LoyaltyLedger::record()` call, so the "one writer" property the ledger was built
 * around still holds.
 *
 * -------------------------------------------------------------------------------------------------
 * EXACTLY ONE AUTHORITY AT A TIME, AND THAT IS THE DESIGN DECISION OF THE SLICE
 * -------------------------------------------------------------------------------------------------
 *
 * The drift the ledger's author refused was two writers over one money-adjacent balance: the
 * vendored `AddRewardClubPointLis` writes `customers.total_club_point`, and a first-party writer of
 * the same column would be a second authority that silently disagrees.
 *
 * SO THIS PROGRAMME NEVER TOUCHES THAT COLUMN AND STANDS DOWN WHERE IT EXISTS.
 * {@see self::substrateAvailable()} requires `LoyaltyBalance::available()` to be **false** — i.e.
 * the vendored module is not installed — and {@see self::balanceFor()} derives a balance from this
 * programme's OWN ledger rows. Where the vendored module is installed it remains the authority,
 * this programme refuses to switch on, and the merchant screen says so in words. There is never a
 * moment when both are live.
 *
 * THAT INVARIANT ALSO KEEPS {@see LoyaltyReconciliation} HONEST. It walks every ledger row of a
 * customer against the vendored balance, so a first-party row carrying a DIFFERENT chain's balance
 * would report a break in both. It cannot happen: it returns `UNOBSERVABLE` before reading any row
 * when the column is absent, and the column being absent is the only state in which a first-party
 * row can exist. `LoyaltyProgrammeTest::test_the_programme_stands_down_where_the_vendored_balance_exists`
 * pins it -- it creates the vendored column, then asserts that not one first-party row is written
 * while it is there. The citation named a method that does not exist until 2026-12-06, when
 * `CitedTestMethodsExistTest` found it: a cited test is the load-bearing kind, because a reader
 * checks the claim by running what it names.
 *
 * -------------------------------------------------------------------------------------------------
 * POLICY DECISIONS
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **THE PROGRAMME SHIPS OFF AND EVERY RULE IS THE MERCHANT'S.** Points are money-adjacent; a
 *    default earn rate would be this project inventing a monetary reward policy, which the recovered
 *    plan's own reading of `MKT-005` forbids. The DEFAULTS below are the values a merchant sees
 *    pre-filled on the form, not values that pay anything while the programme is off.
 *
 * 2. **POINTS ARE EARNED ON A SETTLED ORDER AND NEVER ON A PLACED ONE.** The predicate is
 *    `ReferralRewards::paymentHasSettled()` — the same one the referral grant uses, so a
 *    cash-on-delivery order that is never paid earns nothing and the two programmes cannot disagree
 *    about what "paid" means.
 *
 * 3. **EARNING IS IDEMPOTENT PER ORDER.** The ledger is the idempotency store: an order that already
 *    has an `earn` row from this source earns nothing more, however many times its status is
 *    rewritten. A status column that is written 60-odd times across `app/` makes this mandatory
 *    rather than defensive.
 *
 * 4. **REDEMPTION ISSUES A SINGLE-USE COUPON AND DOES NOT TOUCH THE CHECKOUT PRICE PATH.** This is
 *    the decision with the most consequence and it is deliberate. The alternative — reading a point
 *    balance inside checkout to discount an order — changes the input of every price computation in
 *    the application, including the one the shipped Flutter app calls. A redemption instead debits
 *    the ledger and writes a `coupons` row the existing checkout already honours: `flat`, single
 *    use, expiring, with a `minimum_spend` that enforces the merchant's maximum-share rule
 *    structurally. Nothing in the pricing path changes, and the shopper's journey is complete —
 *    they press a button and get a code they can spend.
 *
 *    THE RESIDUAL IS STATED RATHER THAN HIDDEN: `coupons` has no customer column, so a redeemed code
 *    is a bearer instrument. It is mitigated the way a gift-card code is — 12 random characters from
 *    a 32-letter alphabet, shown only to the shopper who redeemed, single-use, and expiring — and it
 *    is not mitigated by secrecy of the mechanism. A per-customer binding needs a column on a table
 *    four shipped editors write, which is a schema decision this slice does not take alone.
 *
 * 5. **A REVERSAL TAKES BACK WHAT THE ORDER EARNED, CLAMPED AT THE BALANCE.** A shopper who earned
 *    120 points and has already spent 100 cannot be driven to −80: the reversal takes the 20 that
 *    remain and records the shortfall in its reason, which is the same clamp-and-record shape
 *    `ReferralRewards::reverse()` uses for money. A negative balance would be a debt this product
 *    has no mechanism to collect.
 *
 * 6. **POINTS DO NOT EXPIRE.** `LoyaltyLedger::EXPIRE` exists in the vocabulary with no producer,
 *    and that stays true here: an expiry policy costs customers their balance and is an owner's
 *    decision, not a default. The ledger has somewhere honest to write it when one is taken.
 *
 * NO NEW MODEL. The rules are `settings` rows and the movements are the existing
 * `LoyaltyPointTransaction`; the coupon a redemption issues is the existing `Coupon`.
 *
 * @see \App\Support\Loyalty\LoyaltyLedger   the only writer of the log
 * @see \App\Support\Loyalty\LoyaltyBalance  the vendored balance, and why null is not zero
 */
final class LoyaltyProgramme
{
    /** Which writer these rows belong to. `LoyaltyLedger`'s `source` column. */
    public const SOURCE = 'loyalty-programme';

    public const SETTING_ENABLED = 'loyalty_programme_enabled';

    public const SETTING_POINTS_PER_UNIT = 'loyalty_points_per_unit';

    public const SETTING_POINT_VALUE = 'loyalty_point_value';

    public const SETTING_MIN_REDEEM = 'loyalty_min_redeem_points';

    public const SETTING_MAX_ORDER_SHARE = 'loyalty_max_order_share';

    public const SETTING_COUPON_DAYS = 'loyalty_coupon_days';

    /** Pre-filled on the merchant's form. Nothing pays while the programme is off. */
    public const DEFAULT_POINTS_PER_UNIT = 1.0;

    public const DEFAULT_POINT_VALUE = 0.01;

    public const DEFAULT_MIN_REDEEM = 100;

    public const DEFAULT_MAX_ORDER_SHARE = 50;

    public const DEFAULT_COUPON_DAYS = 90;

    public const MAX_POINTS_PER_UNIT = 1000.0;

    public const MAX_POINT_VALUE = 100.0;

    public const MAX_MIN_REDEEM = 1000000;

    public const MAX_COUPON_DAYS = 3650;

    /** The redemption code's alphabet: no `0`/`O`, no `1`/`I`/`L`, so a shopper can read it aloud. */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const CODE_LENGTH = 12;

    private const CODE_PREFIX = 'LP-';

    private const CODE_ATTEMPTS = 25;

    /** How many of a shopper's movements one screen reads. */
    public const HISTORY_LIMIT = 50;

    private function __construct(
        public readonly int $storeId,
        public readonly bool $enabled,
        public readonly float $pointsPerUnit,
        public readonly float $pointValue,
        public readonly int $minRedeemPoints,
        public readonly int $maxOrderSharePercent,
        public readonly int $couponDays,
    ) {
    }

    /** @return list<string> */
    public static function settingNames(): array
    {
        return [
            self::SETTING_ENABLED,
            self::SETTING_POINTS_PER_UNIT,
            self::SETTING_POINT_VALUE,
            self::SETTING_MIN_REDEEM,
            self::SETTING_MAX_ORDER_SHARE,
            self::SETTING_COUPON_DAYS,
        ];
    }

    /**
     * IS THIS PROGRAMME ALLOWED TO OPERATE ON THIS PLATFORM AT ALL?
     *
     * The ledger's table has to exist, and the vendored balance column must NOT — see the class
     * docblock's one-authority invariant. `Schema` is asked each call rather than memoised, because
     * a migration can run between tests in one process and a memoised answer would describe the
     * previous test's schema; {@see LoyaltyBalance::available()} records the same reasoning.
     */
    public static function substrateAvailable(): bool
    {
        return LoyaltyLedger::available() && ! LoyaltyBalance::available();
    }

    public static function off(int $storeId): self
    {
        return new self(
            $storeId,
            false,
            self::DEFAULT_POINTS_PER_UNIT,
            self::DEFAULT_POINT_VALUE,
            self::DEFAULT_MIN_REDEEM,
            self::DEFAULT_MAX_ORDER_SHARE,
            self::DEFAULT_COUPON_DAYS,
        );
    }

    public static function forStore(int $storeId): self
    {
        if ($storeId <= 0) {
            return self::off($storeId);
        }

        $rows = Setting::where('store_id', $storeId)
            ->whereIn('name', self::settingNames())
            ->pluck('value', 'name')
            ->all();

        return new self(
            $storeId,
            trim((string) ($rows[self::SETTING_ENABLED] ?? '')) !== '',
            self::readBoundedFloat($rows[self::SETTING_POINTS_PER_UNIT] ?? null, 0.0, self::MAX_POINTS_PER_UNIT, self::DEFAULT_POINTS_PER_UNIT),
            self::readBoundedFloat($rows[self::SETTING_POINT_VALUE] ?? null, 0.0, self::MAX_POINT_VALUE, self::DEFAULT_POINT_VALUE),
            (int) self::readBoundedFloat($rows[self::SETTING_MIN_REDEEM] ?? null, 1, self::MAX_MIN_REDEEM, self::DEFAULT_MIN_REDEEM),
            (int) self::readBoundedFloat($rows[self::SETTING_MAX_ORDER_SHARE] ?? null, 1, 100, self::DEFAULT_MAX_ORDER_SHARE),
            (int) self::readBoundedFloat($rows[self::SETTING_COUPON_DAYS] ?? null, 1, self::MAX_COUPON_DAYS, self::DEFAULT_COUPON_DAYS),
        );
    }

    /**
     * IS THE PROGRAMME ACTUALLY PAYING ANYBODY?
     *
     * The toggle AND a rate AND a point value, because a programme that earns 0 points, or earns
     * points worth nothing, rewards nobody — the same "substrate and rule, both" question
     * `ReferralProgramme::enabledFor()` asks, for the same reason: a surface must not invite a
     * shopper to collect something that cannot be spent.
     */
    public function rewardsAnything(): bool
    {
        return $this->enabled
            && $this->storeId > 0
            && $this->pointsPerUnit > 0
            && $this->pointValue > 0
            && self::substrateAvailable();
    }

    public static function saveFor(
        int $storeId,
        int $actorId,
        bool $enabled,
        float $pointsPerUnit,
        float $pointValue,
        int $minRedeemPoints,
        int $maxOrderSharePercent,
        int $couponDays,
    ): self {
        Setting::putForStore(self::SETTING_ENABLED, $enabled ? '1' : '', $storeId, $actorId);
        Setting::putForStore(self::SETTING_POINTS_PER_UNIT, (string) $pointsPerUnit, $storeId, $actorId);
        Setting::putForStore(self::SETTING_POINT_VALUE, (string) $pointValue, $storeId, $actorId);
        Setting::putForStore(self::SETTING_MIN_REDEEM, (string) $minRedeemPoints, $storeId, $actorId);
        Setting::putForStore(self::SETTING_MAX_ORDER_SHARE, (string) $maxOrderSharePercent, $storeId, $actorId);
        Setting::putForStore(self::SETTING_COUPON_DAYS, (string) $couponDays, $storeId, $actorId);

        return self::forStore($storeId);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The balance, derived from this programme's own rows
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * ONE SHOPPER'S POINTS IN ONE STORE.
     *
     * DERIVED AND NEVER STORED. There is no first-party balance column, by the one-authority
     * invariant, so the balance is the sum of this source's signed deltas. That has a property worth
     * having on a money-adjacent figure: it cannot drift from its own log, because it IS its log.
     *
     * THE SOURCE PREDICATE IS NOT DECORATION. The same table holds the vendored observer's rows
     * (`customer-observer`), whose deltas describe the OTHER balance; summing both would invent a
     * third figure that is neither. The store is stated because this model is absent from
     * `scoped_models`, so no scope filters it for any principal and `customers.id` repeats across
     * tenants.
     *
     * THE SUM IS TAKEN IN SQL ON AN INDEXED PREDICATE and clamped at zero: a negative total would
     * mean the clamp in {@see self::reverseForOrder()} had failed, and showing a shopper a negative
     * balance is worse than showing them zero while the reconciliation screen shows the rows.
     *
     * TO SPEND POINTS OR TAKE THEM BACK, ASK WITH `$toSpend` AND INSIDE A TRANSACTION. Two requests that only read
     * both see the same points and both use them. The second one then waits for the first.
     */
    public static function balanceFor(int $storeId, int $customerId, bool $toSpend = false): float
    {
        if (! self::substrateAvailable() || $storeId <= 0 || $customerId <= 0) {
            return 0.0;
        }

        $total = (float) DB::table('loyalty_point_transactions')
            ->where('store_id', $storeId)
            ->where('customer_id', $customerId)
            ->where('source', self::SOURCE)
            ->when($toSpend, fn ($movements) => $movements->lockForUpdate())
            ->sum('points_delta');

        return max(0.0, round($total, 2));
    }

    /** What a balance is worth in money, to the minor unit. */
    public function valueOf(float $points): float
    {
        if ($points <= 0 || $this->pointValue <= 0) {
            return 0.0;
        }

        return round($points * $this->pointValue, 2);
    }

    /** How many points one order's total earns, to the ledger column's own two places. */
    public function pointsFor(float $orderTotal): float
    {
        if ($orderTotal <= 0 || $this->pointsPerUnit <= 0) {
            return 0.0;
        }

        return round($orderTotal * $this->pointsPerUnit, 2);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Earning
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * CREDIT ONE ORDER, ONCE. Returns the points credited, or 0.0.
     *
     * NEVER THROWS AND NEVER FAILS A CHECKOUT. This is called from `OrderObserver`, i.e. from inside
     * the request that just took a payment; CLAUDE.md records a post-commit insert throwing there and
     * leaving a half-written order at HTTP 500. A missing points row is a smaller defect than a
     * failed payment, so everything is caught and reported.
     *
     * THE STORE AND THE CUSTOMER COME FROM THE ORDER, never from a session: this runs on a
     * merchant's status change, a courier webhook and a console command, where `auth('customers')`
     * is null.
     */
    public static function earnForOrder(int $storeId, int $customerId, int $orderId, float $orderTotal): float
    {
        try {
            if (! self::substrateAvailable() || $storeId <= 0 || $customerId <= 0 || $orderId <= 0) {
                return 0.0;
            }

            $programme = self::forStore($storeId);

            if (! $programme->rewardsAnything()) {
                return 0.0;
            }

            return RetriedTransaction::forOrder(
                $orderId,
                fn (): float => self::earnOnce($programme, $storeId, $customerId, $orderId, $orderTotal)
            );
        } catch (\Throwable $e) {
            RetriedTransaction::rethrowIfLost($e);
            report($e);

            return 0.0;
        }
    }

    private static function earnOnce(self $programme, int $storeId, int $customerId, int $orderId, float $orderTotal): float
    {
        if (self::alreadyEarned($storeId, $orderId)) {
            return 0.0;
        }

        /*
         * AND ONLY WHAT IS STORED NOW COUNTS. A cancellation that was saved first found no points to take back,
         * so points given after it would stay for ever. The same goes for an order that is unpaid again.
         */
        $order = DB::table('orders')
            ->where('store_id', $storeId)
            ->where('id', $orderId)
            ->first(['payment_status', 'delivered_status']);

        if ($order !== null && (
            ! ReferralRewards::paymentHasSettled($order->payment_status)
            || in_array(FulfilmentStateMachine::stateOf($order->delivered_status), FulfilmentStateMachine::TERMINAL, true)
        )) {
            return 0.0;
        }

        $points = $programme->pointsFor($orderTotal);

        if ($points < LoyaltyLedger::EPSILON) {
            return 0.0;
        }

        $before = self::balanceFor($storeId, $customerId);

        $movement = LoyaltyLedger::observe(
            storeId: $storeId,
            customerId: $customerId,
            kind: LoyaltyLedger::EARN,
            delta: $points,
            balanceBefore: $before,
            balanceAfter: round($before + $points, 2),
            source: self::SOURCE,
            orderId: $orderId,
            reason: 'Earned on a settled order',
        );

        /*
         * A MOVEMENT THAT WAS NOT WRITTEN IS NOT REPORTED AS POINTS EARNED.
         *
         * `observe()` is the ledger's "never throw" door: it swallows a failed write, reports
         * it and answers `null`. This method used to return `$points` regardless -- and for
         * THIS programme the ledger IS the balance (`balanceFor()` sums the rows), so a
         * swallowed write means the shopper earned nothing while the caller was told a figure.
         * The standing rule for an unreached send applies to an unwritten movement for the same
         * reason: the unreached state must be honest and visible, not read as done.
         *
         * NO CALLER'S BEHAVIOUR CHANGES TODAY -- `OrderObserver` ignores the return, measured --
         * which is exactly why it was worth fixing before one reads it. A merchant screen
         * reporting "250 points awarded" for a movement that is not in the table would be a
         * figure nobody could reconcile.
         */
        if ($movement === null) {
            return 0.0;
        }

        return $points;
    }

    /**
     * HAS THIS ORDER ALREADY EARNED? Policy decision 3.
     *
     * THE LEDGER IS THE IDEMPOTENCY STORE, which is the cheapest correct answer available: the row
     * that records the credit is the same row that proves it happened, so there is no second place
     * to keep in step. `orders.payment_status` is written from dozens of sites and a merchant can
     * move an order out of and back into a paid state, so this is mandatory rather than defensive.
     */
    public static function alreadyEarned(int $storeId, int $orderId): bool
    {
        if (! LoyaltyLedger::available() || $storeId <= 0 || $orderId <= 0) {
            return false;
        }

        return DB::table('loyalty_point_transactions')
            ->where('store_id', $storeId)
            ->where('order_id', $orderId)
            ->where('source', self::SOURCE)
            ->where('kind', LoyaltyLedger::EARN)
            ->exists();
    }

    /**
     * TAKE BACK WHAT ONE ORDER EARNED. Policy decision 5. Returns the points removed.
     *
     * CLAMPED AT THE BALANCE AND THE SHORTFALL RECORDED. A shopper who earned 120 and spent 100
     * cannot be driven to −80; the reversal takes the 20 that remain and says so in its reason. A
     * negative balance is a debt with no mechanism to collect it.
     *
     * IDEMPOTENT THE SAME WAY EARNING IS: a second reversal of the same order finds its own row and
     * does nothing, so a cancellation written from four screens cannot debit twice.
     *
     * **AND THAT IDEMPOTENCY IS NOW ARITHMETIC RATHER THAN A REFUSAL, WHICH `GAP-964` NEEDED.** This
     * method used to refuse outright when ANY reversing row existed for the order. That is the right
     * answer for a second FULL reversal -- and it is the wrong answer the moment a PARTIAL one can
     * exist, because {@see self::reverseForExchangeDifference()} writes one: the first exchange
     * adjustment would have blocked the later refund from taking the rest, stranding points on a
     * balance for an order whose money had gone back in full. {@see self::headroomOn()} answers both
     * cases in one rule -- what the order earned, less what has already been taken back -- and a
     * second full reversal still takes nothing, because its headroom is zero.
     */
    public static function reverseForOrder(int $storeId, int $customerId, int $orderId, string $reason): float
    {
        try {
            if (! self::substrateAvailable() || $storeId <= 0 || $customerId <= 0 || $orderId <= 0) {
                return 0.0;
            }

            /*
             * THE WHOLE REMAINDER, WHICH IS WHAT "TAKE BACK WHAT THIS ORDER EARNED" MEANS ONCE
             * SOMETHING ELSE MAY ALREADY HAVE TAKEN PART OF IT. {@see self::headroomOn()} carries
             * the arithmetic and {@see self::takeBack()} both the clamp and the refusal of a
             * remainder too small to move -- a second copy of that refusal here would be a guard
             * no test could kill, which is the shape this project's standing rule names.
             */
            return RetriedTransaction::forOrder(
                $orderId,
                fn (): float => self::takeBack($storeId, $customerId, $orderId, self::headroomOn($storeId, $orderId), $reason)
            );
        } catch (\Throwable $e) {
            RetriedTransaction::rethrowIfLost($e);
            report($e);

            return 0.0;
        }
    }

    /**
     * `MKT-006` — THE SAME REVERSAL FOR A CALLER THAT HOLDS ONLY AN ORDER ID.
     *
     * `OrderRefundObserver` is the caller, and an `order_refunds` row names its order by a bare
     * integer: it knows nothing about the shopper and its own `store_id` is nullable. So this entry
     * point takes the id and derives BOTH the store and the customer from the `orders` row.
     *
     * THE SHOPPER IS NOT A PARAMETER, DELIBERATELY, and that is the whole reason this method exists
     * rather than the observer looking the customer up and calling {@see self::reverseForOrder()}.
     * This DEBITS A PERSON'S BALANCE. A caller that chooses whose balance is debited is exactly the
     * defect an independent review found in `ReferralRewards::reverseFor()` and closed by re-reading
     * the store from the stored row: the re-read buys nothing a caller can override. Derive the
     * predicate from the record, never from the input, even when today's input is trustworthy.
     *
     * $storeId, WHEN THE CALLER KNOWS IT, IS COMPARED AND NOT TRUSTED — `ReferralRewards::reverse()`
     * records why the re-read ALONE was not a refusal: discarding a disagreeing claim turns an
     * attempt to aim the reversal at another tenant into a successful foreign debit. A caller that
     * asserts NO store asserts nothing and is not refused for it, which is the documented
     * degradation path for a refund row older than the line that sets `order_refunds.store_id`.
     *
     * THIS IS NOT AN AUTHORIZATION CHECK AND DOES NOT PRETEND TO BE ONE: it runs from an observer
     * with no principal, so there is no caller's tenant to compare against. What it guarantees is
     * that a caller cannot aim it at a store or a shopper by saying so.
     *
     * IT CANNOT FAIL THE WRITE IT RUNS INSIDE. Everything is caught and reported, for the reason
     * every limb of this programme records: letting points bookkeeping roll back a shopper's refund
     * would be a far worse outcome than points that stayed on a balance.
     */
    public static function reverseForOrderId(int $orderId, string $reason, ?int $storeId = null): float
    {
        try {
            if (! self::substrateAvailable() || $orderId <= 0) {
                return 0.0;
            }

            $owner = self::ownerOf($orderId, $storeId);

            if ($owner === null) {
                return 0.0;
            }

            [$ownerStoreId, $customerId] = $owner;

            /*
             * THE CLAIMED STORE IS COMPARED INSIDE {@see self::ownerOf()} NOW, which is the one
             * owner of "derive the pair from the row, refuse a claim that disagrees" for this method
             * and for {@see self::reverseForExchangeDifference()}. The paragraph below is why there
             * is no second copy of the degenerate-value guard here either.
             *
             * THE DEGENERATE CASES ARE NOT RE-CHECKED HERE, AND THAT IS A MEASUREMENT RATHER THAN
             * AN OVERSIGHT. {@see self::reverseForOrder()} already refuses a store, customer or
             * order of `0` at its own first guard, and a copy of that check here is the shape the
             * project's standing rule names: two guards that make each other untestable are not
             * twice as safe -- the inner one holds, so deleting the outer one changes nothing and
             * deleting the INNER one is caught. Measured: with both present, a mutation removing
             * this limb SURVIVED the case that drives a guest order, because the other guard
             * answered. The reversal for such an order is a no-op either way
             * ({@see self::earnForOrder()} never credits customer `0`, so there is nothing to
             * reverse), and one owner for one rule is what makes the rule testable.
             */
            return self::reverseForOrder($ownerStoreId, $customerId, $orderId, $reason);
        } catch (\Throwable $e) {
            RetriedTransaction::rethrowIfLost($e);
            report($e);

            return 0.0;
        }
    }

    /**
     * `GAP-964` — AN EXCHANGE'S SETTLED REFUND DIFFERENCE TAKES BACK THE POINTS THAT ANSWER TO IT.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * WHY THIS IS NOT {@see self::reverseForOrderId()} AND MUST NOT BECOME IT
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * An exchange returns PART of an order and sends part of its money back. The order itself is not
     * refunded, is not cancelled and keeps being a paid order, so every limb that answers to the
     * order's own state is silent — measured, and `ExchangeRewardNeutralityTest` holds the four
     * structural facts that make it silent. What moved is a figure: the difference the merchant owed
     * and has now genuinely paid.
     *
     * **IT MUST NOT ROUTE THROUGH `order_refunds`, AND THAT IS THE DEFECT THIS METHOD EXISTS TO
     * AVOID RATHER THAN A STYLE PREFERENCE.** Writing an `order_refunds` row for an exchange
     * difference would reach {@see self::reverseForOrderId()} through `OrderRefundObserver`, whose
     * basis is the WHOLE order: a 10.00 difference on a 280.00 order would take back every point
     * the order earned. `ExchangeRewardNeutralityTest` keeps a case that fails on exactly that
     * change, so the shortcut cannot be taken later by accident.
     *
     * **LINEAR, NOT APPORTIONED.** The points come from the merchant's own stored rule applied to
     * the settled difference — `pointsFor($refunded)` — because this programme's earning rule is
     * itself linear in money (`points = total × pointsPerUnit`), so the points a part of an order
     * is answerable for need no per-line basis to be derived. That is the difference between this
     * and the referral COMMISSION, which is a percentage of a whole-order figure and whose
     * exchange treatment is correctly still an open question (`J381`): there is no apportionment
     * decision here to get wrong.
     *
     * **BOUNDED BY WHAT THE ORDER ACTUALLY EARNED**, through the same {@see self::headroomOn()} the
     * full reversal uses, for a reason that is not hypothetical: the rate is a `settings` row a
     * merchant can change at any time, so a rate raised after the order was placed would otherwise
     * let a 10.00 difference take back more points than the 280.00 order ever earned.
     *
     * **IDEMPOTENT ON THE EXCHANGE, NOT ON THE ORDER.** The reason column carries a machine-written
     * marker naming the exchange ({@see self::exchangeReason()}), so a settlement recorded twice
     * moves points once, while a SECOND exchange on the same order — and a later full refund of
     * that order — are each still able to take what they are owed. An idempotency key on the order
     * alone would have made those three cases block each other.
     *
     * **IT CANNOT FAIL THE SETTLEMENT IT RUNS INSIDE.** The caller is
     * `OrderExchange::settleRefundDifference()`, in the arm where a provider has already moved a
     * customer's money. Everything here is caught and reported: points that stayed on a balance are
     * a smaller defect than a settled refund this platform then failed to record.
     *
     * @param  float  $refunded  the settled difference, already unsigned by the caller — the stored
     *         `difference` column is signed and NEGATIVE when the merchant owes the customer, and
     *         `settleRefundDifference()` is handed `abs($difference)` by `record()`.
     * @return float the points taken back, or 0.0
     */
    public static function reverseForExchangeDifference(
        int $orderId,
        int $exchangeId,
        float $refunded,
        ?int $storeId = null
    ): float {
        try {
            if (! self::substrateAvailable() || $orderId <= 0 || $exchangeId <= 0) {
                return 0.0;
            }

            if ($refunded < LoyaltyLedger::EPSILON) {
                return 0.0;
            }

            $owner = self::ownerOf($orderId, $storeId);

            if ($owner === null) {
                return 0.0;
            }

            [$ownerStoreId, $customerId] = $owner;

            /*
             * THE RATE IS READ EVEN IF THE PROGRAMME IS NOW OFF, AND THAT IS DELIBERATE. The points
             * being taken back were granted while it was on and are sitting on a balance; a toggle
             * flipped afterwards must not strand them. {@see self::rewardsAnything()} is the
             * question "may this programme grant anything NOW", which is not the question here —
             * the mirror of {@see self::reverseForOrder()}, which has never consulted it either.
             *
             * A store with no rate at all still answers `DEFAULT_POINTS_PER_UNIT`, so the figure is
             * never derived from nothing; the headroom below is what keeps it honest.
             */
            $points = self::forStore($ownerStoreId)->pointsFor($refunded);

            if ($points < LoyaltyLedger::EPSILON) {
                return 0.0;
            }

            /*
             * NO DEGENERATE-VALUE GUARD ON THE PAIR AND NO SECOND REFUSAL OF AN EMPTY REMAINDER,
             * for the reason {@see self::reverseForOrderId()} records at length: a guest order
             * (customer `0`) earned nothing, so the headroom below is zero, and
             * {@see self::takeBack()} already refuses an entitlement too small to move. A second
             * copy of a guard that cannot be reached is a guard no test can kill.
             */
            return RetriedTransaction::forOrder($orderId, fn (): float => self::alreadyReversedForExchange($ownerStoreId, $orderId, $exchangeId)
                ? 0.0
                : self::takeBack(
                    $ownerStoreId,
                    $customerId,
                    $orderId,
                    min($points, self::headroomOn($ownerStoreId, $orderId)),
                    self::exchangeReason($exchangeId)
                ));
        } catch (\Throwable $e) {
            RetriedTransaction::rethrowIfLost($e);
            report($e);

            return 0.0;
        }
    }

    /**
     * THE MACHINE-WRITTEN MARKER THAT MAKES AN EXCHANGE ADJUSTMENT IDEMPOTENT AND NAMEABLE.
     *
     * ONE OWNER FOR THE STRING. The idempotency check, the shopper's history row and the tests all
     * ask this method rather than spelling the sentence again — a second copy of a key is the same
     * hazard as a second copy of a figure.
     *
     * **THE TRAILING FULL STOP IS LOAD-BEARING.** {@see self::takeBack()} may append its shortfall
     * note, so the stored reason is this string or this string plus a suffix, and the check is a
     * prefix test. Without the terminator, exchange `1` would match the row written for exchange
     * `12` and the second exchange's adjustment would be silently skipped.
     */
    public static function exchangeReason(int $exchangeId): string
    {
        return 'Refund difference settled on exchange ' . $exchangeId . '.';
    }

    /** Is a stored ledger reason one of {@see self::exchangeReason()}'s? The shopper's panel asks. */
    public static function isExchangeReversal(?string $reason): bool
    {
        return $reason !== null && str_starts_with($reason, 'Refund difference settled on exchange ');
    }

    /** `GAP-965` — the causes {@see self::movementCause()} recognises. A key, never a sentence. */
    public const CAUSE_EXCHANGE = 'exchange';

    public const CAUSE_REFUNDED = 'refunded';

    public const CAUSE_CANCELLED = 'cancelled';

    public const CAUSE_RETURNED = 'returned';

    public const CAUSE_UNSETTLED = 'unsettled';

    /** Not a fallback that hides a cause: the row still shows its kind and its figures. */
    public const CAUSE_OTHER = 'other';

    /**
     * `GAP-965` — WHY THESE POINTS MOVED, AS A MACHINE NAME A SURFACE CAN TRANSLATE.
     *
     * Every reversal in this programme is an `ADJUST` row with a negative delta, so the KIND cannot
     * tell a refund from a cancellation from an exchange — and a merchant reading one customer's
     * log is asking exactly that. The cause is carried by the `reason` column, which is MACHINE
     * ENGLISH and is never printed: a stored English sentence cannot be translated after the fact,
     * which is the rule `customer/loyalty-history.blade.php` already applies to the kind.
     *
     * A KEY, NOT A SENTENCE, and the translation stays in the view. Two reasons: `__()` calls have
     * to be greppable where they are rendered (`LoyaltyStringsAreTranslatedTest` censuses the
     * surface's literals, and a key built in PHP is invisible to it), and the shopper's panel and
     * this screen word the same cause differently — a shopper reads "your points", a merchant reads
     * "this order".
     *
     * **PREFIX TESTS, NOT EQUALITY.** {@see self::takeBack()} appends " (short by N points already
     * spent)" whenever the balance could not cover a reversal, so an equality map would answer
     * `other` on precisely the rows a merchant is most likely to be asked about.
     *
     * THE LITERALS BELONG TO THE WRITERS, not to this method: `OrderRefundObserver` and
     * `OrderObserver` compose them. `MerchantCustomerLoyaltyPanelTest::
     * test_premise_the_cause_map_names_the_reasons_the_real_writers_write` reads both files with
     * comments stripped and fails if either reword leaves this map behind — nothing else would
     * notice, because a cause that stops matching degrades silently to "Adjustment".
     */
    public static function movementCause(?string $reason): string
    {
        if ($reason === null || trim($reason) === '') {
            return self::CAUSE_OTHER;
        }

        if (self::isExchangeReversal($reason)) {
            return self::CAUSE_EXCHANGE;
        }

        foreach ([
            'This order was refunded' => self::CAUSE_REFUNDED,
            'This order was cancelled' => self::CAUSE_CANCELLED,
            'This order was returned' => self::CAUSE_RETURNED,
            'The payment for this order is no longer settled' => self::CAUSE_UNSETTLED,
        ] as $written => $cause) {
            if (str_starts_with($reason, $written)) {
                return $cause;
            }
        }

        return self::CAUSE_OTHER;
    }

    /**
     * HAS THIS EXCHANGE ALREADY TAKEN ITS POINTS BACK?
     *
     * THE LEDGER IS THE IDEMPOTENCY STORE, for the reason {@see self::alreadyEarned()} states: the
     * row that records the movement is the row that proves it happened. The prefix test runs in PHP
     * over the adjusting rows of ONE order — a handful at most — rather than as a `LIKE`, which
     * keeps a caller-shaped string out of a SQL pattern on a money path and keeps this statement
     * static for the raw-query census.
     */
    private static function alreadyReversedForExchange(int $storeId, int $orderId, int $exchangeId): bool
    {
        $marker = self::exchangeReason($exchangeId);

        $written = DB::table('loyalty_point_transactions')
            ->where('store_id', $storeId)
            ->where('order_id', $orderId)
            ->where('source', self::SOURCE)
            ->where('kind', LoyaltyLedger::ADJUST)
            ->pluck('reason');

        foreach ($written as $reason) {
            if (str_starts_with((string) $reason, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * WHAT ONE ORDER'S POINTS STILL OWE: what it earned, less what has already been taken back.
     *
     * ONE OWNER FOR THE REVERSAL BASIS. Both reversing entry points ask this, so "how much of this
     * order's grant is still reversible" is stated once and a change to it cannot apply to one
     * caller and not the other.
     *
     * **NEGATIVE ADJUSTING ROWS ONLY**, which narrows what the refusal this replaced measured. An
     * `adjust` row is not necessarily a reversal: `CustomerLoyaltyPointObserver` writes one for any
     * balance movement it cannot attribute, and such a row can be POSITIVE. Those rows carry that
     * observer's own `source` and so are already outside this sum — the narrowing costs nothing
     * today and means a future positive adjustment on this source cannot read as points taken back.
     *
     * Never negative: an order whose adjustments exceed its grant (possible only through a manual
     * row) has no headroom rather than negative headroom.
     */
    private static function headroomOn(int $storeId, int $orderId): float
    {
        $earned = (float) DB::table('loyalty_point_transactions')
            ->where('store_id', $storeId)
            ->where('order_id', $orderId)
            ->where('source', self::SOURCE)
            ->where('kind', LoyaltyLedger::EARN)
            ->sum('points_delta');

        $takenBack = (float) DB::table('loyalty_point_transactions')
            ->where('store_id', $storeId)
            ->where('order_id', $orderId)
            ->where('source', self::SOURCE)
            ->where('kind', LoyaltyLedger::ADJUST)
            ->where('points_delta', '<', 0)
            ->sum('points_delta');

        return max(0.0, round($earned + $takenBack, 2));
    }

    /**
     * WRITE ONE ADJUSTING MOVEMENT, CLAMPED AT THE BALANCE, AND RECORD THE SHORTFALL.
     *
     * ONE OWNER FOR THE CLAMP. A shopper who earned 120 and spent 100 cannot be driven to −80: the
     * movement takes the 20 that remain and says so in its reason. A negative balance is a debt
     * with no mechanism to collect it, and the project's standing rule is that two copies of a rule
     * are not twice as safe — this is the only place in the programme that debits.
     *
     * $owed IS THE CALLER'S ENTITLEMENT AND IS NOT RE-DERIVED HERE: the full reversal passes the
     * whole headroom, the exchange limb passes the lesser of its linear figure and that headroom.
     *
     * @param  float  $owed  what this reversal is entitled to take, already bounded by
     *         {@see self::headroomOn()}
     */
    private static function takeBack(
        int $storeId,
        int $customerId,
        int $orderId,
        float $owed,
        string $reason
    ): float {
        if ($owed < LoyaltyLedger::EPSILON) {
            return 0.0;
        }

        $before = self::balanceFor($storeId, $customerId, toSpend: true);
        $take = min($owed, $before);

        if ($take < LoyaltyLedger::EPSILON) {
            /*
             * NOTHING LEFT TO TAKE, AND THE FACT IS STILL WORTH WRITING -- a zero movement is
             * refused by the ledger, so it is recorded where it can be read instead: the shortfall
             * is the whole of what this reversal was owed.
             */
            report(new \RuntimeException(
                'A loyalty reversal for order ' . $orderId . ' in store ' . $storeId
                . ' could take back nothing: ' . round($owed, 2) . ' points were owed and '
                . 'the balance is ' . round($before, 2) . '.'
            ));

            return 0.0;
        }

        $shortfall = round($owed - $take, 2);

        $movement = LoyaltyLedger::observe(
            storeId: $storeId,
            customerId: $customerId,
            kind: LoyaltyLedger::ADJUST,
            delta: -$take,
            balanceBefore: $before,
            balanceAfter: round($before - $take, 2),
            source: self::SOURCE,
            orderId: $orderId,
            reason: $shortfall >= LoyaltyLedger::EPSILON
                ? $reason . ' (short by ' . $shortfall . ' points already spent)'
                : $reason,
        );

        /*
         * NOTHING TAKEN BACK IS REPORTED AS NOTHING TAKEN BACK. {@see self::earnForOrder()} carries
         * the reasoning: a reversal whose row was not written left the points on the balance, so
         * answering with the figure it meant to take would be a claim the table contradicts.
         */
        if ($movement === null) {
            return 0.0;
        }

        return round($take, 2);
    }

    /**
     * DERIVE AN ORDER'S STORE AND SHOPPER FROM THE ORDER ROW, AND REFUSE A CLAIM THAT DISAGREES.
     *
     * ONE OWNER FOR THE RULE THAT MAKES BOTH ID-ONLY ENTRY POINTS SAFE.
     * {@see self::reverseForOrderId()}'s docblock carries the whole argument: the pair is derived
     * from the record and never taken from the caller, and a caller that asserts a store is
     * COMPARED rather than trusted, because discarding a disagreeing claim turns an attempt to aim
     * a debit at another tenant into a successful foreign debit. A caller that asserts no store
     * asserts nothing and is not refused for it.
     *
     * THE WHOLE ROW, NOT A TWO-COLUMN PROJECTION, AND THAT IS A MEASUREMENT.
     *
     * This read was `->first(['store_id', 'customer_id'])`. A test that renamed
     * `orders.customer_id` to prove the failure path PASSED, and the reason is a SQLite
     * misfeature rather than anything in this method: Laravel's grammar quotes a projected
     * column with DOUBLE quotes, and SQLite resolves a double-quoted identifier it does not
     * recognise as a STRING LITERAL. So the query returned a column literally named
     * `"customer_id"` holding the text `customer_id`, with NO error -- the accessor read
     * null, the caller's guard refused, and the case was green for a reason it did not claim.
     * MySQL would have raised an unknown-column error, which is `CLAUDE.md`'s "SQLite hides
     * real MySQL defects" arriving on identifier quoting rather than on type affinity.
     *
     * Reading the row whole costs one row's columns and removes that interaction from a
     * money path entirely: a missing column is then a missing PROPERTY, which the two casts
     * below turn into `0`, which every caller of this method refuses, on either engine.
     *
     * @return array{0: int, 1: int}|null the store and customer, or null for no such order or a
     *         claim that disagrees
     */
    private static function ownerOf(int $orderId, ?int $claimedStoreId): ?array
    {
        $order = DB::table('orders')->where('id', $orderId)->first();

        if ($order === null) {
            return null;
        }

        $ownerStoreId = (int) ($order->store_id ?? 0);
        $customerId = (int) ($order->customer_id ?? 0);

        if ($claimedStoreId !== null && $claimedStoreId > 0 && $claimedStoreId !== $ownerStoreId) {
            return null;
        }

        return [$ownerStoreId, $customerId];
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Redeeming
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * WHAT A SHOPPER MAY REDEEM RIGHT NOW, as the panel states it.
     *
     * @return array{balance: float, value: float, min: int, can_redeem: bool, reason: string|null}
     */
    public function quoteFor(int $customerId): array
    {
        $balance = self::balanceFor($this->storeId, $customerId);

        $quote = [
            'balance' => $balance,
            'value' => $this->valueOf($balance),
            'min' => $this->minRedeemPoints,
            'can_redeem' => false,
            'reason' => null,
        ];

        if (! $this->rewardsAnything()) {
            $quote['reason'] = 'programme_off';

            return $quote;
        }

        if ($balance + LoyaltyLedger::EPSILON < $this->minRedeemPoints) {
            $quote['reason'] = 'below_minimum';

            return $quote;
        }

        if ($quote['value'] <= 0) {
            $quote['reason'] = 'worth_nothing';

            return $quote;
        }

        $quote['can_redeem'] = true;

        return $quote;
    }

    /**
     * SPEND THE WHOLE BALANCE ON ONE SINGLE-USE COUPON. Policy decision 4.
     *
     * Returns the coupon code, or null with nothing written. The debit and the coupon are ONE
     * TRANSACTION: a coupon without its debit is free money, and a debit without its coupon is a
     * shopper's points destroyed. Either is worse than the redemption failing.
     *
     * THE WHOLE BALANCE AND NOT AN AMOUNT THE SHOPPER TYPES, deliberately. A partial redemption
     * needs a second validator over an attacker-controlled number on a money path, and it buys a
     * shopper nothing they cannot get by redeeming again later; the minimum is the merchant's rule
     * and the maximum is their whole balance.
     *
     * `minimum_spend` CARRIES THE MERCHANT'S MAXIMUM-SHARE RULE, which is what keeps this out of the
     * pricing path altogether: a coupon worth 20.00 with a 50% share limit is written with a
     * minimum spend of 40, so the existing checkout refuses it on a smaller basket without one line
     * of pricing code changing. The column is an `integer`, so the bound is rounded UP — rounding
     * down would let the share be exceeded by up to one unit.
     */
    public function redeemFor(int $customerId): ?string
    {
        $quote = $this->quoteFor($customerId);

        if (! $quote['can_redeem']) {
            return null;
        }

        $points = $quote['balance'];
        $value = $quote['value'];

        try {
            return RetriedTransaction::run(function () use ($customerId, $points, $value): ?string {
                /*
                 * READ AGAIN, AND LOCKED. The quote above is only a quote: two clicks arriving together
                 * both see the full balance. Reading it again without the lock was not enough either --
                 * measured on MariaDB, eight clicks at once turned 20 balances into 58 coupons.
                 */
                $balance = self::balanceFor($this->storeId, $customerId, toSpend: true);

                if (abs($balance - $points) >= LoyaltyLedger::EPSILON) {
                    return null;
                }

                $code = $this->issueCode();

                if ($code === null) {
                    return null;
                }

                $movement = LoyaltyLedger::record(
                    storeId: $this->storeId,
                    customerId: $customerId,
                    kind: LoyaltyLedger::REDEEM,
                    delta: -$points,
                    balanceBefore: $balance,
                    balanceAfter: 0.0,
                    source: self::SOURCE,
                    redemptionClaimed: true,
                    reason: 'Redeemed for coupon ' . $code,
                );

                if ($movement === null) {
                    return null;
                }

                Coupon::forceCreate([
                    'coupon_name' => 'Loyalty points',
                    'coupon_code' => $code,
                    'coupon_type' => 'flat',
                    'discount_amount' => $value,
                    /*
                     * THE SHARE RULE, STRUCTURALLY. See the method docblock: rounded UP, because
                     * rounding down lets the configured share be exceeded.
                     */
                    'minimum_spend' => (int) ceil(($value * 100) / max(1, $this->maxOrderSharePercent)),
                    'coupon_limit' => 1,
                    'coupon_limit_user' => 1,
                    'coupon_expiry_date' => Carbon::now()->addDays($this->couponDays)->toDateString(),
                    'status' => 1,
                    'store_id' => $this->storeId,
                ]);

                return $code;
            });
        } catch (\Throwable $e) {
            RetriedTransaction::rethrowIfLost($e);
            report($e);

            return null;
        }
    }

    /**
     * A CODE NOBODY CAN GUESS, UNIQUE WITHIN THE STORE.
     *
     * `random_int` AND NOT `rand`, because this is a bearer instrument: `rand()` is a predictable
     * generator and the codes it produces are enumerable from one observed value. Twelve characters
     * from a 31-letter alphabet is about 59 bits.
     *
     * THE UNIQUENESS CHECK STATES THE STORE, and the reason is the same one that made the referral
     * issuer wrong: `Coupon` carries no global scope at all, so a check without a store predicate
     * asks a platform-wide question and would eventually refuse a code for a reason no merchant can
     * see.
     *
     * AND IT GOES THROUGH `Coupon::findByExactCode()` WITH `$activeOnly = false`, which is a
     * correction: the first version asked `DB::table('coupons')->where('coupon_code', ...)`
     * directly, and `CouponDiscountAuthorizationTest::test_no_storefront_coupon_code_lookup_bypasses_the_status_gate`
     * refused it -- rightly, because that census exists to keep ONE chokepoint for narrowing a
     * coupon by its code, and a ninth lookup outside it is how the status gate stops covering
     * everything. The third argument is the whole point here: a code held by a DEACTIVATED coupon
     * is still taken, so this is the one caller that must see past the status gate, and saying so
     * through the helper's own parameter is better than saying it in a comment beside a raw query.
     */
    private function issueCode(): ?string
    {
        $alphabetSize = strlen(self::CODE_ALPHABET);

        for ($attempt = 0; $attempt < self::CODE_ATTEMPTS; $attempt++) {
            $code = self::CODE_PREFIX;

            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, $alphabetSize - 1)];
            }

            $taken = Coupon::findByExactCode(
                $code,
                fn ($query) => $query->where('store_id', $this->storeId),
                false,
            ) !== null;

            if (! $taken) {
                return $code;
            }
        }

        return null;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * What each side sees
     * ---------------------------------------------------------------------------------------------
     */

    /** One shopper's movements, newest first, for their own panel. */
    public static function historyFor(int $storeId, int $customerId, int $limit = self::HISTORY_LIMIT): array
    {
        if (! self::substrateAvailable() || $storeId <= 0 || $customerId <= 0) {
            return [];
        }

        return LoyaltyPointTransaction::query()
            ->where('store_id', $storeId)
            ->where('customer_id', $customerId)
            ->where('source', self::SOURCE)
            ->orderByDesc('id')
            ->limit(max(1, min(500, $limit)))
            ->get()
            ->all();
    }

    /**
     * THE MERCHANT'S VIEW OF THEIR OWN PROGRAMME.
     *
     * EVERY FIGURE IS ONE AGGREGATE OVER AN INDEXED PREDICATE, and the outstanding total is derived
     * from the same two sums the balance is, so the screen and a shopper's panel cannot disagree.
     *
     * @return array{enabled: bool, substrate: bool, vendored: bool, members: int, earned: float, redeemed: float, reversed: float, outstanding: float, outstanding_value: float, redemptions: int}
     */
    public static function summaryFor(int $storeId): array
    {
        $programme = self::forStore($storeId);

        $summary = [
            'enabled' => $programme->rewardsAnything(),
            'substrate' => self::substrateAvailable(),
            'vendored' => LoyaltyBalance::available(),
            'members' => 0,
            'earned' => 0.0,
            'redeemed' => 0.0,
            'reversed' => 0.0,
            'outstanding' => 0.0,
            'outstanding_value' => 0.0,
            'redemptions' => 0,
        ];

        if (! LoyaltyLedger::available() || $storeId <= 0) {
            return $summary;
        }

        /*
         * FOUR BUILDER AGGREGATES AND DELIBERATELY NO `selectRaw`. A `groupBy('kind')` with
         * `selectRaw('count(*)')` and `selectRaw('sum(points_delta)')` is the obvious one-query
         * version, and it was the first draft. It was rewritten because CLAUDE.md records what a raw
         * projection costs on this surface: `BuilderRawQueryVisibilityTest` measures exactly those
         * sites, 34 of them left `ReportController` for the same reason, and the benefit here is two
         * saved round trips on a screen a merchant opens by hand. `sum()` and `count()` are builder
         * aggregates, so these reach no raw-SQL census at all and run on both engines.
         */
        $base = static fn (): \Illuminate\Database\Query\Builder => DB::table('loyalty_point_transactions')
            ->where('store_id', $storeId)
            ->where('source', self::SOURCE);

        $summary['earned'] = round((float) $base()->where('kind', LoyaltyLedger::EARN)->sum('points_delta'), 2);
        $summary['redeemed'] = round(-(float) $base()->where('kind', LoyaltyLedger::REDEEM)->sum('points_delta'), 2);
        $summary['reversed'] = round(-(float) $base()->where('kind', LoyaltyLedger::ADJUST)->sum('points_delta'), 2);
        $summary['redemptions'] = (int) $base()->where('kind', LoyaltyLedger::REDEEM)->count();

        $summary['outstanding'] = max(0.0, round(
            $summary['earned'] - $summary['redeemed'] - $summary['reversed'],
            2
        ));
        $summary['outstanding_value'] = $programme->valueOf($summary['outstanding']);

        $summary['members'] = (int) $base()->distinct()->count('customer_id');

        return $summary;
    }

    /** The shopper, read under the store, with the scope dropped. See `ReferralProgramme`. */
    public static function customerInStore(int $storeId, int $customerId): ?Customer
    {
        if ($storeId <= 0 || $customerId <= 0) {
            return null;
        }

        return Customer::withoutGlobalScope(StoreScope::class)
            ->where('customers.store_id', $storeId)
            ->where('customers.id', $customerId)
            ->first();
    }

    private static function readBoundedFloat($raw, float $min, float $max, float $fallback): float
    {
        if ($raw === null || trim((string) $raw) === '') {
            return $fallback;
        }

        $value = filter_var(trim((string) $raw), FILTER_VALIDATE_FLOAT);

        if ($value === false) {
            return $fallback;
        }

        return max($min, min($max, (float) $value));
    }
}
