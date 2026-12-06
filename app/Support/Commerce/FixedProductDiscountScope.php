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
}
