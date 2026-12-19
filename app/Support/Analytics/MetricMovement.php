<?php

namespace App\Support\Analytics;

use App\Models\Setting;

/**
 * `D2` / `GAP-225` / `ANA-009` — TREND, ANOMALY AND FORECAST: THE INFRASTRUCTURE, AND NO POLICY.
 * =================================================================================================
 *
 * The owner's ruling, verbatim:
 *
 *   > "Preserve the original alerting, trend, anomaly and forecasting scope. **Build configurable
 *   > infrastructure and truthful indicators.** Do not invent unsupported forecasts, business
 *   > thresholds or default recipients. Keep outbound delivery disabled until approved
 *   > configuration exists."
 *
 * `ANA-009`'s traceability row measured the gap: *"No sales-drop, trend, anomaly, forecast or
 * threshold-on-a-metric detection exists anywhere."* {@see MetricThreshold} delivered the
 * threshold-on-a-metric half, and said so: *"IT IS A FLOOR, NOT A TREND... Trend and anomaly
 * detection remain genuinely absent."* This class is the other three, built the way `D2` asks:
 * infrastructure plus an honest statement of what is not known, and **no invented parameter**.
 *
 * -------------------------------------------------------------------------------------------------
 * THE THREE ARE NOT THE SAME KIND OF THING, AND THAT IS THE DESIGN
 * -------------------------------------------------------------------------------------------------
 *
 * Collapsing them into one "insight" would have forced a policy on the two that need one, so each is
 * answered at its own honesty level:
 *
 *   **TREND NEEDS NO POLICY AND IS THEREFORE REALLY COMPUTED.** "This window's figure against the
 *   preceding window of equal length" is arithmetic. There is no baseline to choose, no seasonality
 *   to assume and no model to fit, so {@see self::trend()} answers a real number whenever both
 *   windows have data — and `NO_BASELINE`, never `0`, when the earlier one does not.
 *
 *   **AND IT IS THE SECOND PLACE THAT ARITHMETIC LIVES, WHICH IS A FINDING AND NOT A FEATURE —
 *   `GAP-963`.** Found by reading `/analytics` after building this, not by a failure.
 *   `MerchantAnalyticsFigures::comparison()` has computed the same percentage change since
 *   `ANA-002`, with the same honest zero-baseline branch, and the merchant screen's tiles already
 *   print it. So `D2`'s trend limb was in substance **already delivered**, and this method is a
 *   second implementation of it. That is exactly what `ARCH-002` and the recovered plan's «دون
 *   إنشاء نظام محاسبي موازٍ» forbid, and this project's own rule says a duplicated figure is safe
 *   only when something checks it — and nothing checks these two against each other.
 *
 *   **WHY IT IS NOT COLLAPSED HERE, AND THE REASON IS A BOUNDARY RATHER THAN A PREFERENCE.** The
 *   one-authority fix is to have `comparison()` delegate to this method. `comparison()` returns
 *   FORMATTED strings — `number_format`, an LTR mark, a translated note — that the shipped merchant
 *   tiles and their tests read, so collapsing the two changes the path a rendered figure travels on
 *   a screen merchants use. `CLAUDE.md` §2 reserves a material change to a rendered figure to the
 *   owner, and this slice is not entitled to take it.
 *
 *   **AND IT IS NOW CHECKED, WHICH IS WHAT THE ROW ACTUALLY ASKED FOR (2026-12-16).**
 *   `Tests\Unit\Metrics\TrendPercentageHasOneAuthorityTest` drives both computations over a grid
 *   of currents and baselines and fails if their magnitudes, their directions or the set of inputs
 *   each one refuses disagree. **The paragraph above used to say "neither is wrong today ... both
 *   divide by the baseline's magnitude", and the second half was measurably false:**
 *   `comparison()` divided by the SIGNED baseline, so with a negative one it answered
 *   `direction => 'up'` beside `percent => '-150.0%'` while this method answered `+150.0`. Neither
 *   caller of `comparison()` can pass a negative baseline -- both pass SQL counts -- so it was a
 *   drift hazard and not a live defect exactly as the row said, but it was already a DISAGREEMENT
 *   and the row's stated reason for believing otherwise was wrong. `comparison()` now divides by
 *   `abs($baseline)`, which is an identity on every reachable input and moved no rendered figure.
 *
 *   **SO THE DIVISION OF LABOUR IS STATED INSTEAD, AND IT IS NARROW:** the merchant SCREEN's trend
 *   is `comparison()` and must stay so — nothing in this slice makes a screen read `trend()`. This
 *   method exists for a caller that needs the honest-state vocabulary rather than display strings:
 *   an alert, a scheduled report, anything that has to distinguish *"no earlier period"* from
 *   *"no change"*, which a formatted percentage cannot. Until `GAP-963` is answered, **a second
 *   surface printing a trend should read `comparison()` and not this** -- the UNIFICATION is still
 *   owner-reserved, because having `comparison()` delegate here changes the path a rendered figure
 *   travels on a screen merchants use. What has changed is that the two can no longer drift apart
 *   in silence.
 *
 *   **WHETHER A TREND MATTERS IS A POLICY, SO IT IS A SEPARATE READING.** A fall of three per cent
 *   is a fact; calling it a *drop* is a judgement, and `MetricThreshold`'s docblock already records
 *   why this project will not make it — *"20%? against last week? against the same week last
 *   year?"*. {@see self::significance()} is therefore `NOT_CONFIGURED` until a merchant sets a
 *   percentage, and the trend is reported WITHOUT a verdict in the meantime. Those are two readings
 *   on purpose: a single one would have had to either invent the threshold or suppress the fact.
 *
 *   **ANOMALY NEEDS A NOTION OF NORMAL, WHICH IS TWO DECISIONS.** How many prior windows make
 *   "normal", and how far from it is unusual. Both are the merchant's, both are unset, and
 *   {@see self::anomaly()} is `NOT_CONFIGURED` until both are given. It never answers "normal":
 *   that is the state this class exists to refuse, because "no baseline is configured" and "nothing
 *   is wrong" render identically on a screen and mean opposite things.
 *
 *   **FORECAST NEEDS A MODEL, AND THERE IS NONE.** {@see self::MODELS} is empty, deliberately, so
 *   {@see self::forecast()} is `NOT_SUPPORTED` — and it is `NOT_SUPPORTED` even when a model NAME is
 *   configured, because a name is not an implementation. It can never carry a value: the reading
 *   class refuses one on any state but `COMPUTED`, so there is no path by which a number reaches a
 *   screen as a forecast.
 *
 * -------------------------------------------------------------------------------------------------
 * CONFIGURATION IS THE MERCHANT'S, IN `settings`, FOR THE REASON `ANA-009` ALREADY ESTABLISHED
 * -------------------------------------------------------------------------------------------------
 *
 * The same mechanism `MetricThreshold` uses: an ordinary `settings` row per store, no new table and
 * no migration. These are judgements about one merchant's own business, so a platform-wide value
 * would be exactly the invented business threshold `D2` forbids — one number standing in for every
 * store's idea of a quiet week.
 *
 * THE FORECAST MODEL IS THE ONE EXCEPTION AND IS PLATFORM CONFIGURATION, because *which models
 * exist* is not a merchant's decision. It reads `analytics_movement.forecast_model`, which is null.
 *
 * -------------------------------------------------------------------------------------------------
 * NOTHING HERE SENDS, AND NOTHING HERE OPENS AN INCIDENT
 * -------------------------------------------------------------------------------------------------
 *
 * `D2`: *"Keep outbound delivery disabled until approved configuration exists."* This class
 * computes and explains. `StoreNotificationService` writes `push_sent => false` at every site and
 * nothing dispatches; `PlatformIncidentPolicy::isAlertingConfigured()` and
 * `PlatformOperationsControls::deliveryIsWired()` are both hard-coded `false`. A safe-set import
 * census over this file fails on anything that could deliver.
 *
 * @see MetricMovementReading  the invariant that keeps an absent figure out of a surface
 * @see MetricThreshold        the floor half of `ANA-009`, and why a floor is not a trend
 */
final class MetricMovement
{
    /** How many prior windows make "normal". The merchant's, and unset. */
    public const BASELINE_WINDOWS_SETTING = 'anomaly_baseline_windows';

    /** How far from normal is unusual, as a percentage. The merchant's, and unset. */
    public const DEVIATION_PERCENT_SETTING = 'anomaly_deviation_percent';

    /** What size of change the merchant calls a drop, as a percentage. Theirs, and unset. */
    public const SIGNIFICANCE_PERCENT_SETTING = 'trend_significant_percent';

    /**
     * THE FORECASTING MODELS THIS PRODUCT IMPLEMENTS. EMPTY, AND THE EMPTINESS IS THE DECISION.
     *
     * A forecast asserts something about a future that has not happened, so a model chosen by
     * engineering would be a prediction the business never agreed to make — and a merchant cannot
     * tell a forecast they commissioned from one that arrived with an upgrade. `D2` says it in as
     * many words: *"Do not invent unsupported forecasts."*
     *
     * A CONFIGURED NAME THAT IS NOT IN HERE IS STILL `NOT_SUPPORTED`, which is the half that matters:
     * naming `linear_regression` in an environment file must not conjure one.
     *
     * @var array<string, string>
     */
    public const MODELS = [];

    /** The settings this class reads, so a form and a reader cannot disagree about the list. */
    public const SETTINGS = [
        self::BASELINE_WINDOWS_SETTING,
        self::DEVIATION_PERCENT_SETTING,
        self::SIGNIFICANCE_PERCENT_SETTING,
    ];

    private function __construct()
    {
    }

    /**
     * HOW A FIGURE MOVED between two comparable windows. Arithmetic, so it is really computed.
     *
     * @param  float       $current   this window's figure
     * @param  float|null  $previous  the preceding window of EQUAL LENGTH, or null if there is none
     *
     * A ZERO BASELINE IS `NO_BASELINE` AND NOT AN INFINITE RISE. Percentage change from nothing is
     * undefined, and the two plausible stand-ins — `0` and some very large number — are both
     * inventions, one reassuring and one alarming. Saying so is the honest answer.
     */
    public static function trend(float $current, ?float $previous): MetricMovementReading
    {
        if ($previous === null) {
            return MetricMovementReading::noBaseline(__(
                'There is no earlier period of the same length to compare this with, so no change can be shown.'
            ));
        }

        if ($previous === 0.0) {
            return MetricMovementReading::noBaseline(__(
                'The earlier period of the same length was zero, so a percentage change cannot be worked out from it.'
            ));
        }

        $change = (($current - $previous) / abs($previous)) * 100;

        return MetricMovementReading::computed(round($change, 2), __(
            'Measured against the period of the same length immediately before this one. It is the change itself, not a judgement about whether the change matters.'
        ));
    }

    /**
     * IS THAT CHANGE A DROP? Only the merchant can say, and they have not.
     *
     * The reading carries the merchant's own percentage when they have set one, so a surface can
     * compare it against {@see self::trend()}'s figure — this method answers *what counts as
     * significant*, never *whether this particular change is*. Keeping those apart is what lets the
     * trend be shown truthfully while the verdict stays absent.
     */
    public static function significance(int $storeId): MetricMovementReading
    {
        $percent = self::settingFor($storeId, self::SIGNIFICANCE_PERCENT_SETTING);

        if ($percent === null) {
            return MetricMovementReading::notConfigured(__(
                'No size of change has been set as significant, so a change is shown as it is and nothing is called a drop.'
            ));
        }

        return MetricMovementReading::computed($percent, __(
            'A change of at least this percentage is treated as significant, because that is what was configured for this store.'
        ));
    }

    /**
     * IS THIS FIGURE UNUSUAL? NOT ANSWERABLE UNTIL "NORMAL" IS DEFINED, AND IT IS NOT.
     *
     * TWO SETTINGS ARE NEEDED AND BOTH MUST BE PRESENT. A baseline length with no deviation rule
     * cannot say what is far from it, and a deviation rule with no baseline length has nothing to be
     * far from. Accepting one would produce a reading that looked configured and judged nothing.
     *
     * IT NEVER ANSWERS "NORMAL". That is the whole point of the method: "no baseline is configured"
     * and "nothing is wrong" render identically on a screen and mean opposite things, and the
     * reading class refuses a value on any state but `COMPUTED` so that the first cannot be printed
     * as the second.
     *
     * WHAT IT RETURNS WHEN CONFIGURED is the configured deviation percentage — the definition, not a
     * verdict about a particular figure. Judging one figure needs the baseline's own history, which
     * the caller holds; this class is deliberately not a second place where the figure is fetched.
     */
    public static function anomaly(int $storeId): MetricMovementReading
    {
        $windows = self::settingFor($storeId, self::BASELINE_WINDOWS_SETTING);
        $deviation = self::settingFor($storeId, self::DEVIATION_PERCENT_SETTING);

        if ($windows === null || $deviation === null) {
            return MetricMovementReading::notConfigured(__(
                'Nothing is called unusual here, because how many earlier periods count as normal and how far from normal is unusual have not been set. This is not a statement that the figure is normal.'
            ));
        }

        return MetricMovementReading::computed($deviation, __(
            'A figure this far from the average of the earlier periods you chose is treated as unusual, because that is what was configured for this store.'
        ));
    }

    /**
     * WHAT WILL THIS FIGURE BE? NOTHING IN THIS PRODUCT CAN SAY.
     *
     * `NOT_SUPPORTED` and not `NOT_CONFIGURED`, and the distinction is load-bearing: a merchant who
     * reads "not configured" will reasonably go looking for the setting, and there is no setting
     * that would help — {@see self::MODELS} is empty, so there is nothing to configure. Sending
     * somebody to look for a switch that does not exist is its own small untruth.
     *
     * A CONFIGURED NAME DOES NOT CHANGE THE ANSWER. Naming a model in an environment file must not
     * conjure one, and the explanation says which name was asked for so that an operator who set it
     * learns why nothing happened instead of assuming the key was ignored.
     */
    public static function forecast(): MetricMovementReading
    {
        $requested = config('analytics_movement.forecast_model');
        $requested = is_string($requested) ? trim($requested) : '';

        if ($requested !== '' && ! array_key_exists($requested, self::MODELS)) {
            return MetricMovementReading::notSupported(__(
                'No forecast is shown. The model named :model is configured, and this product does not implement it or any other, so nothing is predicted.',
                ['model' => $requested]
            ));
        }

        return MetricMovementReading::notSupported(__(
            'No forecast is shown. Predicting a future figure needs a method that somebody has approved, and this product implements none.'
        ));
    }

    /**
     * Every reading for one store, so a surface prints a complete picture rather than the parts
     * somebody remembered.
     *
     * THE TREND IS ABSENT FROM THIS SET ON PURPOSE: it needs two figures the caller holds, and
     * fetching them here would make this a second place the metric layer is read — which is how a
     * figure on an alert comes to disagree with the screen the merchant checks after receiving it.
     *
     * @return array<string, MetricMovementReading>
     */
    public static function readingsFor(int $storeId): array
    {
        return [
            'significance' => self::significance($storeId),
            'anomaly' => self::anomaly($storeId),
            'forecast' => self::forecast(),
        ];
    }

    /**
     * The stored values exactly as a merchant last typed them, for the configuration FORM.
     *
     * RAW AND NOT THE READER'S VIEW, for the reason `MetricThreshold::rawFor()` records: this class
     * REFUSES a value out of range, and a form showing the reader's filtered view would present an
     * empty field while the row still held the merchant's typo — which they would then re-save as
     * empty, destroying the evidence of what they meant.
     *
     * @return array<string, string>
     */
    public static function rawFor(int $storeId): array
    {
        $rows = Setting::where('store_id', $storeId)
            ->whereIn('name', self::SETTINGS)
            ->pluck('value', 'name')
            ->all();

        $raw = [];

        foreach (self::SETTINGS as $name) {
            $raw[$name] = (string) ($rows[$name] ?? '');
        }

        return $raw;
    }

    /**
     * One positive setting, or null.
     *
     * ZERO IS REFUSED AND IS THE READING THAT MATTERS, in all three. Zero baseline windows is no
     * baseline; a zero deviation makes every figure unusual; a zero significance makes every change
     * a drop. Each of those is far likelier to be an unset field that an `empty()` turned into a
     * number than a decision somebody took, and each produces a surface that cries wolf — which is
     * the failure the `OPS-003` policy class prices as *"trains an operator to ignore the log"*.
     */
    private static function settingFor(int $storeId, string $name): ?float
    {
        if ($storeId <= 0) {
            return null;
        }

        $value = Setting::where('store_id', $storeId)->where('name', $name)->value('value');

        if (! is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        return $number > 0 ? $number : null;
    }
}
