#!/usr/bin/env python3
r"""
`GAP-966` — MUTATIONS FOR "THE VIP TIER READS WHICHEVER LOYALTY PROGRAMME IS IN FORCE".

THE QUESTION THIS ROSTER ASKS. Three of the eleven cases in the new file PASSED BEFORE the fix —
they assert that something does NOT happen (another tenant's points, the vendored observer's rows,
the vendored column's precedence), and before the change the rule narrowed to `1 = 0` for every
input, which satisfies all three. That is the clearest possible instance of this project's
"passes for the wrong reason" family, so the roster breaks the limb in specific ways and names, for
each, the case that must go red.

MUTATION 1 IS THE DEFECT ITSELF: the capability back to the vendored column alone, which is where
`MKT-005`'s only expression of «VIP» stood until this change — unavailable on every store running
the programme that actually holds balances.

MUTATED FILES are this lane's: the segment rule's capability gate and its evaluator.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

RULE = 'app/Support/Segments/SegmentDefinition.php'

FIRST_PARTY = 'tests/Feature/Marketing/VipLoyaltySegmentFirstPartyTest.php'
VENDORED = 'tests/Feature/Marketing/VipTierSegmentRuleTest.php'

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # The capability: which balance the gate asks about
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='1. the pre-GAP-966 state: the capability is the VENDORED column alone',
        path=RULE,
        old="""            self::CAPABILITY_LOYALTY_BALANCE => \\App\\Support\\Loyalty\\LoyaltyBalance::available()
                || \\App\\Support\\Loyalty\\LoyaltyProgramme::substrateAvailable(),""",
        new="""            self::CAPABILITY_LOYALTY_BALANCE => \\App\\Support\\Loyalty\\LoyaltyBalance::available(),""",
        test_file=FIRST_PARTY,
        filter='test_the_rule_is_offered_where_the_first_party_programme_is_the_authority',
    ),
    Mutation(
        name='2. the capability is met unconditionally (the gate is disabled)',
        path=RULE,
        old="""            self::CAPABILITY_LOYALTY_BALANCE => \\App\\Support\\Loyalty\\LoyaltyBalance::available()
                || \\App\\Support\\Loyalty\\LoyaltyProgramme::substrateAvailable(),""",
        new="""            self::CAPABILITY_LOYALTY_BALANCE => true,""",
        test_file=VENDORED,
        filter='test_the_loyalty_rule_is_not_offered_where_neither_programme_is_observable',
    ),
    Mutation(
        name='3. an unknown capability is reported as met (a typo would offer an unevaluable rule)',
        path=RULE,
        old='            default => false,\n        };',
        new='            default => true,\n        };',
        test_file=FIRST_PARTY,
        filter='test_an_unknown_capability_is_not_met',
    ),

    # ---------------------------------------------------------------------------------------------
    # The evaluator: the derived balance
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='4. the first-party branch narrows to nothing (the capability is widened and the rule still answers nobody)',
        path=RULE,
        old="""        $query->whereIn('customers.id', function ($sub) use ($storeId, $points): void {""",
        new="""        $query->whereRaw('1 = 0');

        $query->whereIn('customers.id', function ($sub) use ($storeId, $points): void {""",
        test_file=FIRST_PARTY,
        filter='test_the_threshold_selects_on_the_first_party_balance',
    ),
    Mutation(
        name='5. the vendored column stops taking precedence (the first-party branch answers for it too)',
        path=RULE,
        old='        if (\\App\\Support\\Loyalty\\LoyaltyBalance::available()) {',
        new='        if (! \\App\\Support\\Loyalty\\LoyaltyBalance::available()) {',
        test_file=FIRST_PARTY,
        filter='test_where_the_vendored_column_exists_it_is_still_the_authority',
    ),
    Mutation(
        name='6. the store predicate is dropped from the subquery (another tenant\'s points count)',
        path=RULE,
        old="                ->where('store_id', $storeId)\n                ->where('source', \\App\\Support\\Loyalty\\LoyaltyProgramme::SOURCE)",
        new="                ->where('source', \\App\\Support\\Loyalty\\LoyaltyProgramme::SOURCE)",
        test_file=FIRST_PARTY,
        filter='test_another_stores_points_do_not_make_this_stores_customer_a_vip',
    ),
    Mutation(
        name='7. the store predicate becomes `getCurrentStore()` rather than the segment\'s own store (F169)',
        path=RULE,
        old="                ->where('store_id', $storeId)",
        new="                ->where('store_id', (int) getCurrentStore())",
        test_file=FIRST_PARTY,
        filter='test_the_store_predicate_is_the_segments_own_store',
    ),
    Mutation(
        name='8. the source predicate is dropped (the vendored observer\'s balance is summed in as well)',
        path=RULE,
        old="                ->where('source', \\App\\Support\\Loyalty\\LoyaltyProgramme::SOURCE)\n                ->groupBy('customer_id')",
        new="                ->groupBy('customer_id')",
        test_file=FIRST_PARTY,
        filter='test_the_vendored_observers_rows_do_not_count_toward_the_tier',
    ),
    Mutation(
        name='9. the threshold counts MOVEMENTS instead of summing the balance',
        path=RULE,
        old="                ->havingRaw('SUM(points_delta) >= ?', [$points])",
        new="                ->havingRaw('COUNT(*) >= ?', [$points])",
        test_file=FIRST_PARTY,
        filter='test_the_threshold_selects_on_the_first_party_balance',
    ),
    Mutation(
        name='10. the comparison becomes strictly greater, so a customer exactly on the threshold is out',
        path=RULE,
        old="                ->havingRaw('SUM(points_delta) >= ?', [$points])",
        new="                ->havingRaw('SUM(points_delta) > ?', [$points])",
        test_file=FIRST_PARTY,
        filter='test_the_threshold_selects_on_the_first_party_balance',
    ),
    Mutation(
        name='11. a zero threshold narrows to the customers who HAVE a movement (the orWhereNull lesson in aggregate shape)',
        path=RULE,
        old='        if ($points <= 0) {\n            return;\n        }',
        new='',
        test_file=FIRST_PARTY,
        filter='test_a_threshold_of_zero_includes_a_customer_who_never_earned_a_point',
    ),
    Mutation(
        name='12. the aggregate is grouped by store rather than by customer',
        path=RULE,
        old="                ->groupBy('customer_id')",
        new="                ->groupBy('store_id')",
        test_file=FIRST_PARTY,
        filter='test_the_threshold_selects_on_the_first_party_balance',
    ),

    # ---------------------------------------------------------------------------------------------
    # The capability gate's own doctrine, which this change did NOT touch
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='13. an unevaluable rule is IGNORED rather than narrowing to nothing (the dangerous reading)',
        path=RULE,
        old="""        if (! self::capabilityMet(self::RULES['min_loyalty_points'])) {
            $query->whereRaw('1 = 0');

            return;
        }""",
        new="""        if (! self::capabilityMet(self::RULES['min_loyalty_points'])) {
            return;
        }""",
        test_file=VENDORED,
        filter='test_with_no_capability_at_all_the_rule_matches_nobody_rather_than_everybody',
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
