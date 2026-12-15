<?php

namespace App\Services\Commerce;

use App\Models\Cart;
use App\Support\Commerce\DiscountStackPolicy;

/**
 * ONE COUPON, ONE BASKET — the bound the two cart readers never had.  P4-F001 / P4-F063 / P4-F062.
 * ==============================================================================================
 *
 * `Cart::getCouponTotalAmount()` is a pure function of ONE line's price. Both cart readers called
 * it inside their per-line loop and accumulated the difference, so a `flat` coupon was subtracted
 * once per LINE:
 *
 *     $coupon_apply_price = Cart::getCouponTotalAmount($coupon, $final_price, ...);
 *     $coupon_price      += $final_price - $coupon_apply_price;        // once PER LINE
 *
 * MEASURED, before this class existed, through `api/{slug}/cart-list` on a basket of three 40.00
 * lines with a flat 50.00 coupon:
 *
 *     total_final_price    120.00      (the subtotal, correct)
 *     total_coupon_price   120.00      <- should be 50.00
 *     total_sub_price        0.00      <- should be 70.00
 *
 * and through the real `POST {slug}/process-order` with `payment_type=cod`, the order that basket
 * wrote: **`orders.final_price` = 0.00**. The per-line floor at `Cart.php:1173` makes it worse
 * rather than safer — each 40.00 line floors to zero against the full 50.00 — so five lines give
 * a 200.00 basket away as readily as three give a 120.00 one. `PaymentService::getProductStatus()`
 * takes `$total_sub_price = $response['total_sub_price']` and writes it into `orders.final_price`,
 * which for a COD order is the cash a driver collects.
 *
 * WHY THIS IS A CLASS AND NOT TWO EDITS. The fix needs a decision the per-line loop structurally
 * cannot make: how much of the basket-wide allowance a line may consume. That state has to outlive
 * one line and die with one basket. Both readers now build one allocator per cart read and ask it
 * per line, so there is exactly one definition of the bound and the two arithmetics cannot drift —
 * which is the failure mode this codebase has already paid for twice (P1-ORD-01 review item (A):
 * fixing two of three `coupon_limit` gates made the preview and the charge disagree, and the
 * shopper was told "applied successfully" with a discount of 0.00).
 *
 * WHAT IT DOES NOT CHANGE, and why those two arms are deliberately untouched:
 *
 *   - `percentage` never multiplied. D% of each line, summed, IS D% of the basket. Passing it
 *     through the allocator leaves every figure identical, which
 *     `MultiLineCouponArithmeticTest::test_a_percentage_coupon_is_not_changed_by_the_per_basket_fix`
 *     pins — it passed before this class and must keep passing.
 *   - `fixed product discount` is per-line BY DESIGN: it is a per-product discount and two matching
 *     lines earn it twice. Only `flat` carries a basket-wide budget here.
 *
 * THE GATES STAY WHERE THEY ARE. Expiry, `coupon_limit` and `coupon_limit_user` are read by
 * `Cart::getCouponTotalAmount()`, which this class still calls; it adds no second copy of them.
 * What it adds is the `minimum_spend` / `maximum_spend` pair, which that function never read at all
 * (P4-F062) — the basket subtotal is not knowable from one line, so the gate was only ever enforced
 * in `ApiController::apply_coupon`, and a coupon the basket did not qualify for still reduced the
 * cart's figure, and so the order's total, while `orders.coupon_price` stayed 0.
 *
 * The reading of those two columns is `App\\Support\\Commerce\\CouponSpendRule`'s — asked, not
 * copied — and owner ruling `J181` (2026-12-03) changed half of it: a null maximum is no maximum,
 * and a **zero** maximum is no longer unlimited. `CouponSpendLimitRulingTest` drives all three
 * states through both cart readers.
 *
 * **AND THE REASON THE OLD READING WAS DEFENDED WITH WAS FALSE.** This docblock said "both columns
 * default to 0, so reading 0 as a limit of zero would silently refuse every coupon in the
 * catalogue", and `MultiLineCouponArithmeticTest`'s zero-limit case repeated it.
 * `database/migrations/2023_12_29_092412_create_coupons_table.php` declares both columns
 * `integer()->nullable()` with **no default**, so an unfilled maximum is NULL, not 0 — which is
 * exactly the distinction the ruling turns on. `CLAUDE.md` §1: the migrations are not the schema
 * and a migration's wording is not its column, so it was checked against the migration AND against
 * the booted schema (`PRAGMA table_info('coupons')`: `notnull=0`, `default=NULL` for both) rather
 * than believed in either direction. That reading is SQLite's, which is the engine the suite runs
 * on; no MySQL is installed in this container, re-measured 2026-12-03, so the MySQL default is
 * taken from the same `nullable()` blueprint and not from a server.
 */
final class CouponBasketAllocator
{
    /** @var \App\Models\Coupon|null */
    private $coupon;

    /** True when this allocator will never discount anything: no coupon, or the basket is out of range. */
    private bool $inert;

    /** `flat` is the only type with a basket-wide allowance. */
    private bool $isFlat;

    /** The whole basket's pre-coupon subtotal — the denominator of the pro-rata share. */
    private float $basketSubtotal;

    /** What a `flat` coupon is worth across this basket, already capped at the basket. */
    private float $flatDiscount;

    /**
     * THE PRO-RATA DENOMINATOR, which is the ELIGIBLE mass and not always the basket.
     *
     * `P4-F151`: a coupon that excludes sale items may not be spread over the lines it excludes,
     * and spreading it over the whole basket while refusing those lines would throw the excluded
     * lines' share away rather than move it. Equal to `$basketSubtotal` whenever nothing is
     * excluded, which is every basket until a merchant sets `sale_items` — so no existing figure
     * moves. See `FlashSaleExemption::eligibleSubtotal()` for the measured 15.00-versus-30.00 case.
     */
    private float $flatBase;

    /**
     * WHAT FRACTION OF ITS DISCOUNT A `fixed product discount` COUPON KEEPS UNDER
     * `coupon_limit_x_item` -- 1.0 for every other type and for every coupon with no limit set, so
     * no existing figure moves. `P4-F153`: the merchant's limit was honoured by the PREVIEW and
     * ignored by the CHARGE, which contained zero occurrences of the column. Computed once, from
     * the basket's qualifying units, by `FixedProductDiscountScope::itemLimitFactor()` -- the same
     * expression the preview arms call, so the two sides cannot drift apart again.
     */
    private float $itemLimitFactor;

    /**
     * What is left of `$flatDiscount`. For a well-formed basket the pro-rata shares already sum to
     * exactly `$flatDiscount`, so this never binds and allocation stays order-free. It exists for
     * the malformed case -- see `discountForLine()`.
     */
    private float $flatRemaining;

    private function __construct(
        $coupon,
        bool $inert,
        float $basketSubtotal,
        float $flatDiscount,
        ?float $flatBase = null,
        float $itemLimitFactor = 1.0
    ) {
        $this->coupon = $coupon;
        $this->inert = $inert;
        $this->isFlat = $coupon !== null && $coupon->coupon_type === 'flat';
        $this->basketSubtotal = $basketSubtotal;
        $this->flatDiscount = $flatDiscount;
        $this->flatRemaining = $flatDiscount;
        $this->flatBase = $flatBase ?? $basketSubtotal;
        $this->itemLimitFactor = $itemLimitFactor;
    }

    /**
     * @param  \App\Models\Coupon|null  $coupon          already resolved AND store-scoped by the caller
     * @param  float  $basketSubtotal  the PRE-coupon subtotal of the whole basket
     * @param  float|null  $eligibleSubtotal  `P4-F151`: the subtotal of the lines this coupon may
     *                                        discount, from `FlashSaleExemption::eligibleSubtotal()`.
     *                                        Omitted means "all of them", which is every basket
     *                                        until a merchant sets `sale_items`, so every existing
     *                                        caller and figure is unchanged.
     */
    public static function forBasket(
        $coupon,
        float $basketSubtotal,
        ?float $eligibleSubtotal = null,
        ?int $qualifyingUnits = null
    ): self
    {
        if (empty($coupon)) {
            return new self(null, true, 0.0, 0.0);
        }

        /*
         * THE SPEND RANGE IS JUDGED ON THE WHOLE BASKET, not on the eligible part. `minimum_spend`
         * is what the shopper spends, which the sale lines count towards; narrowing it would refuse
         * coupons the merchant meant to allow. Only the DISCOUNT is narrowed by `P4-F151`.
         */
        if (self::spendIsOutOfRange($coupon, $basketSubtotal)) {
            return new self($coupon, true, 0.0, 0.0);
        }

        $flatBase = $eligibleSubtotal ?? $basketSubtotal;

        /*
         * `P4-F153`. A caller that does not know the basket's qualifying units passes none and gets
         * 1.0, i.e. exactly the behaviour every caller had before this parameter existed -- so an
         * un-updated call site cannot silently start capping, and cannot silently stop either,
         * because the two readers that DO pass it are pinned by name.
         */
        $itemLimitFactor = $qualifyingUnits === null
            ? 1.0
            : \App\Support\Commerce\FixedProductDiscountScope::itemLimitFactor($coupon, $qualifyingUnits);

        $flatDiscount = 0.0;

        if ($coupon->coupon_type === 'flat') {
            /*
             * THE BASKET-WIDE DISCOUNT IS ASKED FOR ONCE, FROM THE SAME FUNCTION, ON THE WHOLE
             * SUBTOTAL. That is deliberately `apply_coupon`'s own arithmetic
             * (`ApiController.php:4581`, one subtraction from one basket figure) rather than a
             * second expression that happens to agree today. `getCouponTotalAmount()` keeps every
             * gate — expiry, `coupon_limit`, `coupon_limit_user` — and its floor at `Cart.php:1173`
             * caps the result at the basket, so a 50.00 coupon on a 40.00 basket is worth 40.00 and
             * never pays the shopper.
             *
             * The null product and category ids are correct rather than a shortcut: the `flat` arm
             * reads neither. Only `fixed product discount` does, and that type never reaches here.
             */
            /*
             * `P4-F151`: worth `min(discount, ELIGIBLE subtotal)`, so a basket whose every line is
             * excluded gets 0.00 and one with a single eligible line gets the whole coupon, up to
             * that line.
             */
            $flatDiscount = self::basketDiscountFor($coupon, max(0.0, $flatBase));
        }

        return new self($coupon, false, max(0.0, $basketSubtotal), $flatDiscount, max(0.0, $flatBase), $itemLimitFactor);
    }

    /**
     * WHAT THIS COUPON TAKES OFF A WHOLE BASKET, CAPPED AT THE BASKET — the expression this class
     * has always used for `flat`, lifted out so the PREVIEW can ask it instead of keeping its own.
     *
     * `P4-F149`, OWNER RULING 2026-12-06: *"the preview carries the charge's cap. Publishing
     * `amount` 5000.00 against a charge of 220.00 is bad; publishing `discount_price` -4780.00
     * beside its own `final_price` of 0.00 is worse, because the payload contradicts ITSELF and a
     * client has no way to tell which number to believe. The charge's `P4-2` cap is correct. Apply
     * the same cap to the preview, and let a discount never exceed the basket."*
     *
     * IT IS NOT A NEW CAP AND THAT IS THE POINT. `Cart::getCouponTotalAmount()` floors its answer
     * at zero — *"a coupon may reduce a line to nothing; it may not pay the shopper"* — so asking
     * it for the whole basket and subtracting gives `min(basket, discount)` for `flat` and
     * `min(basket, rate% of basket)` for `percentage`, which is exactly what the charge takes. A
     * second `min()` written in the preview would agree today and is how the scope rule came to
     * have two signs; this method exists so there is one expression with two callers.
     *
     * Every gate inside that function still applies — status, expiry, `coupon_limit`,
     * `coupon_limit_user` and, since `P4-F151`, the flash-sale exemption — so a coupon that does
     * not apply answers 0.0 here rather than a figure.
     *
     * The null product and category ids are correct rather than a shortcut, for the reason
     * `forBasket()` gives: only `fixed product discount` reads them, and that type is priced per
     * line by `FixedProductDiscountScope` on both sides, never here.
     */
    public static function basketDiscountFor($coupon, float $basketSubtotal): float
    {
        return max(0.0, $basketSubtotal - (float) Cart::getCouponTotalAmount(
            $coupon,
            $basketSubtotal,
            null,
            null
        ));
    }

    /**
     * THE SHARED SPEND PREDICATE, ASKED RATHER THAN MIRRORED — `App\\Support\\Commerce\\CouponSpendRule`.
     *
     * This method used to carry a COPY of `ApiController::couponSpendRefusal()`'s two comparisons,
     * with a comment saying it mirrored them. Owner ruling `J181` (2026-12-03) changed what a
     * stored zero maximum means, and a copy is how the shopper's refusal and the cart preview's
     * arithmetic come to disagree — the failure P1-ORD-01 review item (A) already paid for. So the
     * reading now comes from the one class both readers and the save path ask, and this method is
     * the boolean the allocator needs.
     *
     * A null limit is still no limit. A **zero** maximum is no longer no limit: see
     * `CouponSpendRule::maximumState()` and its docblock for why it is refused rather than read as
     * a ceiling of zero, and for why the MINIMUM's zero is untouched.
     */
    public static function spendIsOutOfRange($coupon, float $baseline): bool
    {
        if (empty($coupon)) {
            return false;
        }

        return \App\Support\Commerce\CouponSpendRule::spendRangeRefusal(
            $coupon->minimum_spend,
            $coupon->maximum_spend,
            $baseline
        ) !== null;
    }

    /**
     * This line's share of the coupon.
     *
     * `percentage` and `fixed product discount` are answered per line by
     * `Cart::getCouponTotalAmount()`, exactly as before — one definition of the gates and of each
     * type's arithmetic.
     *
     * `flat` is allocated **PRO RATA**, and that is a correctness requirement rather than a
     * preference. The first version of this class consumed a running allowance first-come, which
     * made the allocation depend on cart row order — and the two readers do not even iterate in the
     * same order (`ApiController::cart_list` orders by id DESC at `:362`, `Cart::cart_list_cookie`
     * has no `orderBy` at `:253`). Because tax is charged per line, at each line's own rate, on the
     * price AFTER its share of the coupon, an order-dependent allocation moves `total_tax_price`
     * and therefore `orders.final_price`: two 100.00 lines, one taxed at 0% and one at 20%, with a
     * flat 100.00 coupon, shift about 20.00 of tax according to which row is newer — which a
     * shopper controls by removing and re-adding a product. Found by independent review of the
     * first version of this class, not by a test.
     *
     * Pro rata is order-free and sums exactly: `Σ (D × line_i / subtotal) = D`. No per-line
     * rounding is applied, so there is no remainder to carry on a last line; the published figures
     * are rounded once, by `SetNumber()`, as they always were.
     */
    public function discountForLine(float $lineTotal, $productId, $categoryId, $qty = null): float
    {
        if ($this->inert || $lineTotal <= 0.0) {
            return 0.0;
        }

        /*
         * `PRICE-005` / owner ruling `J18` — THE STORE'S STACKING RULE, asked once per line.
         *
         * Under the default (`DiscountStackPolicy::STACK_ALL`, every store until a merchant
         * configures otherwise) this short-circuits inside `couponIsSuppressedFor()` before any
         * query, so nothing about the figure below changes for anybody. Under
         * `HIGHEST_PRIORITY_ONLY` a line already carrying a higher-priority discount — a live
         * flash sale, or a `sale_price` — gets no share of the coupon, which is *"do not stack
         * mutually exclusive promotions"* applied where the per-line decision is actually made.
         *
         * THE STORE COMES FROM THE COUPON'S OWN ROW, never from request input. `forBasket()`'s
         * contract is that the coupon was already resolved AND store-scoped by the caller, so
         * `store_id` here is server-derived; `CLAUDE.md` §1 records that a predicate built from
         * caller-supplied input is not a tenant check.
         *
         * IT RETURNS BEFORE `$this->flatRemaining` IS TOUCHED, which matters: a suppressed line
         * must not consume part of a flat coupon's budget, or the remaining lines would silently
         * share less than the coupon is worth. The shares then still sum to at most the coupon's
         * value — the one direction that cannot overpay a shopper.
         */
        if (DiscountStackPolicy::couponIsSuppressedFor($this->coupon->store_id ?? null, $productId, $qty)) {
            return 0.0;
        }

        /*
         * `P4-F151`, OWNER RULING 2026-12-06 -- THE COUPON'S OWN *"not on sale items"* FLAG, asked
         * per line beside the store's stacking rule above and for the same reason: this is where
         * the per-line decision is made. It was asked NOWHERE on the charge side until this line.
         *
         * `FlashSaleExemption::excludesLine()` is the one expression the PREVIEW asks too. As with
         * the stacking rule, this returns BEFORE `$this->flatRemaining` is touched, so an excluded
         * line consumes none of a flat coupon's budget -- and `forBasket()` has already narrowed
         * that budget and the pro-rata denominator to the eligible mass, which is what moves the
         * discount onto the eligible lines rather than throwing it away.
         */
        if (\App\Support\Commerce\FlashSaleExemption::excludesLine($this->coupon, $productId)) {
            return 0.0;
        }

        if ($this->isFlat) {
            if ($this->flatBase <= 0.0) {
                return 0.0;
            }

            $share = min($lineTotal, $this->flatDiscount * $lineTotal / $this->flatBase);

            /*
             * AND THE SUM IS BOUNDED, WHICH PRO RATA ALONE IS NOT.  Found by a second round of
             * independent review, as a regression THIS CLASS introduced when it replaced the
             * first-come allowance -- whose running budget was a hard cap -- with a ratio.
             *
             * A non-positive line returns 0.0 above but stays in `$flatBase` (the same figure as
             * `$basketSubtotal` unless `P4-F151` has excluded a line), so
             * `Sum(shares) = D x (positive mass) / (total mass)`, and one negative line makes the
             * denominator the smaller of the two. MEASURED on the basket this codebase already
             * records at `ApiController.php:3555-3565` -- one 1000.00 product plus a 50.00 product
             * at `qty = -5`, subtotal 750.00 -- with a flat 700.00 coupon: the discount came out at
             * **933.33** and `total_sub_price` at **-183.33**. Negative `carts.qty` is reachable
             * today through two vendored module writers (`GuardsGatewayReturn.php:622-628`, S29).
             *
             * For a well-formed basket the shares already sum to exactly `$flatDiscount`, so this
             * budget never binds and the allocation stays order-free -- which is what keeps
             * `test_the_flat_discount_does_not_depend_on_cart_row_order` green. It binds only in the
             * malformed case, where a bounded total matters more than order-independence.
             *
             * The denominator is NOT narrowed to the positive mass instead: the allocator is not
             * told that figure, so it would mean changing both readers for a case three order
             * writers already refuse before pricing.
             */
            $share = min($share, max(0.0, $this->flatRemaining));
            $this->flatRemaining -= $share;

            return $share;
        }

        $after = (float) Cart::getCouponTotalAmount($this->coupon, $lineTotal, $productId, $categoryId);

        /*
         * `P4-F153` -- `coupon_limit_x_item`. The factor is 1.0 for every type but
         * `fixed product discount` and for every coupon with no limit set, so this multiplication
         * is a no-op on every basket the product priced before it existed. Scaling each line by the
         * same factor scales their sum by it, which is what a BASKET-level limit on a PER-LINE
         * discount means; the factor is derived once in `forBasket()` because a per-line call
         * cannot see the basket's quantities.
         */
        return max(0.0, $lineTotal - $after) * $this->itemLimitFactor;
    }

    /**
     * Whether this allocator can discount at all.
     *
     * `ApiController::cart_list` consults it before filling `coupon_info`, because that block
     * re-resolves the coupon and applies expiry and the two usage limits but NOT the spend gate — so
     * a coupon the basket does not qualify for was echoed with its real id, name and headline
     * discount beside an amount of 0.00, and a client reading `coupon_info.coupon_id != 0` concluded
     * it was active. `coupon_info.coupon_final_amount` is also read as money by
     * `PaymentService.php:2460` on the path where no top-level `coupon_code` was posted.
     */
    public function isInert(): bool
    {
        return $this->inert;
    }
}
