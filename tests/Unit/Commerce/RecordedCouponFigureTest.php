<?php

namespace Tests\Unit\Commerce;

use App\Models\Coupon;
use App\Support\Commerce\RecordedCouponFigure;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P01-C2` — THE ARMS OF `RecordedCouponFigure` A CHECKOUT CANNOT REACH.
 * =================================================================================================
 *
 * `RelayCouponPrintedFigureTest` drives the two that a real `POST {slug}/whatsapp` produces: a
 * priced answer that belongs to the recorded coupon, and a caller's figure that must not be
 * recorded. The shapes below have no HTTP form on that door and are the ones a later change is
 * most likely to get wrong — the `json_decode` OBJECT form `apply_coupon()`'s response really is
 * once it has been cast, `SetNumber()`'s formatted string, the `coupon_id => 0` that method writes
 * when it priced no coupon at all, and the code/id pairing the independent review of
 * `$ssAppliedCouponDiscount` named as the reason that column stays NULL on this door.
 */
final class RecordedCouponFigureTest extends TestCase
{
    private function coupon(int $id, $configured = 10): Coupon
    {
        $coupon = new Coupon();
        $coupon->forceFill(['id' => $id, 'discount_amount' => $configured]);

        return $coupon;
    }

    /** `apply_coupon()`'s `data` payload, in the ARRAY shape. */
    private function answer(int $couponId, $discountAmount = 22, $finalPrice = 198): array
    {
        return [
            'final_price' => $finalPrice,
            'amount' => $discountAmount,
            'coupon_info' => [
                'coupon_id' => $couponId,
                'coupon_discount_amount' => $discountAmount,
            ],
        ];
    }

    #[Test]
    public function test_a_priced_answer_for_this_coupon_supplies_the_figure(): void
    {
        $this->assertEqualsWithDelta(
            22.0,
            RecordedCouponFigure::discountAmount($this->coupon(7), $this->answer(7)),
            0.005
        );
    }

    /**
     * THE OBJECT FORM IS THE ONE THE HANDLER REALLY HOLDS: `(array) $response->getData()->data`
     * casts the OUTER payload only, so `coupon_info` is still a `stdClass`. A reader that handled
     * arrays alone would silently fall back on every real request.
     */
    #[Test]
    public function test_the_json_decoded_object_form_is_read_the_same_way(): void
    {
        $answer = json_decode(json_encode($this->answer(7)));
        $outerCast = (array) $answer;

        $this->assertInstanceOf(\stdClass::class, $outerCast['coupon_info'],
            'premise: the cast the handler performs no longer leaves an object here, so this case '
            . 'is testing a shape that does not arise.');

        $this->assertEqualsWithDelta(
            22.0, RecordedCouponFigure::discountAmount($this->coupon(7), $outerCast), 0.005
        );
        $this->assertEqualsWithDelta(
            198.0, RecordedCouponFigure::finalAmount($this->coupon(7), $outerCast), 0.005
        );
    }

    /**
     * THE PAIRING THE REVIEW NAMED: the caller's `coupon_code` priced one coupon while their
     * `coupon_id` names another. The priced figure is then NOT this coupon's and must not be
     * recorded against it.
     */
    #[Test]
    public function test_a_priced_answer_for_a_different_coupon_is_refused(): void
    {
        $this->assertEqualsWithDelta(
            10.0,
            RecordedCouponFigure::discountAmount($this->coupon(7), $this->answer(8)),
            0.005,
            'a figure priced for coupon 8 was recorded against coupon 7'
        );

        $this->assertEqualsWithDelta(
            0.0, RecordedCouponFigure::finalAmount($this->coupon(7), $this->answer(8)), 0.005
        );
    }

    /**
     * `apply_coupon()` writes `$coupon->id ?? 0`, so a zero is its "no coupon" value — never a
     * match, however the resolved row is numbered.
     */
    #[Test]
    public function test_a_zero_coupon_id_in_the_answer_never_matches(): void
    {
        $this->assertEqualsWithDelta(
            10.0, RecordedCouponFigure::discountAmount($this->coupon(7), $this->answer(0)), 0.005
        );
    }

    #[Test]
    public function test_an_unreadable_figure_falls_back_rather_than_recording_zero(): void
    {
        $answer = $this->answer(7, '7abc');

        $this->assertEqualsWithDelta(
            10.0, RecordedCouponFigure::discountAmount($this->coupon(7), $answer), 0.005,
            'an unreadable priced figure was recorded as 0.00, which is how Order::order_detail() '
            . 'came to print "( -0 USD)"'
        );
    }

    /** `SetNumber()` answers a formatted string with cents, and that IS a figure. */
    #[Test]
    public function test_a_formatted_numeric_string_is_a_figure(): void
    {
        $this->assertEqualsWithDelta(
            22.5, RecordedCouponFigure::discountAmount($this->coupon(7), $this->answer(7, '22.50')), 0.005
        );
    }

    #[Test]
    public function test_a_negative_priced_figure_is_floored(): void
    {
        $this->assertEqualsWithDelta(
            0.0, RecordedCouponFigure::discountAmount($this->coupon(7), $this->answer(7, -5)), 0.005
        );
        $this->assertEqualsWithDelta(
            0.0, RecordedCouponFigure::finalAmount($this->coupon(7), $this->answer(7, 22, -5)), 0.005
        );
    }

    #[Test]
    public function test_no_priced_answer_at_all_falls_back_to_the_resolved_row(): void
    {
        $this->assertEqualsWithDelta(
            10.0, RecordedCouponFigure::discountAmount($this->coupon(7), null), 0.005
        );
        $this->assertEqualsWithDelta(
            0.0, RecordedCouponFigure::finalAmount($this->coupon(7), null), 0.005
        );
    }

    /**
     * NO RESOLVED COUPON MEANS NO FIGURE. Both `whatsapp()` writers are gated on `$Coupon` by
     * `GAP-410`, so this arm should be unreachable there — it is covered because a null answer of
     * 0.0 is the safe one if a later change reaches it.
     */
    #[Test]
    public function test_an_unresolved_coupon_yields_nothing(): void
    {
        $this->assertEqualsWithDelta(0.0, RecordedCouponFigure::discountAmount(null, $this->answer(7)), 0.005);
        $this->assertEqualsWithDelta(0.0, RecordedCouponFigure::finalAmount(null, $this->answer(7)), 0.005);
    }

    #[Test]
    public function test_an_unreadable_configured_number_on_the_row_is_not_a_figure(): void
    {
        $this->assertEqualsWithDelta(
            0.0, RecordedCouponFigure::discountAmount($this->coupon(7, 'free'), null), 0.005
        );
    }
}
