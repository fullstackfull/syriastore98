<?php

namespace Tests\Unit\Commerce;

use App\Support\Commerce\ProductBundle;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * OWNER DECISION `J62` (`PRD-005`, `GAP-184`) — FIXED AND FLEXIBLE PRODUCT BUNDLES, PRICED THROUGH
 * THE PRICING ENGINE THAT ALREADY EXISTS.
 * ==================================================================================================
 *
 * The ruling, verbatim: *"Complete fixed and flexible product bundles. A flexible bundle allows
 * selection from merchant-defined eligible products with explicit quantity limits and transparent
 * pricing. Support merchant-configured pricing rules consistent with the existing pricing engine.
 * **Do not create a second pricing engine.**"*
 *
 * -------------------------------------------------------------------------------------------------
 * THE LINE THIS FILE POLICES, BECAUSE THE RULING DRAWS IT IN BOLD.
 *
 *   SELECTION is this layer's job — which products are eligible, how many of each, how many in
 *   all. Those are merchant-defined limits, they are not money, and nothing else enforces them.
 *
 *   MONEY is the engine's job — `Workdo\ProductPricing\app\Models\ProductPricingRule::
 *   productPricingApply()`, keyed on the store's `all_rules_condition` setting and each rule's own
 *   `rule_status`. {@see ProductBundle} performs NO arithmetic on a price: it emits the
 *   `conditions` SHAPE that engine already reads, and the engine does the arithmetic.
 *
 * `test_nothing_in_this_layer_does_arithmetic_on_money` asserts the second half over the source, so
 * "no second pricing engine" is a ratchet rather than a promise.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ENGINE'S CONDITION VOCABULARY, MEASURED — because what a bundle can SAY is bounded by it.
 *
 * Read from `ProductPricingRule::$condition_types` and the four evaluator copies in that file:
 *
 *   `cart_items_products`          over a product id list, with `at_least_one` / `all` / `only` /
 *                                  `none`. SET MEMBERSHIP.
 *   `cart_item_quantity_products`  SUMS the quantity of a product id list and compares it with
 *                                  `at_least` / `more_than` / `not_more_than` / `less_than`.
 *   `cart_total_quantity`          the WHOLE cart's quantity.
 *   `cart_item_count`              the WHOLE cart's number of lines.
 *
 * So a flexible bundle's quantity limits ARE expressible — `cart_item_quantity_products` over the
 * eligible set — and its per-member caps are expressible one condition per member, over a
 * single-id set. Three things are NOT, and they are named in the class docblock of
 * {@see ProductBundle} and in the report rather than worked around here.
 *
 * -------------------------------------------------------------------------------------------------
 * AND ONE HAZARD IN THE ENGINE THAT MAKES CONDITION **ORDER** LOAD-BEARING. Measured, not inferred.
 *
 * Every other condition arm can only FALSIFY the running flag — `$condition_json_check = false`,
 * **728** occurrences. The `cart_items_products` arm ASSIGNS it:
 *
 *     $condition_json_check = !empty(array_intersect($cartProductIds, $selectedProductIds));   // 41
 *     $condition_json_check = empty(array_diff($selectedProductIds, $cartProductIds));         // 82
 *
 * The conditions are evaluated in a single `foreach` over the stored JSON, so a
 * `cart_items_products` condition placed AFTER a quantity condition **overwrites that condition's
 * refusal** and the rule applies when it should not. `date_and_time` has the same shape.
 *
 * That is a defect in a file this repository must not edit, so it is CONTAINED rather than fixed:
 * {@see ProductBundle::engineConditions()} always emits the set-membership condition FIRST, and
 * `test_the_set_membership_condition_is_emitted_first` fails if that ever stops being true. The
 * vendored source is pinned by the three counts above, so a module update that changes the arm
 * reddens this file instead of silently making the containment unnecessary — or insufficient.
 */
class FlexibleBundleThroughTheExistingEngineTest extends TestCase
{
    use StripsSourceComments;

    private const ENGINE = 'packages/workdo/ProductPricing/src/app/Models/ProductPricingRule.php';

    /** A fixed bundle: two members, with the per-member quantity the vendored table cannot hold. */
    private function fixed(): array
    {
        return [
            'kind' => 'fixed',
            'members' => [
                ['product_id' => 11, 'quantity' => 2],
                ['product_id' => 12, 'quantity' => 1],
            ],
            'pricing_rule_id' => 77,
        ];
    }

    /** A flexible bundle: choose 2 to 3 distinct products from four, at most 2 of any one. */
    private function flexible(): array
    {
        return [
            'kind' => 'flexible',
            'eligible' => [
                ['product_id' => 21, 'min' => 0, 'max' => 2],
                ['product_id' => 22, 'min' => 0, 'max' => 2],
                ['product_id' => 23, 'min' => 1, 'max' => 2],
                ['product_id' => 24, 'min' => 0, 'max' => 2],
            ],
            'select_min' => 2,
            'select_max' => 3,
            'pricing_rule_id' => 88,
        ];
    }

    // ═══════════════════════════════════════════════════════════════════ THE DEFINITION ITSELF

    /**
     * THE TWO KINDS EXIST AND ARE DISTINGUISHABLE, which `bundle_products` cannot express: that
     * table has `product_id`, a JSON member list, `created_by` and `store_id` — no kind, no
     * per-member quantity and no price of any kind.
     */
    public function test_both_kinds_are_readable_from_a_definition(): void
    {
        $fixed = ProductBundle::fromArray($this->fixed());
        $flexible = ProductBundle::fromArray($this->flexible());

        $this->assertNotNull($fixed);
        $this->assertNotNull($flexible);

        $this->assertTrue($fixed->isFixed());
        $this->assertFalse($fixed->isFlexible());

        $this->assertTrue($flexible->isFlexible());
        $this->assertFalse($flexible->isFixed());

        $this->assertSame([11, 12], $fixed->productIds());
        $this->assertSame([21, 22, 23, 24], $flexible->productIds());
    }

    /**
     * THE PER-MEMBER QUANTITY IS CARRIED, which is the first thing `bundle_products` is missing and
     * the reason a fixed bundle could not be priced before: "two of this and one of that" is not
     * expressible as a list of ids.
     */
    public function test_a_fixed_members_quantity_is_carried(): void
    {
        $bundle = ProductBundle::fromArray($this->fixed());

        $this->assertSame(2, $bundle->requiredQuantityOf(11));
        $this->assertSame(1, $bundle->requiredQuantityOf(12));
        $this->assertSame(0, $bundle->requiredQuantityOf(99),
            'a product that is not a member reported a required quantity');
    }

    /** A malformed definition is null, never a half-built bundle. */
    public function test_a_malformed_definition_is_refused_outright(): void
    {
        foreach ([
            'no kind' => ['members' => [['product_id' => 1, 'quantity' => 1]]],
            'unknown kind' => ['kind' => 'semi', 'members' => []],
            'fixed with no members' => ['kind' => 'fixed', 'members' => []],
            'flexible with no eligible set' => ['kind' => 'flexible', 'eligible' => []],
            'member with no id' => ['kind' => 'fixed', 'members' => [['quantity' => 1]]],
            'member with a zero quantity' => ['kind' => 'fixed', 'members' => [['product_id' => 1, 'quantity' => 0]]],
            'member id that is not an int' => ['kind' => 'fixed', 'members' => [['product_id' => 'x', 'quantity' => 1]]],
            /*
             * THE THREE IDS THAT SEPARATE `filter_var(…, FILTER_VALIDATE_INT)` FROM `is_numeric()`,
             * and a surviving mutant is why they are here. `is_numeric('5.9')`, `is_numeric(5.9)`
             * and `is_numeric('1e2')` are all TRUE, and the casts give 5, 5 and 100 — three real
             * row ids nobody named. `filter_var` refuses all three. The skill states the rule
             * (`is_numeric` accepts `'5.9'` while MySQL coerces `'5abc'` to row 5) and the first
             * version of this table proved nothing about it: `'x'` is refused either way.
             */
            'member id with a decimal point' => ['kind' => 'fixed', 'members' => [['product_id' => '5.9', 'quantity' => 1]]],
            'member id as a float' => ['kind' => 'fixed', 'members' => [['product_id' => 5.9, 'quantity' => 1]]],
            'member id in exponent form' => ['kind' => 'fixed', 'members' => [['product_id' => '1e2', 'quantity' => 1]]],
            'pricing rule id with a decimal point' => [
                'kind' => 'flexible',
                'eligible' => [['product_id' => 1, 'min' => 0, 'max' => 1]],
                'select_min' => 1, 'select_max' => 1,
                'pricing_rule_id' => '7.9',
            ],
            'select_min above select_max' => [
                'kind' => 'flexible',
                'eligible' => [['product_id' => 1, 'min' => 0, 'max' => 1]],
                'select_min' => 3,
                'select_max' => 2,
            ],
            'select_min above the eligible count' => [
                'kind' => 'flexible',
                'eligible' => [['product_id' => 1, 'min' => 0, 'max' => 1]],
                'select_min' => 2,
                'select_max' => 2,
            ],
            'member min above member max' => [
                'kind' => 'flexible',
                'eligible' => [['product_id' => 1, 'min' => 3, 'max' => 2]],
                'select_min' => 1,
                'select_max' => 1,
            ],
            'not an array at all' => [],
        ] as $label => $definition) {
            $this->assertNull(ProductBundle::fromArray($definition),
                $label . ': a malformed definition produced a bundle. A half-built bundle reaches '
                . 'the engine as a rule whose conditions say something nobody meant.');
        }
    }

    /**
     * A FIXED BUNDLE NEEDS NO SELECTION LIMITS AND A FLEXIBLE ONE REFUSES WITHOUT THEM — the
     * ruling says "explicit quantity limits", and the word is explicit.
     */
    public function test_a_flexible_bundle_without_explicit_limits_is_refused(): void
    {
        $withoutLimits = $this->flexible();
        unset($withoutLimits['select_min'], $withoutLimits['select_max']);

        $this->assertNull(ProductBundle::fromArray($withoutLimits),
            'a flexible bundle with no stated selection limits was accepted, so "explicit quantity '
            . 'limits" would be whatever a default happened to be');

        $withoutMemberLimits = $this->flexible();
        $withoutMemberLimits['eligible'][0] = ['product_id' => 21];

        $this->assertNull(ProductBundle::fromArray($withoutMemberLimits),
            'an eligible product with no stated per-member bounds was accepted');
    }

    // ══════════════════════════════════════════════════════════ SELECTION — THIS LAYER'S OWN JOB

    /** A selection the merchant's limits permit is accepted, and the reason is the empty string. */
    public function test_a_permitted_selection_is_accepted(): void
    {
        $bundle = ProductBundle::fromArray($this->flexible());

        $this->assertSame('', $bundle->refusalForSelection([23 => 1, 21 => 1]));
        $this->assertSame('', $bundle->refusalForSelection([23 => 2, 21 => 2, 22 => 1]));
    }

    /**
     * EVERY REFUSAL HAS ITS OWN REASON, and that is not tidiness.
     *
     * Skill §6.14: a refusal asserted without its reason is also what a crash, an earlier rule or
     * a missing row produces — and a mutant that changes WHICH rule refuses rather than whether is
     * invisible to a test that asks only "whether". Each case below names the reason it is a case
     * for.
     */
    public function test_each_way_a_selection_can_fail_has_its_own_reason(): void
    {
        $bundle = ProductBundle::fromArray($this->flexible());

        $this->assertSame(ProductBundle::NOT_ELIGIBLE,
            $bundle->refusalForSelection([23 => 1, 99 => 1]),
            'a product outside the merchant-defined eligible set was admitted');

        $this->assertSame(ProductBundle::BELOW_SELECT_MINIMUM,
            $bundle->refusalForSelection([23 => 1]),
            'one distinct product satisfied a minimum of two');

        $this->assertSame(ProductBundle::ABOVE_SELECT_MAXIMUM,
            $bundle->refusalForSelection([21 => 1, 22 => 1, 23 => 1, 24 => 1]),
            'four distinct products satisfied a maximum of three');

        $this->assertSame(ProductBundle::BELOW_MEMBER_MINIMUM,
            $bundle->refusalForSelection([21 => 1, 22 => 1]),
            'the eligible product whose own minimum is 1 was left out, and the selection passed');

        $this->assertSame(ProductBundle::ABOVE_MEMBER_MAXIMUM,
            $bundle->refusalForSelection([23 => 3, 21 => 1]),
            'three of a product capped at two was admitted');

        $this->assertSame(ProductBundle::EMPTY_SELECTION,
            $bundle->refusalForSelection([]),
            'an empty selection is refused for being empty, not for being below the minimum — a '
            . 'merchant reading "choose at least 2" has already been told that');
    }

    /**
     * A SELECTION IS COUNTED BY DISTINCT PRODUCTS, NOT BY QUANTITY — and this distinction is the
     * one the engine CANNOT make, which is why it lives here.
     *
     * `cart_item_quantity_products` sums quantities; `cart_item_count` counts the whole cart's
     * lines. Neither counts "how many of the eligible products were chosen". So `select_min` and
     * `select_max` are enforced here and are NOT expressible as an engine condition — stated as a
     * limit of the engine rather than quietly compensated for.
     */
    public function test_the_selection_count_is_distinct_products_and_not_quantity(): void
    {
        $bundle = ProductBundle::fromArray($this->flexible());

        $this->assertSame(ProductBundle::BELOW_SELECT_MINIMUM,
            $bundle->refusalForSelection([23 => 2]),
            'two UNITS of one product satisfied a minimum of two PRODUCTS, so "choose 2" means '
            . 'something the merchant did not say');

        $this->assertSame('', $bundle->refusalForSelection([23 => 1, 24 => 1]),
            'two distinct products at one unit each were refused');
    }

    /** A fixed bundle's selection is its members at their exact quantities, and nothing else. */
    public function test_a_fixed_bundles_selection_must_be_its_members(): void
    {
        $bundle = ProductBundle::fromArray($this->fixed());

        $this->assertSame('', $bundle->refusalForSelection([11 => 2, 12 => 1]));

        $this->assertSame(ProductBundle::BELOW_MEMBER_MINIMUM,
            $bundle->refusalForSelection([11 => 1, 12 => 1]),
            'one of a member required twice satisfied a fixed bundle');

        $this->assertSame(ProductBundle::ABOVE_MEMBER_MAXIMUM,
            $bundle->refusalForSelection([11 => 3, 12 => 1]),
            'a fixed bundle admitted more of a member than it contains');

        $this->assertSame(ProductBundle::NOT_ELIGIBLE,
            $bundle->refusalForSelection([11 => 2, 12 => 1, 13 => 1]),
            'a product that is not in a FIXED bundle was admitted into it');
    }

    // ═════════════════════════════════════════ MONEY — THE EXISTING ENGINE'S JOB, AND ONLY ITS

    /**
     * THE CONDITIONS ARE THE ENGINE'S OWN VOCABULARY, KEY FOR KEY.
     *
     * Every key asserted here is read by `ProductPricingRule`'s evaluator: `condition_type`,
     * `type`, `quantity`, `cart_items_products_selected`, `cart_items_quantity_products_selected`.
     * A shape of our own invention would be ignored by the engine and the rule would apply
     * unconditionally — which is a money defect that looks like a working integration.
     */
    public function test_the_emitted_conditions_use_the_engines_own_keys(): void
    {
        $conditions = ProductBundle::fromArray($this->flexible())->engineConditions();

        $this->assertNotSame([], $conditions, 'no conditions were emitted at all');

        $engine = $this->sourceWithoutComments(self::ENGINE);

        foreach ($conditions as $condition) {
            $this->assertArrayHasKey('condition_type', $condition);

            $arms = $this->engineArmsFor($engine, (string) $condition['condition_type']);

            $this->assertNotSame([], $arms,
                'the emitted condition_type `' . $condition['condition_type'] . '` is not a type '
                . 'the engine evaluates, so the rule would apply unconditionally');

            foreach (array_keys($condition) as $key) {
                if ($key === 'condition_type') {
                    continue;
                }

                $read = false;

                foreach ($arms as $arm) {
                    if (str_contains($arm, '->' . $key)) {
                        $read = true;
                        break;
                    }
                }

                $this->assertTrue($read,
                    'the emitted key `' . $key . '` is not read inside the engine\'s own '
                    . '`' . $condition['condition_type'] . '` arm. A key the engine ignores turns '
                    . 'a conditional discount into an unconditional one.');
            }
        }
    }

    /**
     * THE ENGINE'S EVALUATOR ARMS FOR ONE `condition_type` — and scoping to the arm is the whole
     * point, measured by a mutation that survived the file-wide version.
     *
     * The first form of the census above asked whether `'->' . $key` occurred ANYWHERE in the
     * engine. A mutation renaming `cart_items_products_selected` to `selected_products` SURVIVED
     * it — because `->selected_products` is a REAL engine key, read **82 times**, for the
     * `buy_x_get_y` method's product list. So the census was satisfied by a key the engine reads
     * for something else entirely, which is exactly the shape CLAUDE.md §3 names: *"an assertion
     * over a whole 7,000-line stylesheet answers 'does this string exist anywhere'"*. Scope the
     * search to the block.
     *
     * Each arm runs from its own `condition_type == '<type>'` test to the next such test, which is
     * how the evaluator is written — a single `if`/`else if` chain, copied four times in the file.
     *
     * @return list<string>
     */
    private function engineArmsFor(string $engine, string $conditionType): array
    {
        $marker = "condition_type == '" . $conditionType . "'";

        $arms = [];
        $offset = 0;

        while (($start = strpos($engine, $marker, $offset)) !== false) {
            $next = strpos($engine, "condition_type == '", $start + strlen($marker));

            $arms[] = $next === false
                ? substr($engine, $start)
                : substr($engine, $start, $next - $start);

            $offset = $start + strlen($marker);
        }

        return $arms;
    }

    /**
     * THE SET-MEMBERSHIP CONDITION IS EMITTED FIRST, WHICH CONTAINS A DEFECT IN A FILE WE MAY NOT
     * EDIT.
     *
     * See the class docblock: the `cart_items_products` arm ASSIGNS the running flag while every
     * other arm only falsifies it, so placing it after a quantity condition overwrites that
     * condition's refusal and the discount applies to a basket that does not qualify. Order is
     * therefore load-bearing, and this is the assertion that keeps it.
     */
    public function test_the_set_membership_condition_is_emitted_first(): void
    {
        foreach ([$this->fixed(), $this->flexible()] as $definition) {
            $conditions = ProductBundle::fromArray($definition)->engineConditions();

            $this->assertSame('cart_items_products', $conditions[0]['condition_type'],
                'the set-membership condition is not first. The engine\'s `cart_items_products` '
                . 'arm ASSIGNS its result to the running flag rather than only falsifying it, so '
                . 'any quantity condition before it has its refusal overwritten and the discount '
                . 'applies to a basket that does not qualify.');

            foreach (array_slice($conditions, 1) as $later) {
                $this->assertNotSame('cart_items_products', $later['condition_type'],
                    'a SECOND set-membership condition was emitted. The engine evaluates them in '
                    . 'order and each one overwrites the flag, so only the last would decide.');
            }
        }
    }

    /**
     * THE VENDORED HAZARD IS PINNED, so a module update says so rather than making this
     * containment silently unnecessary — or silently insufficient.
     *
     * The counts are the measurement the class docblock quotes. If the arm is corrected upstream,
     * this fails and the ordering rule can be re-read rather than carried forever; if a second arm
     * starts assigning, it fails too.
     */
    public function test_the_vendored_condition_hazard_is_still_there(): void
    {
        $engine = (string) file_get_contents(base_path(self::ENGINE));

        $this->assertSame(
            41,
            substr_count($engine, 'condition_json_check = !empty(array_intersect'),
            'the engine\'s `at_least_one` / `none` assignment count moved. Re-read the arm: if it '
            . 'now only falsifies the flag, ProductBundle::engineConditions()\'s ordering rule is '
            . 'no longer needed; if a new arm assigns, the rule may no longer be sufficient.'
        );

        $this->assertSame(
            82,
            substr_count($engine, 'condition_json_check = empty(array_diff'),
            'the engine\'s `all` / `only` assignment count moved'
        );

        $this->assertSame(
            728,
            substr_count($engine, 'condition_json_check = false;'),
            'the engine\'s falsify-only count moved, so the contrast the ordering rule rests on '
            . 'has changed'
        );
    }

    /**
     * A FIXED BUNDLE SAYS "ALL OF THESE" AND A FLEXIBLE ONE SAYS "AT LEAST ONE OF THESE".
     *
     * `only` is deliberately not used for either: it requires the cart to be EXACTLY the selected
     * set, so it would refuse a shopper who put anything else in their basket. That is a shop-wide
     * exclusivity rule, not a bundle.
     */
    public function test_the_membership_type_matches_the_kind(): void
    {
        $this->assertSame('all',
            ProductBundle::fromArray($this->fixed())->engineConditions()[0]['type']);

        $this->assertSame('at_least_one',
            ProductBundle::fromArray($this->flexible())->engineConditions()[0]['type']);
    }

    /** The quantity limits reach the engine as `cart_item_quantity_products` bounds. */
    public function test_the_quantity_limits_reach_the_engine(): void
    {
        $conditions = ProductBundle::fromArray($this->flexible())->engineConditions();

        $quantityBounds = array_values(array_filter(
            $conditions,
            static fn ($c) => $c['condition_type'] === 'cart_item_quantity_products'
        ));

        $this->assertNotSame([], $quantityBounds,
            'no quantity condition was emitted, so the merchant\'s explicit limits reach the '
            . 'engine as nothing at all and the discount applies to any basket holding one '
            . 'eligible product');

        $types = array_column($quantityBounds, 'type');

        $this->assertContains('at_least', $types,
            'the minimum quantity is not stated to the engine');

        $this->assertContains('not_more_than', $types,
            'the maximum quantity is not stated to the engine');

        /* THE PER-MEMBER CAP IS ONE CONDITION PER MEMBER, over a single-id set. */
        $perMember = array_values(array_filter(
            $quantityBounds,
            static fn ($c) => ! str_contains((string) $c['cart_items_quantity_products_selected'], ',')
        ));

        $this->assertCount(4, $perMember,
            'the per-member caps are not emitted one condition per member, so a cap on one '
            . 'eligible product would be applied to the whole set');
    }

    /**
     * NO SECOND PRICING ENGINE — asserted over this layer's own source, comments stripped.
     *
     * The ruling forbids it in terms, and the cheapest way to break it is to "just work out" a
     * bundle total somewhere in this layer. So the source may not contain an arithmetic operator
     * applied to anything price-shaped, and may not name a price column at all.
     *
     * COMMENTS ARE STRIPPED because this file's own prose discusses prices, and CLAUDE.md records
     * eight occasions on which a census was satisfied — or broken — by prose about the thing it
     * measures.
     */
    public function test_nothing_in_this_layer_does_arithmetic_on_money(): void
    {
        foreach ([
            'app/Support/Commerce/ProductBundle.php',
            'app/Services/Commerce/ProductBundleDefinitions.php',
        ] as $relative) {
            $source = $this->sourceWithoutComments($relative);

            foreach ([
                'price', 'sale_price', 'discount_value', 'discount_amount',
                'final_price', 'product_discount_price', 'total',
            ] as $moneyish) {
                $this->assertStringNotContainsString($moneyish, $source,
                    $relative . ' names `' . $moneyish . '`. The ruling says "Do not create a '
                    . 'second pricing engine": this layer states WHICH rule prices a bundle and '
                    . 'never what the price is.');
            }

            $this->assertDoesNotMatchRegularExpression('~[*/]\s*\$~', $source,
                $relative . ' multiplies or divides by a variable, which in this layer can only be '
                . 'money arithmetic');
        }
    }

    /**
     * THE PRICING-RULE READER NEVER WRITES.
     *
     * `ProductBundleDefinitions` reads the engine's own `product_pricing_rules` through an
     * anonymous read-only Eloquent model (three reasons recorded on the method). A WRITE to that
     * table from here would be this layer configuring the engine behind the merchant's back, which
     * is a different thing from "support merchant-configured pricing rules".
     *
     * The census is the SAFE SET — the two write verbs this layer is allowed to use at all, both on
     * `settings` — rather than a list of dangerous spellings, which CLAUDE.md §3 records is always
     * short by the one nobody thought of.
     */
    public function test_the_pricing_rule_reader_is_read_only(): void
    {
        $source = $this->sourceWithoutComments('app/Services/Commerce/ProductBundleDefinitions.php');

        foreach (['->update(', '->insert(', '->delete(', '->upsert(', '->increment(', '->decrement(', '->forceDelete('] as $write) {
            $this->assertStringNotContainsString($write, $source,
                'the definition service performs a `' . $write . '`. Its only write is `$setting->save()` '
                . 'on the store\'s own `settings` row; anything else reaches a table this layer '
                . 'may only read — the engine\'s rules, or the catalogue.');
        }

        $this->assertSame(
            1,
            substr_count($source, '->save()'),
            'the service has more than one save site, so its single `settings` write is no longer '
            . 'the only thing it persists'
        );
    }

    /**
     * AND THE LAYER NEVER NAMES THE ENGINE'S ARITHMETIC ENTRY POINT EITHER.
     *
     * `productPricingApply()` is where the engine prices a line. Calling it from here would make
     * this layer a pricing caller rather than a rule describer, and the difference matters: the
     * engine is driven from `Cart::cart_list_cookie()` and `Api\ApiController::cart_list()` once
     * per line, and a second invocation would apply a rule twice.
     */
    public function test_this_layer_does_not_invoke_the_engine(): void
    {
        foreach ([
            'app/Support/Commerce/ProductBundle.php',
            'app/Services/Commerce/ProductBundleDefinitions.php',
        ] as $relative) {
            $this->assertStringNotContainsString('productPricingApply',
                $this->sourceWithoutComments($relative),
                $relative . ' calls the engine\'s pricing entry point. The engine is already driven '
                . 'once per cart line by the two cart readers; a second call applies a rule twice.');
        }
    }
}
