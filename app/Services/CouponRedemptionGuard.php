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
 * {@see claim()} is called **inside the order writer's own transaction, before the ORDER is
 * written** -- and that qualifier is load-bearing, because the first version of this sentence said
 * "before anything is written" and a reviewer found three give-backs missing behind it (F1,
 * 2026-12-06). The storefront writers decrement stock and take a 120-second duplicate-submission
 * claim **before** they open the transaction, both in autocommit, so a caller refusing on this
 * guard's verdict must compensate those two itself: `DB::rollBack()` is correct and reaches
 * neither of them. See `Api\ApiController::ssCompensateRefusedOrder()`. (The third was the shopper's
 * basket; since 2026-12-22 it is emptied inside the transaction and needs no give-back.) It takes
 * `lockForUpdate()` on the `coupons` row, so every concurrent redemption of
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
        /*
         * `activeOnly: false` IS DELIBERATE AND IT IS NOT A RELAXATION -- F3, independent review.
         *
         * `findByExactCode()`'s own docblock says it exists for one caller. This is the second,
         * and the reason is that this guard must cap the row `CouponRedemptionRecorder` will
         * RECORD, and the recorder opts out of the active filter for its own documented reason. If
         * a later change "restores the invariant" by passing `true` here, a coupon deactivated
         * between preview and write resolves to NULL, `claim()` answers `NO_COUPON`, **neither
         * call site branches on `NO_COUPON`** -- so no cap check runs at all while the recorder
         * still writes the redemption. That is a silent cap bypass, which is why the two must stay
         * in step.
         */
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
         * **AND THE TWO LIMITS COME OFF THIS LOCKED ROW, NOT OFF THE ELOQUENT MODEL.** The earlier
         * version selected `value('id')` and then read `$coupon->coupon_limit`, which is a
         * `Cachable` model's attribute: the COUNTS were the locked row's and the THRESHOLDS they
         * were compared against could be a cached row's, so a merchant who had just lowered a cap
         * would have been decided against the old number. Independent review, 2026-12-06 -- it is
         * this class's own argument about `DB::table()` versus Eloquent, not carried through to the
         * limits. The lock statement already touches the row, so selecting the two columns from it
         * costs nothing.
         */
        $ssLocked = DB::table('coupons')
            ->where('id', $coupon->id)
            ->lockForUpdate()
            ->first(['id', 'coupon_limit', 'coupon_limit_user']);

        if ($ssLocked === null) {
            /* Deleted between the resolve and the lock. Nothing to cap and nothing to record. */
            return self::NO_COUPON;
        }

        $totalLimit = $ssLocked->coupon_limit === null ? 0 : (int) $ssLocked->coupon_limit;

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

        $userLimit = (int) ($ssLocked->coupon_limit_user ?: 0);

        if ($userLimit > 0 && $this->userUses($coupon->id, $customerId, $email, $excludeOrderId) >= $userLimit) {
            return self::USER_SPENT;
        }

        return self::OK;
    }

    /**
     * THE SAME VERDICT, AT A SITE WHERE REFUSING WOULD TAKE MONEY AND CREATE NOTHING.
     * ---------------------------------------------------------------------------------------------
     *
     * `P04-P2-02`, second slice. Ten further sites compare `coupon_limit_user` by hand:
     * {@see \App\Services\PaymentService::getProductStatus()}, {@see
     * \App\Http\Controllers\PaymentController::getProductStatus()} and ::whatsapp(), and one
     * method each in `PayUPaymentController`, `NMIPayController`, `KhaltiPaymnetController`,
     * `EasebuzzController`, `CinetPayController`, `PaiementProPaymentController` and
     * `AuthorizeNetPaymnetController`. **EIGHT OF THE TEN ARE GATEWAY RETURNS, so by the time the
     * comparison runs the shopper has already paid** -- measured, not inferred: the shopper reaches
     * seven of them by coming back from the provider's own page, and the eighth
     * (`NMIPayController::getNMIProductStatus()`) charges the card ITSELF, through
     * `NmiService::chargeSale()`, roughly 140 lines ABOVE its cap comparison, under a docblock whose
     * own words are *"everything above this line can refuse WITHOUT taking money"*.
     *
     * So at those eight a refusal is not a safe default. It is the worst available outcome: the card
     * is charged, the order is not written, and the shopper has paid for nothing. **This method
     * therefore NEVER REFUSES.**
     *
     * **AND IT IS USED AT ALL TEN, INCLUDING THE TWO THAT ARE PRE-CAPTURE** -- which was not the
     * first design and is the better one. Those two were given {@see claim()} and a refusal on the
     * reasoning that a pre-capture refusal costs the shopper nothing, and
     * `WebCheckoutCouponRedemptionTest::
     * test_a_one_per_shopper_coupon_cannot_be_used_twice_through_the_web_checkout` went red: its own
     * premise states this application's rule, which is **refuse the DISCOUNT, not the ORDER** -- the
     * second checkout still writes an order, with `coupon_price` 0. "Is a refusal safe here" and "is
     * a refusal the rule here" are two questions and only the first had been asked. So no refusal is
     * added at any of the ten; the refusal lives only in the two storefront API writers, where
     * `apply_coupon()`'s preview is the thing it must agree with. It answers the verdict {@see claim()} would have answered and, when
     * a cap is already spent, records it where an operator can see it. The decision is deliberate
     * and it is recorded here rather than in a document: at a post-capture site the correct
     * behaviour is to honour the order and surface the overrun, and the correct FIX is to move the
     * comparison above the capture, which is a restructuring of four-figure-line money handlers and
     * a separate slice.
     *
     * WHAT IT IS GOOD FOR TODAY. Three things the hand-rolled comparison does not do, all of which
     * this reports without changing a single refusal:
     *
     *   - the **total** cap (`coupon_limit`) is compared at NONE of the ten sites, only
     *     `coupon_limit_user`; so a coupon limited to 50 redemptions in total is unchecked on every
     *     gateway path;
     *   - the per-user cap is compared only inside `if (! auth('customers')->user())`, i.e. **for
     *     guests only**, so a signed-in shopper's cap is unchecked on every gateway path;
     *   - the guest comparison matches a posted `billing_info.email` against
     *     `Coupon::PerUsesCouponCount()` with no normalisation, where {@see claim()} compares
     *     `LOWER(TRIM(...))`.
     *
     * The `$site` string names the call site in the log record. It is not used for control flow.
     */
    public function observe(
        Store $store,
        ?string $code,
        ?int $customerId = null,
        ?string $email = null,
        ?int $excludeOrderId = null,
        string $site = 'unknown'
    ): string {
        $verdict = $this->claim($store, $code, $customerId, $email, $excludeOrderId);

        if ($verdict === self::OK || $verdict === self::NO_COUPON) {
            return $verdict;
        }

        /*
         * `\Log::warning` and not an exception, and not a flash message: the shopper has paid and
         * must get their order. This is the merchant's and the operator's signal, and it is the
         * signature the tests key reachability on -- a status code cannot distinguish this branch
         * from the handler's six other redirects.
         */
        \Illuminate\Support\Facades\Log::warning('coupon redemption cap overrun admitted post-capture', [
            'site' => $site,
            'verdict' => $verdict,
            'store_id' => $store->id,
            'coupon_code' => $code,
            'customer_id' => $customerId,
            'email' => $email,
            'order_id' => $excludeOrderId,
        ]);

        return $verdict;
    }

    /**
     * For an order writer that has taken no money yet: why an order that carries a discount may no longer be written,
     * or null. Called first thing inside the transaction that writes the order.
     *
     * A coupon that is spent when the checkout begins is left off and the order is written without it; that rule
     * stands. This is for the shoppers who were all granted the last use at the same moment: 13 of 13 single-use
     * coupons were taken more than once that way. The order in hand holds a discounted price, so it is not written,
     * and the shopper is told rather than handed a price they have not seen. Their basket is untouched, and the next
     * attempt goes through at the full price.
     *
     * @param  array<string, mixed>  $input  what the writer was handed, for the code of the coupon
     */
    public function refusalForDiscountedOrder(Store $store, mixed $discount, array $input, ?int $customerId): ?string
    {
        if ((float) $discount <= 0) {
            return null;
        }

        $code = ! empty($input['coupon_code']) ? $input['coupon_code'] : (((array) ($input['cartlist'] ?? []))['coupon_code'] ?? null);
        $email = ((array) ($input['billing_info'] ?? []))['email'] ?? null;

        return match ($this->claim($store, is_scalar($code) ? (string) $code : null, $customerId, is_scalar($email) ? (string) $email : null)) {
            self::TOTAL_SPENT => __('This coupon has been fully redeemed.'),
            self::USER_SPENT => __("Sorry, you've exceeded the usage limit for this coupon. Please choose another coupon or proceed without applying one."),
            default => null,
        };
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
             * THE LEGACY ATTRIBUTION. It is counted because rows written before `P1-ORD-01` carry
             * no usable `user_id`. Normalised on BOTH sides, which is the asymmetry
             * `usesByCustomer()` already fixed in PHP; done in SQL here because the count must
             * happen inside the lock window.
             *
             * `order_billing_details.email` IS WRITTEN STRAIGHT FROM THE REQUEST, so a shopper can
             * post a victim's address and drive the VICTIM's count up. That is pre-existing and
             * deliberate -- `Coupon::usesByCustomer()` has the identical `max()` and the preview
             * already refuses on it, and a guard laxer than the preview is the worse error (F4,
             * independent review: this sentence previously said the limb "cannot be trusted
             * upward", which is backwards -- raising the count is precisely what `max()` lets a
             * posted address do; what it cannot do is LOWER anyone's count).
             *
             * ── THE LOCK IS ON THE `user_coupons` SIDE AND THE JOIN IS READ PLAIN ──────────────
             *
             * F2, independent review, and MEASURED on MariaDB 10.11 rather than reasoned. The
             * first version took `FOR UPDATE` over the JOIN. `order_billing_details` has **no
             * index of any kind** -- its only migration declares
             * `$table->integer('order_id')->default(0)` and nothing else -- and no index can serve
             * a `LOWER(TRIM(email))` predicate, so `EXPLAIN` gave `type: ALL` on BOTH tables with
             * `Using join buffer (flat, BNL join)`, i.e. the BNL join discarded even
             * `user_coupons`'s own `coupon_id` index. InnoDB locks every row a locking read
             * EXAMINES, not only those it matches, so the lock set spanned the unindexed table
             * entirely. Held to the caller's `commit()`, **a concurrent INSERT into
             * `order_billing_details` for ANOTHER TENANT's order was blocked**, as was one for a
             * brand-new order id: a coupon checkout in one store stalled every other tenant's.
             *
             * THE FIRST PROBE OVERSTATED IT AND THE CORRECTED READING IS THE ONE TO CARRY. At 50
             * rows a table all four concurrent writes blocked, including a DIFFERENT coupon's
             * redemption, because the optimiser scans a toy table. Re-measured at 20,000 rows a
             * table, which is the size the harness now seeds: the old shape blocks TWO of three,
             * because `user_coupons` is reached by `k_coupon` even inside the join and is locked by
             * RANGE in both shapes. So the precise harm is "all of `order_billing_details`, which
             * is every tenant's", not "everything" -- and a harness that seeds a toy table measures
             * the optimiser rather than the lock.
             *
             * NARROWED, NOT INDEXED: an index on a production table is a persistent migration and
             * an escalation, and it is not needed. The phantom this limb must refuse is a rival
             * `user_coupons` row, and a rival's billing row cannot exist without one -- so the
             * locking read goes on `user_coupons` over `coupon_id`, and the e-mail comparison is
             * read plain. Re-measured at 20,000 rows a table so the optimiser behaves as it would
             * in production: `EXPLAIN` gives `type: ref`, `key: user_coupons_coupon_id_foreign`,
             * `rows: 100`, and of the same three concurrent writes **only the one that is the
             * phantom is blocked** -- `order_billing_details` is free for every tenant, a different
             * coupon's redemption is free, and a rival redemption of THIS coupon waits. Both shapes
             * are kept in `verify-coupon-redemption-cap-on-mysql.php` section [6], the old one as a
             * control, so this negative cannot decay into a belief.
             *
             * IT CANNOT BE FOLDED INTO `totalUses()`, which takes the same locking read: that
             * method only runs when `coupon_limit > 0`, and 0 is the schema default. The lock has
             * to be taken here or a coupon with a per-user cap and no total cap would have none.
             */
            DB::table('user_coupons')->where('coupon_id', $couponId)->lockForUpdate()->count();

            /*
             * `distinct()->count('user_coupons.id')` AND `order_id > 0`, AND BOTH ARE CORRECTIONS
             * FROM AN INDEPENDENT REVIEW RATHER THAN DEFENSIVE NOISE (F-1, 2026-12-06).
             *
             * This limb is required to restate `Coupon::usesByCustomer()`'s comparison, and the
             * first version did not: that scope walks REDEMPTION ROWS and takes at most ONE e-mail
             * per row (`Coupon::PerUsesCouponCount()` ends in `->pluck('email')->first()`), while a
             * plain `count()` over this join counts JOIN ROWS. `order_billing_details` carries no
             * index and no uniqueness of any kind -- measured, see the note above -- so two billing
             * rows for one order made this count 2 where the preview counted 1.
             *
             * AND THE MULTIPLIER COULD COME FROM ANOTHER TENANT. `user_coupons.order_id` defaults
             * to 0 with its foreign key commented out in the migration, and
             * `order_billing_details.order_id` defaults to 0 as well, so a redemption row carrying
             * the default joins EVERY tenant's orphaned billing rows. The join key degenerates to
             * the default value on both sides. `> 0` removes that arm, and the report command
             * beside this class exists precisely because nobody has ever looked for such rows.
             *
             * `> 0` DOES make this limb count less than `usesByCustomer()` would for such a row --
             * the preview has the same degenerate lookup and no `> 0` -- and that divergence is in
             * the harmless direction: the preview then refuses FIRST, so the shopper is told the
             * coupon is unavailable before any discount is shown and no order is at risk. The
             * forbidden direction is the other one.
             *
             * THE DIRECTION OF THE HARM IS WHY THIS IS NOT COSMETIC. This limb drives a REFUSAL,
             * and `max($byId, $byEmail)` below can only raise the count, never lower it -- so an
             * overcount makes `claim()` answer `USER_SPENT` where `apply_coupon()`'s preview had
             * just told the shopper "applied successfully", which is the preview/charge
             * disagreement this class's own header forbids. The shopper loses the ORDER, not the
             * discount. No test in the suite could see it: every per-user case uses
             * `coupon_limit_user = 1`, the one cap value at which one row and three rows give the
             * same verdict.
             */
            $query = DB::table('user_coupons')
                ->join('order_billing_details', 'order_billing_details.order_id', '=', 'user_coupons.order_id')
                ->where('user_coupons.coupon_id', $couponId)
                ->where('user_coupons.order_id', '>', 0)
                ->whereRaw('LOWER(TRIM(order_billing_details.email)) = ?', [$normalised]);

            if ($excludeOrderId !== null) {
                $query->where('user_coupons.order_id', '!=', $excludeOrderId);
            }

            $byEmail = (int) $query->distinct()->count('user_coupons.id');
        }

        return max($byId, $byEmail);
    }
}
