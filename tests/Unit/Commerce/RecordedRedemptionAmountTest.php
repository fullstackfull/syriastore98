<?php

namespace Tests\Unit\Commerce;

use App\Support\Commerce\RecordedRedemptionAmount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The arithmetic of the two recorded money columns, driven rather than read.
 *
 * WHY THIS FILE EXISTS. Until 2026-12-13 the only coverage of `RecordedRedemptionAmount` was a
 * SOURCE census (`RecordedCouponTotalCensusTest`, which asks which writers call it) and a Feature
 * provenance test (which drives one checkout). Neither evaluates the function. So the seam that
 * decides what goes into `user_coupons.amount` -- the column every redemption cap counts -- had its
 * call sites pinned and its ANSWERS unpinned, which is how a non-finite payload reached INF through
 * an arm whose sibling had refused one since the day it was written.
 *
 * Both arms of `forHistoryRow()` are driven here, in both directions, including the fall-through
 * that distinguishes it from its sibling: a non-finite SERVER figure must not answer 0.0, because
 * this function has a second figure to try, and the caller's own recorded value is a better answer
 * than a zero nobody computed.
 */
class RecordedRedemptionAmountTest extends TestCase
{
    public static function nonFiniteProvider(): array
    {
        /* The overflowing NUMERIC literal is the whole hazard: the word spellings all cast to 0.0
           and were never the risk. A JSON body needs no string route at all --
           `json_decode('{"x":1e999}', true)` yields float(INF) straight into the payload array. */
        return [
            'string overflow' => ['1e999'],
            'float INF' => [INF],
            'float -INF' => [-INF],
            'float NAN' => [NAN],
        ];
    }

    #[Test]
    #[DataProvider('nonFiniteProvider')]
    public function test_a_non_finite_payload_is_not_recorded_as_an_amount($figure): void
    {
        $answer = RecordedRedemptionAmount::forHistoryRow(null, $figure);

        $this->assertTrue(is_finite($answer),
            'A non-finite figure reached `user_coupons.amount`. That column is what a redemption '
            . 'cap counts, and the `mysql` connection ships `strict => false`, so the write is a '
            . 'warning rather than an error and no instrument reports the stored value.');
        $this->assertSame(0.0, $answer,
            'The payload arm is the last figure there is, so "not established" and "no figure" are '
            . 'the same state and the answer is 0.0 -- the sibling\'s case exactly.');
    }

    #[Test]
    #[DataProvider('nonFiniteProvider')]
    public function test_a_non_finite_server_figure_falls_through_to_the_recorded_one($figure): void
    {
        /* THE DIFFERENCE FROM THE SIBLING, ASSERTED. `RecordedCouponTotal::fromServerFigure()`
           answers 0.0 for a non-finite figure because it has nothing else; this one must NOT, or a
           server-side glitch would overwrite a perfectly good caller figure with a zero. */
        $this->assertSame(12.5, RecordedRedemptionAmount::forHistoryRow($figure, 12.5),
            'A non-finite SERVER figure must fall through to the recorded one, not answer 0.0.');
    }

    #[Test]
    public function test_the_server_figure_wins_when_it_is_established(): void
    {
        $this->assertSame(7.25, RecordedRedemptionAmount::forHistoryRow(7.25, 99.0));
        $this->assertSame(0.0, RecordedRedemptionAmount::forHistoryRow(0.0, 99.0),
            'Zero is an ESTABLISHED server figure -- a 100%-covered line really does deduct '
            . 'nothing -- so it must win over the caller\'s, not read as "absent".');
        $this->assertSame(0.0, RecordedRedemptionAmount::forHistoryRow(-5.0, 99.0),
            'A negative server figure is floored rather than falling through: it IS established, '
            . 'and a redemption that pays the shopper is not one.');
    }

    #[Test]
    public function test_the_recorded_figure_is_used_when_no_server_figure_was_derived(): void
    {
        $this->assertSame(3.0, RecordedRedemptionAmount::forHistoryRow(null, 3.0));
        $this->assertSame(3.0, RecordedRedemptionAmount::forHistoryRow(null, '3.00'),
            'The writers pass this value straight out of a decoded payload, so a numeric STRING is '
            . 'the ordinary case and not an edge one.');
        $this->assertSame(0.0, RecordedRedemptionAmount::forHistoryRow(null, -3.0),
            'A negative is reachable only because a caller posted one.');
    }

    #[Test]
    #[DataProvider('nonFiniteProvider')]
    public function test_the_legacy_discount_column_refuses_the_same_figures($figure): void
    {
        $this->assertSame(0.0, RecordedRedemptionAmount::forLegacyDiscountColumn($figure));
    }

    #[Test]
    public function test_the_legacy_discount_column_passes_an_honest_figure_through_unchanged(): void
    {
        /* THE RULING'S OWN BOUNDARY: nothing here re-sources, derives or zeroes this column. Only a
           caller-impossible value is corrected; every honest input is returned as it arrived. */
        $this->assertSame(10.0, RecordedRedemptionAmount::forLegacyDiscountColumn(10.0));
        $this->assertSame(10.5, RecordedRedemptionAmount::forLegacyDiscountColumn('10.50'));
        $this->assertSame(0.0, RecordedRedemptionAmount::forLegacyDiscountColumn(0));
        $this->assertSame(0.0, RecordedRedemptionAmount::forLegacyDiscountColumn(-1.0));
    }

    #[Test]
    public function test_premise_the_hazard_this_file_guards_is_real_on_this_php(): void
    {
        /* Without this case the four above could pass on a PHP where the cast does not overflow,
           and would then be asserting nothing. Measured on 8.3: both are INF, and `max()` keeps
           its FIRST operand against NAN -- which is why `max(0.0, NAN)` is 0.0 and `max(NAN, 0.0)`
           is NAN, a refactor away from reintroducing it silently. */
        $this->assertFalse(is_finite((float) '1e999'),
            'The overflowing literal no longer overflows on this PHP, so the cases above would '
            . 'pass without exercising the limb they exist for.');
        $this->assertSame(INF, max(0.0, INF), 'A `max()` floor passes INF through.');
        $this->assertTrue(is_nan(max(NAN, 0.0)), 'The operand order of `max()` is load-bearing.');
        $this->assertSame(0.0, (float) 'abc', 'The word spellings were never the hazard.');
    }
}
