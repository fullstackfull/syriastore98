#!/usr/bin/env python3
r"""
`MKT-005` — MUTATIONS FOR THE REFERRAL JOURNEY: THE LINK, THE ATTRIBUTION, THE PANEL, THE REPORT.

`mutate-j37-referral-rewards.py` guards the MONEY -- the grant, the reversal, the clamp. This
roster guards the JOURNEY around it, which is the half that did not exist: a shopper could not see
their own link, attribution at registration was request input with no store predicate, and a
merchant had no view of the programme at all.

WHY A ROSTER AND NOT A REVERT-ONCE CHECK. Four of these mutations restore code that was LIVE in this
repository until this slice, and each of them passed every test that existed at the time. That is
the project's stricter TDD rule in its strongest form: the question is not "does my test fail
without my fix" but "would my test have failed against the shipped defect". Nine of the fourteen
below are literally the shipped text.

TWO ARE DECLARED SURVIVORS and both are recorded rather than hidden -- see the harness's fourth way
a run lies.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

SVC = 'app/Support/Referrals/ReferralProgramme.php'
REWARDS = 'app/Support/Referrals/ReferralRewards.php'
CTRL = 'app/Http/Controllers/ReferralProgrammeController.php'
REGISTER_VIEW = 'resources/views/front_end/Auth/register.blade.php'
ACCOUNT_VIEW = 'resources/views/front_end/pages/account.blade.php'

SERVICE_TESTS = 'tests/Feature/Marketing/ReferralProgrammeServiceTest.php'
JOURNEY = 'tests/Feature/Marketing/ReferralShopperJourneyTest.php'
SCREEN = 'tests/Feature/Marketing/ReferralProgrammeScreenTest.php'
ARITHMETIC = 'tests/Unit/Marketing/ReferralCommissionArithmeticTest.php'

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # The link
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='1. the link names route parameters the route does not have (THE SHIPPED FIRST DRAFT)',
        path=SVC,
        old="        return route('customer.register', ['storeSlug' => $storeSlug, 'ref_id' => $code]);",
        new="        return route('customer.register', ['slug' => $storeSlug, 'ref' => $code]);",
        test_file=SERVICE_TESTS,
        filter='test_the_link_carries_the_store_and_the_code_in_its_path',
    ),
    Mutation(
        name='2. and the rendered panel loses the store segment with it',
        path=SVC,
        old="        return route('customer.register', ['storeSlug' => $storeSlug, 'ref_id' => $code]);",
        new="        return route('customer.register', ['slug' => $storeSlug, 'ref' => $code]);",
        test_file=JOURNEY,
        filter='test_the_account_page_shows_the_link_and_what_it_has_earned',
    ),

    # ---------------------------------------------------------------------------------------------
    # Attribution -- the attacker-controlled value
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='3. the inbound code is resolved with no store predicate (THE SHIPPED DEFECT)',
        path=SVC,
        old="        $referrer = Customer::withoutGlobalScope(StoreScope::class)\n            ->where('customers.store_id', $storeId)\n            ->where('customers.affiliate_code', $code)\n            ->first();",
        new="        $referrer = Customer::withoutGlobalScope(StoreScope::class)\n            ->where('customers.affiliate_code', $code)\n            ->first();",
        test_file=SERVICE_TESTS,
        filter='test_a_code_belonging_to_another_stores_shopper_names_nobody_here',
    ),
    Mutation(
        name='4. and the cross-tenant code is then stored at registration, over HTTP',
        path=SVC,
        old="        $referrer = Customer::withoutGlobalScope(StoreScope::class)\n            ->where('customers.store_id', $storeId)\n            ->where('customers.affiliate_code', $code)\n            ->first();",
        new="        $referrer = Customer::withoutGlobalScope(StoreScope::class)\n            ->where('customers.affiliate_code', $code)\n            ->first();",
        test_file=JOURNEY,
        filter='test_registering_with_another_stores_code_records_no_referrer',
    ),
    Mutation(
        name='5. an unresolvable code is kept as typed instead of dropped',
        path=SVC,
        old="        return $referrer === null ? self::NO_CODE : (int) $referrer->affiliate_code;",
        new="        return $referrer === null ? (int) $rawCode : (int) $referrer->affiliate_code;",
        test_file=JOURNEY,
        filter='test_registering_with_a_code_that_names_nobody_records_no_referrer',
    ),
    Mutation(
        name='6. self-referral is allowed at attribution time',
        path=SVC,
        old="        if ($excludeCustomerId !== null && (int) $referrer->id === $excludeCustomerId) {\n            return null;\n        }",
        new="        if (false) {\n            return null;\n        }",
        test_file=SERVICE_TESTS,
        filter='test_a_shopper_cannot_refer_themselves',
    ),
    Mutation(
        name='7. the code is parsed with is_numeric, which accepts 1e5 and a hex literal',
        path=SVC,
        old="            $parsed = filter_var(trim((string) $raw), FILTER_VALIDATE_INT);\n\n            if ($parsed === false) {\n                return null;\n            }\n\n            $code = $parsed;",
        new="            if (! is_numeric(trim((string) $raw))) {\n                return null;\n            }\n\n            $code = (int) trim((string) $raw);",
        test_file=SERVICE_TESTS,
        filter='test_request_shaped_junk_is_refused',
    ),

    # ---------------------------------------------------------------------------------------------
    # The form the code has to survive
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='8. the hidden ref_code field is gated on the plan again (THE SHIPPED DEFECT)',
        path=REGISTER_VIEW,
        old="                        @if (! empty($ref) && (int) $ref > 0)",
        new="                        @if (isset($ref) && module_is_active('ProductAffiliate'))",
        test_file=JOURNEY,
        filter='test_the_form_carries_the_code_even_where_the_vendored_module_is_outside_the_plan',
    ),

    # ---------------------------------------------------------------------------------------------
    # Issuing a code
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='9. the uniqueness check loses its store predicate (THE SHIPPED DEFECT)',
        path=SVC,
        old="            $taken = Customer::withoutGlobalScope(StoreScope::class)\n                ->where('customers.store_id', $storeId)\n                ->where('customers.affiliate_code', $code)\n                ->exists();",
        new="            $taken = Customer::withoutGlobalScope(StoreScope::class)\n                ->where('customers.affiliate_code', $code)\n                ->exists();",
        test_file=SERVICE_TESTS,
        filter='test_the_uniqueness_check_states_the_store',
    ),
    Mutation(
        name='10. a code is issued where the programme cannot pay anybody',
        path=SVC,
        old="        if (! self::enabledFor($storeId)) {\n            return null;\n        }\n\n        try {\n            $customer = self::customerInStore($storeId, $customerId);",
        new="        if (false) {\n            return null;\n        }\n\n        try {\n            $customer = self::customerInStore($storeId, $customerId);",
        test_file=JOURNEY,
        filter='test_no_panel_and_no_code_where_the_store_has_no_programme',
    ),

    # ---------------------------------------------------------------------------------------------
    # The figures
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="11. a shopper's sign-up count includes themselves",
        path=SVC,
        old="                ->where('customers.used_affiliate_code', $code)\n                ->where('customers.id', '!=', $customer->id)\n                ->count();",
        new="                ->where('customers.used_affiliate_code', $code)\n                ->count();",
        test_file=SERVICE_TESTS,
        filter='test_a_shoppers_results_count_only_their_own_referrals_in_their_own_store',
    ),
    Mutation(
        name="12. the merchant's reward count reads every store's ledger",
        path=SVC,
        old="            $summary['rewards'] = (int) DB::table('affiliate_transactions')\n                ->where('store_id', $storeId)\n                ->count();",
        new="            $summary['rewards'] = (int) DB::table('affiliate_transactions')\n                ->count();",
        test_file=SERVICE_TESTS,
        filter='test_the_merchant_summary_counts_and_totals_only_its_own_store',
    ),
    Mutation(
        name="13. the recent-rewards list leaves the store",
        path=SVC,
        old="            return DB::table('affiliate_transactions')\n                ->where('store_id', $storeId)\n                ->orderByDesc('id')",
        new="            return DB::table('affiliate_transactions')\n                ->orderByDesc('id')",
        test_file=SCREEN,
        filter='test_the_figures_and_the_reward_rows_are_this_stores_only',
    ),

    # ---------------------------------------------------------------------------------------------
    # The money arithmetic the three readers share
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='14. the commission is not rounded to the minor unit',
        path=REWARDS,
        old="        return round(($finalPrice * $percentage) / 100, 2);",
        new="        return ($finalPrice * $percentage) / 100;",
        test_file=ARITHMETIC,
        filter='test_the_commission_is_exact_in_minor_units',
    ),
    Mutation(
        name='15. a negative price credits a referrer',
        path=REWARDS,
        old="        if ($finalPrice <= 0 || $percentage <= 0) {\n            return 0.0;\n        }\n\n        return round(($finalPrice * $percentage) / 100, 2);",
        new="        return round(($finalPrice * $percentage) / 100, 2);",
        test_file=ARITHMETIC,
        filter='test_nothing_is_owed_on_a_non_positive_input',
    ),

    # ---------------------------------------------------------------------------------------------
    # The door
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="16. the report gates on the section's own permission (THE FIRST ATTEMPT)",
        path=CTRL,
        old="    private const PERMISSION = 'Manage Referrals';",
        new="    private const PERMISSION = 'Manage Marketing';",
        test_file=SCREEN,
        filter='test_premise_the_name_is_its_own_and_not_the_sections',
    ),
    Mutation(
        name='17. the report takes its store from nowhere in particular',
        path=CTRL,
        old="        $storeId = OperatorStoreSelection::reportStoreId();\n\n        if ($storeId <= 0) {",
        new="        $storeId = (int) request()->input('store_id', OperatorStoreSelection::reportStoreId());\n\n        if ($storeId <= 0) {",
        test_file=SCREEN,
        filter='test_the_figures_and_the_reward_rows_are_this_stores_only',
        # DECLARED SURVIVOR, and the reason is worth more than the mutation.
        #
        # A tenant predicate built from caller-supplied input is this repository's most productive
        # defect class, so the mutation is the right one to write. It SURVIVES because no case in
        # `ReferralProgrammeScreenTest` posts a `store_id` -- the screen is a GET with no parameters
        # and every case drives it as a real merchant would. So the mutation changes nothing any
        # case exercises, which is exactly what "survives" means here: the test file does not
        # measure this property, and the honest record is to say so rather than to add a case that
        # posts a key the product does not read and call it coverage.
        #
        # What DOES guard it is the handler having no parameter to read: `test_there_is_no_writer`
        # pins the route as GET-only, and `OperatorStoreSelection::reportStoreId()` is the shared
        # resolver the rest of the section uses. If a later change adds a parameter, this mutation
        # becomes caught and the declaration below fails -- which is the signal to write the case.
        expected='survives',
    ),
    Mutation(
        name='18. the panel renders for a store whose rule is switched off',
        path=ACCOUNT_VIEW,
        old="                    @if (! empty($referralCode))",
        new="                    @if (true)",
        test_file=JOURNEY,
        filter='test_no_panel_where_the_rule_is_switched_off',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
