<?php

namespace Tests\Unit\Commerce;

use App\Models\Setting;
use App\Services\Commerce\BogoBasketAllocator;
use App\Support\Promotions\BogoRule;
use PHPUnit\Framework\TestCase;

/**
 * `MKT-003` — WHICH UNITS ARE FREE, AND WHAT THAT IS WORTH TO THE MINOR UNIT.
 *
 * A UNIT TEST ON PURPOSE. {@see BogoBasketAllocator} reads no database, no store and no product: it
 * is handed the line figures the two basket readers have already computed and answers a discount
 * per line. Driving it through a basket would mean every case paid for a tenant, a product and a
 * cart row, and the arithmetic — which is the part that decides what a shopper is charged — would
 * be measured through three layers that can mask a rounding error.
 *
 * THE RULE IS BUILT WITHOUT TOUCHING `settings`, through a reflection constructor. `BogoRule` is a
 * value object with a private constructor and a `forStore()` reader; this file is about the
 * ALLOCATOR, and `BogoPromotionTest` covers the reader. {@see self::rule()}.
 */
class BogoBasketAllocatorTest extends TestCase
{
    /** A rule with no `settings` row behind it, so these cases need no database at all. */
    private function rule(array $overrides = []): BogoRule
    {
        $values = $overrides + [
            'storeId' => 7,
            'enabled' => true,
            'buyQty' => 2,
            'freeQty' => 1,
            'scope' => BogoRule::SCOPE_PRODUCT,
            'maxFreeUnits' => BogoRule::DEFAULT_MAX_FREE_UNITS,
        ];

        $constructor = (new \ReflectionClass(BogoRule::class))->getConstructor();
        $constructor->setAccessible(true);

        $rule = (new \ReflectionClass(BogoRule::class))->newInstanceWithoutConstructor();

        $constructor->invoke(
            $rule,
            $values['storeId'],
            $values['enabled'],
            $values['buyQty'],
            $values['freeQty'],
            $values['scope'],
            $values['maxFreeUnits'],
        );

        return $rule;
    }

    /** @return array<string, mixed> one basket line in the shape both readers build. */
    private function line(float $total, int $qty = 1, int $productId = 1, int $variantId = 0): array
    {
        return [
            'final_price' => $total,
            'qty' => $qty,
            'product_id' => $productId,
            'variant_id' => $variantId,
        ];
    }

    private function assertLinesSumToTotal(BogoBasketAllocator $allocator, array $lines): void
    {
        $sum = 0.0;

        foreach (array_keys($lines) as $index) {
            $sum += $allocator->discountForLine($index);
        }

        $this->assertSame(round($allocator->total(), 2), round($sum, 2),
            'the per-line discounts do not sum to the basket discount, so one of the two figures '
            . 'the shopper and the merchant each see is wrong');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Nothing happens unless the merchant asked for it
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_rule_that_is_off_discounts_nothing(): void
    {
        $lines = [$this->line(120.0), $this->line(80.0), $this->line(100.0)];

        $allocator = BogoBasketAllocator::forBasket($this->rule(['enabled' => false]), $lines);

        $this->assertSame(0.0, $allocator->total());
        $this->assertSame(0, $allocator->freeUnits());
        $this->assertFalse($allocator->discountsAnything());
    }

    public function test_a_rule_that_gives_away_nothing_discounts_nothing(): void
    {
        /*
         * `givesAnythingAway()` ASKS THREE QUESTIONS AND THIS DRIVES EACH ONE. A rule that is on
         * but gives away zero units, or whose cap is zero, is off however the toggle reads — and
         * each of these passes every field-level bound on the merchant's form.
         */
        $lines = [$this->line(100.0, 10)];

        foreach ([['freeQty' => 0], ['buyQty' => 0], ['maxFreeUnits' => 0]] as $broken) {
            $allocator = BogoBasketAllocator::forBasket($this->rule($broken), $lines);

            $this->assertSame(0.0, $allocator->total(),
                'a rule with ' . json_encode($broken) . ' gave something away');
        }
    }

    public function test_an_empty_basket_discounts_nothing(): void
    {
        $this->assertSame(0.0, BogoBasketAllocator::forBasket($this->rule(), [])->total());
        $this->assertSame(0.0, BogoBasketAllocator::none()->total());
    }

    public function test_a_basket_that_does_not_reach_one_group_discounts_nothing(): void
    {
        // Buy 2 get 1 is a group of THREE units. Two units earn nothing, and that is the boundary
        // a merchant will test first.
        $lines = [$this->line(120.0), $this->line(80.0)];

        $this->assertSame(0.0, BogoBasketAllocator::forBasket($this->rule(), $lines)->total());
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The owner's rule: the free unit is the LOWEST-PRICED qualifying unit
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_free_unit_is_the_cheapest_one_and_not_the_first_added(): void
    {
        /*
         * THE ORDER OF THE LINES IS THE ORDER THEY WERE ADDED TO THE BASKET, and a "first added"
         * rule would make this basket's free unit the 120.00 one. A shopper could then reorder a
         * basket to choose which item is free, which is the exploit the owner's rule closes.
         */
        $lines = [$this->line(120.0), $this->line(80.0), $this->line(100.0)];

        $allocator = BogoBasketAllocator::forBasket($this->rule(), $lines);

        $this->assertSame(1, $allocator->freeUnits());
        $this->assertSame(80.0, $allocator->total());
        $this->assertSame(80.0, $allocator->discountForLine(1), 'the cheapest line is index 1');
        $this->assertSame(0.0, $allocator->discountForLine(0));
        $this->assertSame(0.0, $allocator->discountForLine(2));
        $this->assertLinesSumToTotal($allocator, $lines);
    }

    public function test_the_same_basket_in_any_order_produces_the_same_answer(): void
    {
        /*
         * A NON-DETERMINISTIC ALLOCATOR ON A MONEY PATH CANNOT BE RECONCILED against what the
         * shopper was shown. Same three prices, reversed: the TOTAL must not move and the free unit
         * must still be the 80.00 one, wherever it now sits.
         */
        $forwards = BogoBasketAllocator::forBasket(
            $this->rule(),
            [$this->line(120.0), $this->line(80.0), $this->line(100.0)]
        );

        $backwards = BogoBasketAllocator::forBasket(
            $this->rule(),
            [$this->line(100.0), $this->line(80.0), $this->line(120.0)]
        );

        $this->assertSame($forwards->total(), $backwards->total());
        $this->assertSame(80.0, $backwards->discountForLine(1));
    }

    public function test_two_groups_give_away_the_two_cheapest_units(): void
    {
        $lines = [
            $this->line(120.0), $this->line(80.0), $this->line(100.0),
            $this->line(60.0), $this->line(140.0), $this->line(90.0),
        ];

        $allocator = BogoBasketAllocator::forBasket($this->rule(), $lines);

        $this->assertSame(2, $allocator->freeUnits(), 'six units are two groups of three');
        $this->assertSame(140.0, $allocator->total(), '60.00 and 80.00, not 120.00 and 140.00');
        $this->assertSame(80.0, $allocator->discountForLine(1));
        $this->assertSame(60.0, $allocator->discountForLine(3));
        $this->assertLinesSumToTotal($allocator, $lines);
    }

    public function test_a_single_line_of_several_units_qualifies_on_its_own(): void
    {
        // Three of one thing is the commonest BOGO basket there is, and it arrives as ONE line with
        // a quantity rather than three lines.
        $lines = [$this->line(300.0, 3)];

        $allocator = BogoBasketAllocator::forBasket($this->rule(), $lines);

        $this->assertSame(1, $allocator->freeUnits());
        $this->assertSame(100.0, $allocator->total());
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Minor units, which is where a float would quietly invent or lose money
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_line_that_does_not_divide_evenly_is_split_exactly(): void
    {
        /*
         * 100.00 ACROSS THREE UNITS IS 33.333... AND THERE IS NO SUCH PRICE. The line is split into
         * integer minor-unit shares with the remainder spread — 33.34, 33.33, 33.33 — which sum to
         * exactly 100.00. `round(100 / 3, 2) * 3` is 99.99, and a float division would make a
         * merchant's reconciliation out by a cent per line with no way to find it.
         *
         * Buy 1 get 2 makes the whole line free, so this case reads the WHOLE split rather than one
         * share of it: the total must be exactly the line total.
         */
        $allocator = BogoBasketAllocator::forBasket(
            $this->rule([
                'buyQty' => 1,
                'freeQty' => 3,
                'maxFreeUnits' => 3,
                'scope' => BogoRule::SCOPE_BASKET,
            ]),
            [$this->line(100.0, 3, productId: 1), $this->line(1000.0, 1, productId: 2)]
        );

        /*
         * THE SHAPE TOOK TWO TRIES AND THE FIRST ONE PROVED NOTHING. `buyQty 1 / freeQty 2` over a
         * three-unit line gives TWO free units, not three (a group is buy + free = three units, so
         * one group yields two) -- and two shares of 33.33 add to 66.66 whether the split was exact
         * or naive, so the case could not see the remainder at all. Four units with `get 3` make
         * one group whose three cheapest units are exactly the three shares of the 100.00 line, so
         * the assertion below reads the WHOLE split: exact gives 100.00, a naive
         * `round(100 / 3, 2)` per unit gives 99.99 and the merchant is a cent out per line.
         */
        $this->assertSame(3, $allocator->freeUnits());
        $this->assertSame(100.0, $allocator->total(),
            'the three shares of a 100.00 line do not add back up to 100.00');
        $this->assertSame(100.0, $allocator->discountForLine(0));
        $this->assertSame(0.0, $allocator->discountForLine(1),
            'the expensive single unit was given away instead of the three cheap ones');
    }

    public function test_one_free_share_of_an_uneven_line_is_exact_in_minor_units(): void
    {
        $allocator = BogoBasketAllocator::forBasket(
            $this->rule(['buyQty' => 2, 'freeQty' => 1]),
            [$this->line(100.0, 3)]
        );

        $discount = $allocator->total();

        // THE MINOR-UNIT ASSERTION IN THE FORM THIS LANE MEASURED. `$discount * 100` is the obvious
        // spelling and it fails against CORRECT behaviour: `0.07 * 100 === 7.000000000000001`.
        $this->assertSame(round($discount, 2), $discount,
            'the discount is not an exact number of minor units');
        $this->assertSame(33.33, $discount, 'the cheapest of 33.34 / 33.33 / 33.33');
    }

    public function test_a_price_whose_minor_units_are_a_float_trap_is_still_exact(): void
    {
        // 0.07 and 0.29 are the two prices this project has already been bitten by.
        foreach ([[0.07, 0.07], [0.29, 0.29], [1.05, 1.05], [19.99, 19.99]] as [$price, $expected]) {
            $allocator = BogoBasketAllocator::forBasket(
                $this->rule(),
                [$this->line($price), $this->line($price), $this->line($price)]
            );

            $this->assertSame($expected, $allocator->total(), "a basket of {$price} units");
            $this->assertSame(round($allocator->total(), 2), $allocator->total());
        }
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The owner's rule: variants are distinct units, and the narrowing that undoes it
     * ---------------------------------------------------------------------------------------------
     */

    public function test_two_variants_of_one_product_count_as_two_units_by_default(): void
    {
        /*
         * THE SENTENCE FROM THE RULING: "Two sizes of the same shirt are two units toward a
         * buy-two, because that is what the shopper bought." Under the default scope these two
         * lines are one pool, so buy-1-get-1 gives one away.
         */
        $lines = [
            $this->line(120.0, 1, productId: 5, variantId: 11),
            $this->line(80.0, 1, productId: 5, variantId: 12),
        ];

        $allocator = BogoBasketAllocator::forBasket(
            $this->rule(['buyQty' => 1, 'freeQty' => 1]),
            $lines
        );

        $this->assertSame(1, $allocator->freeUnits());
        $this->assertSame(80.0, $allocator->total());
    }

    public function test_the_same_variant_only_narrowing_refuses_that_basket(): void
    {
        /*
         * THE SAME BASKET AND THE SAME RULE, one setting apart: this is what makes the case above a
         * measurement of the SCOPE rather than of the pooling happening to work.
         */
        $lines = [
            $this->line(120.0, 1, productId: 5, variantId: 11),
            $this->line(80.0, 1, productId: 5, variantId: 12),
        ];

        $allocator = BogoBasketAllocator::forBasket(
            $this->rule(['buyQty' => 1, 'freeQty' => 1, 'scope' => BogoRule::SCOPE_VARIANT]),
            $lines
        );

        $this->assertSame(0.0, $allocator->total(),
            'the same-variant-only narrowing pooled two different variants');

        // And it still works WITHIN one variant, so the narrowing is a narrowing and not an off
        // switch.
        $sameVariant = BogoBasketAllocator::forBasket(
            $this->rule(['buyQty' => 1, 'freeQty' => 1, 'scope' => BogoRule::SCOPE_VARIANT]),
            [$this->line(200.0, 2, productId: 5, variantId: 11)]
        );

        $this->assertSame(100.0, $sameVariant->total());
    }

    public function test_the_default_scope_does_not_pool_across_products(): void
    {
        /*
         * POLICY DECISION 5. "Buy two shirts, get one free" is what a merchant means; pooling across
         * unrelated products gives away the cheapest thing in a basket for buying two of something
         * else. The basket-wide widening exists and is never the default — both directions here.
         */
        $lines = [
            $this->line(120.0, 1, productId: 5),
            $this->line(80.0, 1, productId: 6),
        ];

        $this->assertSame(0.0, BogoBasketAllocator::forBasket(
            $this->rule(['buyQty' => 1, 'freeQty' => 1]),
            $lines
        )->total(), 'the product scope pooled two different products');

        $this->assertSame(80.0, BogoBasketAllocator::forBasket(
            $this->rule(['buyQty' => 1, 'freeQty' => 1, 'scope' => BogoRule::SCOPE_BASKET]),
            $lines
        )->total(), 'the basket-wide scope did not pool them');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The cap, which is the merchant's cost control
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_cap_limits_how_many_units_are_given_away(): void
    {
        $lines = [];

        foreach ([10.0, 20.0, 30.0, 40.0, 50.0, 60.0, 70.0, 80.0, 90.0, 100.0] as $price) {
            $lines[] = $this->line($price);
        }

        $uncapped = BogoBasketAllocator::forBasket(
            $this->rule(['buyQty' => 1, 'freeQty' => 1, 'maxFreeUnits' => 100]),
            $lines
        );

        $this->assertSame(5, $uncapped->freeUnits(), 'ten units are five groups of two');
        $this->assertSame(150.0, $uncapped->total(), '10 + 20 + 30 + 40 + 50');

        $capped = BogoBasketAllocator::forBasket(
            $this->rule(['buyQty' => 1, 'freeQty' => 1, 'maxFreeUnits' => 2]),
            $lines
        );

        $this->assertSame(2, $capped->freeUnits());
        $this->assertSame(30.0, $capped->total(),
            'the cap awards the CHEAPEST candidates, which is the least-cost reading for the '
            . 'merchant and is stated in the allocator rather than left to a pool order');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Lines that are not money
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_line_with_no_quantity_or_no_price_is_not_a_qualifying_unit(): void
    {
        /*
         * A ZERO-PRICED UNIT WOULD BE A FREE QUALIFIER: three of them would earn a real free unit
         * from a basket the shopper paid nothing extra for. A zero quantity would be a unit that
         * does not exist. Both are reachable — `carts.qty` and a 0.00 line price are both ordinary
         * data — so both are skipped rather than trusted.
         */
        $lines = [
            $this->line(0.0, 5),
            $this->line(-10.0, 1),
            $this->line(100.0, 0),
            $this->line(120.0),
            $this->line(80.0),
        ];

        $allocator = BogoBasketAllocator::forBasket($this->rule(), $lines);

        $this->assertSame(0.0, $allocator->total(),
            'a zero-priced, negative or quantity-less line was counted toward a group');

        // The two real units become three with one more, and then it pays.
        $lines[] = $this->line(100.0);

        $this->assertSame(80.0, BogoBasketAllocator::forBasket($this->rule(), $lines)->total());
    }
}
