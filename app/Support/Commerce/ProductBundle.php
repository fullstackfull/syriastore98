<?php

namespace App\Support\Commerce;

/**
 * OWNER DECISION `J62` (`PRD-005`, `GAP-184`) — A FIXED OR FLEXIBLE BUNDLE'S DEFINITION, ITS
 * SELECTION LIMITS, AND THE CONDITION SHAPE THE EXISTING PRICING ENGINE ALREADY READS.
 * =================================================================================================
 *
 * The ruling, verbatim: *"Complete fixed and flexible product bundles. A flexible bundle allows
 * selection from merchant-defined eligible products with explicit quantity limits and transparent
 * pricing. Support merchant-configured pricing rules consistent with the existing pricing engine.
 * **Do not create a second pricing engine.**"*
 *
 * -------------------------------------------------------------------------------------------------
 * THE ONE LINE THIS CLASS IS BUILT AROUND
 * -------------------------------------------------------------------------------------------------
 *
 *   SELECTION is here. Which products are eligible, how many of each, how many in all — merchant
 *   limits, not money, and nothing else in the platform enforces them.
 *
 *   MONEY IS NOT HERE AND NEVER IS. This class emits the `conditions` SHAPE that
 *   `Workdo\ProductPricing\app\Models\ProductPricingRule::productPricingApply()` already reads, and
 *   that engine does every arithmetic step. There is no price, no discount and no multiplication
 *   anywhere below, and `FlexibleBundleThroughTheExistingEngineTest` asserts that over this file's
 *   own source with comments stripped — so "no second pricing engine" is a ratchet and not a
 *   promise.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS THERE BEFORE, MEASURED
 * -------------------------------------------------------------------------------------------------
 *
 * `packages/workdo/BundleProduct`'s `bundle_products` table is `product_id`, a JSON list of member
 * ids, `created_by` and `store_id`. **No kind, no per-member quantity, and no price of any kind** —
 * so "two of this and one of that" was not expressible, and neither was "choose three of these
 * eight". And its only storefront surface is `ViewComposer::boot()`, which pushes
 * `bundle_product_slider.blade.php`: a **swiper of product cards** on the product-detail page.
 *
 * SO THE VENDORED "BUNDLE" IS A RECOMMENDATION STRIP, NOT A SELLABLE BUNDLE — no bundle line item,
 * no bundle price, no quantity, nothing at checkout. That is recorded here because the Phase 04
 * traceability row's *"the fixed half exists"* is a claim about the definition table and its
 * ownership guards, and a reader could take it for a working bundle.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ENGINE'S CONDITION VOCABULARY, AND THE THREE THINGS IT CANNOT SAY
 * -------------------------------------------------------------------------------------------------
 *
 * Read from `ProductPricingRule::$condition_types` and its four evaluator copies:
 *
 *   `cart_items_products`          set membership over a product id list — `at_least_one` / `all` /
 *                                  `only` / `none`.
 *   `cart_item_quantity_products`  SUMS the quantity of a product id list and bounds it with
 *                                  `at_least` / `more_than` / `not_more_than` / `less_than`.
 *   `cart_total_quantity`          the WHOLE cart's quantity.
 *   `cart_item_count`              the WHOLE cart's line count.
 *
 * NOT EXPRESSIBLE, and each is a finding rather than something worked around:
 *
 *   1. **"How many of the eligible products were chosen."** `cart_item_quantity_products` sums
 *      QUANTITIES and `cart_item_count` counts the WHOLE cart's lines; neither counts distinct
 *      products within a set. So `select_min` / `select_max` are enforced by
 *      {@see refusalForSelection()} and are stated to the engine only as the quantity bounds they
 *      imply. A basket of two units of ONE eligible product satisfies the engine's quantity
 *      condition for "at least 2" and is refused here.
 *   2. **A single total for a flexible bundle.** `discount_type => 'fixed_price'` is applied PER
 *      UNIT — the engine's own arm computes `final_price = discount_value * qty` — so "any three
 *      for 99" cannot be stated. "33 each once you take at least three of these" can, and is a
 *      different offer. A FIXED bundle has no such limit, because the bundle is itself a product
 *      and its own `products.price` is the total.
 *   3. **A bundle as one cart line.** `carts` has no bundle grouping column, and the engine prices
 *      lines. A bundle is therefore a set of separately-discounted lines, which is also why
 *      nothing here writes a cart row.
 *
 * -------------------------------------------------------------------------------------------------
 * AND ONE DEFECT IN THE ENGINE THAT MAKES CONDITION **ORDER** LOAD-BEARING
 * -------------------------------------------------------------------------------------------------
 *
 * Measured in `ProductPricingRule`: every condition arm falsifies the running flag —
 * `$condition_json_check = false`, **728** occurrences — except `cart_items_products`, which
 * ASSIGNS it:
 *
 *     $condition_json_check = !empty(array_intersect($cartProductIds, $selectedProductIds));   // 41
 *     $condition_json_check = empty(array_diff($selectedProductIds, $cartProductIds));         // 82
 *
 * The arms run in one `foreach` over the stored JSON, so a `cart_items_products` condition placed
 * AFTER a quantity condition **overwrites that condition's refusal** and the discount applies to a
 * basket that does not qualify. `date_and_time` has the same shape.
 *
 * That file must not be edited, so the defect is CONTAINED here: {@see engineConditions()} always
 * emits the set-membership condition FIRST and never emits a second one. The vendored counts above
 * are pinned by a test, so an upstream correction reddens it and the rule can be re-read rather
 * than carried forever.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SHAPE OF A DEFINITION
 * -------------------------------------------------------------------------------------------------
 *
 *     ['kind' => 'fixed',
 *      'members' => [['product_id' => 11, 'quantity' => 2], …],
 *      'pricing_rule_id' => 77]
 *
 *     ['kind' => 'flexible',
 *      'eligible' => [['product_id' => 21, 'min' => 0, 'max' => 2], …],
 *      'select_min' => 2, 'select_max' => 3,
 *      'pricing_rule_id' => 88]
 *
 * `pricing_rule_id` names a row in the engine's own `product_pricing_rules`; this class never reads
 * it. {@see \App\Services\Commerce\ProductBundleDefinitions::pricingRuleFor()} resolves it, with a
 * store predicate, and refuses a rule belonging to another tenant.
 *
 * EVERY LIMIT IS EXPLICIT AND NOTHING DEFAULTS. {@see fromArray()} returns **null** rather than
 * filling in a bound, because the ruling's word is *explicit* and a default would make "choose
 * three" mean whatever the default happened to be.
 */
final class ProductBundle
{
    public const FIXED = 'fixed';

    public const FLEXIBLE = 'flexible';

    /** A product that is not in the bundle's eligible set at all. */
    public const NOT_ELIGIBLE = 'not_eligible';

    /** Nothing was chosen. Distinguished from "below the minimum" on purpose. */
    public const EMPTY_SELECTION = 'empty_selection';

    public const BELOW_SELECT_MINIMUM = 'below_select_minimum';

    public const ABOVE_SELECT_MAXIMUM = 'above_select_maximum';

    public const BELOW_MEMBER_MINIMUM = 'below_member_minimum';

    public const ABOVE_MEMBER_MAXIMUM = 'above_member_maximum';

    /**
     * @param  array<int, array{min:int,max:int}>  $bounds  product id => its own bounds
     */
    private function __construct(
        private readonly string $kind,
        private readonly array $bounds,
        private readonly int $selectMin,
        private readonly int $selectMax,
        private readonly ?int $pricingRuleId,
    ) {
    }

    /**
     * A definition, or null.
     *
     * NULL AND NOT AN EXCEPTION: a definition is merchant data read back out of storage, so a
     * malformed one is an ordinary state rather than a programming error, and every caller has
     * somewhere sensible to go when there is no bundle. An exception here would turn a bad stored
     * row into a 500 on a storefront product page.
     *
     * @param  array<string, mixed>  $definition
     */
    public static function fromArray(array $definition): ?self
    {
        $kind = $definition['kind'] ?? null;

        if ($kind === self::FIXED) {
            return self::fixedFrom($definition);
        }

        if ($kind === self::FLEXIBLE) {
            return self::flexibleFrom($definition);
        }

        return null;
    }

    /**
     * A FIXED bundle: every member at exactly its stated quantity.
     *
     * The bounds are `min = max = quantity`, which is what makes a fixed bundle a special case of
     * the same selection check rather than a second code path. One checker, two kinds.
     *
     * @param  array<string, mixed>  $definition
     */
    private static function fixedFrom(array $definition): ?self
    {
        $members = $definition['members'] ?? null;

        if (! is_array($members) || $members === []) {
            return null;
        }

        $bounds = [];

        foreach ($members as $member) {
            if (! is_array($member)) {
                return null;
            }

            $id = self::identifier($member['product_id'] ?? null);
            $quantity = self::quantity($member['quantity'] ?? null);

            if ($id === null || $quantity === null || $quantity < 1) {
                return null;
            }

            $bounds[$id] = ['min' => $quantity, 'max' => $quantity];
        }

        $rule = self::pricingRuleIn($definition);

        if ($rule === false) {
            return null;
        }

        $count = count($bounds);

        return new self(self::FIXED, $bounds, $count, $count, $rule);
    }

    /**
     * A FLEXIBLE bundle: a merchant-defined eligible set, per-member bounds, and explicit
     * selection limits.
     *
     * @param  array<string, mixed>  $definition
     */
    private static function flexibleFrom(array $definition): ?self
    {
        $eligible = $definition['eligible'] ?? null;

        if (! is_array($eligible) || $eligible === []) {
            return null;
        }

        $bounds = [];

        foreach ($eligible as $member) {
            if (! is_array($member)) {
                return null;
            }

            $id = self::identifier($member['product_id'] ?? null);

            /*
             * BOTH BOUNDS MUST BE STATED. `array_key_exists` and not `??`, so an explicit `0`
             * minimum is accepted and an ABSENT one is refused: those are the two readings the
             * skill's §6.9 case is about, and here they differ — a flexible bundle's optional
             * member has a real minimum of zero.
             */
            if ($id === null
                || ! array_key_exists('min', $member)
                || ! array_key_exists('max', $member)) {
                return null;
            }

            $min = self::quantity($member['min']);
            $max = self::quantity($member['max']);

            if ($min === null || $max === null || $max < 1 || $min > $max) {
                return null;
            }

            $bounds[$id] = ['min' => $min, 'max' => $max];
        }

        if (! array_key_exists('select_min', $definition) || ! array_key_exists('select_max', $definition)) {
            return null;
        }

        $selectMin = self::quantity($definition['select_min']);
        $selectMax = self::quantity($definition['select_max']);

        if ($selectMin === null || $selectMax === null) {
            return null;
        }

        if ($selectMin < 1 || $selectMin > $selectMax || $selectMax > count($bounds)) {
            return null;
        }

        $rule = self::pricingRuleIn($definition);

        if ($rule === false) {
            return null;
        }

        return new self(self::FLEXIBLE, $bounds, $selectMin, $selectMax, $rule);
    }

    public function isFixed(): bool
    {
        return $this->kind === self::FIXED;
    }

    public function isFlexible(): bool
    {
        return $this->kind === self::FLEXIBLE;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    /**
     * Every product the bundle names — a fixed bundle's members, a flexible bundle's eligible set.
     *
     * @return list<int>
     */
    public function productIds(): array
    {
        return array_keys($this->bounds);
    }

    /** How many of a product a FIXED bundle contains, or 0 for a product it does not name. */
    public function requiredQuantityOf(int $productId): int
    {
        return $this->bounds[$productId]['min'] ?? 0;
    }

    /**
     * THE QUANTITY RANGE A FLEXIBLE BUNDLE ALLOWS OF ONE ELIGIBLE PRODUCT, for the merchant's own
     * composer screen — which has to render back what is stored, or it is a create screen wearing
     * an edit screen's name.
     *
     * `requiredQuantityOf()` is the FIXED reading of the same storage and answers the minimum
     * alone, which is the whole truth for a fixed member (`min === max`) and half of it for an
     * eligible one. Both bounds are returned here, and `['min' => 0, 'max' => 0]` for a product the
     * bundle does not name — the same "not a member" answer `requiredQuantityOf()` gives as `0`,
     * rather than a null the caller has to branch on in markup.
     */
    public function allowedRangeOf(int $productId): array
    {
        return $this->bounds[$productId] ?? ['min' => 0, 'max' => 0];
    }

    public function selectMinimum(): int
    {
        return $this->selectMin;
    }

    public function selectMaximum(): int
    {
        return $this->selectMax;
    }

    /** The engine rule that prices this bundle. Resolved elsewhere; never read here. */
    public function pricingRuleId(): ?int
    {
        return $this->pricingRuleId;
    }

    /**
     * WHY A SELECTION IS NOT PERMITTED — `''` when it is.
     *
     * The order of the checks is the order a merchant would explain them, and each has its own
     * reason because a refusal without one is indistinguishable from a crash, from an earlier rule
     * and from a rule that never ran (skill §6.14). A mutant that changes WHICH rule refuses rather
     * than whether is invisible to a test that asks only "whether".
     *
     * @param  array<int|string, int|string>  $selection  product id => quantity
     */
    public function refusalForSelection(array $selection): string
    {
        $chosen = [];

        foreach ($selection as $productId => $quantity) {
            $id = self::identifier($productId);
            $want = self::quantity($quantity);

            if ($id === null || $want === null || $want < 1) {
                continue;
            }

            $chosen[$id] = ($chosen[$id] ?? 0) + $want;
        }

        if ($chosen === []) {
            return self::EMPTY_SELECTION;
        }

        foreach (array_keys($chosen) as $id) {
            if (! array_key_exists($id, $this->bounds)) {
                return self::NOT_ELIGIBLE;
            }
        }

        /*
         * COUNTED BY DISTINCT PRODUCTS, NOT BY QUANTITY — and this is the distinction the engine
         * cannot make, which is why the check lives here. Two units of one product is ONE chosen
         * product; the engine's `cart_item_quantity_products` would read it as two.
         */
        $distinct = count($chosen);

        if ($distinct < $this->selectMin) {
            return self::BELOW_SELECT_MINIMUM;
        }

        if ($distinct > $this->selectMax) {
            return self::ABOVE_SELECT_MAXIMUM;
        }

        foreach ($this->bounds as $id => $bound) {
            $have = $chosen[$id] ?? 0;

            if ($have < $bound['min']) {
                return self::BELOW_MEMBER_MINIMUM;
            }

            if ($have > $bound['max']) {
                return self::ABOVE_MEMBER_MAXIMUM;
            }
        }

        return '';
    }

    /**
     * THE CONDITIONS THE EXISTING ENGINE READS — its own vocabulary, key for key.
     *
     * SET MEMBERSHIP FIRST, ALWAYS, AND EXACTLY ONCE. See the class docblock: the engine's
     * `cart_items_products` arm assigns the running flag rather than only falsifying it, so a
     * quantity condition emitted before it would have its refusal overwritten. Order is the
     * containment.
     *
     * The emitted keys are the ones the evaluator reads — `condition_type`, `type`, `quantity`,
     * `cart_items_products_selected`, `cart_items_quantity_products_selected`. A key of our own
     * invention would be silently ignored and the rule would apply unconditionally, which is a
     * money defect that looks like a working integration; a test compares every emitted key against
     * the engine's own source.
     *
     * @return list<array<string, mixed>>
     */
    public function engineConditions(): array
    {
        $ids = $this->productIds();
        $all = implode(',', $ids);

        $conditions = [[
            'condition_type' => 'cart_items_products',
            'type' => $this->isFixed() ? 'all' : 'at_least_one',
            'cart_items_products_selected' => $all,
        ]];

        /*
         * THE SET'S TOTAL QUANTITY, BOUNDED BOTH WAYS.
         *
         * These are the quantity limits `select_min` / `select_max` IMPLY, not the limits
         * themselves: the engine cannot count distinct products (see the class docblock), so the
         * minimum it is given is the number of products at their own minima, and the maximum is
         * the sum of the chosen-able maxima. `refusalForSelection()` is what enforces the real
         * limits; this is what stops the engine's own rule applying to a basket holding one
         * eligible unit.
         */
        $minimumUnits = $this->isFixed()
            ? array_sum(array_column($this->bounds, 'min'))
            : max($this->selectMin, array_sum(array_column($this->bounds, 'min')));

        $conditions[] = [
            'condition_type' => 'cart_item_quantity_products',
            'type' => 'at_least',
            'quantity' => $minimumUnits,
            'cart_items_quantity_products_selected' => $all,
        ];

        $conditions[] = [
            'condition_type' => 'cart_item_quantity_products',
            'type' => 'not_more_than',
            'quantity' => array_sum(array_column($this->bounds, 'max')),
            'cart_items_quantity_products_selected' => $all,
        ];

        /*
         * AND ONE CONDITION PER MEMBER FOR ITS OWN CAP, over a single-id set, because
         * `cart_item_quantity_products` SUMS its set: a cap stated over the whole eligible set
         * would bound the total and not the member.
         */
        foreach ($this->bounds as $id => $bound) {
            $conditions[] = [
                'condition_type' => 'cart_item_quantity_products',
                'type' => 'not_more_than',
                'quantity' => $bound['max'],
                'cart_items_quantity_products_selected' => (string) $id,
            ];
        }

        return $conditions;
    }

    /**
     * THE NAMED PRICING RULE, OR A REFUSAL — `false` when the key is present and unusable.
     *
     * A PRESENT-BUT-UNPARSEABLE REFERENCE MUST NOT DEGRADE TO "NO RULE", and this was a real defect
     * found by this layer's own test: `pricing_rule_id => '7.9'` ran through the identifier parser,
     * came back null, and the definition was built with no rule at all. The merchant had named a
     * rule and would have been shown a bundle with no discount, no refusal and no explanation —
     * the opposite of the "transparent pricing" the ruling asks for. Absent is a different fact
     * from unusable, so `array_key_exists` separates them.
     *
     * @return int|null|false  the id, null when no rule is named, false when one is named badly
     */
    private static function pricingRuleIn(array $definition): int|null|false
    {
        if (! array_key_exists('pricing_rule_id', $definition)) {
            return null;
        }

        $value = $definition['pricing_rule_id'];

        if ($value === null || $value === '') {
            return null;
        }

        return self::identifier($value) ?? false;
    }

    /**
     * A positive integer identifier, strictly.
     *
     * `filter_var(..., FILTER_VALIDATE_INT)` and not `is_numeric()`, which the skill records:
     * `is_numeric` accepts `'5.9'` and rejects `'5abc'`, while MySQL coerces `'5abc'` to row 5 in
     * a `WHERE id = ?` comparison.
     */
    private static function identifier(mixed $value): ?int
    {
        if (is_bool($value) || $value === null) {
            return null;
        }

        $int = filter_var($value, FILTER_VALIDATE_INT);

        return ($int === false || $int < 1) ? null : $int;
    }

    /** A non-negative integer quantity or bound. Zero is a value, not an absence. */
    private static function quantity(mixed $value): ?int
    {
        if (is_bool($value) || $value === null) {
            return null;
        }

        $int = filter_var($value, FILTER_VALIDATE_INT);

        return ($int === false || $int < 0) ? null : $int;
    }
}
