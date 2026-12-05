<?php

namespace Tests\Unit\Commerce;

use App\Support\Commerce\PrintedCouponFigures as Figures;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P01-C2` — the one decision about which coupon figure carries a `%`, asserted per coupon type.
 *
 * A plain `PHPUnit\Framework\TestCase`: the helper has no container behind it on purpose, so this
 * runs without booting the application and the twenty-one call sites it replaces are each free to
 * be driven by a Feature test of their own route.
 */
final class PrintedCouponFiguresTest extends TestCase
{
    #[Test]
    public function test_a_percentage_coupon_prints_the_rate_with_a_percent_sign(): void
    {
        $this->assertSame('-10%', Figures::discountString('percentage', 10, 22.0, '$'),
            'the rate carries the `%`; the money is 22.00 and must not appear here');
    }

    #[Test]
    public function test_a_flat_coupon_prints_the_money_with_the_currency(): void
    {
        $this->assertSame('-10$', Figures::discountString('flat', 10, 10.0, '$'));
    }

    /** THE DEFECT THIS HELPER EXISTS FOR: neither `percentage` nor `flat`. */
    #[Test]
    public function test_a_fixed_product_discount_prints_its_amount_with_the_currency_and_no_percent(): void
    {
        $printed = Figures::discountString('fixed product discount', 7, 14.0, '$');

        $this->assertSame('-7$', $printed);
        $this->assertStringNotContainsString('%', $printed,
            'this type is a currency amount per item. Twenty-one copies of `if (type == flat) … '
            . 'else … "%"` printed it as a percentage, which is the whole reason this class exists.');
    }

    /**
     * AN UNRECOGNISED TYPE TAKES THE ARM THAT CANNOT ASSERT A FALSE UNIT.
     *
     * A `%` on a currency amount is a claim about the figure; a currency symbol on a rate is merely
     * odd. These values arrive from three sources with no shared validation — `coupons.coupon_type`,
     * a request-built `coupon_info` and a stored order row — so the default matters.
     */
    #[Test]
    public function test_an_unknown_or_missing_type_does_not_claim_a_percentage(): void
    {
        foreach ([null, '', 'something else', 'PERCENTAGE '] as $type) {
            $printed = Figures::discountString($type, 7, 14.0, '$');

            if (trim(strtolower((string) $type)) === 'percentage') {
                $this->assertSame('-7%', $printed,
                    'the comparison is trimmed and case-insensitive, because these three sources '
                    . 'do not agree on spelling');

                continue;
            }

            $this->assertStringNotContainsString('%', $printed,
                'an unrecognised type printed a percent sign for ' . var_export($type, true));
        }
    }

    /**
     * NO FORMATTING IS APPLIED, and that is asserted rather than left to be noticed.
     *
     * Every call site this replaces built its string by raw concatenation of a float column, so
     * `10.0` printed as `10`. Passing the values through unchanged is what keeps the lines that
     * were already right byte-for-byte right; a `SetNumber()` in here would silently restyle
     * paths this work is not about.
     */
    #[Test]
    public function test_the_figures_pass_through_exactly_as_given(): void
    {
        $this->assertSame('-10%', Figures::discountString('percentage', 10.0, 0, '$'));
        $this->assertSame('-10.00%', Figures::discountString('percentage', '10.00', 0, '$'));
        $this->assertSame('-1234.56 USD', Figures::discountString('flat', 0, '1234.56', ' USD'));
    }
}
