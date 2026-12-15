#!/usr/bin/env python3
r"""
`MKT-002` — MUTATIONS FOR "SIMPLE BY DEFAULT, ADVANCED WHEN NEEDED" ON THE MARKETING FORMS.

THE QUESTION THIS ROSTER ASKS. Progressive disclosure is the kind of change whose failures are
INVISIBLE to a screen that renders: a collapsed field that stops being submitted, a value in force
that nobody can see, a `required` control the browser refuses to focus. Every one of those renders
HTTP 200 and looks right. So the roster breaks each decision and asks whether the suite notices.

FOUR FILES CARRY IT:

  * `resources/views/coupon/create.blade.php`           the named half of the requirement
  * `resources/views/coupon/edit.blade.php`             its twin, plus the open-when-set rule
  * `resources/views/marketing/loyalty/index.blade.php` the same on the loyalty rules
  * `resources/views/marketing/promotions/index.blade.php` and on the promotion

WHAT IS DELIBERATELY NOT MUTATED HERE. The guard's focus fix cannot be measured by any PHP test --
focus and the UA's hiding of a closed `<details>` are browser facts -- so it is driven by
`docs/development/phase-2/tools/check-coupon-spend-guard-offline.cjs` section 2 instead, in real
Chromium, in both directions. A mutation whose only detector is a tool this roster does not run
would read as a survivor and say nothing true.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

CREATE = 'resources/views/coupon/create.blade.php'
EDIT = 'resources/views/coupon/edit.blade.php'
LOYALTY = 'resources/views/marketing/loyalty/index.blade.php'
PROMO = 'resources/views/marketing/promotions/index.blade.php'

TEST = 'tests/Feature/Marketing/MarketingProgressiveDisclosureTest.php'

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # What is SAVED -- the only hazard that costs a merchant anything
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='1. the collapsed controls are `disabled`, so a closed section drops them from the POST',
        path=CREATE,
        old="""            :fields="['minimum_spend', 'maximum_spend', 'coupon_limit_user', 'sale_items', 'free_shipping_coupon']">
            <div class="row">""",
        new="""            :fields="['minimum_spend', 'maximum_spend', 'coupon_limit_user', 'sale_items', 'free_shipping_coupon']">
            <div class="row" inert>""",
        test_file=TEST,
        # `inert` IS THE HONEST SPELLING OF THE MISTAKE. A hand-written `disabled` on each control
        # would be an obvious edit; `inert` on the wrapper is the one-word version a careful
        # engineer might reach for to "stop the hidden fields interfering", and it disables every
        # control inside for submission purposes in a real browser. The PHP suite sees it as a
        # markup change -- so what must catch it is the case that POSTS the form and reads the
        # stored row, which is why that case exists.
        filter='test_a_coupon_saved_without_opening_the_section_keeps_the_values_the_flat_grid_saved',
        # DECLARED SURVIVOR, AND THE REASON IS THE INSTRUMENT RATHER THAN THE SUITE. A Laravel test
        # posts a payload directly; it is not a browser and does not assemble a form, so NO PHP
        # test can observe `inert` or `disabled` dropping a field. The real detector is
        # `check-advanced-fields-live.cjs`, which reads the actual POST body, and which caught
        # exactly this on the product editor. Kept in the roster as the permanent record of what
        # the PHP half cannot see.
        expected='survives',
    ),
    Mutation(
        name='2. the two switches lose their pre-set value, so a collapsed section saves different data',
        path=CREATE,
        old="{!! Form::checkbox('sale_items', 1, 1, ['class' => 'form-check-input input-primary', 'id' => 'coupon_sale_items']) !!}",
        new="{!! Form::checkbox('sale_items', 1, 0, ['class' => 'form-check-input input-primary', 'id' => 'coupon_sale_items']) !!}",
        test_file=TEST,
        # THE SAME DEFECT IN THE SHAPE A PHP TEST *CAN* SEE: the value the form renders is the value
        # the browser posts, and this changes it. If the open-section case were the only one, this
        # would survive.
        filter='test_a_coupon_saved_without_opening_the_section_keeps_the_values_the_flat_grid_saved',
    ),

    # ---------------------------------------------------------------------------------------------
    # WHICH fields are collapsed
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='3. a `required` field is collapsed too, which makes the form\'s own Create button do nothing',
        path=CREATE,
        old="""            :fields="['minimum_spend', 'maximum_spend', 'coupon_limit_user', 'sale_items', 'free_shipping_coupon']">
            <div class="row">""",
        new="""            :fields="['minimum_spend', 'maximum_spend', 'coupon_limit_user', 'sale_items', 'free_shipping_coupon']">
            <div class="row">
                <div class="form-group col-md-6">
                    {{ Form::label('coupon_limit', __('Usage limit per coupon'), ['class' => 'form-label']) }}
                    {{ Form::number('coupon_limit', old('coupon_limit'), ['class' => 'form-control', 'min' => '1', 'required' => 'required']) }}
                </div>""",
        test_file=TEST,
        filter='test_no_required_control_sits_inside_any_disclosure',
    ),
    Mutation(
        name='4. the type-conditional product picker is collapsed, so choosing that type reveals nothing',
        path=CREATE,
        old="""            :fields="['minimum_spend', 'maximum_spend', 'coupon_limit_user', 'sale_items', 'free_shipping_coupon']">
            <div class="row">""",
        new="""            :fields="['minimum_spend', 'maximum_spend', 'coupon_limit_user', 'sale_items', 'free_shipping_coupon']">
            <div class="row">
                <div class="form-group col-md-6 format">
                    {!! Form::select('applied_product[]', $product, old('applied_product'), ['class' => 'form-control', 'id' => 'applied_product_2', 'multiple']) !!}
                </div>""",
        test_file=TEST,
        filter='test_the_advanced_fields_are_inside_the_disclosure_and_the_essential_ones_are_outside',
    ),
    Mutation(
        name='5. the spend limits are left OUT of the section, so the requirement\'s named half is not met',
        path=CREATE,
        old="""                    {{ Form::label('minimum_spend', __('Minimum spend'), ['class' => 'form-label']) }}
                    {{ Form::number('minimum_spend', old('minimum_spend'), ['class' => 'form-control', 'aria-describedby' => 'minimum_spend-help']) }}""",
        new="""                    {{ Form::label('ss_spend_floor', __('Minimum spend'), ['class' => 'form-label']) }}
                    {{ Form::number('ss_spend_floor', old('ss_spend_floor'), ['class' => 'form-control']) }}""",
        test_file=TEST,
        # THE FIRST DRAFT OF THIS MUTATION PROVED NOTHING AND SURVIVED, WHICH IS WORTH KEEPING ON
        # THE RECORD: it renamed the LABEL and added `d-none` to the wrapper, leaving
        # `Form::number('minimum_spend', ...)` inside the section -- so the field really was still
        # there and the suite was right to be quiet. A mutation that does not do what its name says
        # reads as a gap in the tests and is a gap in the roster. It now renames the CONTROL.
        filter='test_the_advanced_fields_are_inside_the_disclosure_and_the_essential_ones_are_outside',
    ),

    # ---------------------------------------------------------------------------------------------
    # "Advanced WHEN NEEDED" -- the open state, in both directions, on all three edit surfaces
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='6. the coupon section NEVER opens, so a minimum spend in force is out of sight',
        path=EDIT,
        old=':open="$ssCouponAdvancedInUse"',
        new=':open="false"',
        test_file=TEST,
        filter='test_the_coupon_edit_section_is_closed_for_an_ordinary_coupon_and_open_when_a_spend_limit_is_set',
    ),
    Mutation(
        name='7. the coupon section ALWAYS opens, which is the flat grid with an extra heading',
        path=EDIT,
        old=':open="$ssCouponAdvancedInUse"',
        new=':open="true"',
        test_file=TEST,
        filter='test_the_coupon_edit_section_is_closed_for_an_ordinary_coupon_and_open_when_a_spend_limit_is_set',
    ),
    Mutation(
        name='8. the coupon open state reads a column that is never null, so it is always open',
        path=EDIT,
        old="$ssCouponAdvancedInUse = ($coupon->minimum_spend !== null && $coupon->minimum_spend !== '')",
        new="$ssCouponAdvancedInUse = ($coupon->sale_items !== null && $coupon->sale_items !== '')",
        test_file=TEST,
        filter='test_the_coupon_edit_section_is_closed_for_an_ordinary_coupon_and_open_when_a_spend_limit_is_set',
    ),
    Mutation(
        name='9. the loyalty section NEVER opens, so a merchant\'s own ceiling is hidden from them',
        path=LOYALTY,
        old=':open="$ssLoyaltyAdvancedInUse"',
        new=':open="false"',
        test_file=TEST,
        filter='test_the_loyalty_section_is_closed_on_the_defaults_and_open_once_a_rule_is_changed',
    ),
    Mutation(
        name='10. the loyalty section ALWAYS opens',
        path=LOYALTY,
        old=':open="$ssLoyaltyAdvancedInUse"',
        new=':open="true"',
        test_file=TEST,
        filter='test_the_loyalty_section_is_closed_on_the_defaults_and_open_once_a_rule_is_changed',
    ),
    Mutation(
        name='11. the loyalty open state is keyed on the WRONG default, so it opens on a fresh shop',
        path=LOYALTY,
        old="|| (int) $programme->maxOrderSharePercent !== \\App\\Support\\Loyalty\\LoyaltyProgramme::DEFAULT_MAX_ORDER_SHARE",
        new="|| (int) $programme->maxOrderSharePercent !== 999",
        test_file=TEST,
        filter='test_the_loyalty_section_is_closed_on_the_defaults_and_open_once_a_rule_is_changed',
    ),
    Mutation(
        name='12. the promotion section NEVER opens, so a variant-only money rule is invisible',
        path=PROMO,
        old=':open="$ssBogoAdvancedInUse"',
        new=':open="false"',
        test_file=TEST,
        filter='test_the_promotion_section_is_closed_on_the_defaults_and_open_once_the_scope_is_narrowed',
    ),
    Mutation(
        name='13. the promotion section ALWAYS opens',
        path=PROMO,
        old=':open="$ssBogoAdvancedInUse"',
        new=':open="true"',
        test_file=TEST,
        filter='test_the_promotion_section_is_closed_on_the_defaults_and_open_once_the_scope_is_narrowed',
    ),
    Mutation(
        name='14. the promotion open state stops watching the scope and watches only the ceiling',
        path=PROMO,
        old="$ssBogoAdvancedInUse = $rule->scope !== \\App\\Support\\Promotions\\BogoRule::DEFAULT_SCOPE",
        new="$ssBogoAdvancedInUse = false",
        test_file=TEST,
        filter='test_the_promotion_section_is_closed_on_the_defaults_and_open_once_the_scope_is_narrowed',
    ),

    # ---------------------------------------------------------------------------------------------
    # Keyboard, both languages, and one mechanism
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='15. the title is a bare string, so an Arabic merchant reads English',
        path=PROMO,
        old=""":title="__('How the free items are chosen')" """.rstrip() + '\n',
        new=""":title="'How the free items are chosen'" """.rstrip() + '\n',
        test_file=TEST,
        filter='test_the_section_reads_in_arabic_and_the_page_is_right_to_left',
    ),
    Mutation(
        name='16. the hint is a bare string, so the sentence under the title stays English',
        path=PROMO,
        old=":hint=\"__('Which items count as the same thing, and your own ceiling on one basket. The usual answers are already set.')\"",
        new=":hint=\"'Which items count as the same thing, and your own ceiling on one basket. The usual answers are already set.'\"",
        test_file=TEST,
        filter='test_the_section_reads_in_arabic_and_the_page_is_right_to_left',
    ),
    Mutation(
        name='17. a second disclosure mechanism is used beside the component',
        path=PROMO,
        old='                    <x-ss.advanced-fields class="mt-3"',
        new='                    <details class="ss-advanced mt-3"><summary>x</summary></details>\n                    <x-ss.advanced-fields class="mt-3"',
        test_file=TEST,
        filter='test_every_disclosure_uses_the_design_systems_own_component_rather_than_a_hand_rolled_one',
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
