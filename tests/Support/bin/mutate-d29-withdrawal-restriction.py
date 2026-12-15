#!/usr/bin/env python3
"""
`D-29` — DOES THE RESTRICTION'S TEST SUITE NOTICE WHEN THE RULING STOPS BEING OBEYED?

This is a money refusal, so the mutations are the ones that would let money leave when it should
not, or stop it when it should not — and the second kind is the one a reader is tempted to dismiss:

  M1  the restriction never blocks — the pre-`D-29` state, where a lapse cost nothing.
  M2  an ABSENCE counts as a lapse, which with the ruled default pauses EVERY withdrawal on the
      platform for four document-kind cells nobody has decided to fill.
  M3  an authority missing from the config costs nothing instead of restricting.
  M4  the per-authority switch is ignored, so the ruling's "configurable" is a word.
  M5  the stored status is trusted instead of the date, so a missed sweep GRANTS a withdrawal.
      (M2 and M5 mutate the same two lines in opposite directions: M2 drops the status requirement
      and must pause a store that was never verified, M5 drops the date requirement and must stop
      pausing one whose expiry has passed. Either alone would be satisfied by a one-sided rule.)
  M6  an `expired` row stops restricting on its own.
  M7  the request door stops refusing.
  M8  the pay door stops refusing — the half that makes the control real rather than cosmetic.
  M9  the REJECT door starts refusing, stranding the merchant's own money inside the control.
  M10 the notice fires at the cliff instead of before it.
  M11 the notice window is ignored, so every valid verification reads as expiring soon.
  M12 the finance screen offers a form that would be refused.
  M13 the refusal stops naming WHICH verification lapsed.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

SERVICE = 'app/Services/Kyc/KycWithdrawalRestriction.php'
FINANCE = 'app/Http/Controllers/StoreFinanceController.php'
VIEW = 'resources/views/finance/index.blade.php'
TEST = 'tests/Feature/Kyc/WithdrawalIsRefusedAfterAVerificationLapsesTest.php'

MUTATIONS = [
    Mutation(
        name='M1 the restriction never blocks (the pre-D-29 state)',
        path=SERVICE,
        old="        return self::lapsedFor($storeId, $asOf)->isNotEmpty();",
        new="        return false;",
        test_file=TEST,
        filter='test_an_expired_verification_pauses_the_withdrawal_door',
    ),
    # THE FIRST VERSION OF THIS MUTATION SURVIVED, AND THE SURVIVOR WAS THE FINDING.
    #
    # It deleted a `whereIn('status', [APPROVED, EXPIRED])` from the query and the suite stayed
    # green -- because `restricts()` asked the same question again, so each guard covered for the
    # other and NOTHING was asserting the rule that keeps the ruled default from pausing every
    # withdrawal on the platform. The query filter was REMOVED rather than the mutation re-aimed:
    # two guards that make each other untestable are worse than one that is driven.
    Mutation(
        name='M2 an absence counts as a lapse',
        path=SERVICE,
        old="        return (string) $record->status === KycVerification::APPROVED\n            && ! $record->isCurrent($at);",
        new="        return ! $record->isCurrent($at);",
        test_file=TEST,
        filter='test_a_store_that_was_never_verified_is_not_restricted',
    ),
    Mutation(
        name='M3 an authority missing from the config costs nothing',
        path=SERVICE,
        old="        return (bool) ($map[$key] ?? true);",
        new="        return (bool) ($map[$key] ?? false);",
        test_file=TEST,
        filter='test_an_authority_missing_from_the_configuration_still_restricts',
    ),
    Mutation(
        name='M4 the per-authority switch is ignored',
        path=SERVICE,
        old="        if (! self::enabledFor((string) $record->authority)) {\n            return false;\n        }",
        new="",
        test_file=TEST,
        filter='test_the_restriction_is_per_authority_and_can_be_switched_off',
    ),
    Mutation(
        name='M5 the stored status is trusted instead of the date',
        path=SERVICE,
        old="        return (string) $record->status === KycVerification::APPROVED\n            && ! $record->isCurrent($at);",
        new="        return false;",
        test_file=TEST,
        filter='test_a_record_the_sweep_has_marked_expired_pauses_it_too_and_the_sweep_is_not_needed',
    ),
    Mutation(
        name='M6 an expired row stops restricting on its own',
        path=SERVICE,
        old="        if ((string) $record->status === KycVerification::EXPIRED) {\n            return true;\n        }",
        new="",
        test_file=TEST,
        filter='test_the_restriction_is_per_authority_and_can_be_switched_off',
    ),
    Mutation(
        name='M7 the request door stops refusing',
        path=FINANCE,
        old="""        if (KycWithdrawalRestriction::blocks((int) $storeId)) {
            return redirect()
                ->route('finance.index')
                ->with('error', KycWithdrawalRestriction::refusalMessage((int) $storeId));
        }""",
        new="",
        test_file=TEST,
        filter='test_an_expired_verification_pauses_the_withdrawal_door',
    ),
    Mutation(
        name='M8 the pay door stops refusing',
        path=FINANCE,
        old="""        if (KycWithdrawalRestriction::blocks((int) $storeId)) {
            return redirect()
                ->back()
                ->with('error', KycWithdrawalRestriction::refusalMessage((int) $storeId));
        }""",
        new="",
        test_file=TEST,
        filter='test_paying_an_approved_withdrawal_is_refused_after_a_lapse_but_rejecting_it_is_not',
    ),
    Mutation(
        name='M9 the reject door starts refusing, stranding the merchant money',
        path=FINANCE,
        old="""        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore(
                'rejectWithdrawal',
                redirect()->back()
            );
        }""",
        new="""        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore(
                'rejectWithdrawal',
                redirect()->back()
            );
        }

        if (KycWithdrawalRestriction::blocks((int) $storeId)) {
            return redirect()->back()->with('error', 'mutant');
        }""",
        test_file=TEST,
        filter='test_paying_an_approved_withdrawal_is_refused_after_a_lapse_but_rejecting_it_is_not',
    ),
    Mutation(
        name='M10 the notice fires at the cliff instead of before it',
        path=SERVICE,
        old="                && ! $record->isCurrent($deadline))",
        new="                && ! $record->isCurrent($at))",
        test_file=TEST,
        filter='test_the_merchant_is_warned_before_the_cliff_and_not_at_it',
    ),
    Mutation(
        name='M11 the notice window is ignored',
        path=SERVICE,
        old="        $deadline = $at->copy()->addDays(max(0, (int) config('kyc.renewal_notice_days', 30)));",
        new="        $deadline = $at->copy()->addYears(100);",
        test_file=TEST,
        filter='test_the_merchant_is_warned_before_the_cliff_and_not_at_it',
    ),
    Mutation(
        name='M12 the finance screen offers a form that would be refused',
        path=VIEW,
        old="        @if(auth()->user()->isAbleTo('Request Finance Withdrawal') && ! ($kycWithdrawalsBlocked ?? false))",
        new="        @if(auth()->user()->isAbleTo('Request Finance Withdrawal'))",
        test_file=TEST,
        filter='test_the_finance_screen_hides_the_form_and_says_why',
    ),
    Mutation(
        name='M13 the refusal stops naming which verification lapsed',
        path=SERVICE,
        old="            'kinds' => $names === [] ? __('Store Syria verification') : implode($glue, $names),",
        new="            'kinds' => __('verification'),",
        test_file=TEST,
        filter='test_the_restriction_is_per_authority_and_can_be_switched_off',
    ),
]

if __name__ == '__main__':
    main(MUTATIONS)
