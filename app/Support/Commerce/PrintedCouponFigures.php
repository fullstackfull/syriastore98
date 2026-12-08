<?php

namespace App\Support\Commerce;

/**
 * `P01-C2` -- THE ONE DEFINITION OF THE COUPON LINE A PERSON READS: WHICH FIGURE CARRIES THE `%`.
 * =================================================================================================
 *
 * There were **twenty-one** copies of this three-line decision in `app/`, and they did not agree.
 * Nineteen were
 *
 *     $discount_string = '-' . $someAmount;
 *     if ($type == 'flat') { $discount_string .= $CURRENCY; } else { $discount_string .= '%'; }
 *
 * where `$someAmount` was whichever coupon column the file happened to have. That shape is wrong
 * twice over:
 *
 *   1. **`!= 'flat'` IS NOT `== 'percentage'`.** `fixed product discount` is neither, so it took the
 *      percentage arm and printed a per-item CURRENCY amount with a percent sign after it -- "-14%"
 *      for a coupon configured at 7.00 per item, measured on the Khalti return
 *      (`FixedProductDiscountAppliedFigureTest`).
 *   2. **The amount printed before the `%` has to be the RATE, and on half these paths it was the
 *      money.** `Api\ApiController::apply_coupon()` answers `coupon_info.coupon_discount_amount` as
 *      the configured number on its unflagged arm -- so "-10%" came out TRUE by luck -- but its
 *      free-shipping arm overwrites that key with the cart's allocated MONEY, and for
 *      `fixed product discount` it is money on both. Those printed "-22%" for a 10% coupon.
 *
 * So the decision lives here once, and every call site passes the two figures it holds:
 *
 *   - `$configured`: the coupon's own configured value, from `coupons.discount_amount` or from
 *     `order_coupon_details.coupon_discount_number`, which every writer fills from the coupon row.
 *     It is a RATE for `percentage` and a CURRENCY amount for the two amount types.
 *   - `$money`: what was actually taken off. `AppliedCouponDiscount::capFor()` where a writer
 *     established it, else the column or local the caller already had.
 *
 * NO FORMATTING IS APPLIED, deliberately. Each call site's previous output was raw concatenation of
 * a float column, so `10.0` printed as `10` and `10.00` as `10.00`; passing the values through
 * unchanged keeps every line that was already right byte-for-byte right, and formatting is a
 * separate question from which column the figure comes out of. `SetNumber()` here would have
 * changed `-7$` to `-7.00$` on paths this work is not about.
 */
final class PrintedCouponFigures
{
    /**
     * The `-10%` / `-7$` half of a coupon line, without the trailing "for all products".
     *
     * @param  string|null  $type      `order_coupon_details.coupon_discount_type` / `coupons.coupon_type`
     * @param  mixed        $configured the coupon's configured value (a rate for `percentage`)
     * @param  mixed        $money      the money taken off
     * @param  string       $currency   the store's currency SYMBOL, as the call sites' `$CURRENCY`
     */
    public static function discountString(?string $type, $configured, $money, string $currency): string
    {
        /*
         * Compared case-insensitively and trimmed, which is not defensive noise: these values reach
         * here from `coupons.coupon_type`, from a request-built `coupon_info` and from a stored
         * order row, three sources with no shared validation. An unrecognised type takes the
         * amount-with-currency arm, which is the arm that cannot assert a false unit -- a `%` on a
         * currency amount is a claim about the figure, a currency symbol on a rate is merely odd.
         */
        $normalised = strtolower(trim((string) $type));

        if ($normalised === 'percentage') {
            return '-' . $configured . '%';
        }

        if ($normalised === 'flat') {
            return '-' . $money . $currency;
        }

        return '-' . $configured . $currency;
    }
}
