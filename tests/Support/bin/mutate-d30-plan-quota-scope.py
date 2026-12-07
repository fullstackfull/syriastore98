#!/usr/bin/env python3
"""
OWNER RULING `D-30`: a plan declares whether its quota counts per storefront or per account.

THE TWO DIRECTIONS ARE NOT SYMMETRIC HERE, which is why this roster is worth more than its size.
A basis that stops working one way lets a merchant with ten storefronts hold ten times the products
they paid for — a revenue leak. The OTHER way takes a live allowance away from every multi-storefront
merchant, which is the outcome the owner explicitly declined. So the roster drives BOTH: mutations
1–3 break the new `account` basis, and 4–5 break the `store` DEFAULT, i.e. they are the ones that
would silently narrow a subscription somebody has already paid for.

MUTATION 8 IS THE SECOND DECISION POINT, and it is on the roster because a coordinator ruling
the same day named this exact shape: two guards expressing one rule, each covering for the
other while nothing asserts either. `usedInStore()` reads the basis a SECOND time, for a
different question — not "how many" but "can this be known at all" — and the two bases have
opposite correct answers to an unresolved storefront. Deleting the basis limb leaves every
door enforcing correctly while the merchant's own screen reports "unknown" about a figure the
class knows exactly, which is the ruling's third condition failing silently.

MUTATION 6 IS THE ONE THAT MATTERS MOST AND LOOKS LIKE NOTHING. Removing the delegation in
`User::countProducts()` leaves the whole feature apparently working — the operator still picks a
basis, the plan still stores it, the merchant's screen still says it — while every one of the eight
doors, five first-party and three VENDORED, quietly keeps selling the old basis. That is the
"seventh door" condition in the ruling, and it is invisible to any test that reads the plan instead
of the counter.

Run from the repository root:
  python3 tests/Support/bin/mutate-d30-plan-quota-scope.py
  python3 tests/Support/bin/mutate-d30-plan-quota-scope.py --check
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

TEST = 'tests/Feature/Saas/PlanDeclaresHowItsQuotaIsCountedTest.php'
ENT = 'app/Support/Saas/PlanEntitlements.php'
SCOPE = 'app/Support/Saas/QuotaScope.php'

MUTATIONS = [
    Mutation(
        name='the counter ignores the basis and always narrows to one storefront',
        path=ENT,
        old="""        if ($this->quotaScope() === QuotaScope::STORE) {
            $query->where('store_id', $storeId);
        }""",
        new="""        if (true) {
            $query->where('store_id', $storeId);
        }""",
        test_file=TEST,
        filter='test_the_account_basis_counts_every_storefront_together',
    ),
    Mutation(
        name='the plan column is never read, so every plan sells the fallback basis',
        path=ENT,
        old="        return QuotaScope::normalise($this->plan?->quota_scope);",
        new="        return QuotaScope::STORE;",
        test_file=TEST,
        filter='test_the_account_basis_counts_every_storefront_together',
    ),
    Mutation(
        name='the merchant is told the wrong basis applies to them',
        path=SCOPE,
        old="            self::ACCOUNT => __('Your product limit is shared across all of your storefronts.'),",
        new="            self::ACCOUNT => __('Your product limit applies to each storefront on its own.'),",
        test_file=TEST,
        filter='test_the_merchant_screen_says_which_basis_applies_to_them',
    ),
    Mutation(
        name='THE NARROWING DIRECTION: the fallback becomes account-wide',
        path=SCOPE,
        old="    public const FALLBACK = self::STORE;",
        new="    public const FALLBACK = self::ACCOUNT;",
        test_file=TEST,
        filter='test_an_unreadable_basis_resolves_to_the_wider_of_the_two',
    ),
    Mutation(
        name='THE NARROWING DIRECTION: a silent save flips a stored account basis back',
        path='app/Http/Controllers/PlanController.php',
        old="""                    if (array_key_exists('quota_scope', $post)) {
                        $post['quota_scope'] = \\App\\Support\\Saas\\QuotaScope::normalise($post['quota_scope']);
                    }""",
        new="""                    $post['quota_scope'] = \\App\\Support\\Saas\\QuotaScope::normalise($post['quota_scope'] ?? null);""",
        test_file=TEST,
        filter='test_a_request_that_says_nothing_does_not_flip_a_stored_basis',
    ),
    Mutation(
        name='THE INVISIBLE ONE: the doors stop asking the one counter',
        path='app/Models/User.php',
        old="""        return \\App\\Support\\Saas\\PlanEntitlements::forActor($this)
            ->countProductsAgainstQuota(getCurrentStore());""",
        new="""        return Product::where('created_by', '=', $this->creatorId())->where('store_id', getCurrentStore())->count();""",
        test_file=TEST,
        filter='test_the_account_basis_counts_every_storefront_together',
    ),
    Mutation(
        name='the basis applies to the staff seat too, multiplying it by the storefront count',
        path=SCOPE,
        old="    private const SCOPED_QUOTAS = [PlanEntitlements::PRODUCTS];",
        new="    private const SCOPED_QUOTAS = [PlanEntitlements::PRODUCTS, PlanEntitlements::STAFF];",
        test_file=TEST,
        filter='test_the_rows_carry_a_basis_only_for_the_quota_that_has_two',
    ),
    Mutation(
        name='the REPORTING reader says "unknown" about a figure the account basis knows exactly',
        path=ENT,
        old="""                if ($this->quotaScope() === QuotaScope::STORE
                    && ($storeId === null || $storeId === '')) {
                    return null;
                }""",
        new="""                if ($storeId === null || $storeId === '') {
                    return null;
                }""",
        test_file=TEST,
        filter='test_the_reported_figure_is_unknown_only_when_the_basis_makes_it_unknowable',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
