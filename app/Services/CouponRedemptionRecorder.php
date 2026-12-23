<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderCouponDetail;
use App\Models\Store;
use App\Models\UserCoupon;
use Illuminate\Support\Facades\DB;

/**
 * THE ONE PLACE A COUPON REDEMPTION IS RECORDED. P4-F134 / P4-F135.
 * =================================================================
 *
 * WHY `user_coupons` IS NOT AN AUDIT TABLE. Every coupon cap in the application is a count on it:
 * `Coupon::usesByCustomer()`, `Coupon::PerUsesCouponCount()`, `Coupon::coupon_uses()` and
 * `Coupon::UsesCouponCount()`. A redemption missing from that table is a limit that cannot fire; a
 * redemption wrongly in it is an allowance a shopper never spent. Both happened, in opposite
 * directions, on the two API order writers:
 *
 *   P4-F134 — `ordersave` recorded NOTHING, for every order. Its child-row block was gated on
 *   `isset($coupon_data['coupon_id'])`, and the complete set of keys that handler ever puts in
 *   `$order_array['coupon_info']` is message / status / code / discount / discount_string /
 *   discount_string2 / price / discount_amount. There is no `coupon_id`, so the guard was always
 *   false. MEASURED end to end: a coupon with `coupon_limit_user = 1` discounted TWO orders for the
 *   same shopper through `POST /api/{slug}/order-save`.
 *
 *   P4-F135 — `place_order` recorded a REFUSED coupon. Its block was gated on
 *   `!empty($request->coupon_info)` -- the request -- rather than on whether the server's own
 *   `apply_coupon()` accepted anything, and every column came from that request array, including
 *   the discount amount. It also resolved `Coupon::find($coupon_data['coupon_id'])`, a
 *   caller-named id with no store predicate. MEASURED: it additionally answered HTTP 500 with NO
 *   ORDER AT ALL (`Undefined array key "coupon_id"`) for any client that posted the code it typed
 *   without the server-derivable fields beside it.
 *
 * THE ONE RULE THIS CLASS EXISTS TO HOLD. The caller supplies a CODE, because that is the only
 * thing a client can honestly know. Everything else -- which coupon row, its name, its type, its
 * configured discount, whose redemption it is -- is derived here. Nothing on a request may name a
 * coupon by id: CLAUDE.md records that a predicate built from caller-supplied input is not a check,
 * and `Coupon::find()` on a posted id reaches every tenant's coupons.
 *
 * IT RECORDS ONLY WHAT THE SERVER ACTUALLY GRANTED. `$discountAmount` is the server's own figure --
 * `$order->coupon_price`, written from `apply_coupon()`'s answer -- so a coupon the server refused
 * has nothing to record and this returns null without writing. That is F135 closed at the source
 * rather than at each caller.
 *
 * IDEMPOTENT PER ORDER -- AND UNTIL `P04-P2-02` THAT SENTENCE WAS A READ-THEN-INSERT. It read:
 * *"A retry, or a second call from a handler that later grows one, must not double a cap. The order
 * already has its own uniqueness upstream; this adds the narrow guarantee that one order never
 * counts twice against one coupon."* The guarantee was a `SELECT ... LIMIT 1` followed by two
 * INSERTs, over two tables that carry **no unique index of any kind** -- measured on a real
 * MariaDB by `verify-coupon-redemption-cap-on-mysql.php` section [1], not inferred from the
 * migrations. So two concurrent calls for one order both read nothing and both wrote: the
 * `user_coupons` row the caps count, twice, and an `order_coupon_details` row twice, whose
 * `applied_discount_amount` is a REFUND ENTITLEMENT CAP. MEASURED, 8 concurrent calls for one
 * order and one coupon: 8 detail rows and 8 redemptions where the sentence promised one.
 *
 * SQLite COULD NOT HAVE SHOWN THIS. It is a single writer, so a sequential "call it twice" test
 * passes against the unfixed code -- the first call's row is there for the second to find.
 *
 * THE GUARANTEE IS NOW REAL, AND IT IS THE SAME LOCK THE CAPS USE. {@see
 * App\Services\CouponRedemptionGuard} takes `lockForUpdate()` on the coupon row; this method
 * takes it too, immediately before the existence check, so the check and the two inserts are one
 * serialised window per coupon. Both callers already hold a transaction (below), which is what
 * makes the lock outlive the statement. A unique index would be the stronger instrument and is
 * **deliberately not added**: both tables may already hold duplicates written by the pre-fix
 * writers this class replaced, so a `unique` migration would fail on a real deployment rather than
 * protect it -- recorded as a residual on `P04-P2-02` with the reconciliation it would need first.
 *
 * NO TRANSACTION OF ITS OWN. Both callers are already inside one (P4-F026 wrapped them), and a
 * nested boundary here would let a `rollBack()` in a caller's catch roll back to the wrong level --
 * the exact hazard `ordersave` documents around `$ssTransactionDepth`.
 *
 * WHAT `$finalAmount` IS, AND IS NOT -- recorded because an independent review traced it and the
 * answer is not the obvious one. It is the caller's own post-discount BASKET SUBTOTAL, which is
 * neither `orders.final_price` (that adds tax and delivery) nor `product_price - discountAmount`
 * (for a flat coupon worth more than the basket, `apply_coupon`'s face value is uncapped while the
 * cart allocator floors its discount at the basket, so the two columns of one row can disagree).
 * Both figures are server-derived -- no caller input reaches either -- so this is a question of
 * reporting fidelity rather than of money, and it is written down rather than quietly relied on.
 * The pre-fix column took this value straight from the request, so it is strictly better than it was.
 */
final class CouponRedemptionRecorder
{
    /**
     * Record one redemption, from the server's own resolution.
     *
     * @param Order       $order          the order that has just been written
     * @param Store       $store          the tenant predicate; a code is resolved only within it
     * @param string|null $code           the coupon code the caller typed -- a LOOKUP KEY, never a value
     * @param float       $discountAmount what the SERVER granted; <= 0 records nothing
     * @param float       $finalAmount    the post-discount total the server computed
     * @param int|null    $customerId     server-derived; null for a guest checkout
     * @param float|null  $appliedDiscount `GAP-1401`: the amount by which THIS ORDER'S STORED
     *                                     TOTAL is lower because of the coupon -- not the coupon's
     *                                     configured value, and not what `apply_coupon()` said it
     *                                     would be. `null` means the caller cannot establish it,
     *                                     which leaves `applied_discount_amount` NULL and every
     *                                     reader on its pre-existing arithmetic. See
     *                                     App\Support\Commerce\AppliedCouponDiscount for the two
     *                                     API writers' figures and why they differ.
     * @param bool        $openedFreeDelivery the coupon took nothing off, and was what made delivery free: a use
     *
     * @return OrderCouponDetail|null the row written, or null when there was nothing to record
     */
    public function record(
        Order $order,
        Store $store,
        ?string $code,
        float $discountAmount,
        float $finalAmount,
        ?int $customerId = null,
        ?float $appliedDiscount = null,
        bool $openedFreeDelivery = false,
    ): ?OrderCouponDetail {
        // The server granted nothing, so there is nothing to record. This is F135's whole fix.
        if ($discountAmount <= 0.0 && ! $openedFreeDelivery) {
            return null;
        }

        /*
         * THE SERVER'S OWN RESOLUTION, scoped to this store -- the same call `apply_coupon()` makes,
         * so the row recorded is the row that was validated. `findByExactCode` re-compares the code
         * in PHP because MySQL's default collation is case-insensitive while `BINARY` is MySQL-only
         * and broke SQLite; that is the model's concern, not this one's, but it is why a plain
         * `where()` is not enough.
         */
        /*
         * AND IT DELIBERATELY IGNORES `coupons.status`. P4-F061 / GAP-132 put an active-only
         * predicate in `findByExactCode()`, because every storefront VALIDATION comes through it.
         * This is not a validation: the server has already granted the discount above, and this
         * method's whole job is to record the redemption against the row that was granted. If a
         * merchant switches the coupon off between acceptance and the order write, refusing here
         * would write no `user_coupons` row -- and every coupon cap is a count on that table, so a
         * missing row is a limit that cannot fire. That is P4-F134's harm, which this class exists
         * to close, arriving through the F061 fix. The opt-out is explicit and this is its only
         * permitted use.
         */
        $coupon = Coupon::findByExactCode(
            $code === null ? null : trim($code),
            fn ($query) => $query->where('store_id', $store->id),
            activeOnly: false
        );

        if ($coupon === null) {
            return null;
        }

        /*
         * THE SERIALISATION POINT FOR THE IDEMPOTENCE CHECK BELOW. See the class header: without
         * it, "one order never counts twice" was a read followed by two unprotected inserts.
         *
         * `DB::table()`, NOT `Coupon::query()`, AND THAT IS LOAD-BEARING RATHER THAN STYLISTIC.
         * `Coupon` is `Cachable`: an Eloquent read can be answered from the model cache with no
         * statement reaching the server, and a `SELECT ... FOR UPDATE` served from a cache takes
         * NO LOCK -- silently, with no error and nothing a test could see. Under
         * `CACHE_STORE=database` that cache is shared between the processes this lock exists to
         * serialise. A raw builder never reaches the model layer. It is a READ, so it introduces
         * none of the staleness CLAUDE.md records for a raw WRITE.
         */
        DB::table('coupons')->where('id', $coupon->id)->lockForUpdate()->value('id');

        /*
         * IDEMPOTENCE: one order never counts twice against one coupon -- and this read is
         * **LOCKING**, which is the whole of why the sentence is now true.
         *
         * IT WAS `OrderCouponDetail::query()->...->first()`, AND THE LOCK ABOVE DID NOT HELP IT.
         * Measured on MariaDB 10.11 with the lock in place and this read left plain: 8 concurrent
         * calls for ONE order wrote **8** detail rows and 8 redemptions. InnoDB's default isolation
         * is REPEATABLE READ, where a plain read answers from the snapshot taken at the
         * transaction's FIRST consistent read -- `findByExactCode()` above -- so every waiter woke
         * from the lock queue and read the table as it had been before it queued. A locking read is
         * the exception that reads the latest committed version. See
         * App\Services\CouponRedemptionGuard's header: a lock with a consistent read behind it is
         * WORSE than no lock, because it turns an intermittent duplicate into a certain one.
         *
         * RAW, AND HYDRATED BY HAND. `OrderCouponDetail` is `Cachable`, so an Eloquent read here
         * could be answered from the model cache -- which would both skip the lock and answer a
         * question about a cache rather than about the table. `newFromBuilder()` returns the same
         * model object the previous code returned, from the row the server just gave us, with no
         * second query.
         */
        $already = DB::table('order_coupon_details')
            ->where('order_id', $order->id)
            ->where('coupon_id', $coupon->id)
            ->lockForUpdate()
            ->first();

        if ($already !== null) {
            return (new OrderCouponDetail())->newFromBuilder((array) $already);
        }

        $detail = new OrderCouponDetail();
        $detail->order_id = $order->id;
        $detail->product_order_id = $order->product_order_id;
        $detail->coupon_id = $coupon->id;
        // FROM THE ROW, not from the request: these four describe the coupon the merchant created.
        $detail->coupon_name = $coupon->coupon_name;
        $detail->coupon_code = $coupon->coupon_code;
        $detail->coupon_discount_type = $coupon->coupon_type;
        $detail->coupon_discount_number = $coupon->discount_amount;
        // FROM THE SERVER'S ARITHMETIC: what it actually took off, and what it left to pay.
        $detail->coupon_discount_amount = $discountAmount;
        $detail->coupon_final_amount = $finalAmount;
        /*
         * `GAP-1401` -- THE DISCOUNT THE ORDER'S STORED TOTAL REALLY LOST, which is a DIFFERENT
         * question from either column above and is why a fourth money field exists on this row.
         *
         * `coupon_discount_number` is the coupon's configured value (7.00 for a 7.00 flat coupon
         * whatever the basket did; a RATE for a percentage one) and `coupon_discount_amount` is
         * the figure this handler granted -- which on `place_order` is `apply_coupon()`'s answer
         * even though that handler's `final_price` keeps the PRE-coupon total. Only the caller
         * knows which of its own variables is "what the stored total lost", so it passes it; a
         * caller that cannot tell passes nothing and the column stays NULL, meaning *unknown*.
         *
         * Assigned explicitly rather than mass-assigned, and deliberately NOT in `$fillable`: the
         * column caps a refund entitlement, and `GAP-413` records a web branch that still writes
         * `coupon_discount_amount` from the request. Keeping this one off `$fillable` means a
         * future `create($request->all())` drops it instead of honouring it.
         */
        $detail->applied_discount_amount = $appliedDiscount === null ? null : max(0.0, $appliedDiscount);
        $detail->save();

        /*
         * AND THE ROW THE CAPS COUNT. Written after the detail row, as both handlers already did, but
         * now unconditionally reachable: the pre-fix `ordersave` never got here at all and the
         * pre-fix `place_order` could die between the two on `$Coupon->id` for a posted id that
         * resolved to null -- "the discount is recorded, the redemption is not", which is a coupon
         * limit silently not firing.
         */
        $redemption = new UserCoupon();
        $redemption->user_id = $customerId;
        $redemption->coupon_id = $coupon->id;
        $redemption->amount = $discountAmount;
        $redemption->order_id = $order->id;
        $redemption->date_used = now();
        $redemption->save();

        return $detail;
    }
}
