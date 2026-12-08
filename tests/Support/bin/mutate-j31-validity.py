#!/usr/bin/env python3
"""
`J31`'s VALIDITY PERIODS — DOES THE SUITE NOTICE WHEN NOTHING LAPSES AGAIN?

The defect this closed was a NON-EVENT: an approval with the date left blank never expired, so every
mechanism downstream measured a fact nobody wrote. A non-event is the hardest thing to keep tested,
because the broken state produces no error, no log line and a green screen — so half this roster
removes the writer in a different way each time and asks whether anything notices.

  V1  the writer goes entirely -- the defect exactly as it was found.
  V2  the period is applied on REJECT as well, so a refusal starts a renewal clock.
  V3  the period OVERWRITES the reviewer's own date, which is the product overruling the person
      holding the document.
  V4  a date already on the record is re-stamped, which silently moves an expiry nobody changed.
  V5  the period leaks onto the two authorities the decision deliberately leaves without one, so a
      payment provider's own verification expires on Store Syria's clock.
  V6  a `0` period reads as "expires today" -- a configuration typo becoming a platform-wide money
      refusal, since `D-29` closes the withdrawal door on a lapse.
  V7  the merchant's screen stops stating the policy.
  V8  the operator's form stops saying what a blank date does, which is how "forever" became the
      shipped default.
  V9  the Arabic sentence is deleted, so `trans_choice` falls back to ENGLISH on an Arabic page:
      200, no error, no log line, and the only symptom is the wrong language.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

REVIEW = 'app/Services/Kyc/KycReview.php'
VALIDITY = 'app/Services/Kyc/KycValidity.php'
CONFIG = 'config/kyc.php'
MERCHANT_VIEW = 'resources/views/kyc/index.blade.php'
QUEUE_VIEW = 'resources/views/kyc/queue.blade.php'
AR = 'resources/lang/ar.json'
TEST = 'tests/Feature/Kyc/ApprovalCarriesAValidityPeriodTest.php'
SCREENS = 'tests/Feature/Kyc/KycScreensRenderBilinguallyTest.php'

MUTATIONS = [
    Mutation(
        name='V1 the writer goes entirely',
        path=REVIEW,
        old="            } elseif ($decision === self::APPROVE && $record->expires_on === null) {",
        new="            } elseif (false) {",
        test_file=TEST,
        filter='test_the_lapse_the_period_creates_really_restricts_withdrawals',
    ),
    Mutation(
        name='V2 the period is applied on reject too',
        path=REVIEW,
        old="            } elseif ($decision === self::APPROVE && $record->expires_on === null) {",
        new="            } elseif ($record->expires_on === null) {",
        test_file=TEST,
        filter='test_a_rejection_stamps_no_expiry',
    ),
    Mutation(
        name='V3 the period overwrites the reviewer own date',
        path=REVIEW,
        old="            if ($expiresOn !== null) {",
        new="            if ($expiresOn !== null && ! KycValidity::hasPeriod((string) $record->authority)) {",
        test_file=TEST,
        filter='test_the_reviewers_own_date_beats_the_period',
    ),
    Mutation(
        name='V4 a date already on the record is restamped',
        path=REVIEW,
        old="            } elseif ($decision === self::APPROVE && $record->expires_on === null) {",
        new="            } elseif ($decision === self::APPROVE) {",
        test_file=TEST,
        filter='test_a_date_already_on_the_record_is_not_restamped',
    ),
    Mutation(
        name='V5 the period leaks onto every authority',
        path=CONFIG,
        old="        'payment_provider' => null,\n        'government_licence' => null,\n    ],",
        new="        'payment_provider' => 365,\n        'government_licence' => 365,\n    ],",
        test_file=TEST,
        filter='test_premise_an_approval_with_no_period_and_no_date_never_lapses',
    ),
    Mutation(
        name='V6 a zero period reads as expires today',
        path=VALIDITY,
        old="        return $days > 0 ? $days : null;",
        new="        return $days;",
        test_file=TEST,
        filter='test_a_zero_or_negative_period_is_no_period_and_not_an_instant_lapse',
    ),
    Mutation(
        name='V7 the merchant screen stops stating the policy',
        path=MERCHANT_VIEW,
        old="                <p class=\"ss-muted\" data-ss-kyc-validity=\"{{ $authority }}\">",
        new="                <p class=\"ss-muted d-none\" data-ss-kyc-validity-hidden=\"{{ $authority }}\">",
        test_file=SCREENS,
        filter='test_the_validity_period_is_stated_on_both_screens_in_both_languages',
    ),
    Mutation(
        name='V8 the operator form stops saying what a blank date does',
        path=QUEUE_VIEW,
        old="                               aria-describedby=\"kyc-record-expires-help-{{ $record->id }}\">",
        new=">",
        test_file=SCREENS,
        filter='test_the_validity_period_is_stated_on_both_screens_in_both_languages',
    ),
    Mutation(
        name='V9 the arabic sentence is deleted so english renders on an arabic page',
        path=AR,
        old="\"{1} Valid for one year after approval.|[2,*] Valid for :count years after approval.\": \"{1} صالح لمدة سنة واحدة بعد الموافقة.|[2,*] صالح لمدة :count سنوات بعد الموافقة.\",\n    ",
        new="",
        test_file=SCREENS,
        filter='test_the_validity_period_is_stated_on_both_screens_in_both_languages',
    ),
]

if __name__ == '__main__':
    main(MUTATIONS)
