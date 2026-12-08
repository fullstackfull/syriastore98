<?php

namespace App\Support\Commerce;

/**
 * `P04-P2-03` / `P4-F118` — WHICH LINES A `fixed product discount` COUPON IS FOR. ONE PREDICATE.
 * =================================================================================================
 *
 * OWNER DECISION, 2026-12-06, verbatim:
 *
 *     "A `fixed product discount` coupon applies to the products it NAMES, minus any the merchant
 *      has excluded. Fix both sites and unify them. ... financial correctness ranks above backward
 *      compatibility in this phase's order, and the present behaviour is not a compatible contract
 *      but a wrong number. No backfill of existing orders -- historical rows stay exactly as
 *      recorded; this changes what happens from now on."
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IT REPLACES, AND WHY TWO COPIES WAS THE WHOLE DEFECT
 * -------------------------------------------------------------------------------------------------
 *
 * The scope rule existed twice, in two files, with OPPOSITE SIGNS -- measured by execution on one
 * basket holding one named and one unnamed product with the coupon at 10.00
 * (`FixedProductDiscountTwoAnswersTest`):
 *
 *   - `Cart::getCouponTotalAmount()` -- the CHARGE -- asked `! in_array($productId,
 *     $coupon_applied)` and discounted the product the coupon did NOT name;
 *   - `Api\ApiController::apply_coupon()` -- the PREVIEW the storefront and the shipped app call
 *     before checkout -- asked `in_array(...) == true` and discounted the one it DID name.
 *
 * Same basket, same coupon, two answers. A shopper saw a preview that disagreed with the charge,
 * and on lines of different prices the FIGURES differed and not only which line carried them.
 *
 * THE CHARGE'S PREDICATE WAS A SIGN ERROR, NOT AN ALTERNATIVE RULE, AND THE EVIDENCE IS IN ITS OWN
 * FILE. The arm had five branches of which only the first could ever fire (see the `count()` note
 * below); the fifth -- dead, and therefore never "corrected" to match the live one -- reads
 * `if (in_array($productId, $coupon_applied))`, the direction decided here. So the author's intent
 * is written in the same method that contradicted it, and the merchant form's own label, *applied
 * products*, says the same thing.
 *
 * -------------------------------------------------------------------------------------------------
 * THE THREE SUB-DEFECTS THIS CLOSES BY CONSTRUCTION
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **THE INVERSION.** {@see self::appliesTo()} asks whether the product is NAMED.
 *
 * 2. **FOUR UNREACHABLE BRANCHES.** The old nest selected between five configurations with tests
 *    like `count(explode(',', $column)) == 0`, and `count(explode(',', ''))` is **1**, never 0 --
 *    so only the first branch could fire and the `applied_categories`-only and
 *    `applied_product`-only configurations the merchant form offers did not exist at runtime.
 *    There is no branch selection here at all: one expression over normalised lists, so an empty
 *    column is an empty list and nothing is reachable-by-accident.
 *
 * 3. **AN EMPTY EXCLUSION LIST REFUSED EVERYTHING.** The old limb `! in_array($categoryId,
 *    $exclude_categories)` against an empty column is `in_array(null, [''])`, which PHP 8 reads as
 *    TRUE -- so a coupon with no exclusions, or a product with no category, silently discounted
 *    nothing. {@see self::idsIn()} drops empty entries, so an empty column excludes nothing.
 *
 * AND THE FOURTH, WHICH ONLY THE PREVIEW HAD: it reported a discount on a product the coupon
 * EXPLICITLY EXCLUDED. Found by mutating the test that pinned the preview's direction. Exclusion is
 * asked FIRST here and wins over every inclusion, so neither site can do that again.
 *
 * -------------------------------------------------------------------------------------------------
 * THE RULE, IN ORDER, AND WHAT IS DELIBERATELY *NOT* DECIDED
 * -------------------------------------------------------------------------------------------------
 *
 *     excluded by product or by category  ->  NO      (an exclusion is absolute)
 *     named in applied_product            ->  YES
 *     its category in applied_categories  ->  YES     (the form's second way of naming products)
 *     neither inclusion list is set       ->  YES     (an unrestricted coupon, as before)
 *     otherwise                           ->  NO
 *
 * The two inclusion lists are an OR because the merchant form offers them as alternative ways of
 * saying which products a coupon is for, and refusing a product whose CATEGORY is named would make
 * the `applied_categories`-only configuration -- one of the four that branch 2 above made
 * unreachable -- mean "discount nothing", which is the defect being fixed rather than a rule.
 *
 * NOT DECIDED HERE, because the ruling does not reach it and inventing it would be inventing
 * product: `coupon_limit_x_item`, the per-line AMOUNT, the flash-sale interaction, and whether the
 * discount is per unit or per line. Each stays exactly where it was -- this predicate answers one
 * question, WHICH lines, and the two call sites keep their own arithmetic for HOW MUCH.
 *
 * HISTORICAL ORDERS ARE NOT TOUCHED. This is read at pricing time only; no stored row is rewritten,
 * which is F120's ruling (*"do not silently rewrite historical order values"*) observed here too.
 */
class FixedProductDiscountScope
{
    /**
     * The ids a comma-joined coupon column really names.
     *
     * `explode(',', '')` is `['']` and `explode(',', null)` is the same with a deprecation, so a
     * census of "is this list empty" has to ask about the CONTENTS and never about `count()`. That
     * is sub-defect 2 and sub-defect 3 in one line.
     *
     * @return list<string>
     */
    private static function idsIn($column): array
    {
        $parts = array_map('trim', explode(',', (string) ($column ?? '')));

        return array_values(array_filter($parts, static fn ($part) => $part !== ''));
    }

    /**
     * Whether a list names this id.
     *
     * Compared as STRINGS, strictly. The columns hold text while the ids arrive as integers, and a
     * loose `in_array` over mixed types is how `in_array(null, [''])` answered true in the code
     * this replaces. An id that is null or empty matches nothing, which is the honest answer for a
     * product with no category.
     */
    private static function names(array $ids, $candidate): bool
    {
        if ($candidate === null || $candidate === '' || $ids === []) {
            return false;
        }

        return in_array((string) $candidate, $ids, true);
    }

    /**
     * Whether this `fixed product discount` coupon applies to this line. The ONE rule.
     *
     * @param  mixed  $coupon       the resolved Coupon
     * @param  mixed  $productId    the line's product id
     * @param  mixed  $categoryId   that product's category id, or null when it has none
     */
    public static function appliesTo($coupon, $productId, $categoryId): bool
    {
        $excludedProducts = self::idsIn($coupon->exclude_product ?? null);
        $excludedCategories = self::idsIn($coupon->exclude_categories ?? null);

        /* AN EXCLUSION IS ABSOLUTE and is asked first, which is the preview's fourth defect. */
        if (self::names($excludedProducts, $productId) || self::names($excludedCategories, $categoryId)) {
            return false;
        }

        $namedProducts = self::idsIn($coupon->applied_product ?? null);
        $namedCategories = self::idsIn($coupon->applied_categories ?? null);

        if (self::names($namedProducts, $productId) || self::names($namedCategories, $categoryId)) {
            return true;
        }

        /* NO INCLUSION LIST AT ALL means the coupon is not restricted to particular products. */
        return $namedProducts === [] && $namedCategories === [];
    }

    /**
     * WHAT A LINE COSTS ONCE THIS COUPON HAS BEEN APPLIED TO IT. The ONE amount, as `appliesTo()`
     * is the one scope.
     * ---------------------------------------------------------------------------------------------
     *
     * OWNER RULING 2026-12-06 (the second one on this type, after the scope): *"the CHARGE is
     * correct and the PREVIEW is wrong. Fix the preview."* The two sites disagreed about the amount
     * as well as the scope: `Api\ApiController::apply_coupon()` subtracted `discount_amount * qty`
     * -- once per UNIT -- while `Cart::getCouponTotalAmount()` subtracted it once per LINE.
     * MEASURED on a single line of quantity 2 with the coupon at 10.00: the preview offered
     * **20.00** and the charge took **10.00**.
     *
     * WHY PER LINE IS THE ESTABLISHED SEMANTIC, from the codebase rather than from preference, in
     * the ruling's own words: *"it is already pinned by name --
     * `MultiLineCouponArithmeticTest::test_a_fixed_product_discount_stays_per_line` … A discount
     * type whose own test name says "stays per line" takes the amount once per line. The preview's
     * `x quantity` is the outlier, and it is the outlier on the side that OVERSTATES what the
     * shopper will receive, which is the worse direction: a shopper promised 20.00 and charged
     * 10.00 less than they expected has been misled at the moment of payment."*
     *
     * THE FLOOR IS PART OF THE ANSWER AND NOT AN EXTRA. `Cart::getCouponTotalAmount()` ends in
     * `return max(0, $coupon_price)` with its own note -- *"a coupon may reduce a line to nothing;
     * it may not pay the shopper"* -- so the charge has always capped the discount at the line's
     * own value. The preview had no floor at all: with the per-unit multiplication gone, a coupon
     * worth more than the line would otherwise have sent a NEGATIVE line price into
     * `array_sum($total_price)` and reported a discount larger than the basket. Both sides now get
     * the floor from here, so the two cannot disagree on an over-large coupon either.
     *
     * NOT A SECOND DEFINITION OF A TOTAL: this answers for ONE line, and each caller sums its own
     * lines exactly as it did before. `coupon_limit_x_item`, the flash-sale exemption and the
     * basket-level refusal are each caller business and are untouched.
     *
     * @param  mixed  $coupon     the resolved Coupon
     * @param  mixed  $lineTotal  the line's own total before this coupon (a float or a numeric
     *                            string: the cart payload publishes `final_price` through
     *                            `SetNumber()`)
     */
    public static function lineTotalAfter($coupon, $lineTotal): float
    {
        return max(0.0, (float) $lineTotal - (float) ($coupon->discount_amount ?? 0));
    }

    /**
     * HOW MANY UNITS IN THIS BASKET THE COUPON MAY ACTUALLY DISCOUNT.
     *
     * The denominator `coupon_limit_x_item` has to be measured against, and the whole reason this
     * method exists rather than a `array_sum($quty)` at each call site: **the shipped clause summed
     * the quantity of the WHOLE BASKET, qualifying or not**, so adding an unrelated product to the
     * cart shrank the merchant's own per-item allowance. Measured 2026-12-06 on a `fixed product
     * discount` of 10.00 naming one line, `coupon_limit_x_item = 1`:
     *
     *     two qty-1 lines, one named          preview 5.00
     *     the SAME, plus a third unrelated    preview 3.33   <- the shopper's other purchase
     *     the named line at qty 2             preview 3.33   <- indistinguishable from the above
     *
     * The second and third rows are the same figure from different causes, which is the proof that
     * the old divisor was not asking about the coupon at all. Counted here over the lines the
     * coupon may discount -- `appliesTo()` and not excluded by `FlashSaleExemption` -- so the two
     * causes separate and basket composition cannot move the limit.
     *
     * @param  mixed  $coupon  the resolved Coupon
     * @param  array<int, array{0: mixed, 1: mixed, 2: mixed}>  $lines  `[productId, qty, categoryId]`
     * @param  array<int, string>|null  $excludedIds  the flash-sale set, when the caller holds it
     */
    public static function qualifyingUnits($coupon, array $lines, ?array $excludedIds = null): int
    {
        if (empty($coupon)) {
            return 0;
        }

        $units = 0;

        foreach ($lines as $line) {
            $productId = $line[0] ?? null;

            if (! self::appliesTo($coupon, $productId, $line[2] ?? null)) {
                continue;
            }

            if (FlashSaleExemption::excludesLine($coupon, $productId, $excludedIds)) {
                continue;
            }

            $units += max(0, (int) ($line[1] ?? 0));
        }

        return $units;
    }

    /**
     * WHAT FRACTION OF ITS DISCOUNT A COUPON KEEPS UNDER `coupon_limit_x_item`. ONE EXPRESSION,
     * ASKED BY THE PREVIEW AND BY THE CHARGE.
     *
     * **THE DEFECT THIS CLOSES: the merchant's limit was enforced where the shopper was SHOWN a
     * figure and ignored where they were CHARGED.** `coupon_limit_x_item` is configurable --
     * `coupon/create.blade.php` and `edit.blade.php` carry the control, labelled *"Limit usage to X
     * items"* in both catalogues, and `CouponController` writes it on store and on update -- and
     * `apply_coupon()` honoured it while `Cart`, `CouponBasketAllocator` and `PaymentService`
     * contained **ZERO** occurrences of the column. Measured on the fixture above with the limit
     * set to 1: **preview 5.00, charge 10.00**, so a merchant who limited their coupon to one item
     * paid for two. That is the same direction as `P4-F151` -- the merchant pays a discount their
     * own coupon excluded -- and it is the second limb in this family found to be inert exactly
     * where the money is.
     *
     * THE DENOMINATOR IS UNITS BY OWNER RULING (2026-12-06), NOT BY INFERENCE, AND A FUTURE READER
     * MUST NOT "SIMPLIFY" IT TO A LINE COUNT.
     * ---------------------------------------------------------------------------------------------
     * Ruled verbatim: *"`coupon_limit_x_item` counts UNITS, not lines. The column name, the
     * merchant-facing label and the only shipped implementation all say units, and a merchant
     * reading 'Limit usage to X items' on a qty-2 line expects one item discounted, not two."* And
     * the reason the question arose at all, also ruled: *"My earlier per-LINE amount ruling was
     * about where the discount ATTACHES, not about what the cap COUNTS; it does not extend here."*
     *
     * **PER-LINE WAS CONSIDERED AND REFUSED, AND THE TWO READINGS DIFFER BY THE WHOLE CAP.** On one
     * qualifying line of quantity 2 against a limit of 1:
     *
     *     units:  2 qualifying units > 1  ->  the coupon keeps 1/2  ->   5.00   <- RULED
     *     lines:  1 qualifying line  <= 1  ->  no cap at all        ->  10.00
     *
     * They COINCIDE on a basket of qty-1 lines, which is why this is written out: a reader who
     * meets such a fixture cannot tell the two apart, and the ruling was made explicit precisely so
     * it would not be re-litigated there.
     *
     * A BOGO-FREE UNIT STILL CONSUMES THE ALLOWANCE -- ALSO RULED, WITH TWO REASONS.
     * ---------------------------------------------------------------------------------------------
     * `qty` is read off the cart line, so a unit the vendored `ProductPricing` engine has made free
     * is still counted. Ruled deliberately: **(a)** the cap is the merchant's limit on how many
     * items one coupon may discount, and a unit the pricing engine made free is still an item in
     * the basket the coupon would otherwise have discounted; **(b)** and the stronger reason --
     * **there is no authoritative "units bought" figure to read.** Measured by census over the
     * comment-stripped vendored engine: `ProductPricingRule::productPricingApply()` assigns exactly
     * two keys, `final_price` and `product_discount_price`, and writes a quantity NOWHERE, while
     * `ApiController::cart_list()` consumes no quantity from it. So counting units-bought would
     * mean DERIVING a second quantity basis beside the cart's -- a parallel pricing engine, which
     * the standing instruction forbids.
     *
     * Driven, not reasoned: `PricingModulePremiseTest::test_a_bogo_free_unit_still_consumes_the_per_item_coupon_allowance()`
     * loads `ProductPricing`, fires a `buy_x_get_x` rule that makes the second unit free (measured
     * `product_discount_price` 100.00, basket 220.00 -> 120.00) and reads the coupon at **5.00** of
     * its 10.00 with the line's `qty` still 2.
     *
     * ONLY `fixed product discount` IS AFFECTED, deliberately. A `flat` coupon is one amount per
     * basket and a `percentage` is a proportion of it; neither has a per-item quantity for a
     * per-item limit to bind on, and the shipped clause sat in the fixed-product arm alone. Scaling
     * those two here would re-price every such coupon on an unruled reading of a field that means
     * nothing to them.
     *
     * @param  mixed  $coupon  the resolved Coupon
     * @param  int  $qualifyingUnits  from `qualifyingUnits()`
     */
    public static function itemLimitFactor($coupon, int $qualifyingUnits): float
    {
        if (empty($coupon) || ($coupon->coupon_type ?? null) !== 'fixed product discount') {
            return 1.0;
        }

        $limit = $coupon->coupon_limit_x_item;

        if ($limit === null || $limit === '' || (int) $limit <= 0) {
            return 1.0;
        }

        /*
         * `$qualifyingUnits <= 0` RETURNS 1.0 RATHER THAN DIVIDING. The shipped clause computed
         * `$discount_amounts / $sum` with no guard at all, so a basket summing to zero quantity
         * would have divided by zero. Nothing here measured that basket -- the arm may be
         * unreachable with an empty cart -- so this is stated as a guard and not as a closed
         * defect. Returning 1.0 leaves the uncapped figure, which is what every basket got before
         * this method existed.
         */
        if ($qualifyingUnits <= 0) {
            return 1.0;
        }

        /*
         * ONE DECISION POINT, AND THE FIRST VERSION HAD TWO THAT COVERED FOR EACH OTHER.
         *
         * It read `if ($qualifyingUnits <= (int) $limit) { return 1.0; }` and then divided. That
         * comparison and this clamp are the same rule written twice, and the measurement proved
         * it: mutating the comparison from `<=` to `<` reddened **nothing**, because at units
         * equal to the limit the division returns 1.0 anyway. A guard whose mutation cannot fail
         * is not a guard, and a pair of them is not twice as safe -- it is one assertable decision
         * and one decoration. The comparison is gone and the clamp is asserted:
         * `::test_a_limit_larger_than_the_basket_cannot_inflate_the_discount` drives one
         * qualifying unit against a limit of two, where the unclamped ratio is 2.0 and would turn
         * the merchant's LIMIT into a DOUBLING -- 20.00 off a 10.00 coupon. Replacing `min` with
         * `max`, or dropping the clamp, reddens that case.
         */
        return min(1.0, (int) $limit / $qualifyingUnits);
    }
}
