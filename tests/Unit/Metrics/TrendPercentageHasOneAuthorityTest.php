<?php

namespace Tests\Unit\Metrics;

use App\Support\Analytics\MetricMovement;
use App\Support\Analytics\MetricMovementReading;
use App\Support\Metrics\MerchantAnalyticsFigures;
use ReflectionMethod;
use Tests\TestCase;

/**
 * `GAP-963` -- PERCENTAGE CHANGE IS COMPUTED IN TWO PLACES, AND NOTHING CHECKED THEM AGAINST EACH
 * OTHER.
 * =================================================================================================
 *
 * `MerchantAnalyticsFigures::comparison()` has computed "this window against the one before it"
 * since `ANA-002`, and the merchant tiles print it. `App\Support\Analytics\MetricMovement::trend()`
 * computes the same arithmetic for `D2`, in the honest-state vocabulary an alert needs. The row was
 * raised by READING `/analytics`, not by a failure, and `MetricMovement`'s own docblock records the
 * duplication -- which is this project's rule arriving one step short: *a duplicated figure is only
 * safe if something checks it*, and nothing did.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ROW SAID "NEITHER IS WRONG TODAY ... BOTH DIVIDE BY THE BASELINE'S MAGNITUDE". THE SECOND HALF
 * WAS MEASURABLY FALSE, AND IT IS WHY A CROSS-CHECK IS NOT THE SAME THING AS TWO READINGS.
 * -------------------------------------------------------------------------------------------------
 *
 * Measured 2026-12-16 on `290dcca55`, by calling both:
 *
 *   * `trend()` divides by `abs($previous)`;
 *   * `comparison()` divided by `$baseline` -- SIGNED -- while taking `abs($difference)` for the
 *     numerator, because it carries direction in a separate `direction` key.
 *
 * With a negative baseline the two therefore disagreed in SIGN, and `comparison()`'s own output
 * contradicted itself: `comparison(50, -100)` answered `direction => 'up'` with
 * `percent => '-150.0%'`, so a merchant tile would have rendered *"up −150.0%"*, and
 * `comparison(150, -50)` answered *"up −400.0%"*. `trend()` answered `+150.0` and `+400.0`.
 *
 * **IT WAS NOT A LIVE DEFECT, AND THE REACHABILITY ARGUMENT IS WHY THE FIX NEEDED NO OWNER
 * DECISION.** `comparison()` is `private static` and has exactly two callers,
 * `comparison($orders, $baselineOrders, …)` and `comparison($visits, $baselineVisits, …)`; all four
 * arguments are SQL counts and cannot be negative. So the correction -- dividing by `abs($baseline)`
 * -- is an identity on every input the product can produce, and
 * `test_the_correction_moves_no_figure_the_product_can_actually_render` below proves that over the
 * whole non-negative grid rather than asserting it. `CLAUDE.md` §2 reserves a material change to a
 * rendered figure to the owner; a change that provably renders the same string on every reachable
 * input is not one. **What remains owner-reserved is the unification the row asks for** -- having
 * `comparison()` delegate to `trend()` so one method owns the arithmetic -- because that changes the
 * path a rendered figure travels. This test is what makes postponing it safe: the two may stay
 * separate, but they can no longer drift apart silently.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THE COMPARISON IS MADE, AND WHAT IS DELIBERATELY NOT COMPARED
 * -------------------------------------------------------------------------------------------------
 *
 * The two return different KINDS of thing on purpose -- `comparison()` returns display strings with
 * an LTR isolate and a translated note, `trend()` returns a state and a float -- so this reads each
 * one's own answer and compares the NUMBERS:
 *
 *   * the magnitude, `comparison()`'s `percent` parsed back out of its formatted string (thousands
 *     separators and bidi marks stripped) against `abs(trend value)`;
 *   * the direction, `comparison()`'s `direction` key against the SIGN of the trend value -- which
 *     is the half a magnitude-only comparison would miss, and the half that broke.
 *
 * PRECISION IS A DECLARED DIFFERENCE, NOT A DISAGREEMENT: `comparison()` prints one decimal place
 * and `trend()` rounds to two, so comparing them exactly would fail on double rounding alone
 * (`0.449` rounds to `0.45` and then to `0.5`, where one step gives `0.4`). The grid assertion
 * therefore allows half of the last printed digit, which cannot absorb a sign flip, a different
 * divisor or a missing `abs()` -- the three ways these can actually drift -- and a second assertion
 * pins a set of pairs whose true percentage is exact at one decimal place to the STRING.
 *
 * THE ONE BEHAVIOURAL ASYMMETRY IS DECLARED AND RATCHETED IN BOTH DIRECTIONS: a window where both
 * figures are zero. `comparison()` answers `0.0%`, because nothing changed and a merchant reading a
 * quiet month should be told so; `trend()` answers `NO_BASELINE`, because a caller that must tell
 * *"no earlier period"* from *"no change"* cannot be handed a zero. Both are right for their
 * surface, and `test_the_only_declared_asymmetry_is_the_window_where_both_figures_are_zero` fails if
 * a SECOND such pair appears -- which is the drift this row is really about.
 */
class TrendPercentageHasOneAuthorityTest extends TestCase
{
    /**
     * Currents and baselines spanning both signs and zero. Negative baselines are UNREACHABLE
     * through the two shipped callers and are driven anyway: the row is about drift, and the next
     * caller is the one nobody has written yet.
     *
     * @var list<int>
     */
    private const CURRENTS = [-30, -7, -1, 0, 1, 7, 50, 150, 1000];

    /** @var list<int> */
    private const BASELINES = [-100, -50, -7, -1, 0, 1, 3, 8, 100, 1000];

    public function test_the_two_percentage_computations_agree_on_every_pair(): void
    {
        $disagreements = [];
        $compared = 0;

        foreach (self::CURRENTS as $current) {
            foreach (self::BASELINES as $baseline) {
                $comparison = $this->comparison($current, $baseline);
                $trend = MetricMovement::trend((float) $current, (float) $baseline);

                if ($comparison['percent'] === null || $trend->state !== MetricMovementReading::COMPUTED) {
                    continue;   // refusals are the next test's subject
                }

                $compared++;

                $printed = $this->percentOf($comparison);
                $expected = abs((float) $trend->value);

                if (abs($printed - $expected) > 0.051) {
                    $disagreements[] = sprintf(
                        'current=%d baseline=%d: comparison printed %s%%, trend computed %s',
                        $current,
                        $baseline,
                        (string) $printed,
                        (string) $trend->value
                    );

                    continue;
                }

                $sign = match (true) {
                    $trend->value > 0.0 => 'up',
                    $trend->value < 0.0 => 'down',
                    default => 'same',
                };

                if ($comparison['direction'] !== $sign) {
                    $disagreements[] = sprintf(
                        'current=%d baseline=%d: comparison says "%s", trend\'s sign says "%s"',
                        $current,
                        $baseline,
                        (string) $comparison['direction'],
                        $sign
                    );
                }
            }
        }

        /*
         * THE REACHABILITY PREMISE. A grid that compared nothing -- because one side started
         * refusing every input -- would pass this test in silence, which is the failure mode
         * `CLAUDE.md` names: a census that finds nothing is indistinguishable from one that cannot
         * run.
         */
        $this->assertGreaterThan(
            60,
            $compared,
            'premise: the grid compared almost no pairs, so the assertion below is vacuous. One of '
            . 'the two computations has started refusing inputs it used to answer; find out which '
            . 'before touching this number. compared: ' . $compared
        );

        $this->assertSame(
            [],
            $disagreements,
            "The two places this codebase computes percentage change have drifted apart (`GAP-963`).\n\n"
            . "`MerchantAnalyticsFigures::comparison()` renders the merchant tiles; "
            . "`App\\Support\\Analytics\\MetricMovement::trend()` answers an alert or a scheduled "
            . "report. They were separated deliberately -- one returns display strings, the other a "
            . "state an absent figure can be expressed in -- and the price of keeping them separate "
            . "is that this test exists. A difference here means one of them now computes a "
            . "DIFFERENT NUMBER from the other, which is how a figure in an alert comes to disagree "
            . "with the screen the merchant checks on receiving it.\n\nDo NOT fix this by relaxing "
            . "the comparison. Fix the arithmetic, or -- if the owner has authorised the "
            . "unification `GAP-963` asks for -- make `comparison()` delegate to `trend()`, which "
            . "ends the question.\n\nmeasured: "
        );
    }

    /**
     * THE SECOND AXIS: WHICH INPUTS EACH ONE REFUSES. A disagreement here is not an arithmetic drift
     * but a drift in what counts as an answerable question, and it is the likelier of the two.
     */
    public function test_the_only_declared_asymmetry_is_the_window_where_both_figures_are_zero(): void
    {
        $asymmetric = [];

        foreach (self::CURRENTS as $current) {
            foreach (self::BASELINES as $baseline) {
                $comparison = $this->comparison($current, $baseline);
                $trend = MetricMovement::trend((float) $current, (float) $baseline);

                $comparisonAnswered = $comparison['percent'] !== null;
                $trendAnswered = $trend->state === MetricMovementReading::COMPUTED;

                if ($comparisonAnswered !== $trendAnswered) {
                    $asymmetric[] = sprintf(
                        'current=%d baseline=%d: comparison %s, trend %s',
                        $current,
                        $baseline,
                        $comparisonAnswered ? 'answers' : 'refuses',
                        $trendAnswered ? 'answers' : 'refuses'
                    );
                }
            }
        }

        sort($asymmetric);

        $this->assertSame(
            [
                /*
                 * DECLARED, WITH THE REASON, because the two surfaces need opposite things from an
                 * empty window: a merchant tile that printed nothing for a quiet month would read
                 * as a broken screen, and an alert handed `0.0%` cannot tell "nothing changed" from
                 * "there is nothing to compare with". `MetricMovement`'s docblock makes that
                 * distinction the whole reason the class exists.
                 */
                'current=0 baseline=0: comparison answers, trend refuses',
            ],
            $asymmetric,
            'One of the two computations now answers an input the other refuses, and it is not the '
            . 'declared zero-window case. That is `GAP-963` drifting in the way a magnitude '
            . 'comparison cannot see: both numbers can be right and the two surfaces still disagree '
            . 'about whether the question has an answer at all. Read both branches, and if a new '
            . 'asymmetry is deliberate, declare it HERE with the reason rather than widening this '
            . 'list. measured: ' . json_encode($asymmetric)
        );
    }

    /**
     * EXACT, on pairs whose true percentage needs no rounding, so the tolerance above cannot be the
     * only thing holding the agreement up.
     */
    public function test_the_rendered_percentage_is_exact_where_no_rounding_is_involved(): void
    {
        $cases = [
            // current, baseline, the percentage both must produce
            [50, 100, '50.0', 'down'],
            [150, 100, '50.0', 'up'],
            [0, 10, '100.0', 'down'],
            [3, 2, '50.0', 'up'],
            [1, 8, '87.5', 'down'],
            [20, 8, '150.0', 'up'],
            [100, 100, '0.0', 'same'],
        ];

        foreach ($cases as [$current, $baseline, $percent, $direction]) {
            $comparison = $this->comparison($current, $baseline);
            $trend = MetricMovement::trend((float) $current, (float) $baseline);

            $this->assertSame(
                $percent,
                number_format($this->percentOf($comparison), 1),
                "comparison({$current}, {$baseline}) no longer prints {$percent}%"
            );

            $this->assertSame(
                $percent,
                number_format(abs((float) $trend->value), 1),
                "trend({$current}, {$baseline}) no longer computes {$percent}%"
            );

            $this->assertSame(
                $direction,
                $comparison['direction'],
                "comparison({$current}, {$baseline}) no longer reports the direction as {$direction}"
            );
        }
    }

    /**
     * `GAP-963`'s FIX IS AN IDENTITY ON EVERY INPUT THE PRODUCT CAN RENDER, and this is the proof
     * rather than the claim.
     *
     * The correction was `abs($difference) / $baseline` -> `abs($difference) / abs($baseline)`.
     * `comparison()`'s two callers pass SQL counts, so `$baseline >= 0` on every reachable call, and
     * there `abs($baseline) === $baseline`. This recomputes the pre-correction formula beside the
     * shipped one across the whole non-negative grid and requires the printed strings to be
     * identical -- which is what keeps the change out of the owner-reserved class of "a material
     * change to a rendered figure".
     *
     * IT ALSO FAILS IF SOMEBODY LATER MAKES `comparison()` NEGATIVE-SAFE SOME OTHER WAY and moves a
     * reachable figure while doing it, which is the regression this is really guarding.
     */
    public function test_the_correction_moves_no_figure_the_product_can_actually_render(): void
    {
        $moved = [];
        $checked = 0;

        foreach (self::CURRENTS as $current) {
            foreach (self::BASELINES as $baseline) {
                if ($baseline < 0) {
                    continue;   // unreachable through either caller; see the docblock
                }

                $comparison = $this->comparison($current, $baseline);

                if ($comparison['percent'] === null) {
                    continue;
                }

                $checked++;

                /* The formula exactly as it stood before the correction, signed divisor and all. */
                $beforeTheFix = $baseline === 0
                    ? number_format(0, 1)
                    : number_format(abs($current - $baseline) / $baseline * 100, 1);

                $now = number_format($this->percentOf($comparison), 1);

                if ($now !== $beforeTheFix) {
                    $moved[] = sprintf(
                        'current=%d baseline=%d: was %s%%, now %s%%',
                        $current,
                        $baseline,
                        $beforeTheFix,
                        $now
                    );
                }
            }
        }

        $this->assertGreaterThan(
            40,
            $checked,
            'premise: almost no reachable pair was checked, so this proves nothing. checked: ' . $checked
        );

        $this->assertSame(
            [],
            $moved,
            'A figure a merchant can actually see has MOVED. `GAP-963`\'s correction was justified '
            . 'to the owner as an identity on the reachable domain -- every caller of '
            . '`comparison()` passes SQL counts, so the baseline is never negative and '
            . '`abs($baseline)` is `$baseline` there. If this fails, that justification no longer '
            . 'holds and the change needs the owner decision `CLAUDE.md` §2 reserves for a material '
            . 'change to a rendered figure.'
        );
    }

    /**
     * `comparison()` is `private static`, which is correct -- it is an implementation detail of one
     * screen -- so the cross-check reaches it by reflection rather than by widening its visibility
     * for a test's convenience.
     *
     * @return array<string, mixed>
     */
    private function comparison(int $current, int $baseline): array
    {
        $method = new ReflectionMethod(MerchantAnalyticsFigures::class, 'comparison');
        $method->setAccessible(true);

        return (array) $method->invoke(null, $current, $baseline, 'the preceding period');
    }

    /**
     * The number back out of a formatted percentage.
     *
     * THREE THINGS HAVE TO COME OFF AND EACH WOULD BREAK THIS SILENTLY: the `%`, the LTR isolate
     * `comparison()` wraps every figure in so an Arabic screen renders it left to right, and the
     * THOUSANDS SEPARATOR -- `number_format` writes `1,900.0` past a thousand per cent, and
     * `(float) '1,900.0'` is `1.0`, which would have read as a 1,899-point disagreement.
     */
    private function percentOf(array $comparison): float
    {
        return (float) preg_replace('/[^0-9.\-]/', '', (string) $comparison['percent']);
    }
}
