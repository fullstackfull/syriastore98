<?php

namespace Tests\Unit\Commerce;

use App\Support\Commerce\PartialPaymentDepositCoupon;
use Tests\TestCase;

/**
 * `P01-C2` ITEM (d) — THE FOUR ARMS OF THE DEPOSIT'S COUPON COMPONENT, DRIVEN DIRECTLY.
 * =================================================================================================
 *
 * The end-to-end charge is measured in
 * `Tests\Feature\Commerce\PartialPaymentDepositCouponBasisTest`; this file exists because three of
 * the four arms cannot be reached through a checkout. The live web route always supplies a
 * server-derived figure (`PaymentController::processOrder()` merges a `coupon_info` before the
 * handler runs, and `AppliedCouponDiscount::fromServerCart()` then reads the cart's
 * `total_coupon_price`), so the null, unreadable and negative arms have no HTTP shape — and a
 * mutation to any of them would survive a test that only drives the charge.
 *
 * EACH ARM IS A DIFFERENT AMOUNT OF MONEY, which is why they are separate cases rather than one
 * table: the fallback keeps today's charge, zero removes a granted discount from the deduction and
 * RAISES the deposit by the whole coupon, and a negative component would make
 * `$deposit_price -= $coupon_price` ADD to the charge.
 */
class PartialPaymentDepositCouponComponentTest extends TestCase
{
    public function test_a_server_derived_figure_is_the_component(): void
    {
        $this->assertSame(22.0, PartialPaymentDepositCoupon::componentFor(22.0, 10.0),
            'the applied monetary discount is the answer whenever one exists, in both directions — '
            . 'this is not a cap');
    }

    public function test_an_applied_figure_below_the_configured_one_is_still_the_component(): void
    {
        /*
         * THE DIRECTION THAT RAISES A CHARGE, AND IT IS DELIBERATE. A flat coupon larger than the
         * basket is floored by `CouponBasketAllocator` ("a 50.00 coupon on a 40.00 basket is worth
         * 40.00"), so the configured 50.00 is above the applied 40.00. Subtracting 50.00 from the
         * deposit takes off a discount the basket never received and the shopper pays 10.00 less
         * than they owe. A `min()` or a one-direction cap would keep that error; the applied figure
         * is the truth either way.
         */
        $this->assertSame(40.0, PartialPaymentDepositCoupon::componentFor(40.0, 50.0),
            'a floored flat coupon: the deposit may only take off what the basket really lost');
    }

    public function test_a_numeric_string_is_read_as_the_figure(): void
    {
        /* `SetNumber()` and the cart payload publish money as strings, so the server-derived figure
           arrives as one on the branch that reads `total_coupon_price` out of a decoded payload. */
        $this->assertSame(22.0, PartialPaymentDepositCoupon::componentFor('22.00', 10.0));
    }

    public function test_no_server_figure_leaves_todays_charge_exactly_where_it_is(): void
    {
        /*
         * The `cartlist`-nested `coupon_info` arm sets nothing, and no test drives it because the
         * top-level `coupon_code` the cart builders price is empty there by construction. Returning
         * 0.0 would stop subtracting a discount that WAS granted and raise that deposit by the whole
         * coupon, so the fallback is the handler's own figure and the arm is a no-op.
         */
        $this->assertSame(10.0, PartialPaymentDepositCoupon::componentFor(null, 10.0));

        $this->assertSame('7.50', PartialPaymentDepositCoupon::componentFor(null, '7.50'),
            'and the handler\'s value is returned UNCHANGED rather than cast, so the fallback cannot '
            . 'hand the module a type it has not already been given');
    }

    public function test_an_unreadable_figure_is_not_coerced_into_money(): void
    {
        /* `(float) "22abc"` is 22.0, which would invent a component out of unreadable bytes —
           the reason `AppliedCouponDiscount::capFor()` tests `is_numeric` rather than casting. */
        $this->assertSame(10.0, PartialPaymentDepositCoupon::componentFor('22abc', 10.0));
        $this->assertSame(10.0, PartialPaymentDepositCoupon::componentFor([], 10.0));
        $this->assertSame(10.0, PartialPaymentDepositCoupon::componentFor('', 10.0));
    }

    public function test_a_negative_figure_cannot_add_to_the_deposit(): void
    {
        /* `ManageDeposit()` does `$deposit_price -= $coupon_price`, so a negative component would
           increase what the shopper is charged. Floored, not refused: a negative discount is not a
           discount. */
        $this->assertSame(0.0, PartialPaymentDepositCoupon::componentFor(-5.0, 10.0));
    }

    public function test_zero_is_a_real_answer_and_not_a_missing_one(): void
    {
        /*
         * A basket the allocator took nothing off lost nothing, and that is exactly the `GAP-1401`
         * shape: a coupon recorded beside a basket that dropped by zero. 0.0 must therefore reach
         * the module as 0.0 rather than falling back to the configured figure, or the deposit would
         * keep subtracting a discount nobody received.
         */
        $this->assertSame(0.0, PartialPaymentDepositCoupon::componentFor(0.0, 10.0));
        $this->assertSame(0.0, PartialPaymentDepositCoupon::componentFor('0', 10.0));
    }
}
