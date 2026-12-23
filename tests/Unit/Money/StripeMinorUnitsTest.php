<?php

namespace Tests\Unit\Money;

use App\Support\Money\StripeMinorUnits;
use PHPUnit\Framework\TestCase;

/**
 * R02/R04 finding, 2026-12-22. `PaymentService` scaled every non-zero-decimal currency ×100, so
 * THREE-DECIMAL currencies (BHD, JOD, KWD, OMR, TND) were sent to Stripe at one TENTH of the
 * amount owed — a 10× undercharge. These assertions pin the scale per decimal class and the
 * de-duplicated helper both call sites now use. Financial change; the amount only reaches a live
 * Stripe account after the independent human H2 review.
 */
class StripeMinorUnitsTest extends TestCase
{
    /** Two-decimal currencies (the common case) scale ×100 — unchanged behaviour. */
    public function test_two_decimal_currencies_scale_by_one_hundred(): void
    {
        $this->assertSame(1000.0, (float) StripeMinorUnits::amount(10.00, 'USD'));
        $this->assertSame(1000.0, (float) StripeMinorUnits::amount(10.00, 'SAR'));
        $this->assertSame(1000.0, (float) StripeMinorUnits::amount(10.00, 'AED'));
        $this->assertSame(2550.0, (float) StripeMinorUnits::amount(25.50, 'EUR'));
    }

    /** THE FIX: three-decimal currencies scale ×1000, not ×100. */
    public function test_three_decimal_currencies_scale_by_one_thousand(): void
    {
        foreach (['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'] as $code) {
            $this->assertSame(
                10000.0,
                (float) StripeMinorUnits::amount(10.00, $code),
                "$code must scale ×1000 (a 10.000 basket is 10000 minor units, not 1000)"
            );
        }
    }

    /** Zero-decimal currencies are charged in whole units (preserved: no ×100). */
    public function test_zero_decimal_currencies_are_not_scaled(): void
    {
        $this->assertSame('1000.00', (string) StripeMinorUnits::amount(1000.00, 'JPY'));
        $this->assertSame('5000.00', (string) StripeMinorUnits::amount(5000.00, 'KRW'));
    }

    /** Unknown / null currency falls back to ×100 — the safe default the inline code had. */
    public function test_unknown_or_null_currency_falls_back_to_hundredths(): void
    {
        $this->assertSame(1000.0, (float) StripeMinorUnits::amount(10.00, 'SYP'));
        $this->assertSame(1000.0, (float) StripeMinorUnits::amount(10.00, null));
        $this->assertSame(1000.0, (float) StripeMinorUnits::amount(10.00, ''));
    }

    /** Code matching is case- and whitespace-insensitive, as GetValueByName values can carry either. */
    public function test_currency_code_matching_is_normalised(): void
    {
        $this->assertSame(10000.0, (float) StripeMinorUnits::amount(10.00, ' kwd '));
        $this->assertSame('1000.00', (string) StripeMinorUnits::amount(1000.00, 'jpy'));
    }

    /**
     * nonZeroDecimalAmount is the exact slot the two PaymentService call sites use (the ternary's
     * false branch, after the inline zero-decimal check): ×1000 for three-decimal, ×100 otherwise.
     */
    public function test_non_zero_decimal_amount_is_the_call_site_contract(): void
    {
        $this->assertSame(10000.0, (float) StripeMinorUnits::nonZeroDecimalAmount(10.00, 'KWD'));
        $this->assertSame(1000.0, (float) StripeMinorUnits::nonZeroDecimalAmount(10.00, 'USD'));
        $this->assertSame(1000.0, (float) StripeMinorUnits::nonZeroDecimalAmount(10.00, 'SYP'));
    }
}
