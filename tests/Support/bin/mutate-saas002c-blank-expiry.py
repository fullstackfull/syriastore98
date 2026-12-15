#!/usr/bin/env python3
"""
`SAAS-002` (c): a BLANK `users.plan_expire_date` is reconstructed from the settled payment.

THE TWO DIRECTIONS ARE NOT SYMMETRIC AND THE ROSTER IS BUILT AROUND THAT. Evidence that stops being
consulted costs a paying merchant their plan, its modules and every storefront past the free plan's
allowance — the defect this slice closed. Evidence that becomes GENEROUS invents a subscription
nobody paid for, which is free inventory and a money defect in the other direction. Mutations 1–4
make it generous (accept an unsettled payment, another plan's payment, ANOTHER ACCOUNT's payment,
a row with no usable timestamp); mutation 5 makes it answer for a value somebody actually wrote;
mutation 6 disconnects it from the decision; mutation 7 is the one the UNIT suite caught, and it is
the reason that suite is on this roster at all: without bound 0 the decider needs a database, and
the predicate is driven over in-memory `User` objects with no connection.

MUTATION 3 IS THE ONE TO READ. Dropping the `user_id` predicate lets any account's settled purchase
of the same plan reconstruct any other account's expiry — a cross-account entitlement grant that
every behavioural case in the file would still pass, because each one has a payer. Only the case
that seeds a STRANGER's payment sees it, and that case carries its own premise so it cannot pass by
having a broken fixture.

MUTATION 6 IS THE DISCONNECTED WIRE. Dropping the consultation leaves `PaidThroughEvidence` intact
and fully correct, with every one of its own cases still passing, while nothing on the login path
asks it — the original defect with a well-tested class beside it. The behavioural cases WOULD go
red, but as *"the merchant was downgraded"*, which reads like a policy change rather than a wire
that is not connected; it is filtered onto the case that names the connection so the next reader is
sent to the right place.

Run from the repository root:
  python3 tests/Support/bin/mutate-saas002c-blank-expiry.py
  python3 tests/Support/bin/mutate-saas002c-blank-expiry.py --check
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

TEST = 'tests/Feature/Saas/BlankExpiryIsReconstructedTest.php'
EVIDENCE = 'app/Support/Saas/PaidThroughEvidence.php'
DECIDER = 'app/Support/Saas/SubscriptionLifecycle.php'

MUTATIONS = [
    Mutation(
        name='GENEROUS: any payment counts, settled or not',
        path=EVIDENCE,
        old="            if (SubscriptionInvoices::isSettled($purchase->payment_status)) {",
        new="            if (true) {",
        test_file=TEST,
        filter='test_an_unsettled_payment_is_not_evidence_of_a_period',
    ),
    Mutation(
        name='GENEROUS: a purchase of ANY plan grants this plan a period',
        path=EVIDENCE,
        old="            ->where('plan_id', '=', $plan->id)\n",
        new="",
        test_file=TEST,
        filter='test_a_payment_for_a_different_plan_is_not_evidence_for_this_one',
    ),
    Mutation(
        name='THE CROSS-ACCOUNT ONE: the owner predicate is dropped',
        path=EVIDENCE,
        old="            ->where('user_id', '=', $user->getKey())\n",
        new="",
        test_file=TEST,
        filter='test_another_accounts_payment_cannot_reconstruct_this_accounts_expiry',
    ),
    Mutation(
        name='GENEROUS: a row with no usable timestamp is treated as bought now',
        path=EVIDENCE,
        old="""        if ($anchor === null) {
            return null;
        }

        return PaidPeriod::endsAt($plan, $anchor);""",
        new="""        return PaidPeriod::endsAt($plan, $anchor ?? \\Carbon\\CarbonImmutable::now());""",
        test_file=TEST,
        filter='test_a_purchase_with_no_usable_timestamp_is_refused',
    ),
    Mutation(
        name='a present-but-unreadable expiry is answered for instead of left alone',
        path=EVIDENCE,
        old="        return trim((string) $value) === '';",
        new="        return true;",
        test_file=TEST,
        filter='test_an_unreadable_but_present_expiry_is_left_exactly_as_it_stands',
    ),
    Mutation(
        name='THE INVISIBLE ONE: the decision stops consulting the evidence',
        path=DECIDER,
        old="        $expiry = self::expiry($user) ?? PaidThroughEvidence::forAccount($user);",
        new="        $expiry = self::expiry($user);",
        test_file=TEST,
        filter='test_the_downgrade_decision_is_the_caller_of_the_evidence',
    ),
    Mutation(
        name='BOUND 0 REMOVED: the decider starts requiring a database',
        path=EVIDENCE,
        old="""        if (! $user->exists) {
            return null;
        }""",
        new="""        if (false) {
            return null;
        }""",
        test_file='tests/Unit/Saas/SubscriptionLifecycleTest.php',
        filter='test_the_auth_site_predicate_keeps_treating_an_empty_expiry_as_a_downgrade',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
