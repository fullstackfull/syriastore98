<?php

namespace App\Support\Commerce;

/**
 * WHICH COUPON FIGURE A WRITER MAY RECORD WHEN ITS CHECKOUT STATE CAN BE THE CALLER'S — `P01-C2`.
 * =================================================================================================
 *
 * `P01-C2` closed *"`order_coupon_details` and `user_coupons` printed a figure the caller chose"* at
 * `PaymentController::processCoupon()`, and that one line genuinely covers every writer fed by
 * `PaymentService::process()`: that method has exactly one caller, and all of its
 * `Session::put('request_data', …)` arms are built from the request `processCoupon()` has already
 * merged its own `coupon_info` into.
 *
 * **`PaymentController::whatsapp()` IS NOT FED THAT WAY, AND IT WAS THE ONE DOOR LEFT.** It serves
 * `POST {slug}/whatsapp` and `POST {slug}/telegram`; two of its three posting views bypass
 * `processOrder()` entirely, so
 *
 *     $requests_data = $hasStoredState ? $storedState : $request->all();
 *
 * hands the caller's own body to the coupon writer. Measured on 2026-12-13 through
 * `POST {slug}/whatsapp` with a `coupon_info` naming a REAL own-store coupon (the write is gated on
 * a store-scoped resolution by `GAP-410`, so a forgery naming nothing records nothing) and a
 * `coupon_discount_amount` of 99999: `order_coupon_details.coupon_discount_amount` **99999** and
 * `user_coupons.amount` **99999**, for a coupon the store configured at 10.00 — on both the
 * top-level and the `cartlist`-nested arm. The charge was unaffected, so what it wrote was a
 * falsified financial record and a falsified redemption, which is the same thing `P01-C2` closed on
 * the other rails.
 *
 * **THE REASON THE CHARGE WAS UNAFFECTED WAS *"this handler never subtracts the coupon from
 * `final_price` at all"*, AND THAT IS NO LONGER TRUE (`GAP-485`, 2026-12-14).** `whatsapp()` now
 * records `final_price` with its own server-derived `$coupon_price` taken off — the row stated a
 * discount it never gave. **Nothing in this class changes with it**, and the sentence is corrected
 * rather than deleted because it is the kind of claim a reader checks when deciding whether a
 * figure here can move money: the columns this class feeds are a LEDGER and a refund cap, the
 * charge is decided before `$order->save()` from `$coupon_price`, and this class never reads or
 * writes that variable. The relay legs still move no money of their own — WhatsApp and Telegram are
 * settled off-platform (`PaymentVerificationService::OFFLINE_PAYMENT_TYPES`).
 *
 * -------------------------------------------------------------------------------------------------
 * **THE RULE: THE FIGURE COMES FROM THE SAME RESOLVED COUPON ROW AS THE IDENTITY FIELDS, OR FROM A
 * PRICED ANSWER THAT PROVABLY BELONGS TO THAT ROW. NEVER FROM THE REQUEST.**
 *
 * The identity test is not decoration. The reviewed reason `whatsapp()` leaves
 * `applied_discount_amount` NULL on its caller fallback is that *"its `coupon_code` is what gets
 * priced while its `coupon_id` is what the writer records, so a caller holding two of their own
 * store's coupons could pair a small coupon's code with a large one's id"*. This class therefore
 * accepts a priced answer **only when the coupon it priced is the coupon being recorded**, which is
 * exactly that pairing refused. `applied_discount_amount` is deliberately NOT widened here: it caps
 * a refund entitlement, its stated invariant is that no request reaches it, and NULL is the
 * conservative answer on a path that establishes nothing.
 *
 * **THE TWO FALLBACKS DIFFER ON PURPOSE, and the difference is the one `P01-C2` already paid for.**
 * `coupon_discount_amount` falls back to the resolved row's CONFIGURED number — the same quantity
 * the sibling column `coupon_discount_number` already takes off that row — because seventeen
 * display sites print this column as a rate with a `%` appended, and recording 0 there is how
 * `Order::order_detail()` came to print `"( -0 USD)"`. `coupon_final_amount` falls back to 0.00,
 * because that column is a total-left-to-pay and 0.00 is what it has always held on every path that
 * establishes nothing; inventing one would state a total no handler computed.
 *
 * -------------------------------------------------------------------------------------------------
 * **`D-28` IS ANSWERED (owner, 2026-12-14) AND THE ANSWER CHANGES NOTHING HERE — READ THIS BEFORE
 * "FIXING" THE FALLBACK ABOVE.**
 *
 * The question was what `order_coupon_details.coupon_discount_amount` MEANS, with seventeen display
 * sites printing it as a RATE and owner ruling `P4-F150` documenting it as MONEY. Two of the
 * owner's final decisions settle it: *"actual server-calculated monetary discounts are authoritative
 * across orders, reports and customer-facing surfaces"* makes it **money**, and *"preserve legacy
 * API compatibility and historical records"* keeps the apply-coupon response exactly as it is —
 * which is `P4-F150`'s own second clause, *"add `coupon_applied_amount` carrying the money. Do not
 * change what `coupon_discount_amount` returns."*
 *
 * **THE INFERENCE TO REFUSE: "the column is money, so the fallback must stop writing a rate into
 * it."** Three independent reasons, each already paid for:
 *
 *   1. **It is the implementation the owner REJECTED.** Re-sourcing this column from the coupon row
 *      was refused with *"do not revive the rejected implementation"* (`PRICE-007`), and
 *      {@see \App\Support\Commerce\RecordedRedemptionAmount::forLegacyDiscountColumn()} states the
 *      boundary it was built to respect: *"Nothing here re-sources, derives or zeroes it."*
 *   2. **Recording 0.00 here is a MEASURED regression**, not a hypothetical one — it is how
 *      `Order::order_detail()` came to print `"( -0 USD)"`, which the paragraph above records.
 *   3. **The server-derived authority already exists beside it.** `applied_discount_amount` is what
 *      `/analytics` sums and what `GAP-261`'s proration takes as its basis, so nothing a reader
 *      needs depends on re-sourcing this one.
 *
 * And the reach is bounded by a measurement rather than by argument: this fallback fires only when
 * the priced answer does not belong to the resolved coupon, and `PaymentController::whatsapp()` —
 * the one method both relay routes reach — assigns `$ssPricedCouponAnswer` unconditionally in BOTH
 * of its coupon arms, so on an honest path the server's own figure is what gets recorded.
 *
 * **WHAT IS LEFT ALONE, DELIBERATELY, AND IT IS NOT AN OVERSIGHT.** `whatsapp()`'s own success
 * payload still echoes `$coupon_data['coupon_final_amount']` into `$order_array['coupon']['price']`
 * and the caller's figure into its `discount_string`. That array is the JSON returned to the CALLER
 * and forwarded by `resources/views/payment/{whatsapp,telegram}.blade.php` to the thank-you page --
 * it reaches no database column and no other party, and the relay message itself is composed in the
 * caller's own browser, so a figure echoed back to the sender falsifies nothing a merchant reads.
 * The merchant's order screen, the invoice and every report read `Order::order_detail()`, i.e. the
 * columns this class governs. Changing a response payload would also be a change to what a client
 * sees on a live path, which is a different decision from closing a falsified record.
 *
 * @see \App\Support\Commerce\AppliedCouponDiscount   the refund-cap column, which this does not touch
 * @see \App\Support\Commerce\PrintedCouponFigures    which of these figures carries the `%`
 */
final class RecordedCouponFigure
{
    /**
     * The value for `order_coupon_details.coupon_discount_amount` and `user_coupons.amount`.
     *
     * @param  \App\Models\Coupon|null $coupon      the row the writer resolved, store-scoped
     * @param  mixed                   $pricedAnswer `apply_coupon()`'s own `data` payload, array or
     *                                              object, or null when this writer priced nothing
     */
    public static function discountAmount($coupon, $pricedAnswer = null): float
    {
        $priced = self::pricedFigureFor($coupon, $pricedAnswer, 'coupon_discount_amount');

        if ($priced !== null) {
            return $priced;
        }

        return max(0.0, (float) (is_numeric($coupon->discount_amount ?? null) ? $coupon->discount_amount : 0));
    }

    /**
     * The value for `order_coupon_details.coupon_final_amount` — the total the coupon left to pay,
     * by the definition `apply_coupon()` publishes in both of its arms
     * (`final_price - total_coupon_price`).
     *
     * @param  \App\Models\Coupon|null $coupon
     * @param  mixed                   $pricedAnswer
     */
    public static function finalAmount($coupon, $pricedAnswer = null): float
    {
        return self::pricedValue($coupon, $pricedAnswer, 'final_price') ?? 0.0;
    }

    /**
     * The coupon the answer priced, or null when the answer names none. A bare 0 names none:
     * `apply_coupon()` writes `$coupon->id ?? 0`, so 0 is its "no coupon" value and must never
     * match a resolved row.
     */
    private static function pricedCouponId($pricedAnswer): ?int
    {
        $info = self::get($pricedAnswer, 'coupon_info');
        $id = self::get($info, 'coupon_id');

        if ($id === null || ! is_numeric($id) || (int) $id <= 0) {
            return null;
        }

        return (int) $id;
    }

    /** A figure out of the priced answer's `coupon_info`, only when that answer is this coupon's. */
    private static function pricedFigureFor($coupon, $pricedAnswer, string $key): ?float
    {
        if (! self::answersFor($coupon, $pricedAnswer)) {
            return null;
        }

        $value = self::get(self::get($pricedAnswer, 'coupon_info'), $key);

        /* `is_numeric` and not a cast, for the reason `GAP-1105` records on the sibling column:
           `SetNumber()` answers a formatted string and an unreadable one must read as "nothing
           established", never as 0.00. */
        return $value !== null && is_numeric($value) ? max(0.0, (float) $value) : null;
    }

    /** A top-level figure out of the priced answer, only when that answer is this coupon's. */
    private static function pricedValue($coupon, $pricedAnswer, string $key): ?float
    {
        if (! self::answersFor($coupon, $pricedAnswer)) {
            return null;
        }

        $value = self::get($pricedAnswer, $key);

        return $value !== null && is_numeric($value) ? max(0.0, (float) $value) : null;
    }

    /** Does this priced answer provably belong to the coupon the writer resolved? */
    private static function answersFor($coupon, $pricedAnswer): bool
    {
        $resolved = isset($coupon->id) && is_numeric($coupon->id) ? (int) $coupon->id : 0;

        return $resolved > 0 && self::pricedCouponId($pricedAnswer) === $resolved;
    }

    /** Read one key off an array or an object payload; `apply_coupon()` answers both shapes. */
    private static function get($payload, string $key)
    {
        if (is_array($payload)) {
            return $payload[$key] ?? null;
        }

        if (is_object($payload)) {
            return $payload->{$key} ?? null;
        }

        return null;
    }
}
