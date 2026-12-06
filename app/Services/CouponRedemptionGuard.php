<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\Store;
use Illuminate\Support\Facades\DB;

/**
 * THE COUPON CAPS, ENFORCED AT THE MOMENT OF REDEMPTION RATHER THAN AT THE MOMENT OF PREVIEW.
 * =================================================================================================
 *
 * `P04-P2-02`. Every coupon cap in this application is a **count on `user_coupons`** --
 * `Coupon::UsesCouponCount()`, `Coupon::usesByCustomer()`, `Coupon::PerUsesCouponCount()`,
 * `Coupon::coupon_uses()`. `CouponRedemptionRecorder` records truthfully (P4-F134 / P4-F135) and
 * `Api\ApiController::apply_coupon()` reads the caps; **nothing made the read and the write one
 * decision**, and that is this class's whole subject.
 *
 * ── THE SHAPE, AND WHY NO TEST IN THE SUITE COULD SEE IT ────────────────────────────────────────
 *
 * The sequence a storefront order runs is:
 *
 *   1. `apply_coupon()`  -- `SELECT COUNT(*) FROM user_coupons WHERE coupon_id = ?`, compared with
 *                           `coupons.coupon_limit` through `Coupon::applyUsageLimit()`.
 *   2. ... the whole order is computed ...
 *   3. `DB::beginTransaction()`, the order row is written,
 *   4. `CouponRedemptionRecorder::record()` -- `INSERT INTO user_coupons`.
 *
 * Step 1 is a READ and step 4 is the INSERT it was deciding about, with no lock between them and
 * **no unique index on `user_coupons` of any kind** (measured on a real MariaDB by
 * `verify-coupon-redemption-cap-on-mysql.php` section [1]: the table carries `PRIMARY` and the two
 * foreign-key indexes and nothing else). So it is a READ-THEN-INSERT, which means `coupon_limit`
 * was never a cap: it was a cap *as long as no two shoppers checked out at the same moment*.
 *
 * **SQLite CANNOT DECIDE THIS AND NEITHER CAN A SEQUENTIAL TEST.** `lockForUpdate()` compiles to
 * nothing on SQLite and SQLite is a single writer, so the losing branch is unreachable there; and
 * a sequential "redeem twice" test passes against the unfixed code, because the first redemption's
 * row is committed before the second one counts. The only instrument that can see it is N
 * concurrent processes against a real engine, which is why the evidence for this class is a
 * harness and not only a test.
 *
 * ── WHAT THIS CLASS DOES ────────────────────────────────────────────────────────────────────────
 *
 * {@see claim()} is called **inside the order writer's own transaction, before anything is
 * written**. It takes `lockForUpdate()` on the `coupons` row, so every concurrent redemption of
 * ONE coupon is serialised behind the first one to arrive, re-counts the caps inside that window,
 * and answers a verdict. The lock is released when the caller's transaction ends, which is after
 * the redemption row is inserted -- so the next caller counts a table that already holds it.
 *
 * It does **not** change what the caps mean. The two comparisons are
 * `Coupon::applyUsageLimit()`'s and `apply_coupon()`'s, kept identical on purpose: a guard that
 * refused where the preview accepted would tell the shopper "applied successfully" and then refuse
 * the order, which is the preview/charge disagreement `CouponBasketAllocator` records paying for
 * twice already.
 *
 * ── THE COUNTS ARE **LOCKING** READS, AND A LOCK WITHOUT ONE IS WORSE THAN NO LOCK ──────────────
 *
 * The first version of this class took the row lock and then counted with a plain `SELECT
 * COUNT(*)`. **MEASURED ON MariaDB 10.11, 8 concurrent redemptions against `coupon_limit = 1`:
 * EIGHT were written -- MORE than the unguarded code wrote in the same run (five), and more than
 * the same guard called with no transaction at all (three).** The lock was being taken and granted
 * correctly; it made things worse.
 *
 * WHY. InnoDB's default isolation is **REPEATABLE READ**, where a plain (consistent) read answers
 * from the snapshot established at the transaction's FIRST consistent read -- and
 * `Coupon::findByExactCode()` above is that first read, before the lock exists. A locking read
 * (`SELECT ... FOR UPDATE`) is the exception: it reads the LATEST COMMITTED version. So a plain
 * count placed after the lock answers *the world as it was before this transaction waited*, which
 * is precisely the answer the lock was taken to avoid.
 *
 * AND THE LOCK IS WHAT MADE IT DETERMINISTIC. Without a lock the eight processes interleave and
 * some of them happen to read after a rival has committed, so a few are refused by luck. WITH a
 * lock every waiter is released in turn carrying a snapshot taken before it queued, so every one
 * of them reads zero. **A lock plus a consistent read converts an intermittent overspend into a
 * guaranteed one.** Both halves of that are asserted by
 * `verify-coupon-redemption-cap-on-mysql.php`, which keeps the half-locked shape as a permanent
 * control so the reason for `lockForUpdate()` on a COUNT cannot be tidied away as redundant.
 *
 * The locking count also takes a next-key/gap lock over `coupon_id = ?`, so it refuses the phantom
 * INSERT as well as reading the current one. That is a second, independent reason it is right here.
 *
 * ── TWO READS THAT DELIBERATELY BYPASS ELOQUENT ─────────────────────────────────────────────────
 *
 * The lock and both counts go through `DB::table()` rather than through the models, and the reason
 * is not style:
 *
 *   **`Coupon` AND `UserCoupon` ARE BOTH `Cachable`.** An Eloquent read of either can be answered
 *   from the model cache without a statement reaching the server -- and a `SELECT ... FOR UPDATE`
 *   that is served from a cache **takes no lock at all**, silently, with no error and no sign in
 *   any test. Under `CACHE_STORE=database` that cache is shared between the very processes this
 *   class exists to serialise. A raw builder never reaches the model layer, so the statement is
 *   always issued. CLAUDE.md's model-caching section records the opposite direction of the same
 *   fact (a raw WRITE leaves Eloquent reads stale); a raw READ introduces no staleness, because it
 *   is the freshest answer there is.
 *
 * ── WHAT IT DOES NOT COVER, STATED RATHER THAN IMPLIED ──────────────────────────────────────────
 *
 * The two storefront API order writers (`place_order`, `ordersave`) call this. The web checkout and
 * the gateway controllers run their own copies of the per-user comparison
 * (`PaymentService::getProductStatus()` and nine `*PaymentController` siblings) and are **not**
 * guarded here; they are a named residual on `P04-P2-02` with the same measured race. Nothing in
 * this class is storefront-specific, so closing them is a call site each.
 *
 * The pre-existing **guest** evasion is also untouched and is not this class's question: a guest
 * has no principal to count on, so `coupon_limit_user` is counted through a posted billing e-mail
 * for them whatever the locking does. `Coupon::usesByCustomer()` records that, and
 * `GuestCouponRecheckTest` says so rather than letting a green imply otherwise.
 */
/*
 * NOT `final`, AND THE REASON IS A REACHABILITY FACT RATHER THAN A STYLE PREFERENCE.
 *
 * The two order writers' refusal branches are **unreachable sequentially**, and that is the correct
 * state of affairs: `apply_coupon()`'s preview and this guard count the same rows of the same table,
 * so in a single-threaded request they cannot disagree -- which is exactly the preview/charge
 * agreement `CouponBasketAllocator` records paying for twice. A refusal therefore happens only when
 * a rival redemption commits between the two, i.e. only under contention. The harness drives that
 * for real (7 of 8 children refused by the cap); a test double driven through the live route is how
 * the HANDLER's half of it -- the rollback, the message, no order written -- is held in the suite.
 * `CouponRedemptionRecorder` beside it stays `final` because nothing needs to stand in for it.
 */
class CouponRedemptionGuard
{
    /** The coupon may be redeemed: no cap it declares is spent. */
    public const OK = 'ok';

    /** There is no coupon to redeem -- no code, or no row for it in this store. */
    public const NO_COUPON = 'no_coupon';

    /** `coupons.coupon_limit` is spent. The merchant's total allowance for this coupon is gone. */
    public const TOTAL_SPENT = 'total_spent';

    /** `coupons.coupon_limit_user` is spent for this principal. */
    public const USER_SPENT = 'user_spent';

    /**
     * Serialise this redemption against every other redemption of the same coupon, and answer
     * whether the caps still permit it.
     *
     * MUST BE CALLED INSIDE A TRANSACTION. Outside one, `lockForUpdate()` is released by the
     * server the instant the statement returns, so the count that follows it is unprotected and
     * this answers exactly what the unguarded code already answered. {@see takesLockInside()}.
     *
     * @param  Store       $store      the tenant predicate; a code resolves only within it
     * @param  string|null $code       the code the shopper typed -- a LOOKUP KEY, never a value
     * @param  int|null    $customerId the server-derived principal, null for a guest
     * @param  string|null $email      the billing e-mail, for the legacy per-user count only
     * @param  int|null    $excludeOrderId an order whose own rows must not count against it, so a
     *                                     retry of one order is not refused by its own redemption
     * @return string one of the four constants above
     */
    public function claim(
        Store $store,
        ?string $code,
        ?int $customerId = null,
        ?string $email = null,
        ?int $excludeOrderId = null,
    ): string {
        $coupon = Coupon::findByExactCode(
            $code === null ? null : trim($code),
            fn ($query) => $query->where('store_id', $store->id),
            activeOnly: false
        );

        if ($coupon === null) {
            return self::NO_COUPON;
        }

        /*
         * THE SERIALISATION POINT. Everything below it is inside the window, and the window closes
         * when the CALLER's transaction ends -- i.e. after the caller has written its own
         * redemption row, which is what makes the next caller's count include it.
         *
         * `value('id')` rather than `first()`: the row's contents are already in `$coupon` and the
         * only purpose of this statement is the lock.
         */
        DB::table('coupons')->where('id', $coupon->id)->lockForUpdate()->value('id');

        $totalLimit = $coupon->coupon_limit === null ? 0 : (int) $coupon->coupon_limit;

        if ($totalLimit > 0) {
            /*
             * `>=`, NOT `>`, AND IT IS `Coupon::applyUsageLimit()`'s COMPARISON RE-STATED.
             * That scope keeps the coupon when `coupon_limit > $uses`, so it is spent at
             * `$uses >= coupon_limit`. `coupon_limit` NULL or 0 means NO TOTAL LIMIT -- the schema
             * default is 0 and `P1-ORD-01` records reading it as "exhausted" costing every
             * brand-new coupon.
             */
            if ($this->totalUses($coupon->id, $excludeOrderId) >= $totalLimit) {
                return self::TOTAL_SPENT;
            }
        }

        $userLimit = (int) ($coupon->coupon_limit_user ?: 0);

        if ($userLimit > 0 && $this->userUses($coupon->id, $customerId, $email, $excludeOrderId) >= $userLimit) {
            return self::USER_SPENT;
        }

        return self::OK;
    }

    /**
     * Is a transaction open on the connection this guard would lock on?
     *
     * Exposed so a caller, and a test, can assert the precondition rather than assume it -- the
     * failure mode of calling this outside a transaction is not an error, it is a lock that is
     * taken and released before it protects anything.
     */
    public function takesLockInside(): bool
    {
        return DB::transactionLevel() > 0;
    }

    /**
     * Every redemption of this coupon, by anyone. The total cap counts this.
     */
    private function totalUses(int $couponId, ?int $excludeOrderId): int
    {
        $query = DB::table('user_coupons')->where('coupon_id', $couponId)->lockForUpdate();

        if ($excludeOrderId !== null) {
            $query->where('order_id', '!=', $excludeOrderId);
        }

        return (int) $query->count();
    }

    /**
     * This principal's redemptions of this coupon, by the HIGHER of the two counts
     * `Coupon::usesByCustomer()` takes -- the server-derived `user_coupons.user_id` and the legacy
     * `order_billing_details.email` attribution. Neither route may lower what the other found.
     */
    private function userUses(int $couponId, ?int $customerId, ?string $email, ?int $excludeOrderId): int
    {
        $byId = 0;

        if ($customerId !== null && $customerId > 0) {
            $query = DB::table('user_coupons')
                ->where('coupon_id', $couponId)
                ->where('user_id', $customerId)
                ->lockForUpdate();

            if ($excludeOrderId !== null) {
                $query->where('order_id', '!=', $excludeOrderId);
            }

            $byId = (int) $query->count();
        }

        $byEmail = 0;
        $normalised = strtolower(trim((string) $email));

        if ($normalised !== '') {
            /*
             * THE LEGACY ATTRIBUTION, and `order_billing_details.email` is written straight from
             * the request -- so this limb cannot be the only one and cannot be trusted upward. It
             * is counted because rows written before `P1-ORD-01` carry no usable `user_id`.
             * Normalised on BOTH sides, which is the asymmetry `usesByCustomer()` already fixed in
             * PHP; done in SQL here because the count must happen inside the lock window.
             */
            $query = DB::table('user_coupons')
                ->join('order_billing_details', 'order_billing_details.order_id', '=', 'user_coupons.order_id')
                ->where('user_coupons.coupon_id', $couponId)
                ->whereRaw('LOWER(TRIM(order_billing_details.email)) = ?', [$normalised])
                ->lockForUpdate();

            if ($excludeOrderId !== null) {
                $query->where('user_coupons.order_id', '!=', $excludeOrderId);
            }

            $byEmail = (int) $query->count();
        }

        return max($byId, $byEmail);
    }
}
