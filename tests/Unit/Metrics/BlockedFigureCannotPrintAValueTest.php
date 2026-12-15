<?php

namespace Tests\Unit\Metrics;

use App\Support\Metrics\CaveatedFigure;
use App\Support\Metrics\MetricCaveat;
use App\Support\Metrics\MetricResult;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * P05-04 — A BLOCKING CAVEAT AND A PRINTED NUMBER COULD COEXIST, AND NOTHING ANYWHERE SAID SO.
 * =================================================================================================
 *
 * MEASURED 2026-11-30, by rendering the real components through the real Blade compiler rather than
 * reading them. `CaveatedFigure::of('5', 'last 7 days', [MetricCaveat::COUPON_REDEMPTION_UNRELIABLE])`
 * was accepted, `isAuthoritative()` answered `false`, and `<x-ss.figure>` rendered it as:
 *
 *     <span class="ss-stat__value" aria-describedby="ss-stat-hint-...">5</span>
 *     <span class="ss-stat__period">last 7 days</span>
 *     <p class="ss-stat__hint" id="ss-stat-hint-...">Coupon redemption records are known to be
 *        both incomplete and inflated. This figure is not authoritative.</p>
 *
 * -- byte for byte the markup of a trustworthy tile. The disqualification survived only as one
 * sentence among however many the figure happened to carry, in the same muted `--ss-text-xs` as
 * every qualifying caveat on the screen.
 *
 * AND `isAuthoritative()` HAD NO CONSUMER TO CATCH IT. Measured the same day, with comments
 * stripped: `grep -rn 'isAuthoritative()\|isBlocking('` over `app/` outside `app/Support/Metrics/`
 * returns NOTHING, and over `resources/views/` nothing but seven unrelated uses of the English word
 * "authoritative" in prose. So the one machine flag that separates "this number is qualified" from
 * "this number must not be presented as fact" was computed, carried in the wire form, and read by
 * no screen, no export and no mail.
 *
 * WHY THAT IS THE ROW'S OWN DEFECT AND NOT A STYLE PREFERENCE. `P05-04`'s requirement is quoted
 * from `PHASE-05-METRIC-DEFINITIONS.md` §11 rule 5 and names section 9 specifically: "A metric with
 * a known gap displays the gap. **§9 is blocked**, §5 excludes partials, §8 has a cost caveat, §4
 * has a date caveat." Blocked is a stronger statement than qualified, and `MetricCaveat::BLOCKING`
 * holds §9 alone *by owner instruction* -- "Review P4-F134 and P4-F135 before using
 * coupon-redemption records as authoritative data" -- not by engineering judgement. A mechanism
 * that renders the blocked figure exactly like the qualified one has not implemented that
 * instruction; it has recorded it in a constant.
 *
 * THE ONE LIVE CONSUMER ALREADY DOES THE RIGHT THING, BY HAND, WHICH IS THE PROBLEM.
 * `MerchantAnalyticsFigures::redemptions()` asks `$result->isAuthoritative()` and, when it is
 * false, passes `null` as the value and a measured sentence as the reason -- and its own docblock
 * argues the case: "A merchant who is shown a figure and a sentence saying it cannot be trusted
 * will read the figure." That is correct and it is a PER-VIEW decision, which is precisely what
 * `CaveatedFigure` exists to abolish: its docblock says "A per-view caveat is one somebody forgets
 * on the next view", and the second surface to show a coupon figure would have had to remember this
 * on its own. Nothing would have told it. No test asserted the pairing in either direction.
 *
 * SO THE RULE MOVES INTO THE CARRIER: a blocking caveat and a non-null value cannot coexist. The
 * honest absence already exists and is already audited -- `<x-ss.stat>` renders `value === null` as
 * `Not available` in the smaller, non-figure weight (`.ss-stat--unavailable`), which `P05-04` calls
 * "an honest unavailable state [that] must not look like a zero".
 *
 * WHAT THIS CHANGES AND WHAT IT CANNOT CHANGE. It changes no figure, no inclusion rule, no
 * predicate and no label: a blocked figure had no business showing a number, and an unblocked one
 * is untouched. In particular it does NOT decide anything reserved to `D1`/`D2`, nor add a
 * `payment_status` predicate anywhere. Measured against the suite before the guard was written:
 * no caller in `app/` constructs a blocking carrier with a value, so nothing in the product
 * changes shape today -- what changes is that the next one cannot.
 */
final class BlockedFigureCannotPrintAValueTest extends TestCase
{
    /** @param list<string> $caveats */
    private function redemptionResult(array $caveats = []): MetricResult
    {
        return MetricResult::make(
            'coupon_redemption',
            MetricResult::RECORD_ENTITLEMENT,
            'order_coupon_details.coupon_discount_amount',
            ['USD' => 120.0],
            3,
            MetricScope::store(7),
            MetricWindow::allTime(),
            $caveats,
        );
    }

    /**
     * PREMISE, both directions, so the test cannot pass because the vocabulary moved underneath it:
     * exactly one caveat is blocking today, and the one this file drives is it.
     */
    public function test_premise_the_caveat_under_test_is_the_blocking_one_and_the_control_is_not(): void
    {
        $this->assertTrue(MetricCaveat::isBlocking(MetricCaveat::COUPON_REDEMPTION_UNRELIABLE));
        $this->assertFalse(MetricCaveat::isBlocking(MetricCaveat::COUPON_REDEMPTION_COVERAGE));
        $this->assertFalse(MetricCaveat::isBlocking(MetricCaveat::EXCLUDES_PAYMENT_FEES));
    }

    /**
     * THE CONTROL. A qualifying caveat is the ordinary case and must keep printing its number --
     * otherwise the guard below would be indistinguishable from a carrier that refuses everything.
     */
    public function test_a_qualifying_caveat_still_prints_its_figure(): void
    {
        $figure = CaveatedFigure::of('120.00 USD', 'last 7 days', [MetricCaveat::EXCLUDES_PAYMENT_FEES]);

        $this->assertSame('120.00 USD', $figure->value());
        $this->assertTrue($figure->isAuthoritative());
        $this->assertStringContainsString(
            MetricCaveat::message(MetricCaveat::EXCLUDES_PAYMENT_FEES),
            $figure->hint()
        );
    }

    /** THE DEFECT, through `of()`. */
    public function test_a_blocking_caveat_cannot_be_carried_beside_a_printed_value(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(MetricCaveat::COUPON_REDEMPTION_UNRELIABLE);

        CaveatedFigure::of('5', 'last 7 days', [MetricCaveat::COUPON_REDEMPTION_UNRELIABLE]);
    }

    /** THE DEFECT, through the primary door, where the caveat comes off the metric itself. */
    public function test_the_metric_door_refuses_it_too(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(MetricCaveat::COUPON_REDEMPTION_UNRELIABLE);

        CaveatedFigure::from(
            $this->redemptionResult([MetricCaveat::COUPON_REDEMPTION_UNRELIABLE]),
            '5',
            'last 7 days'
        );
    }

    /**
     * AND THE RE-WORDING PATH CANNOT LAUNDER IT. `statedAs` exists so a surface can answer a caveat
     * in truer words than the vocabulary's, and `MerchantAnalyticsFigures::redemptions()` uses it
     * for exactly this caveat. A surface that answered the blocking caveat with a reassuring
     * sentence AND printed the number would be the worst reachable state of this mechanism: the
     * machine key would still say "not authoritative" while every word on the screen said
     * otherwise.
     */
    public function test_restating_the_blocking_caveat_does_not_buy_the_right_to_print_the_number(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CaveatedFigure::of('5', 'last 7 days', [MetricCaveat::COUPON_REDEMPTION_UNRELIABLE], [], [
            MetricCaveat::COUPON_REDEMPTION_UNRELIABLE => 'Coupon redemptions in the period shown.',
        ]);
    }

    /**
     * THE OTHER DIRECTION, and it is the shape the live surface actually builds -- so this case
     * proves the guard refuses the number rather than refusing the caveat. The reason still
     * reaches the merchant, and the keys still survive for an export or a gate to read.
     */
    public function test_a_blocked_figure_with_no_value_is_still_buildable_and_still_says_why(): void
    {
        $reason = 'Coupon redemptions are recorded in full only from 1 March 2026, which is after '
            . 'this period began, so this figure cannot be shown.';

        $figure = CaveatedFigure::from(
            $this->redemptionResult([MetricCaveat::COUPON_REDEMPTION_UNRELIABLE]),
            null,
            'last 7 days',
            [$reason],
            [MetricCaveat::COUPON_REDEMPTION_UNRELIABLE => $reason],
        );

        $this->assertNull($figure->value());
        $this->assertFalse($figure->isAuthoritative());
        $this->assertSame([MetricCaveat::COUPON_REDEMPTION_UNRELIABLE], $figure->caveats());
        $this->assertStringContainsString($reason, $figure->hint());
        $this->assertFalse($figure->toArray()['authoritative']);
    }

    /**
     * A SET'S DISCLOSURE IS NOT AFFECTED. `forFigures()` has no value by construction, so a
     * blocking caveat on a set is a disclosure and not a withheld number, and the guard must not
     * turn it into an exception on a merchant money screen.
     */
    public function test_a_disclosure_for_several_figures_may_carry_a_blocking_caveat(): void
    {
        $set = CaveatedFigure::forFigures('right now', [MetricCaveat::COUPON_REDEMPTION_UNRELIABLE]);

        $this->assertFalse($set->isSingleFigure());
        $this->assertNull($set->value());
        $this->assertFalse($set->isAuthoritative());
    }

    /**
     * THE MESSAGE HAS TO SAY WHAT TO DO, because the only reader of an exception thrown out of a
     * figures class is the person wiring the next surface. Naming the caveat and the null state is
     * the difference between a guard that teaches the rule and one that merely enforces it.
     */
    public function test_the_refusal_names_the_caveat_and_the_honest_alternative(): void
    {
        try {
            CaveatedFigure::of('5', 'last 7 days', [MetricCaveat::COUPON_REDEMPTION_UNRELIABLE]);
            $this->fail('the carrier accepted a blocked figure with a value');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString(MetricCaveat::COUPON_REDEMPTION_UNRELIABLE, $e->getMessage());
            $this->assertStringContainsString('null', $e->getMessage());
        }
    }
}
