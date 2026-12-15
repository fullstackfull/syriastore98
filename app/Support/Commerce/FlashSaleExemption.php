<?php

namespace App\Support\Commerce;

use App\Models\FlashSale;
use Carbon\Carbon;

/**
 * `P4-F151` — `coupons.sale_items`: WHICH LINES A COUPON THAT EXCLUDES SALE ITEMS MAY DISCOUNT.
 * ONE EXPRESSION, ASKED BY THE PREVIEW AND BY THE CHARGE.
 * =================================================================================================
 *
 * THE DEFECT THIS CLASS CLOSES, measured 2026-12-06 by driving both sides on one basket. With
 * comments stripped, `sale_items` occurred in `app/` in exactly TWO files — `apply_coupon()`, where
 * it refused the coupon, and `CouponController`'s two writers, where the merchant sets it. **`Cart`,
 * which is the whole of the charge arithmetic for every order writer, never mentioned it.** So on a
 * basket whose lines were all in an active flash sale:
 *
 *     flat 30.00                  preview REFUSED "This coupon has expired."     charge 30.00
 *     fixed product disc. 10.00   preview REFUSED (same message)                 charge 10.00
 *
 * The shopper was told the coupon was dead and then charged as though it applied, so **the MERCHANT
 * paid a discount their own coupon excluded.** The other three divergences in this pair overstated
 * what the shopper would receive; this one understated it and cost the merchant.
 *
 * OWNER RULING, 2026-12-06, verbatim: *"`sale_items` narrows the applicable line set. It does not
 * refuse the coupon. … The charge must honour the flag. … The preview must stop refusing the
 * coupon, and above all must stop saying "This coupon has expired" about a LIVE coupon. That message
 * is false on its face and it is the kind of sentence a merchant reads in a support ticket and
 * cannot explain. … exclusion narrows the set the coupon applies to; it does not kill the coupon. A
 * basket with one sale line and one ordinary line gets the discount on the ordinary line. A basket
 * where every line is excluded gets no discount and a sentence saying WHY — "this coupon does not
 * apply to items on sale" — not an expiry claim."*
 *
 * It is the same shape as the `fixed product discount` scope ruling of the same day, and it is
 * built the same way for the same reason: **the flag's meaning lives in one expression that both
 * sides call**, so the two-file census that found the defect stays the guard rather than becoming
 * the thing to work around.
 *
 * -------------------------------------------------------------------------------------------------
 * FOUR THINGS MEASURED WHILE BUILDING IT, EACH OF WHICH WOULD HAVE BEEN A DEFECT
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **`flash_sales.sale_product` IS NOT ALWAYS AN ARRAY** and three of the four collector copies
 *      spread it unguarded: `array_merge(...$saleEnableArray)` with a `json_decode` of null in it
 *      is a **TypeError**, not a refused coupon (`P4-F152`). The guard is here now, once, so there
 *      is no fourth copy to forget. The finding said *"the arm you did not rewrite"*; there were
 *      THREE unguarded copies, not one — counted rather than assumed.
 *   2. **THE IDS ARE STRINGS IN THE COLUMN AND INTEGERS IN THE BASKET.** `sale_product` holds
 *      `["1","2"]` while `product_list` carries integer ids, and the old call sites compared them
 *      with a loose `in_array`, which happens to work. This class compares as strings with `true`,
 *      so the comparison is explicit rather than lucky.
 *   3. **THE OLD REFUSAL TESTED SET EQUALITY, NOT ELIGIBILITY — AND THIS IS THE MOST IMPORTANT
 *      THING IN THIS FILE.** It was
 *      `empty(array_diff($saleproducts, $produt_ids)) && empty(array_diff($produt_ids, $saleproducts))`
 *      — the basket and the sale set being the SAME set — so a basket that was a strict SUBSET of
 *      the sale set (every line on sale, plus other products on sale that are not in the basket)
 *      passed the test and was **discounted IN FULL**. **The flag refused what it could not prove
 *      and admitted what it existed to stop**: a live money leak against the merchant, found by
 *      measurement, in a limb that looked like it was already guarding. `eligibleLineExists()` asks
 *      the question the ruling asks — is there a line this coupon may still apply to — which is a
 *      question about the BASKET's lines and does not care what else is on sale.
 *   4. **A PER-LINE PREDICATE ALONE IS NOT ENOUGH FOR `flat`, AND THE HALF-FIX THROWS THE COUPON
 *      AWAY.** With `excludesLine()` in place but the pro-rata denominator still the WHOLE basket,
 *      the one-sale-line basket paid the eligible line `30.00 x 110/220 = 15.00` — half the coupon
 *      evaporated against a line that was excluded from receiving any of it. Refusing a line is
 *      only half of narrowing a set; the other half is that the coupon's budget and the denominator
 *      it is spread over must BOTH be the eligible mass. That is why `eligibleSubtotal()` exists
 *      beside `excludesLine()` and why `CouponBasketAllocator` takes it as `$flatBase`. The spend
 *      RANGE is still judged on the whole basket, deliberately: a minimum-spend condition is about
 *      what the shopper is buying, not about what the coupon may discount.
 *
 * NO STATIC MEMO, DELIBERATELY. One query per call looks wasteful next to a `static` cache keyed on
 * the store, and that is exactly `P4-F123` — `Utility::CustomerAuthCheck()` memoised its answer in
 * process statics keyed on nothing, and it decides which cart reader prices a basket. `FlashSale`
 * is `Cachable`, so the repeated lookup is served by the model cache and a raw write elsewhere
 * flushes it; a static would also leak across tests in one PHPUnit process, which is how a
 * fixture's flash sale would silently price the next case's basket.
 */
final class FlashSaleExemption
{
    /**
     * The product ids this coupon may NOT discount: the active flash sales' products when
     * `sale_items` is on, and nothing at all when it is off.
     *
     * An empty array is the honest answer for a coupon that does not exclude sale items, which is
     * why every caller can ask unconditionally rather than wrapping the call in the flag's test —
     * the wrapping is what produced four copies of the collector.
     *
     * @param  mixed  $coupon   the resolved Coupon
     * @param  mixed  $storeId  the store whose flash sales apply
     * @return array<int, string>
     */
    public static function excludedProductIds($coupon, $storeId): array
    {
        if (empty($coupon) || (int) ($coupon->sale_items ?? 0) === 0) {
            return [];
        }

        $today = Carbon::now()->toDateString();

        $ids = [];

        $sales = FlashSale::where('store_id', $storeId)
            ->where('is_active', 1)
            ->where('start_date', '<=', $today)
            ->where('end_date', '>=', $today)
            ->get();

        foreach ($sales as $sale) {
            $decoded = json_decode((string) $sale->sale_product, true);

            /* `P4-F152`: a row whose `sale_product` is null or not an array is NOT a fatal. */
            if (! is_array($decoded)) {
                continue;
            }

            foreach ($decoded as $id) {
                if (is_scalar($id) && (string) $id !== '') {
                    $ids[] = (string) $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Whether this coupon must skip this line.
     *
     * @param  mixed  $coupon
     * @param  mixed  $productId
     * @param  array<int, string>|null  $excludedIds  the set, when the caller already has it; it is
     *                                               resolved from the coupon's own store otherwise,
     *                                               so a per-line caller needs no extra argument
     */
    public static function excludesLine($coupon, $productId, ?array $excludedIds = null): bool
    {
        if (empty($coupon) || (int) ($coupon->sale_items ?? 0) === 0) {
            return false;
        }

        if ($excludedIds === null) {
            $excludedIds = self::excludedProductIds($coupon, $coupon->store_id ?? null);
        }

        if ($excludedIds === [] || $productId === null || $productId === '') {
            return false;
        }

        return in_array((string) $productId, $excludedIds, true);
    }

    /**
     * THE SUBTOTAL A BASKET-WIDE COUPON MAY BE SPREAD OVER: the lines this coupon is allowed to
     * discount, and nothing else.
     *
     * WHY IT EXISTS, and it is the half of the ruling a per-line predicate alone does not deliver.
     * `flat` is a BASKET amount allocated pro rata by `CouponBasketAllocator`, so refusing an
     * exempt line in isolation would shrink the discount instead of moving it: on a basket of two
     * 110.00 lines with one on sale and a flat 30.00 coupon, pro rata over the WHOLE basket gives
     * the eligible line `30 x 110 / 220 = 15.00` and silently throws the other half away. The
     * ruling says *"A basket with one sale line and one ordinary line gets the discount on the
     * ordinary line"* — so the coupon is worth `min(30.00, eligible subtotal)` and is spread over
     * the eligible mass alone, which gives 30.00 here and 0.00 when every line is excluded.
     *
     * ONE DEFINITION, TWO SHAPES OF CALLER. The charge's readers hold cart rows and the preview
     * holds a `product_list` payload, so each maps its own lines to `[$productId, $lineTotal]`
     * pairs and this method does the arithmetic. Mapping a shape is not a second expression of a
     * figure; computing the same sum twice would be.
     *
     * @param  mixed  $coupon
     * @param  array<int, array{0: mixed, 1: float|int|string}>  $lines  product id and line total
     * @param  array<int, string>|null  $excludedIds
     */
    /**
     * THE ELIGIBLE SHARE OF A BASELINE THE CALLER IS ALREADY PRICING FROM, BY SUBTRACTION.
     *
     * **THIS IS NOT `eligibleSubtotal()` AND THE TWO ARE NOT INTERCHANGEABLE — measured, in both
     * directions, because the first implementation used one where the other belongs.**
     *
     *   - `eligibleSubtotal()` answers the eligible LINE MASS, which is what a PRO-RATA DENOMINATOR
     *     has to be: `CouponBasketAllocator::discountForLine()` divides a line total by it, so
     *     numerator and denominator must be in the same units. **ON THE RULING'S OWN BASKET THE TWO
     *     FORMS COINCIDE AT 110.00** -- baseline 220.00 less the 110.00 sale line is the same as the
     *     surviving line's own 110.00 -- which is exactly why substituting one for the other is
     *     invisible there: swapping the denominator in that case reddens NOTHING (measured). They
     *     part company as soon as the baseline carries anything that is in no line, carriage being
     *     the ordinary case: with a 240.00 baseline over two 100.00 lines and one excluded, the
     *     denominator is 100.00 but `baseline - excluded` is 140.00, so a flat 30.00 coupon pays the
     *     surviving line 30.00 x 100/140 = **21.43** and throws 8.57 of itself away. That is a
     *     constructed figure, not a measurement of a shipped basket, and it is stated as such.
     *   - This method answers the eligible share of the caller's OWN total, which is what a
     *     PERCENTAGE BASE has to be. The preview takes its percentage off `$spendBaseline`
     *     (`cart_list`'s `total_final_price`); re-summing `product_list` instead agreed with it at
     *     220.00 on the fixture **by luck** and would have moved the percentage base on any basket
     *     where the two differ — a silent re-pricing of a live money figure, arriving inside a
     *     change about flash-sale exclusions, that every test in the suite would have passed.
     *
     * Subtraction is also what makes the flag-off case provably inert: nothing is excluded, so the
     * answer is the caller's figure returned unchanged, and no existing basket can move.
     */
    public static function eligibleBaseline($coupon, array $lines, ?array $excludedIds, float $baseline): float
    {
        if (empty($coupon) || (int) ($coupon->sale_items ?? 0) === 0) {
            return max(0.0, $baseline);
        }

        if ($excludedIds === null) {
            $excludedIds = self::excludedProductIds($coupon, $coupon->store_id ?? null);
        }

        $excluded = 0.0;

        foreach ($lines as $line) {
            if (self::excludesLine($coupon, $line[0] ?? null, $excludedIds)) {
                $excluded += (float) ($line[1] ?? 0);
            }
        }

        return max(0.0, $baseline - $excluded);
    }

    public static function eligibleSubtotal($coupon, array $lines, ?array $excludedIds = null): float
    {
        if (empty($coupon) || (int) ($coupon->sale_items ?? 0) === 0) {
            $total = 0.0;

            foreach ($lines as $line) {
                $total += (float) ($line[1] ?? 0);
            }

            return max(0.0, $total);
        }

        if ($excludedIds === null) {
            $excludedIds = self::excludedProductIds($coupon, $coupon->store_id ?? null);
        }

        $total = 0.0;

        foreach ($lines as $line) {
            if (self::excludesLine($coupon, $line[0] ?? null, $excludedIds)) {
                continue;
            }

            $total += (float) ($line[1] ?? 0);
        }

        return max(0.0, $total);
    }

    /**
     * Whether any line of this basket is still eligible — the question the ruling asks in place of
     * the old set-equality refusal.
     *
     * @param  mixed  $coupon
     * @param  array<int, mixed>  $productIds  the basket's product ids
     * @param  array<int, string>|null  $excludedIds
     */
    public static function eligibleLineExists($coupon, array $productIds, ?array $excludedIds = null): bool
    {
        if (empty($coupon) || (int) ($coupon->sale_items ?? 0) === 0) {
            return true;
        }

        if ($excludedIds === null) {
            $excludedIds = self::excludedProductIds($coupon, $coupon->store_id ?? null);
        }

        foreach ($productIds as $productId) {
            if (! self::excludesLine($coupon, $productId, $excludedIds)) {
                return true;
            }
        }

        /* AN EMPTY BASKET HAS NO ELIGIBLE LINE, and saying so here keeps the caller's refusal
           honest: there is nothing for the coupon to apply to. */
        return false;
    }
}
