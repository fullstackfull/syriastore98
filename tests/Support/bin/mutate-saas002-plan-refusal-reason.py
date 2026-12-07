#!/usr/bin/env python3
"""
SAAS-002's residual: a declined plan request says why, and the merchant is told.

THE SLICE HAS FOUR PARTS AND EACH FAILS DIFFERENTLY. The required-reason branch fails by letting a
blank refusal through; the audit key fails by leaving the trail and the merchant holding different
accounts of one decision; the notification fails SILENTLY, because nothing on any screen says a
notice was not sent; and the registry entry fails most quietly of all -- the row is written, the
merchant holds every permission, and `MerchantNotificationController` refuses the TYPE, so the
notice exists and nobody ever reads it.

THE LOCALE MUTATION IS THE ONE WORTH READING. Writing the notice in the REQUESTING locale is what
every other method in that service does, and it looks correct everywhere else: the operator is the
writer here and the merchant is the reader, so the merchant's bell would hold the operator's
language. A test that asserted the key rather than the SCRIPT would not catch it.

Run from the repository root:  python3 tests/Support/bin/mutate-saas002-plan-refusal-reason.py
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

TEST = 'tests/Feature/Saas/PlanRequestDecisionIsRecordedTest.php'
CONTROLLER = 'app/Http/Controllers/PlanRequestController.php'
SERVICE = 'app/Services/StoreNotificationService.php'

MUTATIONS = [
    Mutation(
        name='a blank reason is accepted again, so the merchant reads a refusal with no reason',
        path=CONTROLLER,
        old="""                    if ($reason === '') {""",
        new="""                    if (false) {""",
        test_file=TEST,
        filter='test_a_blank_reason_decides_nothing_at_all',
    ),
    Mutation(
        name='the reason is dropped from the trail, so the record and the merchant differ',
        path=CONTROLLER,
        old="""                        'reason' => $reason,
                    ]);""",
        new="""                    ]);""",
        test_file=TEST,
        filter='test_the_trail_carries_the_operators_own_words',
    ),
    Mutation(
        name='the merchant is never told, which is how it was before and shows on no screen',
        path=CONTROLLER,
        old="""                    app(\\App\\Services\\StoreNotificationService::class)->planRequestDeclined(""",
        new="""                    $this->notTold(""",
        test_file=TEST,
        filter='test_the_merchant_is_told_in_their_own_language_and_reads_the_reason',
    ),
    Mutation(
        name='the notice is written in the operator\'s language rather than the merchant\'s',
        path=SERVICE,
        old="""                'title' => __('Your plan request was declined', [], $locale),""",
        new="""                'title' => __('Your plan request was declined'),""",
        test_file=TEST,
        filter='test_the_merchant_is_told_in_their_own_language_and_reads_the_reason',
    ),
    Mutation(
        name='the reason is dropped from the notice, so the merchant knows only that they lost',
        path=SERVICE,
        old="""                    ? __('The platform declined your plan request. Reason: :reason', ['reason' => $reason], $locale)""",
        new="""                    ? __('Your plan request was declined', [], $locale)""",
        test_file=TEST,
        filter='test_the_notice_names_no_plan_when_the_plan_is_unknown_and_still_carries_the_reason',
    ),
    Mutation(
        name='the reason is dropped from the notice a merchant WITH a plan row reads',
        path=SERVICE,
        old="""                    : __('The platform declined your request for the :plan plan. Reason: :reason', [
                        'plan' => $plan,
                        'reason' => $reason,
                    ], $locale),""",
        new="""                    : __('Your plan request was declined', [], $locale),""",
        test_file=TEST,
        filter='test_the_merchant_is_told_in_their_own_language_and_reads_the_reason',
    ),
    Mutation(
        name='the type names no permission, so the notice is refused on the web and never read',
        path='app/Http/Controllers/MerchantNotificationController.php',
        old="""        'plan_request_declined' => 'Manage Plan',""",
        new="""        'plan_request_declined_unregistered' => 'Manage Plan',""",
        test_file=TEST,
        filter='test_the_notice_names_a_permission_or_no_merchant_can_read_it',
    ),
    Mutation(
        name='the reason is truncated, so the trail is not the sentence the merchant read',
        path=CONTROLLER,
        old="""                    $reason = mb_substr(trim((string) request('reason')), 0, 500);""",
        new="""                    $reason = mb_substr(trim((string) request('reason')), 0, 20);""",
        test_file=TEST,
        filter='test_the_trail_carries_the_operators_own_words',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
