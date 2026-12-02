#!/usr/bin/env python3
"""
MUTATIONS FOR OWNER DECISION `J62` (`PRD-005`, `GAP-184`) — fixed and flexible product bundles.

The ruling: *"Complete fixed and flexible product bundles. A flexible bundle allows selection from
merchant-defined eligible products with explicit quantity limits and transparent pricing. Support
merchant-configured pricing rules consistent with the existing pricing engine. Do not create a
second pricing engine."*

This project's TDD rule is stricter than the vendored skill's: after the fix, revert it and confirm
the test fails again. CLAUDE.md also requires mutation proof for anything touching a price or a
stock figure — this layer touches neither directly, which is precisely the property the last group
below proves, so those mutations ADD money arithmetic and must be caught.

Run from the repository root:
    python3 tests/Support/bin/mutate-j62-product-bundles.py
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

UNIT = "tests/Unit/Commerce/FlexibleBundleThroughTheExistingEngineTest.php"
TENANCY = "tests/Feature/Commerce/ProductBundleDefinitionTenancyTest.php"
BUNDLE = "app/Support/Commerce/ProductBundle.php"
SERVICE = "app/Services/Commerce/ProductBundleDefinitions.php"

MUTATIONS = [
    # -----------------------------------------------------------------------------------------
    #  "explicit quantity limits" — every bound, in both directions
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J62: count a selection by QUANTITY instead of by distinct products",
        path=BUNDLE,
        old="        $distinct = count($chosen);",
        new="        $distinct = (int) array_sum($chosen);",
        test_file=UNIT,
        filter="test_the_selection_count_is_distinct_products_and_not_quantity",
    ),
    Mutation(
        name="J62: drop the selection minimum",
        path=BUNDLE,
        old="""        if ($distinct < $this->selectMin) {
            return self::BELOW_SELECT_MINIMUM;
        }""",
        new="",
        test_file=UNIT,
        filter="test_each_way_a_selection_can_fail_has_its_own_reason",
    ),
    Mutation(
        name="J62: drop the selection maximum",
        path=BUNDLE,
        old="""        if ($distinct > $this->selectMax) {
            return self::ABOVE_SELECT_MAXIMUM;
        }""",
        new="",
        test_file=UNIT,
        filter="test_each_way_a_selection_can_fail_has_its_own_reason",
    ),
    Mutation(
        name="J62: drop the per-member minimum, so a required member can be left out",
        path=BUNDLE,
        old="""            if ($have < $bound['min']) {
                return self::BELOW_MEMBER_MINIMUM;
            }""",
        new="",
        test_file=UNIT,
        filter="test_each_way_a_selection_can_fail_has_its_own_reason",
    ),
    Mutation(
        name="J62: drop the per-member maximum, so a capped member is uncapped",
        path=BUNDLE,
        old="""            if ($have > $bound['max']) {
                return self::ABOVE_MEMBER_MAXIMUM;
            }""",
        new="",
        test_file=UNIT,
        filter="test_each_way_a_selection_can_fail_has_its_own_reason",
    ),
    Mutation(
        name="J62: admit a product outside the merchant-defined eligible set",
        path=BUNDLE,
        old="""        foreach (array_keys($chosen) as $id) {
            if (! array_key_exists($id, $this->bounds)) {
                return self::NOT_ELIGIBLE;
            }
        }""",
        new="",
        test_file=UNIT,
        filter="test_each_way_a_selection_can_fail_has_its_own_reason",
    ),
    Mutation(
        name="J62: collapse the empty selection into the below-minimum reason",
        path=BUNDLE,
        old="""        if ($chosen === []) {
            return self::EMPTY_SELECTION;
        }""",
        new="",
        test_file=UNIT,
        filter="test_each_way_a_selection_can_fail_has_its_own_reason",
    ),
    Mutation(
        name="J62: let a flexible bundle default its selection limits instead of stating them",
        path=BUNDLE,
        old="""        if (! array_key_exists('select_min', $definition) || ! array_key_exists('select_max', $definition)) {
            return null;
        }""",
        new="""        $definition['select_min'] = $definition['select_min'] ?? 1;
        $definition['select_max'] = $definition['select_max'] ?? count($bounds);""",
        test_file=UNIT,
        filter="test_a_flexible_bundle_without_explicit_limits_is_refused",
    ),
    Mutation(
        name="J62: let a per-member bound default, so an optional member's zero is indistinguishable "
             "from an absent bound",
        path=BUNDLE,
        old="""            if ($id === null
                || ! array_key_exists('min', $member)
                || ! array_key_exists('max', $member)) {
                return null;
            }

            $min = self::quantity($member['min']);
            $max = self::quantity($member['max']);""",
        new="""            if ($id === null) {
                return null;
            }

            $min = self::quantity($member['min'] ?? 0);
            $max = self::quantity($member['max'] ?? 1);""",
        test_file=UNIT,
        filter="test_a_flexible_bundle_without_explicit_limits_is_refused",
    ),
    Mutation(
        name="J62: accept a selection maximum above the eligible count",
        path=BUNDLE,
        old="        if ($selectMin < 1 || $selectMin > $selectMax || $selectMax > count($bounds)) {",
        new="        if ($selectMin < 1 || $selectMin > $selectMax) {",
        test_file=UNIT,
        filter="test_a_malformed_definition_is_refused_outright",
    ),
    Mutation(
        name="J62: accept a member whose own minimum is above its own maximum",
        path=BUNDLE,
        old="            if ($min === null || $max === null || $max < 1 || $min > $max) {",
        new="            if ($min === null || $max === null || $max < 1) {",
        test_file=UNIT,
        filter="test_a_malformed_definition_is_refused_outright",
    ),
    Mutation(
        name="J62: parse an identifier with is_numeric, which accepts '5.9', 5.9 and '1e2' and "
             "turns them into the real row ids 5, 5 and 100",
        path=BUNDLE,
        old="""        $int = filter_var($value, FILTER_VALIDATE_INT);

        return ($int === false || $int < 1) ? null : $int;""",
        new="""        return is_numeric($value) && (int) $value >= 1 ? (int) $value : null;""",
        test_file=UNIT,
        filter="test_a_malformed_definition_is_refused_outright",
    ),
    Mutation(
        name="J62: let a named-but-unusable pricing rule degrade to no rule, so a merchant who "
             "chose a discount is shown a bundle without one and no refusal",
        path=BUNDLE,
        old="""        return self::identifier($value) ?? false;""",
        new="""        return self::identifier($value);""",
        test_file=UNIT,
        filter="test_a_malformed_definition_is_refused_outright",
    ),

    # -----------------------------------------------------------------------------------------
    #  Consistency with the EXISTING engine, including the containment of its ordering defect
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J62: emit the quantity conditions BEFORE the set-membership one, which the engine's "
             "assigning arm then overwrites",
        path=BUNDLE,
        old="""        $conditions = [[
            'condition_type' => 'cart_items_products',
            'type' => $this->isFixed() ? 'all' : 'at_least_one',
            'cart_items_products_selected' => $all,
        ]];""",
        new="""        $conditions = [];
        $ssMembership = [
            'condition_type' => 'cart_items_products',
            'type' => $this->isFixed() ? 'all' : 'at_least_one',
            'cart_items_products_selected' => $all,
        ];""",
        test_file=UNIT,
        filter="test_the_set_membership_condition_is_emitted_first",
    ),
    Mutation(
        name="J62: name the condition keys ourselves, so the engine ignores them and the rule "
             "applies unconditionally",
        path=BUNDLE,
        old="            'cart_items_products_selected' => $all,\n        ]];",
        new="            'selected_products' => $all,\n        ]];",
        test_file=UNIT,
        filter="test_the_emitted_conditions_use_the_engines_own_keys",
    ),
    Mutation(
        name="J62: use `only` for a flexible bundle, which refuses a shopper who put anything "
             "else in their basket",
        path=BUNDLE,
        old="            'type' => $this->isFixed() ? 'all' : 'at_least_one',",
        new="            'type' => 'only',",
        test_file=UNIT,
        filter="test_the_membership_type_matches_the_kind",
    ),
    Mutation(
        name="J62: drop the quantity bounds, so the discount applies to a basket holding one "
             "eligible unit",
        path=BUNDLE,
        old="""        $conditions[] = [
            'condition_type' => 'cart_item_quantity_products',
            'type' => 'at_least',
            'quantity' => $minimumUnits,
            'cart_items_quantity_products_selected' => $all,
        ];""",
        new="",
        test_file=UNIT,
        filter="test_the_quantity_limits_reach_the_engine",
    ),
    Mutation(
        name="J62: state a per-member cap over the WHOLE eligible set, which bounds the total "
             "instead of the member",
        path=BUNDLE,
        old="                'cart_items_quantity_products_selected' => (string) $id,",
        new="                'cart_items_quantity_products_selected' => $all,",
        test_file=UNIT,
        filter="test_the_quantity_limits_reach_the_engine",
    ),

    # -----------------------------------------------------------------------------------------
    #  Tenancy — the two ownership questions, and the "ask about the rows" rule
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J62: stop asking whether a member belongs to this store",
        path=SERVICE,
        old="""        $reason = $this->refusalForOwnership($store, array_merge([$product], $bundle->productIds()));

        if ($reason !== '') {
            return $reason;
        }""",
        new="",
        test_file=TENANCY,
        filter="test_a_member_from_another_store_is_refused",
    ),
    Mutation(
        name="J62: ask only about the MEMBERS, leaving the bundle's own product unchecked",
        path=SERVICE,
        old="        $reason = $this->refusalForOwnership($store, array_merge([$product], $bundle->productIds()));",
        new="        $reason = $this->refusalForOwnership($store, $bundle->productIds());",
        test_file=TENANCY,
        filter="test_a_foreign_bundle_product_is_refused",
    ),
    Mutation(
        name="J62: ask about the VALUES rather than the ROWS, so a foreign product reads as missing",
        path=SERVICE,
        old="""        $rows = Product::withoutGlobalScopes()
            ->whereIn('id', $wanted)
            ->get(['id', 'store_id']);

        if ($rows->count() !== count($wanted)) {
            return self::UNKNOWN_PRODUCT;
        }""",
        new="""        $rows = Product::withoutGlobalScopes()
            ->whereIn('id', $wanted)
            ->where('store_id', $storeId)
            ->get(['id', 'store_id']);

        if ($rows->count() !== count($wanted)) {
            return self::UNKNOWN_PRODUCT;
        }""",
        test_file=TENANCY,
        filter="test_a_member_from_another_store_is_refused",
    ),
    Mutation(
        name="J62: tolerate a store-less product, as the cart writer does",
        path=SERVICE,
        old="            if ($row->store_id === null || (int) $row->store_id !== $storeId) {",
        new="            if ($row->store_id !== null && (int) $row->store_id !== $storeId) {",
        test_file=TENANCY,
        filter="test_a_store_less_product_is_refused",
    ),
    Mutation(
        name="J62: drop the store predicate on the pricing-rule resolution, so store A borrows "
             "store B's discount",
        path=SERVICE,
        old="""        return $this->pricingRuleReader()
            ->newQuery()
            ->where('store_id', $store)
            ->whereKey($rule)
            ->first();""",
        new="""        return $this->pricingRuleReader()
            ->newQuery()
            ->whereKey($rule)
            ->first();""",
        test_file=TENANCY,
        filter="test_another_stores_pricing_rule_is_refused",
    ),
    Mutation(
        name="J62: store a definition naming an unresolvable pricing rule anyway",
        path=SERVICE,
        old="""        if ($bundle->pricingRuleId() !== null && $this->pricingRuleFor($store, $bundle->pricingRuleId()) === null) {""",
        new="""        if (false) {""",
        test_file=TENANCY,
        filter="test_a_pricing_rule_that_does_not_exist_is_refused",
    ),
    Mutation(
        name="J62: drop the store predicate on the settings read, so one store reads another's "
             "definitions",
        path=SERVICE,
        old="""        $stored = Setting::query()
            ->where('store_id', $store)
            ->where('name', self::SETTING_NAME)
            ->value('value');""",
        new="""        $stored = Setting::query()
            ->where('name', self::SETTING_NAME)
            ->value('value');""",
        test_file=TENANCY,
        filter="test_one_stores_definitions_are_invisible_to_another",
    ),
    Mutation(
        name="J62: throw on a stale stored entry instead of dropping it",
        path=SERVICE,
        old="""            if ($id === false || $id < 1 || ! is_array($definition)) {
                continue;
            }""",
        new="""            if ($id === false || $id < 1 || ! is_array($definition)) {
                throw new \\RuntimeException('stale bundle definition');
            }""",
        test_file=TENANCY,
        filter="test_a_stale_stored_entry_is_dropped_rather_than_thrown",
    ),
    Mutation(
        name="J62: require the vendored model class, which is not autoloadable when the module "
             "is not registered",
        path=SERVICE,
        old="        if (! Schema::hasTable('product_pricing_rules')) {\n            return null;\n        }",
        new="        if (! class_exists('Workdo\\\\ProductPricing\\\\app\\\\Models\\\\ProductPricingRule')\n"
            "            || ! Schema::hasTable('product_pricing_rules')) {\n            return null;\n        }",
        test_file=TENANCY,
        filter="test_a_pricing_rule_resolves_for_its_own_store",
    ),

    # -----------------------------------------------------------------------------------------
    #  "Do not create a second pricing engine" — these ADD money, and must be caught
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J62: work out a bundle total in this layer, which is a second pricing engine",
        path=BUNDLE,
        old="    public function selectMinimum(): int",
        new="""    public function bundleTotalFor(array $prices): float
    {
        $total = 0.0;

        foreach ($this->bounds as $id => $bound) {
            $total = $total + (($prices[$id] ?? 0) * $bound['min']);
        }

        return $total;
    }

    public function selectMinimum(): int""",
        test_file=UNIT,
        filter="test_nothing_in_this_layer_does_arithmetic_on_money",
    ),
    Mutation(
        name="J62: invoke the engine from this layer, applying every rule a second time",
        path=SERVICE,
        old="    /** @return array<string, mixed> */\n    private function storedDocument(mixed $storeId): array",
        new="    public function priceWithTheEngine($carts, $cartValue, $store, $cartProduct, $listValues, $qtyDiscount)\n"
            "    {\n"
            "        return \\Workdo\\ProductPricing\\app\\Models\\ProductPricingRule::productPricingApply(\n"
            "            $carts, $cartValue, $store, $cartProduct, $listValues, $qtyDiscount\n"
            "        );\n"
            "    }\n\n"
            "    /** @return array<string, mixed> */\n    private function storedDocument(mixed $storeId): array",
        test_file=UNIT,
        filter="test_this_layer_does_not_invoke_the_engine",
    ),
    Mutation(
        name="J62: write to the engine's own rules table from this layer",
        path=SERVICE,
        old="        return $this->pricingRuleReader()\n            ->newQuery()\n            ->where('store_id', $store)",
        new="        $this->pricingRuleReader()->newQuery()->whereKey($rule)->update(['rule_status' => 'none']);\n\n"
            "        return $this->pricingRuleReader()\n            ->newQuery()\n            ->where('store_id', $store)",
        test_file=UNIT,
        filter="test_the_pricing_rule_reader_is_read_only",
    ),
]

if __name__ == "__main__":
    sys.exit(run(MUTATIONS))
