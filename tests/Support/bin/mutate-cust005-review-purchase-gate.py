#!/usr/bin/env python3
"""
`CUST-005` / owner question `J19` — THE REVIEW PURCHASE GATE. Mutation roster.
==================================================================================================

Every case in `ReviewPurchaseGateTest` and `ReviewSettingsPanelAppearanceTest` passed on its FIRST
run, because the implementation was written before them. That is exactly the situation this
project's stricter TDD rule exists for: a green first run proves the test executed, not that it
bites. This roster is the revert step, made repeatable.

WHAT IS DELIBERATELY NOT HERE. No mutation touches `VerifiedPurchase` — its clauses are
`VerifiedPurchaseReviewTest`'s and have their own roster. The mutations below are confined to the
gate, the two doors, the merchant's save path and the panel, which is what this slice added.

THE TWO DOORS' GATE BLOCKS ARE BYTE-IDENTICAL, so each anchor carries the last line of its own
docblock to make it unique. The harness asserts every anchor occurs EXACTLY ONCE before writing,
which is what makes that necessary rather than decorative: a non-unique anchor would be rejected,
and a stale one reported as "NOT APPLIED, proves nothing" instead of silently passing.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

GATE = 'app/Support/Commerce/ReviewEligibility.php'
API = 'app/Http/Controllers/Api/ApiController.php'
CONTROLLER = 'app/Http/Controllers/SettingController.php'
PANEL = 'resources/views/setting/review_setting.blade.php'
RAIL = 'resources/views/setting/index.blade.php'

BEHAVIOUR = 'tests/Feature/Commerce/ReviewPurchaseGateTest.php'
APPEARANCE = 'tests/Unit/Ui/ReviewSettingsPanelAppearanceTest.php'
RAIL_TEST = 'tests/Unit/Ui/SettingsTabRailKeyboardTest.php'
CONTRACT = 'tests/Unit/Ui/SettingsPanelContractTest.php'

READ = "        return is_string($value) && strtolower(trim($value)) === self::ON;"

MUTATIONS = [
    # ---------------------------------------------------------------- the gate's own decision
    Mutation(
        name='the gate defaults to ON, so every existing store starts refusing its shoppers',
        path=GATE,
        old=READ,
        new="        return true;",
        test_file=BEHAVIOUR,
        filter='test_a_store_that_has_not_turned_the_gate_on_still_accepts_an_unverified_review',
    ),
    Mutation(
        name='the gate can never be turned on, so the setting is decoration',
        path=GATE,
        old=READ,
        new="        return false;",
        test_file=BEHAVIOUR,
        filter='test_a_shopper_who_bought_nothing_is_refused_when_the_store_requires_a_purchase',
    ),
    Mutation(
        name='any non-empty stored value closes the gate, so `off` and `0` close it too',
        path=GATE,
        old=READ,
        new="        return ! empty($value);",
        test_file=BEHAVIOUR,
        filter='test_the_reader_only_closes_the_gate_for_an_explicit_on',
    ),
    Mutation(
        name='the stored value is not trimmed, so a padded `on` reads as no gate',
        path=GATE,
        old=READ,
        new="        return is_string($value) && strtolower($value) === self::ON;",
        test_file=BEHAVIOUR,
        filter='test_the_reader_only_closes_the_gate_for_an_explicit_on',
    ),
    Mutation(
        name='the settings read loses its store predicate (the P1-PLT-07 shape)',
        path=GATE,
        old="""            $value = Setting::where('store_id', $storeId)
                ->where('name', self::SETTING)
                ->value('value');""",
        new="""            $value = Setting::where('name', self::SETTING)
                ->value('value');""",
        test_file=BEHAVIOUR,
        filter='test_one_stores_gate_does_not_close_another_stores_review_surface',
    ),
    Mutation(
        name='an unresolvable store fails CLOSED, shutting a review surface nobody shut',
        path=GATE,
        old="""        if ($storeId <= 0) {
            return false;
        }""",
        new="""        if ($storeId <= 0) {
            return true;
        }""",
        test_file=BEHAVIOUR,
        filter='test_an_unresolvable_store_leaves_the_review_surface_open',
    ),
    Mutation(
        name='the gate stops asking the shared predicate and admits everyone',
        path=GATE,
        old="        return VerifiedPurchase::isVerified($customerId, $productId, $storeId);",
        new="        return true;",
        test_file=BEHAVIOUR,
        filter='test_a_shopper_who_bought_nothing_is_refused_when_the_store_requires_a_purchase',
    ),
    Mutation(
        name='the gate refuses everyone, including the shopper who did buy it',
        path=GATE,
        old="        return VerifiedPurchase::isVerified($customerId, $productId, $storeId);",
        new="        return false;",
        test_file=BEHAVIOUR,
        filter='test_a_shopper_who_did_buy_it_is_admitted_when_the_store_requires_a_purchase',
    ),
    Mutation(
        name='the refusal is an untranslated literal, so an Arabic shopper reads English',
        path=GATE,
        old="        return __('Only customers who have bought this product can review it.');",
        new="        return 'Only customers who have bought this product can review it.';",
        test_file=BEHAVIOUR,
        filter='test_every_string_this_slice_adds_is_translated_in_both_languages',
    ),

    # ---------------------------------------------------------------- the two doors
    Mutation(
        name='the gate is removed from `product_rating` (the first door)',
        path=API,
        old="""         * product, never from request input.
         */
        if (! \\App\\Support\\Commerce\\ReviewEligibility::allows($customer->id, $Product->id, $store->id)) {""",
        new="""         * product, never from request input.
         */
        if (false) {""",
        test_file=BEHAVIOUR,
        filter='test_a_shopper_who_bought_nothing_is_refused_when_the_store_requires_a_purchase',
    ),
    Mutation(
        name='the gate is removed from `add_review` (the second door)',
        path=API,
        old="""         * principal from `resolveStoreCustomer()`.
         */
        if (! \\App\\Support\\Commerce\\ReviewEligibility::allows($customer->id, $Product->id, $store->id)) {""",
        new="""         * principal from `resolveStoreCustomer()`.
         */
        if (false) {""",
        test_file=BEHAVIOUR,
        filter='test_a_shopper_who_bought_nothing_is_refused_when_the_store_requires_a_purchase',
    ),
    Mutation(
        # The CENSUS half: `if (false)` above keeps the text, so the two mutations are not
        # interchangeable -- this one deletes the call and is caught by the writer census, which
        # is what guards a THIRD door arriving ungated.
        name='the gate call disappears from `product_rating` entirely (the census half)',
        path=API,
        old="""         * product, never from request input.
         */
        if (! \\App\\Support\\Commerce\\ReviewEligibility::allows($customer->id, $Product->id, $store->id)) {
            $refusal = \\App\\Support\\Commerce\\ReviewEligibility::refusalMessage();

            return $this->error(['message' => $refusal], $refusal);
        }
""",
        new="""         * product, never from request input.
         */
""",
        test_file=BEHAVIOUR,
        filter='test_every_review_writer_on_the_storefront_api_consults_the_gate',
    ),
    Mutation(
        # THE FIRST DRAFT OF THIS ENTRY WAS A BAD MUTATION AND THE HARNESS SAID SO, which is worth
        # recording. It renamed `refusalMessage()` and was declared `survives` on the argument that
        # a fatal error at the call site would be reported as an ERROR rather than as this test's
        # assertion. The run came back `WRONGLY-CAUGHT`: PHPUnit files the fatal against the test
        # that triggered it, so the mutation "passed" for a reason that had nothing to do with the
        # 401. A mutation that is caught for the wrong reason proves exactly as little as a test
        # that is -- so it was replaced by the real thing below, which adds the status code the
        # handler deliberately does not pass.
        name='the refusal is answered as a 401, which logs every Flutter user out',
        path=API,
        old="""         * principal from `resolveStoreCustomer()`.
         */
        if (! \\App\\Support\\Commerce\\ReviewEligibility::allows($customer->id, $Product->id, $store->id)) {
            $refusal = \\App\\Support\\Commerce\\ReviewEligibility::refusalMessage();

            return $this->error(['message' => $refusal], $refusal);
        }""",
        new="""         * principal from `resolveStoreCustomer()`.
         */
        if (! \\App\\Support\\Commerce\\ReviewEligibility::allows($customer->id, $Product->id, $store->id)) {
            $refusal = \\App\\Support\\Commerce\\ReviewEligibility::refusalMessage();

            return $this->error(['message' => $refusal], $refusal, 401);
        }""",
        test_file=BEHAVIOUR,
        filter='test_a_refused_review_is_not_a_401',
    ),

    # ---------------------------------------------------------------- the merchant's save path
    Mutation(
        name='an unchecked switch writes `on`, so the gate can never be turned off',
        path=CONTROLLER,
        old="            : \\App\\Support\\Commerce\\ReviewEligibility::OFF;",
        new="            : \\App\\Support\\Commerce\\ReviewEligibility::ON;",
        test_file=BEHAVIOUR,
        filter='test_the_merchant_can_turn_the_gate_on_and_off_from_the_settings_panel',
    ),
    Mutation(
        name='the save path loses its permission check (the P1-SEC-27 shape)',
        path=CONTROLLER,
        old="""        if (! \\App\\Services\\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        session()->put(['setting_tab' => 'review_setting']);""",
        new="""        session()->put(['setting_tab' => 'review_setting']);""",
        test_file=BEHAVIOUR,
        filter='test_a_tenant_member_without_the_settings_permission_cannot_save_the_gate',
    ),
    Mutation(
        name="the save takes its store from request input instead of the principal's",
        path=CONTROLLER,
        old="""            $value,
            getCurrentStore(),
            auth()->user()->id
        );""",
        new="""            $value,
            $request->store_id,
            auth()->user()->id
        );""",
        test_file=BEHAVIOUR,
        filter='test_a_save_in_one_store_does_not_move_another_stores_row',
    ),
    Mutation(
        name="the tab's map entry goes, so the Review tab silently serves the EMAIL panel",
        path=CONTROLLER,
        old="                'review_setting' => 'setting.review_setting',",
        new="",
        test_file=BEHAVIOUR,
        filter='test_the_settings_screen_serves_this_panel_for_its_own_tab',
    ),

    # ---------------------------------------------------------------- the panel
    Mutation(
        name='the hint is no longer attached to the control it explains',
        path=PANEL,
        old='<fieldset class="ss-field" aria-describedby="review_requires_purchase-help">',
        new='<fieldset class="ss-field">',
        test_file=APPEARANCE,
        filter='test_the_switch_is_grouped_labelled_and_described',
    ),
    Mutation(
        name='the group loses its legend, so the question the switch answers is unnamed',
        path=PANEL,
        old='<legend class="ss-label">{{ __(\'Who can review a product\') }}</legend>',
        new='<p class="ss-label">{{ __(\'Who can review a product\') }}</p>',
        test_file=APPEARANCE,
        filter='test_the_switch_is_grouped_labelled_and_described',
    ),
    Mutation(
        name='the hint paints from a class the design system does not define',
        path=PANEL,
        old='<p class="ss-field__hint" id="review_requires_purchase-help">',
        new='<p class="text-secondary" id="review_requires_purchase-help">',
        test_file=APPEARANCE,
        filter='test_every_class_on_the_panel_is_defined_by_the_design_system',
    ),
    Mutation(
        name='the panel names a physical direction, so it is wrong in Arabic',
        path=PANEL,
        old='<div class="col-md-12">',
        new='<div class="col-md-12 text-left">',
        test_file=APPEARANCE,
        filter='test_the_panel_names_no_physical_direction',
    ),
    Mutation(
        name='the switch posts a name the handler does not read',
        path=PANEL,
        old='<x-ss.switch name="review_requires_purchase" id="review_requires_purchase" value="on"',
        new='<x-ss.switch name="reviewRequiresPurchase" id="review_requires_purchase" value="on"',
        test_file=CONTRACT,
        filter='test_the_panel_still_posts_the_same_fields',
    ),
    Mutation(
        name="the panel posts to another tab's route, so the save lands nowhere",
        path=PANEL,
        old="['route' => 'review.settings', 'method' => 'POST']",
        new="['route' => 'stock.settings', 'method' => 'POST']",
        test_file=CONTRACT,
        filter='test_the_panel_still_posts_to_the_same_route',
    ),
    Mutation(
        name='the tab vanishes from the rail, so the panel is unreachable by a merchant',
        path=RAIL,
        old='data-tab="review_setting" id="pills-review-tab"',
        new='data-tab="review_setting_x" id="pills-review-tab"',
        test_file=BEHAVIOUR,
        filter='test_the_settings_screen_serves_this_panel_for_its_own_tab',
        # DELIBERATELY EQUIVALENT: the behavioural test drives `POST /setting-form` directly, so it
        # cannot see the rail at all -- which is the point of keeping this entry. The rail is
        # guarded by `SettingsTabRailKeyboardTest`'s declared population (30 triggers, each with
        # `data-tab`, `data-url`, `role="tab"` and `aria-selected`), and the mutation below proves
        # THAT. Filed here as a survivor so the gap is written down rather than assumed covered.
        expected='survives',
    ),
    Mutation(
        name='a tab is removed from the rail without the census being told',
        path=RAIL,
        old='data-url="{{ route(\'setting.form\') }}" data-tab="review_setting"',
        new='data-tab="review_setting"',
        test_file=RAIL_TEST,
        filter='test_the_swap_preserves_every_data_attribute_the_fetch_depends_on',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
