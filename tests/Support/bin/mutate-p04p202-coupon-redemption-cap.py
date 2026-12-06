#!/usr/bin/env python3
"""
`P04-P2-02` -- is the coupon-cap guard load-bearing in every limb?

The cap fix went green on its first SQLite run, and this project treats that as a reason for
suspicion: the race it exists for is invisible to SQLite, so the suite's green says only that the
sequential vocabulary is right. These mutations put each wrong implementation in and require a
named case to say so.

  M1   the `place_order` claim removed entirely: the cap goes back to being read ~600 lines before
       the INSERT it decides about, with nothing between them.
  M2   the same on `ordersave`.
  M3   `place_order` refuses on ANY verdict that is not OK -- the "obvious simplification" that
       turns an unresolvable coupon code into a lost checkout.
  M4   the same on `ordersave`.
  M5   `totalUses()` loses `lockForUpdate()`. THE MOST IMPORTANT ONE: on a real engine this single
       edit restores the overspend (measured, 7 of 8), because InnoDB's REPEATABLE READ answers a
       plain read from the snapshot pinned by the transaction's first consistent read -- which
       happens before the lock. No behavioural test on SQLite can fail for it, so a STRUCTURAL
       ratchet is the only instrument, and this mutation is what proves the ratchet works.
  M6   `userUses()`' principal count loses its lock, i.e. half of the per-user cap.
  M7   the recorder's idempotence check goes back to Eloquent on a `Cachable` model -- which both
       drops the lock and asks a cache rather than the table.
  M8   the total cap compares `>` instead of `>=`, so the merchant's allowance is exceeded by
       exactly one. The off-by-one a cap always attracts.
  M9   the per-user count drops the legacy billing-e-mail limb, so a redemption written before
       `P1-ORD-01` stops counting and the cap quietly widens for long-standing shoppers.
  M10  the guard's `store_id` predicate dropped: a posted code reaches another merchant's coupon.
       `Coupon` is in no `scoped_models` entry, so nothing underneath would catch it.
  M11  `coupon_limit = 0` read as exhausted rather than as no limit -- `P1-ORD-01`'s own trap, which
       once refused every brand-new coupon in the product.
  M12  the `excludeOrderId` exclusion dropped from the total count, so a retry of one order is
       refused by the row that order itself wrote.
  M13  the serialisation statement removed from `claim()`.
  M14  the serialisation statement removed from `record()`.
  M15  the per-user refusal answers the total cap's message, so a shopper who has used their own
       allowance is told the whole promotion is gone.

All fifteen are expected to be CAUGHT.
  M16  the stock give-back removed from the cap refusal's compensation: a refused shopper keeps a
       decrement nobody will release. F1, found by independent review -- `DB::rollBack()` does not
       reach it, because the basket loop runs in autocommit before the transaction opens.
  M17  the cart give-back removed: the shopper loses their basket as well as their checkout.
  M18  the intake-claim release removed: the claim stays at 'writing' for 120 seconds and the
       shopper's retry -- with or without the coupon, because the fingerprint excludes it -- is
       refused as a duplicate. Only a cache-reading assertion catches this; a retry-shaped probe
       does NOT, because the cart give-back re-inserts the line with a NEW id and so changes the
       fingerprint (measured: 26 assertions, 0 failures against a leaking claim).
  M19  the e-mail limb's lock put back over the JOIN. F2: InnoDB locks every row a locking read
       EXAMINES and `order_billing_details` has no index, so the lock set becomes every tenant's
       billing rows -- measured on MariaDB, and structural here because no SQLite test can see a
       lock set.
  M20  `claim()` reads its two limits off the Cachable Eloquent model again rather than off the
       locked row, so the counts are the locked row's while the thresholds may be a cached row's.

"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

GUARD = 'app/Services/CouponRedemptionGuard.php'
RECORDER = 'app/Services/CouponRedemptionRecorder.php'
API = 'app/Http/Controllers/Api/ApiController.php'
FEAT = 'tests/Feature/Commerce/CouponRedemptionCapTest.php'

PLACE_ORDER_CLAIM = """        if ($coupon_price > 0) {
            $ssCapCode = is_array($request->coupon_info)
                ? ($request->coupon_info['coupon_code'] ?? null)
                : null;

            $ssCapVerdict = app(\\App\\Services\\CouponRedemptionGuard::class)->claim(
                $store,
                is_scalar($ssCapCode) ? trim((string) $ssCapCode) : null,
                $customerId,
                $customer->email ?? null,
            );

            if ($ssCapVerdict === \\App\\Services\\CouponRedemptionGuard::TOTAL_SPENT) {"""

ORDERSAVE_CLAIM = """        if (!empty($verified_coupon) && $ssCouponChargedDiscount > 0) {
            $ssCapVerdict = app(\\App\\Services\\CouponRedemptionGuard::class)->claim(
                $store,
                is_scalar($order_array['coupon_info']['code'] ?? null)
                    ? trim((string) $order_array['coupon_info']['code'])
                    : null,
                !empty($customer_id) ? (int) $customer_id : null,
                $customer->email ?? null,
            );

            if ($ssCapVerdict === \\App\\Services\\CouponRedemptionGuard::TOTAL_SPENT) {"""

MUTATIONS = [
    Mutation(
        name='M1 the place_order claim is removed: the cap is read 600 lines from its own INSERT',
        path=API,
        old=PLACE_ORDER_CLAIM,
        new=PLACE_ORDER_CLAIM.replace('if ($coupon_price > 0) {', 'if (false) {', 1),
        test_file=FEAT,
        filter='test_a_refused_claim_writes_no_order_at_all',
    ),
    Mutation(
        name='M2 the ordersave claim is removed',
        path=API,
        old=ORDERSAVE_CLAIM,
        new=ORDERSAVE_CLAIM.replace(
            'if (!empty($verified_coupon) && $ssCouponChargedDiscount > 0) {', 'if (false) {', 1),
        test_file=FEAT,
        filter='test_a_refused_claim_writes_no_order_at_all',
    ),
    Mutation(
        name='M3 place_order refuses on any non-OK verdict: an unresolvable code loses the checkout',
        path=API,
        old="""            if ($ssCapVerdict === \\App\\Services\\CouponRedemptionGuard::TOTAL_SPENT) {
                DB::rollBack();
                $this->ssCompensateCouponCapRefusal($ssIntakeClaim ?? null, $appliedStockChanges ?? [], $ssRemovedCartLines ?? []);

                return $this->error(['message' => __('This coupon has been fully redeemed.')]);
            }

            if ($ssCapVerdict === \\App\\Services\\CouponRedemptionGuard::USER_SPENT) {
                DB::rollBack();
                $this->ssCompensateCouponCapRefusal($ssIntakeClaim ?? null, $appliedStockChanges ?? [], $ssRemovedCartLines ?? []);

                return $this->error(['message' => __("Sorry, you've exceeded the usage limit for this coupon. Please choose another coupon or proceed without applying one.")]);
            }
        }

        try {

        /*
         * RECONCILE THE STORED TOTAL AGAINST ITS OWN COMPONENTS.  P1-ORD-02 criterion 3.""",
        new="""            if ($ssCapVerdict !== \\App\\Services\\CouponRedemptionGuard::OK) {
                DB::rollBack();
                $this->ssCompensateCouponCapRefusal($ssIntakeClaim ?? null, $appliedStockChanges ?? [], $ssRemovedCartLines ?? []);

                return $this->error(['message' => __('This coupon has been fully redeemed.')]);
            }
        }

        try {

        /*
         * RECONCILE THE STORED TOTAL AGAINST ITS OWN COMPONENTS.  P1-ORD-02 criterion 3.""",
        test_file=FEAT,
        filter='test_a_claim_that_finds_no_coupon_changes_nothing_about_the_order',
    ),
    Mutation(
        name='M4 ordersave refuses on any non-OK verdict',
        path=API,
        old="""            if ($ssCapVerdict === \\App\\Services\\CouponRedemptionGuard::USER_SPENT) {
                DB::rollBack();
                $this->ssCompensateCouponCapRefusal($ssIntakeClaim ?? null, $appliedStockChanges ?? [], $ssRemovedCartLines ?? []);

                return $this->error(['message' => __("Sorry, you've exceeded the usage limit for this coupon. Please choose another coupon or proceed without applying one.")]);
            }
        }

        try {
        $order->save();""",
        new="""            if ($ssCapVerdict !== \\App\\Services\\CouponRedemptionGuard::OK) {
                DB::rollBack();
                $this->ssCompensateCouponCapRefusal($ssIntakeClaim ?? null, $appliedStockChanges ?? [], $ssRemovedCartLines ?? []);

                return $this->error(['message' => __('This coupon has been fully redeemed.')]);
            }
        }

        try {
        $order->save();""",
        test_file=FEAT,
        filter='test_a_claim_that_finds_no_coupon_changes_nothing_about_the_order',
    ),
    Mutation(
        name='M5 totalUses() loses lockForUpdate(): measured to restore the overspend on a real engine',
        path=GUARD,
        old="""        $query = DB::table('user_coupons')->where('coupon_id', $couponId)->lockForUpdate();""",
        new="""        $query = DB::table('user_coupons')->where('coupon_id', $couponId);""",
        test_file=FEAT,
        filter='test_every_read_the_cap_decision_rests_on_is_a_locking_read',
    ),
    Mutation(
        name='M6 userUses() loses the lock on the principal count: half the per-user cap unprotected',
        path=GUARD,
        old="""                ->where('user_id', $customerId)
                ->lockForUpdate();""",
        new="""                ->where('user_id', $customerId);""",
        test_file=FEAT,
        filter='test_every_read_the_cap_decision_rests_on_is_a_locking_read',
    ),
    Mutation(
        name='M7 the recorder asks a Cachable model instead of the table, so the lock is skipped',
        path=RECORDER,
        old="""        $already = DB::table('order_coupon_details')
            ->where('order_id', $order->id)
            ->where('coupon_id', $coupon->id)
            ->lockForUpdate()
            ->first();

        if ($already !== null) {
            return (new OrderCouponDetail())->newFromBuilder((array) $already);
        }""",
        new="""        $already = OrderCouponDetail::query()
            ->where('order_id', $order->id)
            ->where('coupon_id', $coupon->id)
            ->first();

        if ($already !== null) {
            return $already;
        }""",
        test_file=FEAT,
        filter='test_every_read_the_cap_decision_rests_on_is_a_locking_read',
    ),
    Mutation(
        name='M8 the total cap is exceeded by exactly one: `>` instead of `>=`',
        path=GUARD,
        old="""            if ($this->totalUses($coupon->id, $excludeOrderId) >= $totalLimit) {""",
        new="""            if ($this->totalUses($coupon->id, $excludeOrderId) > $totalLimit) {""",
        test_file=FEAT,
        filter='test_the_total_cap_refuses_once_its_allowance_is_written',
    ),
    Mutation(
        name='M9 the per-user count drops the legacy billing-e-mail limb, widening the cap silently',
        path=GUARD,
        old="""        return max($byId, $byEmail);""",
        new="""        return $byId;""",
        test_file=FEAT,
        filter='test_the_legacy_billing_email_attribution_still_counts_against_the_per_user_cap',
    ),
    Mutation(
        name='M10 the guard drops its store_id predicate: a posted code reaches another tenant',
        path=GUARD,
        old="""            fn ($query) => $query->where('store_id', $store->id),
            activeOnly: false
        );

        if ($coupon === null) {
            return self::NO_COUPON;
        }""",
        new="""            null,
            activeOnly: false
        );

        if ($coupon === null) {
            return self::NO_COUPON;
        }""",
        test_file=FEAT,
        filter='test_another_stores_coupon_code_is_not_a_coupon_here',
    ),
    Mutation(
        name='M11 `coupon_limit = 0` read as exhausted: P1-ORD-01\'s trap, which refused every new coupon',
        path=GUARD,
        old="""        if ($totalLimit > 0) {""",
        new="""        if ($totalLimit >= 0) {""",
        test_file=FEAT,
        filter='test_a_zero_total_limit_means_no_limit_and_not_an_exhausted_coupon',
    ),
    Mutation(
        name='M12 the own-order exclusion is dropped: a retry is refused by its own redemption',
        path=GUARD,
        old="""        $query = DB::table('user_coupons')->where('coupon_id', $couponId)->lockForUpdate();

        if ($excludeOrderId !== null) {
            $query->where('order_id', '!=', $excludeOrderId);
        }""",
        new="""        $query = DB::table('user_coupons')->where('coupon_id', $couponId)->lockForUpdate();""",
        test_file=FEAT,
        filter='test_an_order_is_not_refused_by_its_own_redemption',
    ),
    Mutation(
        name='M13 the serialisation statement is removed from claim()',
        path=GUARD,
        old="""        $ssLocked = DB::table('coupons')
            ->where('id', $coupon->id)
            ->lockForUpdate()
            ->first(['id', 'coupon_limit', 'coupon_limit_user']);""",
        new="""        $ssLocked = DB::table('coupons')
            ->where('id', $coupon->id)
            ->first(['id', 'coupon_limit', 'coupon_limit_user']);""",
        test_file=FEAT,
        filter='test_every_read_the_cap_decision_rests_on_is_a_locking_read',
    ),
    Mutation(
        name='M14 the serialisation statement is removed from record()',
        path=RECORDER,
        old="""        DB::table('coupons')->where('id', $coupon->id)->lockForUpdate()->value('id');

        /*
         * IDEMPOTENCE""",
        new="""        /*
         * IDEMPOTENCE""",
        test_file=FEAT,
        filter='test_every_read_the_cap_decision_rests_on_is_a_locking_read',
    ),
    Mutation(
        name='M15 the per-user refusal answers the total cap\'s message',
        path=API,
        old="""            if ($ssCapVerdict === \\App\\Services\\CouponRedemptionGuard::USER_SPENT) {
                DB::rollBack();
                $this->ssCompensateCouponCapRefusal($ssIntakeClaim ?? null, $appliedStockChanges ?? [], $ssRemovedCartLines ?? []);

                return $this->error(['message' => __("Sorry, you've exceeded the usage limit for this coupon. Please choose another coupon or proceed without applying one.")]);
            }
        }

        try {

        /*
         * RECONCILE THE STORED TOTAL AGAINST ITS OWN COMPONENTS.  P1-ORD-02 criterion 3.""",
        new="""            if ($ssCapVerdict === \\App\\Services\\CouponRedemptionGuard::USER_SPENT) {
                DB::rollBack();
                $this->ssCompensateCouponCapRefusal($ssIntakeClaim ?? null, $appliedStockChanges ?? [], $ssRemovedCartLines ?? []);

                return $this->error(['message' => __('This coupon has been fully redeemed.')]);
            }
        }

        try {

        /*
         * RECONCILE THE STORED TOTAL AGAINST ITS OWN COMPONENTS.  P1-ORD-02 criterion 3.""",
        test_file=FEAT,
        filter='test_the_per_user_refusal_names_the_per_user_cap',
    ),
    Mutation(
        name='M16 the stock give-back is removed from the cap refusal compensation',
        path=API,
        old="""        $this->restoreStockDecrements($appliedStockChanges);
        $this->restoreRemovedCartLines($removedCartLines);""",
        new="""        $this->restoreRemovedCartLines($removedCartLines);""",
        test_file=FEAT,
        filter='test_a_refused_claim_writes_no_order_at_all',
    ),
    Mutation(
        name='M17 the cart give-back is removed, so a refused shopper loses their basket',
        path=API,
        old="""        $this->restoreStockDecrements($appliedStockChanges);
        $this->restoreRemovedCartLines($removedCartLines);""",
        new="""        $this->restoreStockDecrements($appliedStockChanges);""",
        test_file=FEAT,
        filter='test_a_refused_claim_writes_no_order_at_all',
    ),
    Mutation(
        name='M18 the intake claim is left at writing, refusing the shopper own retry',
        path=API,
        old="""        $this->releaseStorefrontIntakeClaim($intakeClaim);
        $this->restoreStockDecrements($appliedStockChanges);""",
        new="""        $this->restoreStockDecrements($appliedStockChanges);""",
        test_file=FEAT,
        filter='test_a_refused_claim_writes_no_order_at_all',
    ),
    Mutation(
        name='M19 the e-mail limb locks the JOIN again, so the lock set spans every tenant',
        path=GUARD,
        old="""            DB::table('user_coupons')->where('coupon_id', $couponId)->lockForUpdate()->count();

            $query = DB::table('user_coupons')
                ->join('order_billing_details', 'order_billing_details.order_id', '=', 'user_coupons.order_id')
                ->where('user_coupons.coupon_id', $couponId)
                ->whereRaw('LOWER(TRIM(order_billing_details.email)) = ?', [$normalised]);""",
        new="""            $query = DB::table('user_coupons')
                ->join('order_billing_details', 'order_billing_details.order_id', '=', 'user_coupons.order_id')
                ->where('user_coupons.coupon_id', $couponId)
                ->whereRaw('LOWER(TRIM(order_billing_details.email)) = ?', [$normalised])
                ->lockForUpdate();""",
        test_file=FEAT,
        filter='test_no_lock_sits_on_a_join_and_the_limits_come_off_the_locked_row',
    ),
    Mutation(
        name='M20 the two limits are read off the Cachable model rather than the locked row',
        path=GUARD,
        old="""        $totalLimit = $ssLocked->coupon_limit === null ? 0 : (int) $ssLocked->coupon_limit;""",
        new="""        $totalLimit = $coupon->coupon_limit === null ? 0 : (int) $coupon->coupon_limit;""",
        test_file=FEAT,
        filter='test_no_lock_sits_on_a_join_and_the_limits_come_off_the_locked_row',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
