<?php

namespace Tests\Unit\Metrics;

use App\Support\Metrics\LoyaltyPointFigures;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * THE CLASS THAT DECIDES WHICH CAVEAT A MERCHANT READS, AND WHICH NO TEST NAMED.
 * =================================================================================================
 *
 * FOUND BY A DIFFERENT ARTEFACT, which is the argument for having built it. `P05-23`'s generated
 * eight-point record reports every identifier a Phase 05 slice names and no test mentions, and this
 * class was the single entry in that list: `grep -rl LoyaltyPointFigures tests/` returned nothing,
 * while `app/` names it in three files. It is what `LoyaltyPointActivity::for()` returns, and both
 * loyalty panels -- the merchant's and the operator's -- branch on `hasObserved()` and
 * `notes()['balance_observable']` to choose which disclosure sentence to print. It was exercised
 * only INDIRECTLY, through fixtures that drive the metric, so no case asked the carrier its own
 * question.
 *
 * THE CASE THAT BITES IS THE ZERO WITH A DATE, and it is the whole reason an indirect test is not
 * enough. This class's own docblock says *"FALSE AND A ZERO ARE DIFFERENT ANSWERS"*: a store whose
 * log has seen movements but none in this window is a real quiet period and its zeros are facts,
 * while a store the log has never seen has no figure at all. A fixture that logs a movement makes
 * both readings agree -- `movements > 0` and `observedFrom !== null` give the same answer -- so a
 * mutant reading the count instead of the date survives every indirect case. CLAUDE.md records that
 * exact shape: *"when a mutation survives, do not weaken the mutation; ask what input would make
 * the two behaviours disagree."* Here that input is **zero movements with a non-null
 * `observedFrom`**, and `tests/Support/bin/mutate-p0511-loyalty-point-figures.py` stages it.
 *
 * A UNIT TEST AND NOT A FEATURE ONE, deliberately: the carrier takes its sixteen values as
 * constructor arguments, so the questions below need no database and no fixture that could satisfy
 * them for a reason other than the code.
 */
final class LoyaltyPointFiguresTest extends TestCase
{
    private function figures(
        ?CarbonImmutable $observedFrom,
        int $movements = 0,
        array $caveats = [],
        array $notes = [],
    ): LoyaltyPointFigures {
        return new LoyaltyPointFigures(
            'loyalty_point_activity',
            'loyalty_point_transactions.created_at',
            $movements,
            0,
            0.0,
            0.0,
            0,
            0,
            0,
            /* `MKT-006`: reversal movements and the points they took back. §17.4. */
            0,
            0.0,
            $observedFrom,
            MetricScope::stores([7]),
            MetricWindow::allTime(),
            $caveats,
            $notes,
        );
    }

    public function test_premise_the_carrier_keeps_the_values_it_was_handed(): void
    {
        $figures = $this->figures(CarbonImmutable::parse('2026-03-04'), movements: 5);

        $this->assertSame(5, $figures->movements(),
            'Premise: if the carrier did not keep its arguments, every case below would be asking '
            .'about a default rather than about the class.');
        $this->assertSame('2026-03-04', $figures->observedFrom()?->toDateString());
    }

    /**
     * NOTHING OBSERVED IS THE DATE BEING NULL, NOT THE COUNT BEING ZERO. Both panels print a
     * different sentence on this answer, so it decides what a merchant is told.
     */
    public function test_nothing_observed_is_decided_by_the_date_and_not_by_the_count(): void
    {
        $this->assertFalse($this->figures(null)->hasObserved(),
            'a log that has never seen this scope must answer FALSE');

        $this->assertTrue($this->figures(CarbonImmutable::parse('2026-01-01'), movements: 5)->hasObserved(),
            'positive control: a scope with movements in the window must answer TRUE');
    }

    /**
     * THE CASE THE INDIRECT TESTS COULD NOT ASK. Zero movements and a date: a real quiet period,
     * whose zeros are facts and must NOT be replaced by "nothing has been recorded".
     */
    public function test_a_quiet_period_with_a_date_is_observed_and_its_zeroes_are_facts(): void
    {
        $figures = $this->figures(CarbonImmutable::parse('2026-01-01'), movements: 0);

        $this->assertTrue($figures->hasObserved(),
            'a scope the log HAS seen, with no movement in this window, is a quiet period: its '
            .'zeroes are facts and the panel must print them rather than a "nothing recorded" '
            .'sentence. A reading keyed on the COUNT answers the opposite here, and that is the only '
            .'input where the two readings disagree.');
        $this->assertSame(0, $figures->movements());
    }

    /**
     * `balance_observable` IS THE KEY BOTH PANELS BRANCH ON for the two causes of a false
     * `hasObserved()`, and the operator panel's 2026-12-02 two-sentence fix reads it through this
     * accessor. Carried through unchanged, including when it is FALSE -- which is the value that
     * selects the "not installed" sentence, so a carrier that dropped a falsey note would silently
     * send every platform back to the movement sentence.
     */
    public function test_the_notes_reach_a_surface_unchanged_including_a_false_value(): void
    {
        $figures = $this->figures(null, notes: [
            'source' => 'loyalty_point_transactions',
            'points_redeemed_not_derivable' => true,
            'balance_observable' => false,
            'observed_from' => null,
        ]);

        $notes = $figures->notes();

        $this->assertArrayHasKey('balance_observable', $notes,
            'the key both loyalty panels branch on did not survive the carrier');
        $this->assertFalse($notes['balance_observable'],
            'a FALSE balance_observable is what selects the "programme is not installed" sentence; '
            .'losing it would send every caller to the movement sentence instead');
        $this->assertTrue($notes['points_redeemed_not_derivable']);
    }

    public function test_a_caveat_is_reported_only_when_it_is_carried(): void
    {
        $withCaveat = $this->figures(null, caveats: ['loyalty_log_coverage']);

        $this->assertTrue($withCaveat->hasCaveat('loyalty_log_coverage'));
        $this->assertFalse($withCaveat->hasCaveat('some_other_caveat'),
            'negative control: the carrier must not claim a caveat it was not handed -- the screen '
            .'refuses to render a statement for a caveat the figure does not carry, and on a '
            .'rendered page that refusal is an HTTP 500');
        $this->assertSame([], $this->figures(null)->caveats());
    }
}
