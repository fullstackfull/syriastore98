<?php

namespace App\Services\Commerce;

use App\Support\Promotions\BogoRule;

/**
 * `MKT-003` — WHICH UNITS ARE FREE, AND WHAT THAT IS WORTH TO THE MINOR UNIT.
 *
 * The twin of {@see CouponBasketAllocator}: it decides money and prices nothing. It is handed the
 * line figures the basket readers have already computed -- `Cart::cart_list_cookie()` and
 * `ApiController::cart_list()` both build the same `$coupon_lines` list -- and answers a discount
 * per line. It never reads a product, a variant or a store.
 *
 * WHY INTEGER MINOR UNITS THROUGHOUT. A free unit is a FRACTION of a line: a line is `qty` units at
 * one price, and `final_price / qty` in floating point does not divide evenly for most prices. The
 * project has already paid for that lesson twice -- `GAP-962`'s referral rate cast, and this lane's
 * own minor-unit assertion, where `0.07 * 100 === 7.000000000000001`. So the line total is split
 * into `qty` integer minor-unit shares with the remainder spread across the first shares, which has
 * two properties no float arithmetic gives: the shares SUM EXACTLY to the line total, and a free
 * unit's value is an integer number of minor units. Nothing here rounds twice.
 *
 * THE FREE UNIT IS THE LOWEST-PRICED QUALIFYING UNIT (owner's rule, {@see BogoRule} policy 1), and
 * the ordering is fully deterministic -- value, then line, then position within the line -- so the
 * same basket always produces the same answer. A non-deterministic allocator on a money path cannot
 * be reconciled against what the shopper was shown.
 *
 * THE CAP BITES CHEAPEST-FIRST, which is the same rule one step further: when
 * `BogoRule::$maxFreeUnits` allows fewer free units than the groups earned, the ones awarded are
 * the cheapest of the candidates. That is the least-cost reading for the merchant, and it is stated
 * here rather than left to the order a pool happens to be built in.
 */
final class BogoBasketAllocator
{
    /** @var array<int, int> line index => discount in minor units */
    private array $perLine;

    private int $freeUnits;

    private function __construct(array $perLine, int $freeUnits)
    {
        $this->perLine = $perLine;
        $this->freeUnits = $freeUnits;
    }

    /** A rule that discounts nothing, which is also what an empty basket gets. */
    public static function none(): self
    {
        return new self([], 0);
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines  each with `final_price`, `qty`,
     *                                                   `product_id` and `variant_id`, exactly as
     *                                                   the two basket readers build them.
     */
    public static function forBasket(BogoRule $rule, array $lines): self
    {
        if (! $rule->givesAnythingAway() || $lines === []) {
            return self::none();
        }

        $units = [];

        foreach ($lines as $index => $line) {
            $qty = (int) ($line['qty'] ?? 0);
            $total = (float) ($line['final_price'] ?? 0);

            if ($qty < 1 || $total <= 0) {
                continue;
            }

            /*
             * THE LINE TOTAL, SPLIT EXACTLY. `intdiv` for the base share and the remainder spread
             * one minor unit at a time, so `array_sum($shares) === $totalMinor` for every qty and
             * every price. A naive `round($total / $qty, 2)` loses or invents up to `qty / 2`
             * minor units on a line, which is a figure a merchant would find in a reconciliation
             * and never be able to explain.
             */
            $totalMinor = (int) round($total * 100);
            $base = intdiv($totalMinor, $qty);
            $remainder = $totalMinor % $qty;

            for ($position = 0; $position < $qty; $position++) {
                $units[] = [
                    'line' => $index,
                    'position' => $position,
                    'minor' => $base + ($position < $remainder ? 1 : 0),
                    'pool' => self::poolKeyFor($rule, $line),
                ];
            }
        }

        if ($units === []) {
            return self::none();
        }

        $pools = [];

        foreach ($units as $unit) {
            $pools[$unit['pool']][] = $unit;
        }

        $candidates = [];

        foreach ($pools as $pool) {
            $groups = intdiv(count($pool), $rule->groupSize());

            if ($groups < 1) {
                continue;
            }

            usort($pool, static fn ($a, $b) => [$a['minor'], $a['line'], $a['position']]
                <=> [$b['minor'], $b['line'], $b['position']]);

            foreach (array_slice($pool, 0, $groups * $rule->freeQty) as $unit) {
                $candidates[] = $unit;
            }
        }

        if ($candidates === []) {
            return self::none();
        }

        usort($candidates, static fn ($a, $b) => [$a['minor'], $a['line'], $a['position']]
            <=> [$b['minor'], $b['line'], $b['position']]);

        $awarded = array_slice($candidates, 0, $rule->maxFreeUnits);

        $perLine = [];

        foreach ($awarded as $unit) {
            $perLine[$unit['line']] = ($perLine[$unit['line']] ?? 0) + $unit['minor'];
        }

        return new self($perLine, count($awarded));
    }

    /**
     * WHICH UNITS QUALIFY TOGETHER. {@see BogoRule} policies 2 and 5.
     *
     * The variant is part of the key only under the narrowing, which is what makes "two sizes of
     * one shirt are two units toward a buy-two" true by default and false when the merchant has
     * asked for same-variant-only.
     */
    private static function poolKeyFor(BogoRule $rule, array $line): string
    {
        if ($rule->scope === BogoRule::SCOPE_BASKET) {
            return 'basket';
        }

        $product = (int) ($line['product_id'] ?? 0);

        if ($rule->scope === BogoRule::SCOPE_VARIANT) {
            return 'variant:' . $product . ':' . (int) ($line['variant_id'] ?? 0);
        }

        return 'product:' . $product;
    }

    /** What comes off this line, in major units, to the minor unit exactly. */
    public function discountForLine(int $lineIndex): float
    {
        return ($this->perLine[$lineIndex] ?? 0) / 100;
    }

    /** What comes off the basket. Equal to the sum of the lines by construction. */
    public function total(): float
    {
        return array_sum($this->perLine) / 100;
    }

    /** How many units were given away, which is what the merchant's cap counts. */
    public function freeUnits(): int
    {
        return $this->freeUnits;
    }

    public function discountsAnything(): bool
    {
        return $this->freeUnits > 0;
    }
}
