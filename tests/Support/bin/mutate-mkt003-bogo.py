#!/usr/bin/env python3
r"""
`MKT-003` — MUTATIONS FOR "BUY X, GET Y FREE", INCLUDING ON VARIANT PRODUCTS.

THE QUESTION THIS ROSTER ASKS. `MKT-003` is a MONEY path: every figure it produces is subtracted
from what a shopper pays. Four files decide those figures --

  * `app/Support/Promotions/BogoRule.php`              the merchant's rule and its bounds
  * `app/Services/Commerce/BogoBasketAllocator.php`    which units are free, and for how much
  * `app/Models/Cart.php`                              the guest reader's wiring
  * `app/Http/Controllers/Api/ApiController.php`       the signed-in reader's wiring

-- and for each one the roster changes a single decision to a value a careful engineer might
plausibly have chosen, then asks whether the four BOGO test files notice.

WHY THE WIRING IS MUTATED TWICE. The two basket readers are near-identical twins and CLAUDE.md
records a measured case where they charged two shoppers differently for one basket. A roster that
mutated only one of them would report a guarded path while the other half was unmeasured, so each
wiring mutation is declared against the reader it belongs to and driven by the case that reads that
reader: the guest arm through the cookie, the signed-in arm through the session.

ONE DECLARED SURVIVOR, AND THE REASON IS IN ITS COMMENT. Everything else is `caught`.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

RULE = 'app/Support/Promotions/BogoRule.php'
ALLOC = 'app/Services/Commerce/BogoBasketAllocator.php'
CART = 'app/Models/Cart.php'
API = 'app/Http/Controllers/Api/ApiController.php'

UNIT = 'tests/Unit/Commerce/BogoBasketAllocatorTest.php'
PRICING = 'tests/Feature/Marketing/BogoBasketPricingTest.php'
SCREEN = 'tests/Feature/Marketing/BogoPromotionScreenTest.php'
RULES = 'tests/Feature/Marketing/BogoPromotionTest.php'

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # The allocation rule: WHICH unit is free
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='1. the cap awards the DEAREST candidates, through the global sort rather than the slice',
        path=ALLOC,
        old="        usort($candidates, static fn ($a, $b) => [$a['minor'], $a['line'], $a['position']]\n            <=> [$b['minor'], $b['line'], $b['position']]);",
        new="        usort($candidates, static fn ($a, $b) => [$b['minor'], $b['line'], $b['position']]\n            <=> [$a['minor'], $a['line'], $a['position']]);",
        test_file=UNIT,
        # THE GLOBAL SORT IS ONLY OBSERVABLE WHERE THE CAP BITES. The per-pool sort (mutation 2)
        # has already chosen the cheapest candidates, so reversing this one changes nothing until
        # more units were earned than the merchant's cap allows -- measured: filtered on the
        # cheapest-unit case it SURVIVED, and it is the cap case that sees it.
        filter='test_the_cap_limits_how_many_units_are_given_away',
    ),
    Mutation(
        name='2. the free unit is the FIRST ADDED, which is gameable by reordering a cart',
        path=ALLOC,
        old="            usort($pool, static fn ($a, $b) => [$a['minor'], $a['line'], $a['position']]\n                <=> [$b['minor'], $b['line'], $b['position']]);",
        new="            usort($pool, static fn ($a, $b) => [$a['line'], $a['position'], $a['minor']]\n                <=> [$b['line'], $b['position'], $b['minor']]);",
        test_file=UNIT,
        filter='test_the_free_unit_is_the_cheapest_one_and_not_the_first_added',
    ),
    Mutation(
        name='3. the cap is applied to the DEAREST candidates, so a capped basket gives away more',
        path=ALLOC,
        old='        $awarded = array_slice($candidates, 0, $rule->maxFreeUnits);',
        new='        $awarded = array_slice(array_reverse($candidates), 0, $rule->maxFreeUnits);',
        test_file=UNIT,
        filter='test_the_cap_limits_how_many_units_are_given_away',
    ),
    Mutation(
        name='4. the cap is not applied at all',
        path=ALLOC,
        old='        $awarded = array_slice($candidates, 0, $rule->maxFreeUnits);',
        new='        $awarded = $candidates;',
        test_file=UNIT,
        filter='test_the_cap_limits_how_many_units_are_given_away',
    ),

    # ---------------------------------------------------------------------------------------------
    # The allocation rule: HOW MANY units are free
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='5. a group is the BUY quantity, so a buy-two-get-one rule gives away a third of the basket',
        path=ALLOC,
        old='            $groups = intdiv(count($pool), $rule->groupSize());',
        new='            $groups = intdiv(count($pool), max(1, $rule->buyQty));',
        test_file=UNIT,
        filter='test_a_basket_that_does_not_reach_one_group_discounts_nothing',
    ),
    Mutation(
        name='6. a part group earns, so a basket one unit short still gets something free',
        path=ALLOC,
        old='            $groups = intdiv(count($pool), $rule->groupSize());',
        new='            $groups = (int) ceil(count($pool) / max(1, $rule->groupSize()));',
        test_file=UNIT,
        filter='test_a_basket_that_does_not_reach_one_group_discounts_nothing',
    ),
    Mutation(
        name='7. one free unit per group whatever the merchant asked for',
        path=ALLOC,
        old="            foreach (array_slice($pool, 0, $groups * $rule->freeQty) as $unit) {",
        new="            foreach (array_slice($pool, 0, $groups) as $unit) {",
        test_file=UNIT,
        # NEEDS A RULE WITH `freeQty > 1`, which only the exact-split case has: with get-one the
        # mutation is a no-op and it survived.
        filter='test_a_line_that_does_not_divide_evenly_is_split_exactly',
    ),

    # ---------------------------------------------------------------------------------------------
    # The arithmetic: minor units
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='8. the line is split by rounding each share, which loses or invents minor units',
        path=ALLOC,
        old="                    'minor' => $base + ($position < $remainder ? 1 : 0),",
        new="                    'minor' => (int) round($totalMinor / $qty),",
        test_file=UNIT,
        filter='test_a_line_that_does_not_divide_evenly_is_split_exactly',
    ),
    Mutation(
        name='9. the remainder is dropped, so a 100.00 line over three units gives away 99.99',
        path=ALLOC,
        old='            $remainder = $totalMinor % $qty;',
        new='            $remainder = 0;',
        test_file=UNIT,
        # THE CASE THAT FREES ONE SHARE CANNOT SEE THIS: the cheapest of 33.34/33.33/33.33 is 33.33
        # either way. Only a case that frees the WHOLE line reads the remainder, which is why the
        # exact-split case is four units with get-three.
        filter='test_a_line_that_does_not_divide_evenly_is_split_exactly',
    ),
    Mutation(
        name='10. the minor-unit conversion truncates instead of rounding, the classic float trap',
        path=ALLOC,
        old='            $totalMinor = (int) round($total * 100);',
        new='            $totalMinor = (int) ($total * 100);',
        test_file=UNIT,
        filter='test_a_price_whose_minor_units_are_a_float_trap_is_still_exact',
    ),

    # ---------------------------------------------------------------------------------------------
    # The scope: WHICH units qualify together. This is the requirement row's own question.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='11. the variant is part of the default pool key, which is the defect MKT-003 recorded',
        path=ALLOC,
        old="        return 'product:' . $product;",
        new="        return 'product:' . $product . ':' . (int) ($line['variant_id'] ?? 0);",
        test_file=UNIT,
        filter='test_two_variants_of_one_product_count_as_two_units_by_default',
    ),
    Mutation(
        name='12. the same-variant narrowing is ignored, so a merchant who asked for it does not get it',
        path=ALLOC,
        old="            return 'variant:' . $product . ':' . (int) ($line['variant_id'] ?? 0);",
        new="            return 'product:' . $product;",
        test_file=UNIT,
        filter='test_the_same_variant_only_narrowing_refuses_that_basket',
    ),
    Mutation(
        name='13. the default scope pools the whole basket, so unrelated products subsidise each other',
        path=ALLOC,
        old="        return 'product:' . $product;",
        new="        return 'basket';",
        test_file=UNIT,
        filter='test_the_default_scope_does_not_pool_across_products',
    ),
    Mutation(
        name='14. a line with no quantity is still a qualifying unit',
        path=ALLOC,
        old='            if ($qty < 1 || $total <= 0) {',
        new='            if (false) {',
        test_file=UNIT,
        filter='test_a_line_with_no_quantity_or_no_price_is_not_a_qualifying_unit',
    ),

    # ---------------------------------------------------------------------------------------------
    # The rule: bounds, defaults and the toggle
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='15. the toggle is ignored and any stored rule is live',
        path=RULE,
        old='        return $this->enabled\n            && $this->storeId > 0',
        new='        return $this->storeId > 0',
        test_file=RULES,
        # `test_the_toggle_is_the_only_thing_that_decides_whether_it_is_on` reads `->enabled`, which
        # this mutation does not touch; the case that asks whether anything is GIVEN AWAY does.
        filter='test_a_store_that_has_set_nothing_gives_nothing_away',
    ),
    Mutation(
        name='16. an unrecognised stored scope widens to the whole basket instead of narrowing to the default',
        path=RULE,
        old="            array_key_exists($scope, self::scopes()) ? $scope : self::DEFAULT_SCOPE,",
        new="            array_key_exists($scope, self::scopes()) ? $scope : self::SCOPE_BASKET,",
        test_file=RULES,
        filter='test_an_unrecognised_scope_falls_back_to_the_default_and_not_to_the_widest',
    ),
    Mutation(
        name='17. a stored quantity is trusted rather than clamped on read',
        path=RULE,
        old='        return max($min, min($max, $parsed));',
        new='        return $parsed;',
        test_file=RULES,
        filter='test_a_quantity_out_of_range_is_clamped_on_read',
    ),
    Mutation(
        name='18. the group is the buy quantity, so the free units are not paid for',
        path=RULE,
        old='        return $this->buyQty + $this->freeQty;',
        new='        return $this->buyQty;',
        test_file=UNIT,
        filter='test_a_basket_that_does_not_reach_one_group_discounts_nothing',
    ),

    # ---------------------------------------------------------------------------------------------
    # The one-authority boundary against the vendored pricing engine
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='19. the promotion runs beside the vendored pricing engine, so two engines discount one basket',
        path=RULE,
        old="        return DB::table('product_pricing_rules')->where('store_id', $storeId)->exists();",
        new='        return false;',
        test_file=RULES,
        filter='test_a_store_whose_plan_carries_the_pricing_module_and_has_rules_stands_down',
    ),
    Mutation(
        name="20. the stand-down is decided by the plan alone, so a store with no rules loses the promotion",
        path=RULE,
        old="        if (! str_contains($modules, 'ProductPricing')) {\n            return false;\n        }",
        new="        if (! str_contains($modules, 'ProductPricing')) {\n            return false;\n        }\n\n        return true;",
        test_file=RULES,
        # A STORE WITHOUT THE MODULE RETURNS BEFORE THE MUTATED LINE, so that filter never reaches
        # it. The case that drives module-without-rules does.
        filter='test_a_store_whose_plan_carries_the_pricing_module_and_has_rules_stands_down',
    ),
    Mutation(
        name='21. the stand-down reads any store\'s pricing rules, not this one\'s',
        path=RULE,
        old="        return DB::table('product_pricing_rules')->where('store_id', $storeId)->exists();",
        new="        return DB::table('product_pricing_rules')->exists();",
        test_file=RULES,
        filter='test_a_store_whose_plan_carries_the_pricing_module_and_has_rules_stands_down',
    ),

    # ---------------------------------------------------------------------------------------------
    # The rule is per-store
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="22. the rule is read without a store predicate, so one merchant's promotion is everyone's",
        path=RULE,
        old="        $rows = Setting::where('store_id', $storeId)\n            ->whereIn('name', self::settingNames())",
        new="        $rows = Setting::whereIn('name', self::settingNames())",
        test_file=RULES,
        filter='test_one_stores_rule_is_not_another_stores_rule',
    ),

    # ---------------------------------------------------------------------------------------------
    # The wiring: the GUEST reader
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='23. the guest basket total is not reduced, so the guest is shown a saving and charged in full',
        path=CART,
        old='        $cart_final_price = max(0.0, (float) $cart_final_price - $ssBogoPrice);',
        new='        $cart_final_price = (float) $cart_final_price;',
        test_file=PRICING,
        filter='test_a_guest_and_a_signed_in_shopper_are_charged_the_same',
    ),
    Mutation(
        name='24. the guest reader stands the promotion down unconditionally',
        path=CART,
        old="        $ssBogo = \\App\\Support\\Promotions\\BogoRule::standsDownFor((int) $store_id)",
        new="        $ssBogo = true",
        test_file=PRICING,
        filter='test_a_guest_and_a_signed_in_shopper_are_charged_the_same',
    ),
    Mutation(
        name="25. the guest reader takes its store from nowhere, so no rule resolves",
        path=CART,
        old="        $ssBogoRule = \\App\\Support\\Promotions\\BogoRule::forStore((int) $store_id);",
        new="        $ssBogoRule = \\App\\Support\\Promotions\\BogoRule::forStore(0);",
        test_file=PRICING,
        filter='test_a_guest_and_a_signed_in_shopper_are_charged_the_same',
    ),

    # ---------------------------------------------------------------------------------------------
    # The wiring: the SIGNED-IN reader, and the coupon it feeds
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="26. the signed-in basket total is not reduced",
        path=API,
        old='        $cart_final_price = max(0.0, (float) $cart_final_price - $ssBogoPrice);',
        new='        $cart_final_price = (float) $cart_final_price;',
        test_file=PRICING,
        filter='test_a_qualifying_basket_is_priced_with_the_cheapest_unit_free',
    ),
    Mutation(
        name="27. the per-line figure the coupon allocator reads is left at the pre-promotion price, so a coupon is measured against a basket nobody is paying",
        path=API,
        old="            $coupon_lines[$ssIndex]['final_price'] = max(0.0, (float) $ssBogoLine['final_price'] - $ssFree);",
        new="            $coupon_lines[$ssIndex]['final_price'] = (float) $ssBogoLine['final_price'];",
        test_file=PRICING,
        # WITH NO TAX BAND THIS IS INVISIBLE -- the coupon's share is proportional, so the coupon
        # total is the same whichever figure the lines carry, and this mutation survived every other
        # case in the file. The tax case is where the per-line figure is money.
        filter='test_the_promotion_reduces_what_is_taxed_and_not_only_the_total',
    ),
    Mutation(
        name='28. the promotion is reported but not taken off the order, so the preview and the charge diverge',
        path=API,
        old="        $cart_array['total_bogo_price'] = SetNumber($ssBogoPrice);",
        new="        $cart_array['total_bogo_price'] = SetNumber($ssBogoPrice + 1);",
        test_file=PRICING,
        filter='test_a_qualifying_basket_is_priced_with_the_cheapest_unit_free',
    ),
    Mutation(
        name='29. the GUEST shopper is never told, so a total lower than the items has nothing to explain it',
        path=CART,
        old="        $cart_array['bogo_sentence'] = $ssBogo->discountsAnything() ? $ssBogoRule->sentence() : '';",
        new="        $cart_array['bogo_sentence'] = '';",
        test_file=PRICING,
        filter='test_the_checkout_tells_the_shopper_about_the_promotion_in_their_own_language',
    ),
    Mutation(
        name='29b. the SIGNED-IN shopper is never told, which the bilingual case cannot see because it drives the guest reader',
        path=API,
        old="        $cart_array['bogo_sentence'] = $ssBogo->discountsAnything() ? $ssBogoRule->sentence() : '';",
        new="        $cart_array['bogo_sentence'] = '';",
        test_file=PRICING,
        filter='test_a_qualifying_basket_is_priced_with_the_cheapest_unit_free',
    ),
    Mutation(
        name="29c. the promotion is written as a lower line price only, so the tax band's self-check fails and the band is ADDED instead of extracted -- the defect this slice measured and fixed",
        path=API,
        old="                'pre_discount' => $linePrice + $ssLineBogo,\n                'discount' => $discount + $ssLineBogo,",
        new="                'pre_discount' => $linePrice,\n                'discount' => $discount,",
        test_file=PRICING,
        filter='test_the_promotion_reduces_what_is_taxed_and_not_only_the_total',
    ),
    Mutation(
        name='29d. the same, in the guest reader',
        path=CART,
        old="                'pre_discount' => $linePrice + $ssLineBogo,\n                'discount' => $discount + $ssLineBogo,",
        new="                'pre_discount' => $linePrice,\n                'discount' => $discount,",
        test_file=PRICING,
        # A BASKET WITH NO TAX BAND CANNOT SEE IT, and neither can the signed-in tax case: a
        # `cart` cookie handed to an already-signed-in session takes the SIGNED-IN arm, so the
        # guest reader needs a case of its own. This mutation is what found that.
        filter='test_the_guest_readers_tax_is_reduced_by_the_promotion_too',
    ),

    # ---------------------------------------------------------------------------------------------
    # The merchant screen
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="30. the screen gates on the section permission, which every principal who can open the overview holds",
        path='app/Http/Controllers/BogoPromotionController.php',
        old="    private const PERMISSION = 'Manage Promotions';",
        new="    private const PERMISSION = 'Manage Marketing';",
        test_file=SCREEN,
        filter='test_premise_the_name_is_its_own_and_not_the_sections',
    ),
    Mutation(
        name='31. the screen writes the rule for a posted store_id',
        path='app/Http/Controllers/BogoPromotionController.php',
        old='        BogoRule::saveFor(\n            $resolved,',
        new="        BogoRule::saveFor(\n            (int) ($request->input('store_id') ?: $resolved),",
        test_file=SCREEN,
        filter='test_a_posted_store_id_does_not_choose_the_store',
    ),
    Mutation(
        name='32. the worked example is a hand-written table rather than the allocator\'s own answer',
        path='app/Http/Controllers/BogoPromotionController.php',
        old="                'free' => $allocator->discountForLine($index),",
        new="                'free' => $index === 0 ? (float) $line['final_price'] : 0.0,",
        test_file=SCREEN,
        filter='test_the_worked_example_is_the_allocators_own_answer_and_not_a_sentence_about_it',
    ),
    Mutation(
        name="33. an operator with no store selected is served store 1",
        path='app/Http/Controllers/BogoPromotionController.php',
        old='        if ($storeId <= 0) {\n            return redirect()->route(\'dashboard\')->with(\'error\', __(\'No store is selected.\'));\n        }\n\n        return $storeId;',
        new='        if ($storeId <= 0) {\n            return 1;\n        }\n\n        return $storeId;',
        test_file=SCREEN,
        filter='test_the_platform_operator_with_no_store_selected_is_told_to_choose_one',
        # DECLARED SURVIVOR, AND THE REASON IS THE ARCHITECTURE RATHER THAN A GAP IN THE SUITE.
        # `MarketingScreenAccess::refusal()` already answers NO_STORE for an operator with no
        # `current_store`, so this inner guard is never reached by any principal a fixture here can
        # build -- it is defence in depth for `OperatorStoreSelection::reportStoreId()` answering 0
        # for a principal the door admitted. Mutating the door instead would mutate a class four
        # other marketing screens share, which is a different claim from this one.
        expected='survives',
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
