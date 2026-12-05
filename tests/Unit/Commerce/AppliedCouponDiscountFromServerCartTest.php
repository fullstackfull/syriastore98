<?php

namespace Tests\Unit\Commerce;

use App\Support\Commerce\AppliedCouponDiscount;
use PHPUnit\Framework\TestCase;

/**
 * `GAP-1401` / `P01-C2` — THE READER THAT TURNS A SERVER CART PAYLOAD INTO AN APPLIED FIGURE.
 * =================================================================================================
 *
 * `AppliedCouponDiscount::fromServerCart()` is what the cash-on-delivery / bank-transfer writer and
 * `NMIPayController`'s order writer use in place of an `apply_coupon()` answer they cannot reach
 * (see `tests/Feature/Commerce/CodAppliedCouponDiscountCoverageTest` for the branch structure and
 * the charges either side of it). That file measures the figure through a real checkout; this one
 * measures the SHAPES the payload arrives in, which a checkout cannot reach:
 *
 *   - `cart_list()` returns an ARRAY and `Cart::cart_list_cookie()` is published through
 *     `SetNumber()`, so the value can be a numeric STRING with the cents attached;
 *   - a `json_decode(json_encode(...))` of the guest payload — which `PaymentController`'s guest
 *     arm really does perform — hands the same data back as an OBJECT;
 *   - a payload from a cart that priced no coupon carries the key as 0, which is a REAL answer;
 *   - and a payload with no such key at all, or an unreadable value, must read as UNKNOWN.
 *
 * THE LAST TWO ARE THE WHOLE POINT, and they are opposites that look alike. 0.0 says *"the server
 * applied nothing"* and so removes a refund withholding entirely — the `GAP-1401` shape, where a
 * 7.00 flat coupon was recorded beside a basket that dropped by zero. NULL says *"unknown"* and
 * leaves the configured value exactly where it was, which is the authorisation's
 * "preserve historical rows". A reader that collapsed them would either refuse to fix the first or
 * invent a cap for every pre-migration row.
 */
class AppliedCouponDiscountFromServerCartTest extends TestCase
{
    public function test_it_reads_the_allocators_figure_off_an_array_payload(): void
    {
        $this->assertSame(22.0, AppliedCouponDiscount::fromServerCart([
            'final_price' => 220.0,
            'total_coupon_price' => 22.0,
        ]));
    }

    public function test_it_reads_a_set_number_string_with_its_cents_intact(): void
    {
        /* `Cart::cart_list_cookie()` publishes `SetNumber($coupon_price)`. `SetNumber()` strips
           thousands separators, so the cast is exact -- and a figure over a thousand is the case
           where a reader that did its own `preg_match('/\d+/')` would lose the cents. */
        $this->assertSame(1234.56, AppliedCouponDiscount::fromServerCart([
            'total_coupon_price' => '1234.56',
        ]));
    }

    public function test_it_reads_the_object_form_the_guest_arm_hands_back(): void
    {
        $payload = json_decode(json_encode(['total_coupon_price' => '22.00']));

        $this->assertSame(22.0, AppliedCouponDiscount::fromServerCart($payload));
    }

    public function test_a_cart_that_applied_nothing_is_a_real_zero_and_not_an_unknown(): void
    {
        $this->assertSame(0.0, AppliedCouponDiscount::fromServerCart([
            'total_coupon_price' => 0,
        ]), 'this is the GAP-1401 shape: a recorded coupon beside a basket that lost nothing. 0.0 '
            . 'removes the withholding, which is the finding the authorisation is about, so it '
            . 'must NOT read as unknown.');
    }

    public function test_an_absent_key_is_unknown_so_the_configured_value_survives(): void
    {
        $this->assertNull(AppliedCouponDiscount::fromServerCart(['final_price' => 220.0]));
    }

    public function test_an_unreadable_value_is_unknown_rather_than_a_cap_invented_from_its_bytes(): void
    {
        $this->assertNull(AppliedCouponDiscount::fromServerCart(['total_coupon_price' => '7abc']),
            '`(float) "7abc"` is 7.0, which is the GAP-1105 reading: a cap invented out of bytes '
            . 'nobody can read. The sibling `capFor()` refuses it for the same reason.');

        $this->assertNull(AppliedCouponDiscount::fromServerCart(['total_coupon_price' => null]));
        $this->assertNull(AppliedCouponDiscount::fromServerCart(['total_coupon_price' => []]));
    }

    public function test_a_negative_figure_is_floored_rather_than_read_as_a_negative_cap(): void
    {
        $this->assertSame(0.0, AppliedCouponDiscount::fromServerCart([
            'total_coupon_price' => -5.0,
        ]), 'a negative discount is not a discount, and `min()` against it would push a deduction '
            . 'below zero and so inflate what is paid back');
    }

    public function test_a_payload_that_is_not_a_structure_at_all_is_unknown(): void
    {
        $this->assertNull(AppliedCouponDiscount::fromServerCart(null));
        $this->assertNull(AppliedCouponDiscount::fromServerCart('22.00'));
        $this->assertNull(AppliedCouponDiscount::fromServerCart(22.0));
    }
}
