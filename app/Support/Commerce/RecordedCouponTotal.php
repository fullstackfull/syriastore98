<?php

namespace App\Support\Commerce;

/**
 * `PRICE-007` RESIDUAL — WHAT A WRITER RECORDS AS *"the total this coupon left to pay"*.
 * =================================================================================================
 *
 * OWNER RULING, 2026-12-13 (`P4-F120`), verbatim: *"The authoritative financial meaning of an
 * applied discount is the actual monetary amount deducted, not the configured percentage rate…
 * Use the existing server-derived `applied_discount_amount` as the authoritative monetary value…
 * Preserve historical records… Preserve existing legacy field semantics wherever changing them
 * would break compatibility… Do not revive the rejected implementation… No production migration or
 * backfill."* The metric half landed in `5808dcb7a`; the remainder was *"correct remaining
 * caller-controlled monetary record fields without changing legitimate historical behaviour"*, and
 * `order_coupon_details.coupon_final_amount` was the field named.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE SEVENTEEN WRITERS DID, AND WHY ZERO IS NOT AN INVENTED FIGURE
 * -------------------------------------------------------------------------------------------------
 * Every one of them read
 *
 *     isset($ssCouponFinalAmount) ? max(0.0, $ssCouponFinalAmount) : ($coupon_data['coupon_final_amount'] ?? 0)
 *
 * -- the server's figure wherever a writer established one (`isset`, not `?? 0`: NULL means *not
 * established* and that distinction is load-bearing), and **the payload otherwise**. `$coupon_data`
 * is `coupon_info`, which reaches those writers from exactly three places, and not one of them
 * publishes a meaningful figure for this key:
 *
 *   1. `Api\ApiController::apply_coupon()` — the server's own resolution, merged into the request
 *      by `PaymentController::processCoupon()` on the live web checkout and carried to every
 *      gateway return through `Session::get('request_data')`. It publishes
 *      `SetNumber($response->data->coupon_discount_amount ?? 0)`, and the cart payload has **no
 *      top-level `coupon_discount_amount` key**: `cart_list()` publishes `final_price`,
 *      `total_coupon_price`, `total_sub_price` and `coupon_info`, and `Cart::cart_list_cookie()`
 *      names the string nowhere. So it is a hard-wired `0.00` for every store, coupon and basket --
 *      MEASURED through the real endpoint by
 *      `tests/Feature/Commerce/RecordedCouponTotalProvenanceTest::test_premise_the_servers_own_coupon_info_states_no_total_left_to_pay`,
 *      not read off the source, because a cart builder that began publishing that key would change
 *      the answer silently.
 *   2. `cart_list()`'s own `coupon_info`, through the `cartlist`-nested arm -- where that method's
 *      docblock records the value as *"the LAST line's post-coupon price"*, a leftover loop
 *      variable published as a Flutter contract key. A line price, never an order total.
 *   3. the CALLER -- `PaymentController::whatsapp()`'s no-stored-state branch, and any relay
 *      reached without a server checkout state. Anything at all, and `99999.00` was driven onto a
 *      recorded order by that file's second case.
 *
 * **So the honest value of the fallback is `0.00` on every path**, which is also what the column
 * held on every cash-on-delivery order before `AppliedCouponDiscount::fromServerCart()` closed the
 * web rail (`CodAppliedCouponDiscountCoverageTest` measured it). Recording the server's figure, or
 * `0.0` when there is none, therefore changes nothing an honest checkout stores and removes the one
 * branch on which a payload decides a recorded money field.
 *
 * WHY `0.0` AND NOT NULL. The column is not nullable --
 * `2024_02_07_090758_create_order_coupon_details_table` declares `float('coupon_final_amount')` --
 * the ruling forbids a migration, and `0.00` is the historical value. NULL would also change what
 * `Order::order_detail()` publishes as the coupon row's `price`, which the shipped Flutter app
 * decodes.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CLASS MUST NEVER BECOME
 * -------------------------------------------------------------------------------------------------
 * It is not a pricing rule and it derives nothing. It takes the figure the handler established from
 * its own `apply_coupon()` answer or from the server-built cart payload, and floors it. A version of
 * this that looked a coupon up, or read `coupons.discount_amount`, would be the repair that was
 * **built, measured and withdrawn** on 2026-12-13 -- see
 * `tests\Unit\Commerce\CouponDiscountAmountProducerCensusTest` for why no rule keyed on anything a
 * writer can observe preserves the stored value, and the ruling's *"do not revive the rejected
 * implementation"*.
 *
 * AND IT IS DELIBERATELY NOT APPLIED TO `order_coupon_details.coupon_discount_amount`. That column's
 * fallback carries a REAL server figure on the honest paths (money on five of its seven producers,
 * the configured rate on two), so zeroing it would move an honest record -- the opposite of this
 * correction. It stays as it is, by the same ruling.
 */
final class RecordedCouponTotal
{
    /**
     * The server's own figure, floored -- or `0.0` when this handler established none.
     *
     * @param  float|null  $established  `$ssCouponFinalAmount` for the total left to pay, or
     *                                   `$ssAppliedCouponDiscount` for the redemption amount on the
     *                                   two writers whose fallback read this same key. NULL (and an
     *                                   undefined local, via `?? null` at the call site) means *the
     *                                   server established nothing here*.
     */
    public static function fromServerFigure(?float $established): float
    {
        if ($established === null || ! is_finite($established)) {
            return 0.0;
        }

        return max(0.0, $established);
    }
}
