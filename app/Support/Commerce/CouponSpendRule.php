<?php

namespace App\Support\Commerce;

/**
 * THE COUPON SPEND RULE, IN ONE PLACE — `GAP-525`, and the owner's rulings `J180` / `J181`.
 * =================================================================================================
 *
 * `CouponController::store()` and `::update()` each carried this block verbatim, and
 * `coupon/create.blade.php` and `coupon/edit.blade.php` each carried a browser guard that agreed
 * with neither of them. Four copies, three different rules. This class is the one the server
 * refuses with, the one the browser guard is rendered from, AND the one the two cart readers ask
 * about a stored coupon — so a change to the rule moves every surface that states it.
 *
 * ------------------------------------------------------------------------------------------------
 * **THE OWNER RULED ON THE TWO ARGUABLE BOUNDARIES ON 2026-12-03** — the questions are
 * `docs/development/OWNER-DECISION-PACKAGE.md` §AJ, the answers
 * `docs/development/OWNER-RULINGS-2026-12-03.md` §3–§4. Both are implemented here, together,
 * because the ruling says "Complete together with `J181`" and because they meet in this class.
 *
 * **`J181`, option B.** A blank or absent maximum spend means **NO MAXIMUM**. **Zero must never
 * mean unlimited.** A **positive** value is the explicitly configured ceiling. A nonsensical zero
 * ceiling is rejected with a clear message. Client validation, server validation, persistence and
 * coupon eligibility must agree. Historical values must not be reinterpreted **silently**.
 *
 * **`J180`.** The configured discount may **equal** the minimum eligible spend — `>`, not `>=`.
 * A valid zero-payable checkout is supported only through the existing authorized financial rules,
 * and never produces a negative payable total, a fabricated capture, a wallet credit or unintended
 * free shipping. Percentage and fixed discounts stay distinguished.
 *
 * ------------------------------------------------------------------------------------------------
 * **WHAT CHANGED AND WHAT DELIBERATELY DID NOT.**
 *
 *   - **The comparisons stay LOOSE** (`>`, `<=`), not numeric. The request gives strings, and
 *     PHP 8.3's string/null semantics are part of what the handler does. Casting to float here
 *     would be a second business-rule change riding along with the ruled one.
 *   - **A discount equal to the minimum spend is now ACCEPTED** (`J180`).
 *   - **A BLANK maximum spend is now accepted and means no ceiling** (`J181`). It was a refusal:
 *     `ConvertEmptyStringsToNull` is in this application's global middleware stack, so an untouched
 *     `Form::number()` arrives as `null`, and `null <= $discount` is TRUE in PHP 8.3.
 *   - **A BLANK minimum spend still skips the discount/spend comparison.** The handler's gate is
 *     `isset($request->minimum_spend)`, and `Illuminate\Http\Request::__isset()` is
 *     `! is_null($this->__get($key))` — so `null` there means "no spend rule", not "a minimum of
 *     zero". Unchanged: `J181` is about the maximum, and making the maximum arm fire with no
 *     minimum set would newly refuse coupons that save today.
 *   - **A discount equal to the MAXIMUM spend is still refused.** The owner ruled on the minimum
 *     only. Changing the maximum's operator too would be an unruled business change.
 *   - **The MINIMUM column's zero is untouched, and that is a measured decision rather than an
 *     omission.** A basket subtotal is never negative, so at eligibility "no floor" and "a floor of
 *     zero" give the same answer for every basket that exists — `0` there is not ambiguous and
 *     nothing has to be reinterpreted. The maximum is the opposite: "no ceiling" admits a 120.00
 *     basket and "a ceiling of zero" refuses it, which is exactly the disagreement `J181` settles.
 *
 * ------------------------------------------------------------------------------------------------
 * **THE HISTORICAL ZERO IS NOT RE-READ AS A NUMBER — IT IS REPORTED AS AMBIGUOUS.**
 *
 * Until this ruling a stored `maximum_spend` of `0` meant "no limit" at eligibility, because the
 * original condition was `$coupon->maximum_spend == null` and `0 == null` is TRUE in PHP. The
 * owner's ruling forecloses that reading, so it had to change. The two candidate replacements are
 * "a literal ceiling of zero" (which refuses every basket) and "not a usable ceiling" — and both
 * refuse the same baskets, so engineering took the one that does **not decide what the merchant
 * meant**: {@see self::MAXIMUM_NOT_A_CEILING}. The coupon is refused with a reason that names the
 * configuration, the refusal is logged by its callers, and the count of such rows is reported to
 * the owner by `tests/Support/Security/bin/report-ambiguous-coupon-maximum-spend.php` — a read-only
 * census. **No migration rewrites a stored value**, which is the hard boundary this slice was given.
 *
 * ------------------------------------------------------------------------------------------------
 * **WHY THE BROWSER GETS A CONTRACT AND NOT A COPY.** `clientContract()` emits the thresholds and
 * the wording as data; `resources/views/coupon/partials/spend-rule-guard.blade.php` is a fixed
 * interpreter of that data, included by both forms. The comparison operators are the one thing
 * that still exists twice — in PHP here and in JavaScript there — because CI installs no Node
 * (`.github/workflows/ci.yml` has no `setup-node`), so no test in the suite can execute the guard.
 * That residual is measured instead, in a real browser, by
 * `docs/development/phase-2/tools/check-client-server-agreement-live.cjs`, which drives the same
 * truth table through the form in both directions. **That path was cited as
 * `check-coupon-spend-guard-live.cjs` in four files until 2026-12-03 and no such file has ever
 * existed** — the live check was written inside the client/server agreement harness. A citation to
 * a tool that is not there reads as evidence and is not, which is the stale-citation class
 * `CLAUDE.md` §3 records; all four were corrected together.
 *
 * Measured by `Tests\Feature\Merchant\CouponSpendGuardAgreesWithTheServerTest` (the save path and
 * the rendered forms) and `Tests\Feature\Commerce\CouponSpendLimitRulingTest` (the three states of
 * the maximum on all four surfaces, and the four negatives of a zero-payable checkout).
 */
final class CouponSpendRule
{
    /** The one coupon type the discount/spend comparison does not apply to. */
    public const EXEMPT_TYPE = 'percentage';

    /**
     * The three states a maximum spend can be in — the whole of `J181` in one vocabulary.
     *
     * `MAXIMUM_NONE` and `MAXIMUM_NOT_A_CEILING` are the two readings of a blank-looking value that
     * the ruling separates, so they are named rather than spelled as `=== null` at each reader: a
     * bare `!== null` test is what let `0` and `null` mean the same thing in the first place.
     */
    public const MAXIMUM_NONE = 'none';

    public const MAXIMUM_CEILING = 'ceiling';

    public const MAXIMUM_NOT_A_CEILING = 'not-a-ceiling';

    /** Why a basket is outside a coupon's spend range. Returned instead of a message so each caller words its own. */
    public const OUT_OF_RANGE_ABOVE_MAXIMUM = 'above-maximum';

    public const OUT_OF_RANGE_BELOW_MINIMUM = 'below-minimum';

    public const OUT_OF_RANGE_MAXIMUM_NOT_A_CEILING = 'maximum-not-a-ceiling';

    /**
     * Which of the three states a maximum spend is in.
     *
     * `null` and `''` are both **no maximum**. They are the same answer for one reason and one
     * only: `ConvertEmptyStringsToNull` means only `null` ever reaches a handler from a form, and a
     * stored `''` — reachable on SQLite's type affinity but not through any writer — read as "no
     * limit" before this ruling too, so treating it as `MAXIMUM_NONE` reinterprets nothing.
     *
     * Anything else that is not a positive number is `MAXIMUM_NOT_A_CEILING`, by default rather
     * than by enumeration: `0`, `'0'`, `0.0`, a negative, and text. `CLAUDE.md` §3's rule — when a
     * census hunts for something dangerous, enumerate the SAFE set — applies to a money gate too,
     * and the safe set here is "a number above zero".
     *
     * @param  mixed  $maximumSpend  as the handler or the column gives it
     */
    public static function maximumState($maximumSpend): string
    {
        if ($maximumSpend === null || $maximumSpend === '') {
            return self::MAXIMUM_NONE;
        }

        $parsed = filter_var($maximumSpend, FILTER_VALIDATE_FLOAT);

        if ($parsed === false) {
            return self::MAXIMUM_NOT_A_CEILING;
        }

        return $parsed > 0.0 ? self::MAXIMUM_CEILING : self::MAXIMUM_NOT_A_CEILING;
    }

    /**
     * The merchant-facing reason this combination is refused, or `null` if it is acceptable.
     *
     * Call it with the values AS THE HANDLER SEES THEM — after `ConvertEmptyStringsToNull`, so a
     * blank field is `null` and not `''`.
     *
     * @param  mixed  $couponType
     * @param  mixed  $discountAmount
     * @param  mixed  $minimumSpend
     * @param  mixed  $maximumSpend
     */
    public static function refusal($couponType, $discountAmount, $minimumSpend, $maximumSpend): ?string
    {
        /*
         * FIRST, AND FOR EVERY COUPON TYPE: is the stored maximum a usable ceiling at all?
         *
         * ABOVE the two gates below, deliberately. The shipped gate is
         * `$couponType !== 'percentage' && isset($request->minimum_spend)`, so a `percentage`
         * coupon or a blank MINIMUM skipped the whole rule — and either door would still have
         * written a `maximum_spend` of 0, a NEW row carrying the reading the owner just forbade,
         * created after the ruling. The ruling asks for the four surfaces to agree, and eligibility
         * reads this column for every type, so the save path must judge it for every type too.
         */
        if (self::maximumState($maximumSpend) === self::MAXIMUM_NOT_A_CEILING) {
            return __('A maximum spend of zero is not a limit. Enter a maximum spend above zero, or leave it empty for no maximum.');
        }

        // `$request->coupon_type !== 'percentage' && isset($request->minimum_spend)`, verbatim.
        if ($couponType === self::EXEMPT_TYPE || $minimumSpend === null) {
            return null;
        }

        // `J180`: a discount EQUAL to the minimum spend is allowed. `>`, not `>=`.
        if ($discountAmount > $minimumSpend) {
            return __('Discount amount is bigger than Minimum spend');
        }

        // `J181`: a blank or absent maximum is no ceiling, so there is nothing left to compare.
        if (self::maximumState($maximumSpend) === self::MAXIMUM_NONE) {
            return null;
        }

        if ($maximumSpend <= $discountAmount) {
            return __('Discount amount is bigger than Maximum spend');
        }

        return null;
    }

    /**
     * ELIGIBILITY: why this basket is outside a STORED coupon's spend range, or `null` if it is in.
     *
     * The one predicate `ApiController::couponSpendRefusal()` and
     * `CouponBasketAllocator::spendIsOutOfRange()` both ask, so the shopper-facing refusal and the
     * cart preview's arithmetic cannot disagree about whether a coupon applies — which is the
     * failure this codebase has already paid for (P1-ORD-01 review item (A): the preview and the
     * charge disagreed and the shopper was told "applied successfully" with a discount of 0.00).
     *
     * THE ORDER OF THE THREE CHECKS IS THE SHIPPED ORDER — the nonsensical maximum, then the
     * maximum, then the minimum — so no existing refusal changes which message it gives. Only the
     * new state is new.
     *
     * @param  mixed  $minimumSpend  the column
     * @param  mixed  $maximumSpend  the column
     * @param  float  $baseline      the SERVER's pre-coupon basket subtotal
     * @return string|null  one of the `OUT_OF_RANGE_*` reasons, or null when the basket qualifies
     */
    public static function spendRangeRefusal($minimumSpend, $maximumSpend, float $baseline): ?string
    {
        $maximum = self::maximumState($maximumSpend);

        /*
         * `J181`: ZERO IS NEVER UNLIMITED. A stored value that is not a usable ceiling leaves this
         * gate unevaluable, and a money gate that cannot be evaluated must not be treated as
         * satisfied — the same fail-closed reasoning `ApiController::couponSpendBaseline()` records
         * for a basket it cannot price. What the merchant MEANT by a zero is not decided here; see
         * this class's docblock.
         */
        if ($maximum === self::MAXIMUM_NOT_A_CEILING) {
            return self::OUT_OF_RANGE_MAXIMUM_NOT_A_CEILING;
        }

        if ($maximum === self::MAXIMUM_CEILING && $baseline > (float) $maximumSpend) {
            return self::OUT_OF_RANGE_ABOVE_MAXIMUM;
        }

        /*
         * THE MINIMUM IS READ EXACTLY AS IT WAS, and the `!= 0.0` arm is kept on purpose: with a
         * non-negative basket, "no floor" and "a floor of zero" admit the same baskets, so there is
         * no ambiguity to settle and no owner ruling to apply. See this class's docblock.
         */
        if ($minimumSpend !== null && (float) $minimumSpend != 0.0 && $baseline < (float) $minimumSpend) {
            return self::OUT_OF_RANGE_BELOW_MINIMUM;
        }

        return null;
    }

    /**
     * The rule as the browser guard reads it.
     *
     * `exemptType` and the messages come from the same places `refusal()` reads, so the guard
     * cannot name a type or a reason the server does not. The booleans state the boundaries the
     * guard must apply, rather than leaving it to remember them:
     *
     *   - `minimumIsExclusive`     — a discount EQUAL to the minimum spend is refused. `J180`: no.
     *   - `maximumIsRequired`      — with a minimum spend set, a blank maximum is refused. `J181`: no.
     *   - `maximumIsExclusive`     — a discount EQUAL to the maximum spend is refused. Unchanged: yes.
     *   - `zeroMaximumIsRefused`   — a maximum of zero is refused rather than read as unlimited. `J181`: yes.
     *
     * @return array<string,mixed>
     */
    public static function clientContract(): array
    {
        return [
            'exemptType' => self::EXEMPT_TYPE,
            'minimumIsExclusive' => false,
            'maximumIsRequired' => false,
            'maximumIsExclusive' => true,
            'zeroMaximumIsRefused' => true,
            'minimumMessage' => __('The discount must not be more than the minimum spend. A discount equal to it is allowed.'),
            'maximumMessage' => __('The discount must be less than the maximum spend.'),
            'zeroMaximumMessage' => __('A maximum spend of zero is not a limit. Enter a maximum spend above zero, or leave it empty for no maximum.'),
        ];
    }
}
