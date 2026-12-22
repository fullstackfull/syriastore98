<?php

namespace App\Support\Money;

/**
 * Stripe charge amounts are expressed in the currency's SMALLEST UNIT, and the scale depends on
 * the currency's decimal places: zero-decimal currencies are charged in whole units, two-decimal
 * in hundredths (×100), three-decimal in thousandths (×1000).
 *
 * WHY THIS EXISTS (R02/R04 finding, 2026-12-22). `PaymentService` carried this conversion inline
 * at two sites (the card checkout and the SOFORT/Stripe-Sources path), each a copy of the same
 * ternary that split only zero-decimal from "everything else ×100". That UNDERCHARGED every
 * THREE-DECIMAL currency by a factor of ten — a 10.000 KWD basket was sent to Stripe as 1000 fils
 * (1.000 KWD) instead of 10000. Those currencies are in platform scope: the sibling MyFatoorah
 * path white-lists OMR/KWD/BHD/JOD. Centralising the rule here removes the duplication (so the two
 * sites cannot drift) and adds the missing three-decimal case; the zero- and two-decimal branches
 * are preserved byte-for-byte so the common currencies (USD, SAR, AED, EUR, SYP, ...) are unchanged.
 *
 * This introduces NO new financial semantics: it makes the existing intent — charge the gateway the
 * amount the shopper owes — correct for a currency class it was getting wrong. The amount that
 * reaches a live Stripe account is still subject to the independent human financial review (H2)
 * before any release.
 *
 * Lists are ISO 4217 exponents as Stripe documents them. The zero-decimal set is Stripe's own
 * "zero-decimal currencies" list (preserved exactly as the inline code carried it). The
 * three-decimal set is the ISO currencies with exponent 3 that a gateway accepts.
 */
final class StripeMinorUnits
{
    /** Stripe zero-decimal currencies — charged in whole units, no scaling. */
    public const ZERO_DECIMAL = [
        'MGA', 'BIF', 'CLP', 'PYG', 'DJF', 'RWF', 'GNF', 'UGX',
        'JPY', 'VND', 'VUV', 'XAF', 'KMF', 'KRW', 'XOF', 'XPF',
    ];

    /** ISO three-decimal currencies — charged in thousandths (×1000). */
    public const THREE_DECIMAL = [
        'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND',
    ];

    /**
     * The amount to send to Stripe for $totalprice in $currencyName, in the currency's minor unit,
     * across all three decimal classes. Provided whole for testability and future callers.
     *
     * The numeric formatting mirrors the inline code this replaces: the figure is normalised to a
     * two-decimal string first (so a float like 10.1 becomes "10.00"-shaped input) and then scaled.
     * Zero-decimal currencies return that two-decimal string unchanged (preserved behaviour);
     * two- and three-decimal currencies return a scaled number.
     *
     * @param  float|int|string  $totalprice  the gross payable in major units
     * @param  string|null  $currencyName  ISO 4217 alpha code (e.g. "KWD"); null/unknown → ×100
     * @return int|float|string  minor-unit amount (string for zero-decimal, numeric otherwise)
     */
    public static function amount(float|int|string $totalprice, ?string $currencyName): int|float|string
    {
        if (in_array(strtoupper(trim((string) $currencyName)), self::ZERO_DECIMAL, true)) {
            return number_format((float) $totalprice, 2, '.', '');
        }

        return self::nonZeroDecimalAmount($totalprice, $currencyName);
    }

    /**
     * The minor-unit amount for a currency the caller has ALREADY established is NOT zero-decimal.
     *
     * This is the exact slot the two `PaymentService` call sites plug into: each keeps its existing
     * inline `in_array($CURRENCY_NAME, [zero-decimal list])` check as the ternary's true branch and
     * routes only the false branch here, so the edit is one line for one line and the ~400
     * `PaymentService.php:<line>` citations in docs/tests do not shift (CLAUDE.md §3). Three-decimal
     * currencies scale ×1000; everything else ×100 — the previously-missing case that undercharged
     * BHD/JOD/KWD/OMR/TND by 10×.
     *
     * @param  float|int|string  $totalprice
     * @param  string|null  $currencyName
     * @return int|float  scaled minor-unit amount
     */
    public static function nonZeroDecimalAmount(float|int|string $totalprice, ?string $currencyName): int|float
    {
        $normalised = number_format((float) $totalprice, 2, '.', '');

        if (in_array(strtoupper(trim((string) $currencyName)), self::THREE_DECIMAL, true)) {
            return $normalised * 1000;
        }

        return $normalised * 100;
    }
}
