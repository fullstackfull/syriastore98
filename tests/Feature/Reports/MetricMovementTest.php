<?php

namespace Tests\Feature\Reports;

use App\Models\Setting;
use App\Support\Analytics\MetricMovement;
use App\Support\Analytics\MetricMovementReading;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `D2` / `GAP-225` / `ANA-009` — TREND, ANOMALY AND FORECAST: INFRASTRUCTURE AND TRUTHFUL INDICATORS.
 * =================================================================================================
 *
 * The owner's ruling, verbatim:
 *
 *   > "Preserve the original alerting, trend, anomaly and forecasting scope. **Build configurable
 *   > infrastructure and truthful indicators.** Do not invent unsupported forecasts, business
 *   > thresholds or default recipients. Keep outbound delivery disabled until approved
 *   > configuration exists."
 *
 * THE LOAD-BEARING INVARIANT, AND EVERY CASE HERE IS ABOUT IT: **only a `COMPUTED` reading may carry
 * a value.** The way a figure like this misleads is not a wrong number, it is a PLAUSIBLE number
 * standing in for an absent one — a forecast with no model answering `0.0`, an anomaly check with no
 * baseline answering "normal", a trend with no prior period answering "flat". Each reads on a screen
 * exactly like a real measurement, and each would be the invented figure `D2` forbids. So the
 * invariant is enforced in a constructor, and the cases below drive it from both sides.
 *
 * AND THE THREE ARE AT DIFFERENT HONESTY LEVELS, which the cases keep apart rather than smoothing
 * over:
 *
 *   - a **trend** needs no policy, so it is really computed and a real number is asserted;
 *   - whether a trend MATTERS is a policy, so it is a separate reading and unanswered;
 *   - an **anomaly** needs a notion of normal — two decisions, both unset, and the reading must
 *     never answer "normal";
 *   - a **forecast** needs a model, there is none, and a configured NAME must not conjure one.
 *
 * `MetricThreshold` delivered `ANA-009`'s floor half and its docblock says *"IT IS A FLOOR, NOT A
 * TREND"*; this is the rest, and `test_the_floor_half_is_not_re_implemented_here` keeps the two from
 * growing into two engines.
 */
final class MetricMovementTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const STORE = 7714;

    private function set(string $name, string $value, int $storeId = self::STORE): void
    {
        Setting::withoutGlobalScopes()->forceCreate([
            'name' => $name,
            'value' => $value,
            'store_id' => $storeId,
            'created_by' => 1,
        ]);
    }

    /*
     * =============================================================================================
     * THE INVARIANT
     * =============================================================================================
     */

    /** A VALUE ON A NON-COMPUTED READING IS REFUSED, in all three non-computed states. */
    public function test_a_non_computed_reading_cannot_carry_a_value(): void
    {
        foreach (['notConfigured', 'noBaseline', 'notSupported'] as $factory) {
            $reading = MetricMovementReading::$factory('because');

            $this->assertNull(
                $reading->value,
                "a [{$factory}] reading carries a value, which is a plausible number standing in "
                . 'for an absent measurement'
            );

            $this->assertFalse($reading->isKnown());
        }

        $computed = MetricMovementReading::computed(1.5, 'because');

        $this->assertSame(1.5, $computed->value);
        $this->assertTrue(
            $computed->isKnown(),
            'premise: a computed reading does not read as known, so the three assertions above '
            . 'cannot be distinguished from "nothing is ever known"'
        );
    }

    /**
     * A MISMATCHED (state, value) PAIR IS REFUSED ON THE PATH A CALLER CAN REALLY TAKE.
     *
     * ADDED BECAUSE TWO MUTATIONS SURVIVED, and the diagnosis matters more than the fix: deleting
     * EITHER half of the invariant left every case in this file green, because the four factories
     * each pass a constant — `computed()` a value and the other three `null` — so no caller could
     * violate the pairing and the guard was unreachable. A check that cannot fail is the trap the
     * project skill names in those words.
     *
     * `of()` is therefore the one named constructor and is public, which is both what makes the
     * guard testable and what makes it a real control: a reading reconstructed from stored data
     * arrives as a `(state, value)` pair from outside, and that is exactly where the two can
     * disagree with nothing else to notice.
     */
    public function test_a_mismatched_state_and_value_is_refused(): void
    {
        foreach ([
            MetricMovementReading::NOT_CONFIGURED,
            MetricMovementReading::NO_BASELINE,
            MetricMovementReading::NOT_SUPPORTED,
        ] as $state) {
            try {
                MetricMovementReading::of($state, 0.0, 'because');
                $this->fail("a [{$state}] reading was built carrying the value 0.0");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Only a computed reading may carry one', $e->getMessage());
            }
        }

        try {
            MetricMovementReading::of(MetricMovementReading::COMPUTED, null, 'because');
            $this->fail('a computed reading was built with no value, so it claims a measurement it lacks');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('claims a measurement', $e->getMessage());
        }

        // The premise: the same constructor DOES accept the two legitimate pairings, so the four
        // refusals above are not "of() always throws".
        $this->assertTrue(MetricMovementReading::of(MetricMovementReading::COMPUTED, 1.0, 'x')->isKnown());
        $this->assertFalse(MetricMovementReading::of(MetricMovementReading::NO_BASELINE, null, 'x')->isKnown());
    }

    /** An undeclared state is refused by the same constructor. */
    public function test_an_undeclared_state_is_refused(): void
    {
        foreach (['', 'normal', 'ok', 'unknown', 'COMPUTED'] as $invented) {
            try {
                MetricMovementReading::of($invented, null, 'because');
                $this->fail("the state [{$invented}] was accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('unknown movement state', $e->getMessage());
            }
        }
    }

    /** AND A READING WITH NO EXPLANATION IS REFUSED — "truthful indicator" is the explanation. */
    public function test_a_reading_must_say_what_it_knows(): void
    {
        foreach (['', '   ', "\n"] as $blank) {
            try {
                MetricMovementReading::notConfigured($blank);
                $this->fail('a reading with a blank explanation was accepted: ' . var_export($blank, true));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('states what it knows', $e->getMessage());
            }
        }
    }

    /** An undeclared state is refused rather than carried into a surface. */
    public function test_every_state_is_declared(): void
    {
        $this->assertSame(
            ['computed', 'not_configured', 'no_baseline', 'not_supported'],
            MetricMovementReading::STATES
        );
    }

    /*
     * =============================================================================================
     * 1. TREND — needs no policy, so it is really computed
     * =============================================================================================
     */

    public function test_a_trend_against_a_real_earlier_period_is_computed(): void
    {
        $reading = MetricMovement::trend(80.0, 100.0);

        $this->assertTrue($reading->isKnown(), 'a trend with both periods present was not computed');
        $this->assertSame(-20.0, $reading->value);

        $rise = MetricMovement::trend(125.0, 100.0);

        $this->assertSame(
            25.0,
            $rise->value,
            'premise: a rise and a fall do not give different answers, so the sign is untested'
        );
    }

    /**
     * NO EARLIER PERIOD IS `NO_BASELINE`, NOT ZERO CHANGE.
     *
     * Zero change is a measurement and reads as "steady", which is the reassuring stand-in this
     * whole class exists to refuse.
     */
    public function test_a_trend_with_no_earlier_period_is_not_zero(): void
    {
        $reading = MetricMovement::trend(80.0, null);

        $this->assertSame(MetricMovementReading::NO_BASELINE, $reading->state);
        $this->assertNull($reading->value, 'a trend with nothing to compare against produced a figure');
        $this->assertStringContainsString('no earlier period', $reading->explanation);
    }

    /**
     * AND A ZERO EARLIER PERIOD IS `NO_BASELINE` TOO, which is the case a division gets wrong.
     *
     * Percentage change from nothing is undefined, and both plausible stand-ins are inventions: `0`
     * reads as steady and a very large number reads as a spike. A division by zero would also be a
     * PHP error on a merchant's screen.
     */
    public function test_a_trend_from_a_zero_earlier_period_is_not_an_infinite_rise(): void
    {
        $reading = MetricMovement::trend(80.0, 0.0);

        $this->assertSame(MetricMovementReading::NO_BASELINE, $reading->state);
        $this->assertNull($reading->value);
        $this->assertStringContainsString('was zero', $reading->explanation);
    }

    /** A negative baseline uses its MAGNITUDE, so a recovery does not read as a fall. */
    public function test_a_negative_earlier_period_uses_its_magnitude(): void
    {
        $reading = MetricMovement::trend(-50.0, -100.0);

        $this->assertSame(
            50.0,
            $reading->value,
            'moving from -100 to -50 is an improvement of 50 per cent of the magnitude. Dividing by '
            . 'the signed value answers -50, so a recovery would print as a fall.'
        );
    }

    /*
     * =============================================================================================
     * 2. SIGNIFICANCE — a policy, and unanswered
     * =============================================================================================
     */

    public function test_no_size_of_change_is_significant_by_default(): void
    {
        $reading = MetricMovement::significance(self::STORE);

        $this->assertSame(MetricMovementReading::NOT_CONFIGURED, $reading->state);
        $this->assertNull($reading->value);
        $this->assertStringContainsString('nothing is called a drop', $reading->explanation);
    }

    public function test_a_configured_significance_is_read_back(): void
    {
        $this->set(MetricMovement::SIGNIFICANCE_PERCENT_SETTING, '15');

        $reading = MetricMovement::significance(self::STORE);

        $this->assertTrue($reading->isKnown());
        $this->assertSame(15.0, $reading->value);
    }

    /** ANOTHER STORE'S SETTING IS NOT THIS STORE'S. `Setting` filters, so this is asserted explicitly. */
    public function test_another_stores_significance_does_not_apply(): void
    {
        $this->set(MetricMovement::SIGNIFICANCE_PERCENT_SETTING, '15', self::STORE + 1);

        $this->assertSame(
            MetricMovementReading::NOT_CONFIGURED,
            MetricMovement::significance(self::STORE)->state,
            "another store's significance threshold was applied to this store"
        );
    }

    /*
     * =============================================================================================
     * 3. ANOMALY — two decisions, both unset, and it never says "normal"
     * =============================================================================================
     */

    public function test_nothing_is_called_unusual_by_default(): void
    {
        $reading = MetricMovement::anomaly(self::STORE);

        $this->assertSame(MetricMovementReading::NOT_CONFIGURED, $reading->state);
        $this->assertNull($reading->value);

        $this->assertStringContainsString(
            'not a statement that the figure is normal',
            $reading->explanation,
            'the unconfigured anomaly reading does not say that it is NOT saying the figure is '
            . 'normal. That sentence is the whole of the truthful indicator: "no baseline is '
            . 'configured" and "nothing is wrong" render identically and mean opposite things.'
        );
    }

    /**
     * ONE SETTING OF THE TWO IS STILL NOT CONFIGURED, in both orders.
     *
     * A baseline length with no deviation rule cannot say what is far from it, and a deviation rule
     * with no baseline has nothing to be far from. Accepting either alone would produce a reading
     * that looked configured and judged nothing — the shape this class exists to refuse.
     */
    public function test_one_of_the_two_anomaly_settings_is_not_enough(): void
    {
        $this->set(MetricMovement::BASELINE_WINDOWS_SETTING, '4');

        $this->assertSame(
            MetricMovementReading::NOT_CONFIGURED,
            MetricMovement::anomaly(self::STORE)->state,
            'a baseline length alone was treated as a definition of unusual'
        );

        Setting::withoutGlobalScopes()->where('store_id', self::STORE)->delete();
        $this->set(MetricMovement::DEVIATION_PERCENT_SETTING, '30');

        $this->assertSame(
            MetricMovementReading::NOT_CONFIGURED,
            MetricMovement::anomaly(self::STORE)->state,
            'a deviation rule alone was treated as a definition of unusual'
        );
    }

    /** AND BOTH TOGETHER ARE, so the refusals above are not "always refuses". */
    public function test_both_anomaly_settings_together_are_configured(): void
    {
        $this->set(MetricMovement::BASELINE_WINDOWS_SETTING, '4');
        $this->set(MetricMovement::DEVIATION_PERCENT_SETTING, '30');

        $reading = MetricMovement::anomaly(self::STORE);

        $this->assertTrue($reading->isKnown());
        $this->assertSame(30.0, $reading->value);
    }

    /**
     * A ZERO OR NEGATIVE SETTING IS REFUSED, in all three.
     *
     * Each zero produces a surface that cries wolf: zero baseline windows is no baseline, a zero
     * deviation makes every figure unusual, a zero significance makes every change a drop. The
     * `OPS-003` policy prices that failure as *"trains an operator to ignore the log"*, and a zero
     * is far likelier to be an unset field an `empty()` turned into a number than a decision.
     */
    public function test_a_zero_or_nonsense_setting_is_refused(): void
    {
        foreach (['0', '-1', '', 'thirty', 'null'] as $nonsense) {
            Setting::withoutGlobalScopes()->where('store_id', self::STORE)->delete();

            $this->set(MetricMovement::BASELINE_WINDOWS_SETTING, $nonsense);
            $this->set(MetricMovement::DEVIATION_PERCENT_SETTING, $nonsense);
            $this->set(MetricMovement::SIGNIFICANCE_PERCENT_SETTING, $nonsense);

            $this->assertSame(
                MetricMovementReading::NOT_CONFIGURED,
                MetricMovement::anomaly(self::STORE)->state,
                'a nonsense anomaly setting was accepted: ' . var_export($nonsense, true)
            );

            $this->assertSame(
                MetricMovementReading::NOT_CONFIGURED,
                MetricMovement::significance(self::STORE)->state,
                'a nonsense significance setting was accepted: ' . var_export($nonsense, true)
            );
        }
    }

    /*
     * =============================================================================================
     * 4. FORECAST — no model, and a configured name does not conjure one
     * =============================================================================================
     */

    public function test_no_forecast_model_is_implemented(): void
    {
        $this->assertSame(
            [],
            MetricMovement::MODELS,
            '`D2`: "Do not invent unsupported forecasts." A model chosen by engineering is a '
            . 'prediction the business never agreed to make.'
        );

        $reading = MetricMovement::forecast();

        $this->assertSame(MetricMovementReading::NOT_SUPPORTED, $reading->state);
        $this->assertNull($reading->value);
        $this->assertStringContainsString('implements none', $reading->explanation);
    }

    /**
     * `NOT_SUPPORTED` AND NOT `NOT_CONFIGURED`, and the distinction is the honest one.
     *
     * A merchant who reads "not configured" will go looking for the setting, and there is no setting
     * that would help. Sending somebody to look for a switch that does not exist is its own untruth.
     */
    public function test_the_forecast_is_unsupported_rather_than_unconfigured(): void
    {
        $this->assertNotSame(
            MetricMovementReading::NOT_CONFIGURED,
            MetricMovement::forecast()->state,
            'the forecast reads as merely unconfigured, which sends a reader looking for a setting '
            . 'that does not exist'
        );
    }

    /** A CONFIGURED MODEL NAME DOES NOT CONJURE ONE, and the reading names it so an operator learns why. */
    public function test_a_configured_model_name_produces_no_forecast(): void
    {
        config(['analytics_movement.forecast_model' => 'linear_regression']);

        $reading = MetricMovement::forecast();

        $this->assertSame(MetricMovementReading::NOT_SUPPORTED, $reading->state);
        $this->assertNull($reading->value, 'naming a model in configuration produced a forecast figure');
        $this->assertStringContainsString('linear_regression', $reading->explanation);
    }

    /** The shipped configuration names none. */
    public function test_no_forecast_model_is_configured(): void
    {
        $this->assertNull(config('analytics_movement.forecast_model'));
    }

    /*
     * =============================================================================================
     * THE SET, AND THE ABSENCES
     * =============================================================================================
     */

    /** Every reading for a store is present and none is computed, so a surface prints a full picture. */
    public function test_the_reading_set_is_complete_and_unanswered(): void
    {
        $readings = MetricMovement::readingsFor(self::STORE);

        $this->assertSame(['significance', 'anomaly', 'forecast'], array_keys($readings));

        foreach ($readings as $name => $reading) {
            $this->assertFalse(
                $reading->isKnown(),
                "the [{$name}] reading is computed in the shipped state, so something was invented"
            );

            $this->assertNotSame('', trim($reading->explanation));
        }
    }

    /** The form sees what the merchant typed, including a value this class refuses. */
    public function test_the_form_shows_the_raw_value_including_a_refused_one(): void
    {
        $this->set(MetricMovement::DEVIATION_PERCENT_SETTING, '-5');

        $raw = MetricMovement::rawFor(self::STORE);

        $this->assertSame('-5', $raw[MetricMovement::DEVIATION_PERCENT_SETTING],
            'the form would show an empty field while the row still held the merchant\'s typo, '
            . 'which they would then re-save as empty');

        $this->assertSame('', $raw[MetricMovement::BASELINE_WINDOWS_SETTING]);
        $this->assertSame(array_values(MetricMovement::SETTINGS), array_keys($raw));
    }

    /**
     * NOTHING HERE SENDS, AND THE FLOOR HALF IS NOT RE-IMPLEMENTED.
     *
     * Two absences in one case because they are the same risk: this class growing into a second
     * engine beside `MetricThreshold`, with its own figures and its own sender, which is how an
     * alert comes to disagree with the screen a merchant checks after receiving it.
     *
     * Keyed on the SAFE SET — this file's permitted imports — rather than on dangerous spellings,
     * which the project skill records as always short by the one nobody thought of.
     */
    public function test_the_floor_half_is_not_re_implemented_here(): void
    {
        $source = $this->sourceWithoutComments('app/Support/Analytics/MetricMovement.php');

        preg_match_all('/^use\s+([^;\s]+)\s*;/m', $source, $matches);

        $this->assertSame(
            ['App\Models\Setting'],
            $matches[1] ?? [],
            '`MetricMovement` imports something outside its declared set. It computes and explains: '
            . 'it must not deliver (`D2` keeps outbound delivery disabled until approved '
            . 'configuration exists), must not open an incident, and must not read the metric layer '
            . '-- a second place the figures are fetched is how an alert comes to disagree with the '
            . 'screen the merchant checks after receiving it. If a new import is genuinely needed, '
            . 'add it here and say why.'
        );
    }
}
