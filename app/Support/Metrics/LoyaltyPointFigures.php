<?php

namespace App\Support\Metrics;

use Carbon\CarbonImmutable;

/**
 * THE RESULT OF THE LOYALTY MEASURE: counts and point quantities, and no money at all.
 * =================================================================================================
 *
 * `MetricResult` is deliberately not reused, for the reason `RetentionFigures` gives of its own
 * shape: that class holds amounts PER CURRENCY and its whole discipline -- `total()` refusing to add
 * two currencies, `assumingUnknownCurrencyIs()`, the mixed-currency caveat -- is about money having
 * a unit. **A loyalty point is not money and has no currency**, and squeezing one into a
 * `byCurrency` map would mean inventing a bucket name for a quantity that has no unit to convert.
 *
 * It is also not money *in disguise*. The vendored module converts a balance into a discount at
 * `reward_point_price / reward_points`, read per store from the settings at the moment of the
 * checkout -- so the money a point was worth is a property of the order, not of the point, and
 * nothing in this schema records it against the movement. §17 states that; this class holds no
 * money field, which is the same statement in the type.
 *
 * What it shares with `MetricResult` and `RetentionFigures` is the part that matters: it names the
 * record it measures, the column it is dated by, the caveats a surface must display, and the choices
 * the metric made that a reader could not otherwise infer.
 *
 * -------------------------------------------------------------------------------------------------
 * THERE IS NO `pointsRedeemed()`, AND THAT ABSENCE IS THE DESIGN
 * -------------------------------------------------------------------------------------------------
 *
 * Gross points redeemed is **not derivable** from this log -- §17 says why, and
 * `notes()['points_redeemed_not_derivable']` says so to any consumer that reads the array rather
 * than the document. An accessor returning the net reduction would be a net figure travelling under
 * a gross name, which is exactly the narrowing `J48` is open about elsewhere in this layer.
 * `LoyaltyPointActivityMetricTest` asserts the method does not exist, so adding one is a red test
 * and a decision rather than a convenience.
 *
 * @see \App\Support\Metrics\LoyaltyPointActivity
 */
final class LoyaltyPointFigures
{
    /**
     * @param  list<string>          $caveats
     * @param  array<string, mixed>  $notes
     */
    public function __construct(
        private readonly string $metric,
        private readonly ?string $datedBy,
        private readonly int $movements,
        private readonly int $customers,
        private readonly float $pointsAwarded,
        private readonly float $netMovement,
        private readonly int $spendMovements,
        private readonly int $unexplainedMovements,
        private readonly int $movementsWithARedemptionClaim,
        private readonly int $reversalMovements,
        private readonly float $pointsTakenBack,
        private readonly ?CarbonImmutable $observedFrom,
        private readonly MetricScope $scope,
        private readonly MetricWindow $window,
        private readonly array $caveats = [],
        private readonly array $notes = [],
    ) {
    }

    public function metric(): string
    {
        return $this->metric;
    }

    public function datedBy(): ?string
    {
        return $this->datedBy;
    }

    /** Balance movements the log recorded inside the window. */
    public function movements(): int
    {
        return $this->movements;
    }

    /** Distinct customers whose balance moved inside the window -- people, not movements. */
    public function customers(): int
    {
        return $this->customers;
    }

    /**
     * Points awarded, counted only from movements that award and nothing else.
     *
     * A movement logged beside a redemption claim is the NET of an award and a spend and names
     * neither, so it is excluded here and reported by
     * {@see self::movementsWithARedemptionClaim()}. An `adjust` is excluded too: nothing records
     * that it was an award.
     */
    public function pointsAwarded(): float
    {
        return $this->pointsAwarded;
    }

    /**
     * The signed sum of every movement in the window: how much the balances this log watched moved.
     *
     * NOT A LIABILITY FIGURE, and §17 says so. Total points outstanding lives in a vendored column
     * this application's schema may not even have, and `LoyaltyReconciliation` refuses to sum it for
     * a stated reason; a balance that leaves because a customer row is removed moves nothing here.
     */
    public function netMovement(): float
    {
        return $this->netMovement;
    }

    /** Movements where an attributed order took the balance DOWN: observed spends, not claims. */
    public function spendMovements(): int
    {
        return $this->spendMovements;
    }

    /** Movements with no recorded cause at all -- the thing a merchant should actually look at. */
    public function unexplainedMovements(): int
    {
        return $this->unexplainedMovements;
    }

    /**
     * Movements whose request claimed a redemption, which is exactly the set where an award and a
     * spend are folded into one observed net. Excluded from {@see self::pointsAwarded()}.
     */
    public function movementsWithARedemptionClaim(): int
    {
        return $this->movementsWithARedemptionClaim;
    }

    /**
     * `MKT-006` — movements in which points were taken back because an order was undone. §17.4.
     *
     * A `reverse` is NOT counted by {@see self::spendMovements()}: a cancellation is not a spend,
     * and the two were one count until `RewardPointReversal` shipped, at which point "times points
     * were spent" would have started rising every time an order was cancelled.
     */
    public function reversalMovements(): int
    {
        return $this->reversalMovements;
    }

    /**
     * The points those reversals took back, as a POSITIVE quantity.
     *
     * `points_delta` is signed and a reversal is always a debit, so the metric negates the sum. The
     * sign lives in the label — a minus figure beside "points awarded" invites a reader to add the
     * two, which is the one arithmetic these rows do not support ({@see self::netMovement()} is the
     * figure that does).
     */
    public function pointsTakenBack(): float
    {
        return $this->pointsTakenBack;
    }

    /**
     * The day of the earliest movement this log holds for the scope, or null if it holds none.
     *
     * Measured over the whole log and NOT over the window, because it answers a different question:
     * from when can these figures be read at all.
     */
    public function observedFrom(): ?CarbonImmutable
    {
        return $this->observedFrom;
    }

    /**
     * Has the log ever seen a movement for this scope?
     *
     * FALSE AND A ZERO ARE DIFFERENT ANSWERS. A store with movements before the window is a real
     * quiet period and its zeros are facts; a store the log has never seen has no figure at all, and
     * the surface must say so rather than print a confident nothing.
     */
    public function hasObserved(): bool
    {
        return $this->observedFrom !== null;
    }

    /** @return list<string> */
    public function caveats(): array
    {
        return $this->caveats;
    }

    public function hasCaveat(string $caveat): bool
    {
        return in_array($caveat, $this->caveats, true);
    }

    /** @return list<string> */
    public function caveatMessages(): array
    {
        return array_map(
            static fn (string $caveat): string => MetricCaveat::message($caveat),
            $this->caveats
        );
    }

    public function isAuthoritative(): bool
    {
        foreach ($this->caveats as $caveat) {
            if (MetricCaveat::isBlocking($caveat)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function notes(): array
    {
        return $this->notes;
    }

    public function scope(): MetricScope
    {
        return $this->scope;
    }

    public function window(): MetricWindow
    {
        return $this->window;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'metric' => $this->metric,
            'dated_by' => $this->datedBy,
            'movements' => $this->movements,
            'customers' => $this->customers,
            'points_awarded' => $this->pointsAwarded,
            'net_movement' => $this->netMovement,
            'spend_movements' => $this->spendMovements,
            'unexplained_movements' => $this->unexplainedMovements,
            'movements_with_a_redemption_claim' => $this->movementsWithARedemptionClaim,
            'reversal_movements' => $this->reversalMovements,
            'points_taken_back' => $this->pointsTakenBack,
            'observed_from' => $this->observedFrom?->toDateString(),
            'caveats' => $this->caveats,
            'authoritative' => $this->isAuthoritative(),
            'notes' => $this->notes,
            'scope' => $this->scope->describe(),
            'window' => $this->window->describe(),
        ];
    }
}
