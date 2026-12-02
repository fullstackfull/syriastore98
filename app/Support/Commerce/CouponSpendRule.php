<?php

namespace App\Support\Commerce;

/**
 * THE COUPON SPEND RULE, IN ONE PLACE — `GAP-525`.
 * =================================================================================================
 *
 * `CouponController::store()` and `::update()` each carried this block verbatim, and
 * `coupon/create.blade.php` and `coupon/edit.blade.php` each carried a browser guard that agreed
 * with neither of them. Four copies, three different rules. This class is the one the server
 * refuses with and the one the browser guard is rendered from, so a change to the rule moves every
 * surface that states it.
 *
 * ------------------------------------------------------------------------------------------------
 * **THE SEMANTICS ARE THE SHIPPED HANDLER'S, PRESERVED EXACTLY, INCLUDING THE PARTS THAT LOOK LIKE
 * ACCIDENTS.** What a coupon may be is a business rule and therefore the owner's, so this class
 * does not improve it. Specifically kept, each one MEASURED by
 * `Tests\Feature\Merchant\CouponSpendGuardAgreesWithTheServerTest` driving the real route:
 *
 *   - **The comparisons stay LOOSE** (`>=`, `<=`), not numeric. The request gives strings, and
 *     PHP 8.3's string/null semantics are part of what the handler does today: `null <= '5'` is
 *     TRUE, which is where the third item below comes from. Casting to float here would be a
 *     silent business-rule change dressed as a tidy-up.
 *   - **A discount EQUAL to the minimum spend is refused** (`>=`, not `>`).
 *   - **A BLANK maximum spend is a refusal.** `ConvertEmptyStringsToNull` is in this application's
 *     global middleware stack, so an untouched `Form::number()` arrives as `null`, and
 *     `null <= $discount` is TRUE. So a merchant who sets a minimum spend and leaves the maximum
 *     blank cannot save a non-percentage coupon at all.
 *   - **A BLANK minimum spend skips the whole rule.** The handler's gate is
 *     `isset($request->minimum_spend)`, and `Illuminate\Http\Request::__isset()` is
 *     `! is_null($this->__get($key))` — so `null` means "no spend rule", not "a minimum of zero".
 *
 * The second and third are raised for the owner as `J180` and `J181`. Until they are answered the
 * server's behaviour is the product's behaviour, and the only defect engineering may close is the
 * client lying about it.
 *
 * ------------------------------------------------------------------------------------------------
 * **WHY THE BROWSER GETS A CONTRACT AND NOT A COPY.** `clientContract()` emits the thresholds and
 * the wording as data; `resources/views/coupon/partials/spend-rule-guard.blade.php` is a fixed
 * interpreter of that data, included by both forms. The comparison operators are the one thing
 * that still exists twice — in PHP here and in JavaScript there — because CI installs no Node
 * (`.github/workflows/ci.yml` has no `setup-node`), so no test in the suite can execute the guard.
 * That residual is measured instead, in a real browser, by
 * `docs/development/phase-2/tools/check-coupon-spend-guard-live.cjs`, which drives the same truth
 * table through the form in both directions.
 */
final class CouponSpendRule
{
    /** The one coupon type the spend rule does not apply to. */
    public const EXEMPT_TYPE = 'percentage';

    /**
     * The merchant-facing reason this combination is refused, or `null` if it is acceptable.
     *
     * Call it with the values AS THE HANDLER SEES THEM — after `ConvertEmptyStringsToNull`, so a
     * blank field is `null` and not `''`. The two are not interchangeable here: `'' <= '5'` and
     * `null <= '5'` happen to agree, but `$discount >= ''` and `$discount >= null` do not for a
     * discount of `0`.
     *
     * @param  mixed  $couponType
     * @param  mixed  $discountAmount
     * @param  mixed  $minimumSpend
     * @param  mixed  $maximumSpend
     */
    public static function refusal($couponType, $discountAmount, $minimumSpend, $maximumSpend): ?string
    {
        // `$request->coupon_type !== 'percentage' && isset($request->minimum_spend)`, verbatim.
        if ($couponType === self::EXEMPT_TYPE || $minimumSpend === null) {
            return null;
        }

        if ($discountAmount >= $minimumSpend) {
            return __('Discount amount is bigger than Minimum spend');
        }

        if ($maximumSpend <= $discountAmount) {
            return __('Discount amount is bigger than Maximum spend');
        }

        return null;
    }

    /**
     * The rule as the browser guard reads it.
     *
     * `exemptType` and the two messages come from the same places `refusal()` reads, so the guard
     * cannot name a type or a reason the server does not. The two booleans state the boundaries the
     * guard must apply, rather than leaving it to remember them:
     *
     *   - `minimumIsExclusive`  — a discount EQUAL to the minimum spend is refused.
     *   - `maximumIsRequired`   — with a minimum spend set, a blank maximum spend is refused.
     *
     * @return array<string,mixed>
     */
    public static function clientContract(): array
    {
        return [
            'exemptType' => self::EXEMPT_TYPE,
            'minimumIsExclusive' => true,
            'maximumIsRequired' => true,
            'minimumMessage' => __('The discount must be less than the minimum spend. A discount equal to it is refused.'),
            'maximumMessage' => __('The discount must be less than the maximum spend, and a maximum spend is required once a minimum spend is set.'),
        ];
    }
}
