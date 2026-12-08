#!/usr/bin/env python3
"""
GAP-353's seventh spelling: the admin app's plan screen reads the authorities.

THE THREE DEFECTS WERE ALL "A FIGURE COMPUTED LOCALLY AGREED WITH NOTHING", so every mutation here
puts one of them back. The grace-period one is the mutation that matters most: it is not a cosmetic
disagreement, it is the product telling a paying merchant their subscription has ended while their
store is still selling, and the only thing that can catch it is a test that drives the endpoint with
a grace-period fixture and compares against `SubscriptionLifecycle` rather than against a literal.

THE LAST TWO MUTATIONS ARE THE OPPOSITE DIRECTION: a key the shipped client reads must keep its
meaning, so `is_expired` is mutated to the OTHER plausible reading ("selling is stopped") and must
be caught by the case that pins it to `hasLapsed()`.

Run from the repository root:  python3 tests/Support/bin/mutate-gap353-admin-app-plan-screen.py
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

TEST = 'tests/Feature/Saas/AdminAppPlanScreenAgreesWithTheAuthoritiesTest.php'
HANDLER = 'app/Http/Controllers/Api/DashboardController.php'

MUTATIONS = [
    Mutation(
        name='the state is computed locally again, so a grace merchant reads "expired"',
        path=HANDLER,
        old="""        $planStatus = \\App\\Support\\Saas\\SubscriptionLifecycle::stateFor($user, $currentPlan);""",
        new="""        $planStatus = $planExpireDate && now()->startOfDay()->greaterThan(\\Carbon\\Carbon::parse($planExpireDate)->startOfDay()) ? 'expired' : 'active';""",
        test_file=TEST,
        filter='test_a_merchant_in_the_grace_period_is_not_told_their_store_has_stopped',
    ),
    Mutation(
        name='the selling consequence is dropped, so the app cannot tell grace from stopped',
        path=HANDLER,
        old="""        $restrictsNewSelling = \\App\\Support\\Saas\\SubscriptionLifecycle::restrictsNewSelling($user, $currentPlan);""",
        new="""        $restrictsNewSelling = false;""",
        test_file=TEST,
        filter='test_past_the_grace_period_the_app_says_new_selling_is_stopped',
    ),
    Mutation(
        name='the translated state goes back to the machine word a client would print raw',
        path=HANDLER,
        old="""                    'state_label' => \\App\\Support\\Saas\\SubscriptionStateText::label($planStatus),""",
        new="""                    'state_label' => $planStatus,""",
        test_file=TEST,
        filter='test_a_merchant_in_the_grace_period_is_not_told_their_store_has_stopped',
    ),
    Mutation(
        name='the lapsed sentence goes back to one that omits whether the store is selling',
        path=HANDLER,
        old="""                    'expire_message' => $isExpired
                        ? $sellingMessage""",
        new="""                    'expire_message' => $isExpired
                        ? 'Your plan has expired on ' . ($planExpireDate ? $user->dateFormat($planExpireDate) : '')""",
        test_file=TEST,
        filter='test_a_merchant_in_the_grace_period_is_not_told_their_store_has_stopped',
    ),
    Mutation(
        name='days remaining counts exclusively again, so the phone and the browser differ by one',
        path='app/Support/Saas/SubscriptionLifecycle.php',
        old="""        return (int) $today->diffInDays($end) + 1;""",
        new="""        return (int) $today->diffInDays($end);""",
        test_file=TEST,
        filter='test_the_days_remaining_figure_is_the_one_the_web_screen_prints',
    ),
    Mutation(
        name='products counts the whole tenant again, which no quota door agrees with',
        path=HANDLER,
        old="""        $usedProducts = (int) ($entitlements->usedInStore(\\App\\Support\\Saas\\PlanEntitlements::PRODUCTS, $storeId) ?? 0);""",
        new="""        $usedProducts = \\App\\Models\\Product::where('created_by', $user->id)->count();""",
        test_file=TEST,
        filter='test_the_products_figure_counts_the_store_the_app_asked_about',
    ),
    Mutation(
        name='staff counts the merchant\'s own admin rows again, where the seat door does not',
        path=HANDLER,
        old="""        $usedUsers = (int) ($entitlements->usedInStore(\\App\\Support\\Saas\\PlanEntitlements::STAFF, $storeId) ?? 0);""",
        new="""        $usedUsers = \\App\\Models\\User::where('created_by', $user->id)->where('type', '!=', 'super admin')->count();""",
        test_file=TEST,
        filter='test_the_staff_figure_uses_the_same_exclusions_as_the_seat_door',
    ),
    Mutation(
        name='the storage quota row is removed, leaving the brochure line beside three real ones',
        path=HANDLER,
        old="""                    'storage' => [
                        'max' => $maxStorage == -1 ? 'Unlimited' : $maxStorage,""",
        new="""                    'storage_removed' => [
                        'max' => $maxStorage == -1 ? 'Unlimited' : $maxStorage,""",
        test_file=TEST,
        filter='test_storage_is_a_quota_row_and_not_only_a_feature_string',
    ),
    Mutation(
        name='`is_expired` is given the OTHER reading, "selling is stopped", and changes meaning',
        path=HANDLER,
        old="""        $isExpired = \\App\\Support\\Saas\\SubscriptionLifecycle::hasLapsed($user);""",
        new="""        $isExpired = \\App\\Support\\Saas\\SubscriptionLifecycle::restrictsNewSelling($user, $currentPlan);""",
        test_file=TEST,
        filter='test_a_merchant_in_the_grace_period_is_not_told_their_store_has_stopped',
    ),
    Mutation(
        name='the no-seventh-spelling census is blinded, so a local expiry could return unseen',
        path=TEST,
        old="""        $spellings = ['greaterThan', 'diffInDays', 'expiring_soon', "'expired'"];""",
        new="""        $spellings = [];""",
        test_file=TEST,
        filter='test_the_handler_computes_no_subscription_arithmetic_of_its_own',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
