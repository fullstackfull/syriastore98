<?php

namespace App\Support\Analytics;

/**
 * `D2` / `ANA-009` — ONE READING ABOUT HOW A FIGURE IS MOVING, AND WHAT IT DOES NOT KNOW.
 * =================================================================================================
 *
 * The owner's ruling: *"Preserve the original alerting, trend, anomaly and forecasting scope.
 * **Build configurable infrastructure and truthful indicators.** Do not invent unsupported
 * forecasts, business thresholds or default recipients. Keep outbound delivery disabled until
 * approved configuration exists."*
 *
 * THIS CLASS IS THE "TRUTHFUL INDICATOR" PART, AND THE INVARIANT IS THE WHOLE OF IT:
 *
 *   **ONLY A `COMPUTED` READING MAY CARRY A VALUE.** Every other state carries `null`.
 *
 * That is enforced in the constructor and asserted in both directions, because the way a figure
 * like this misleads is not a wrong number — it is a **plausible** number standing in for an
 * absent one. A forecast with no model that answers `0.0`, an anomaly score with no baseline that
 * answers "normal", a trend with no prior data that answers "flat": each of those reads on a screen
 * exactly like a real measurement, and each would be the invented figure `D2` forbids.
 *
 * SO "NOT CONFIGURED" IS NOT "FINE". A surface printing a reading must print its explanation, and an
 * absent definition must never render as a reassuring answer. `NO_BASELINE` and `NOT_CONFIGURED` are
 * separate states for the same reason: "I have no history to compare with" and "nobody has decided
 * what unusual means" are different facts, and collapsing them would hide which one a merchant can
 * do something about.
 *
 * IMMUTABLE AND HAS NO BEHAVIOUR. It answers what it was told and nothing else; the deciding is
 * {@see MetricMovement}'s, in one place.
 */
final class MetricMovementReading
{
    /** A real measurement. The ONLY state that may carry a value. */
    public const COMPUTED = 'computed';

    /** The definition this reading needs has not been approved. Not an opinion about the figure. */
    public const NOT_CONFIGURED = 'not_configured';

    /** Configured, but there is no comparable earlier data to measure against. */
    public const NO_BASELINE = 'no_baseline';

    /** Nothing exists in this product that could produce it. The forecast's shipped state. */
    public const NOT_SUPPORTED = 'not_supported';

    public const STATES = [
        self::COMPUTED,
        self::NOT_CONFIGURED,
        self::NO_BASELINE,
        self::NOT_SUPPORTED,
    ];

    /**
     * THE ONE NAMED CONSTRUCTOR, AND IT IS PUBLIC FOR A MEASURED REASON.
     *
     * The four factories below delegate here, and each passes a constant — `computed()` a value and
     * the other three `null` — so **the invariant below was unreachable and therefore untestable**
     * while this was private. That is not a small point: the project skill names a check that cannot
     * disagree with the one before it as *"a trap, not depth: it cannot fail a test"*, and a
     * mutation run proved it, surviving the deletion of BOTH halves of the invariant because no
     * caller could ever violate them.
     *
     * So the pairing is enforced on a path a caller can really take. That also makes it a real API
     * rather than a test hook: a reading reconstructed from stored data — a scheduled export, a
     * cached snapshot — arrives as a `(state, value)` pair from outside, which is exactly the case
     * where the pair can disagree and nothing else would notice.
     */
    public static function of(string $state, ?float $value, string $explanation): self
    {
        return new self($state, $value, $explanation);
    }

    private function __construct(
        public readonly string $state,
        public readonly ?float $value,
        public readonly string $explanation,
    ) {
        if (! in_array($state, self::STATES, true)) {
            throw new \InvalidArgumentException('unknown movement state ' . json_encode($state));
        }

        /*
         * THE INVARIANT, CHECKED HERE AND NOT TRUSTED TO CALLERS. A value on a non-computed reading
         * is the defect this class exists to prevent, and a constructor is the only place it cannot
         * be routed around -- every other spelling leaves one caller free to get it wrong.
         */
        if ($state !== self::COMPUTED && $value !== null) {
            throw new \InvalidArgumentException(
                'a [' . $state . '] reading carries the value ' . $value . '. Only a computed '
                . 'reading may carry one: a plausible number standing in for an absent measurement '
                . 'is indistinguishable from a real one on a screen, and `D2` forbids inventing it.'
            );
        }

        if ($state === self::COMPUTED && $value === null) {
            throw new \InvalidArgumentException(
                'a computed reading carries no value, so it claims a measurement it does not have'
            );
        }

        if (trim($explanation) === '') {
            throw new \InvalidArgumentException(
                'every reading states what it knows and what it does not. An unexplained reading '
                . 'is the thing `D2` asks this class to replace.'
            );
        }
    }

    public static function computed(float $value, string $explanation): self
    {
        return new self(self::COMPUTED, $value, $explanation);
    }

    public static function notConfigured(string $explanation): self
    {
        return new self(self::NOT_CONFIGURED, null, $explanation);
    }

    public static function noBaseline(string $explanation): self
    {
        return new self(self::NO_BASELINE, null, $explanation);
    }

    public static function notSupported(string $explanation): self
    {
        return new self(self::NOT_SUPPORTED, null, $explanation);
    }

    /** Is there a figure to print? The question a surface asks before printing one. */
    public function isKnown(): bool
    {
        return $this->state === self::COMPUTED;
    }
}
