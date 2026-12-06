#!/usr/bin/env python3
r"""
`GAP-965` — MUTATIONS FOR "THE MERCHANT'S CUSTOMER SCREEN READS THE PROGRAMME THAT IS IN FORCE".

THE QUESTION THIS ROSTER ASKS. Fifteen cases went green on the implementation's second run, and a
third of them assert that something is ABSENT — no "not installed" sentence, no vacuous
reconciliation badge, no other store's balance. An absence assertion is satisfied by a screen that
shows nothing at all, so this roster breaks the limb in specific ways and names, for each, the case
that must go red.

TWO OF THEM ARE THE SLICE'S OWN HISTORY RATHER THAN INVENTIONS:

  * mutation 1 restores the single `LoyaltyBalance::available()` the controller passed before this
    change — i.e. the defect: every store running the FIRST-PARTY programme was told loyalty points
    were not installed while its shoppers held balances;
  * mutation 7 asks for the reconciliation in the first-party branch as well, which is what a
    "just read both" fix would have done. It is not a style question: `LoyaltyReconciliation`
    compares the ledger against the VENDORED column and answers `UNOBSERVABLE` without it, so the
    screen then carries a green "Balance matches the history" badge over the sentence "This history
    cannot be checked on this store."

MUTATED FILES are all this lane's: the controller's loyalty block, the partial, the programme's
cause map, and the Arabic catalogue.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

CONTROLLER = 'app/Http/Controllers/CustomerController.php'
VIEW = 'resources/views/customer/loyalty-history.blade.php'
PROGRAMME = 'app/Support/Loyalty/LoyaltyProgramme.php'
ARABIC = 'resources/lang/ar.json'

PANEL = 'tests/Feature/Marketing/MerchantCustomerLoyaltyPanelTest.php'
SCREEN = 'tests/Feature/Loyalty/CustomerLoyaltyHistoryScreenTest.php'

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # The controller: which programme answers
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='1. the pre-GAP-965 state: availability is the VENDORED column alone',
        path=CONTROLLER,
        old="                'available' => $ssVendoredInstalled || $ssProgrammeIsAuthority,",
        new="                'available' => $ssVendoredInstalled,",
        test_file=PANEL,
        filter='test_the_first_party_balance_is_shown_instead_of_the_not_installed_sentence',
    ),
    Mutation(
        name='2. the authority is always reported as the vendored module',
        path=CONTROLLER,
        old="""                'authority' => $ssVendoredInstalled
                    ? 'vendored'
                    : ($ssProgrammeIsAuthority ? 'programme' : 'none'),""",
        new="                'authority' => 'vendored',",
        test_file=PANEL,
        filter='test_the_derived_balance_is_explained_rather_than_reconciled',
    ),
    Mutation(
        name='3. the first-party balance is never read (the screen shows "Not available")',
        path=CONTROLLER,
        old="""                : ($ssProgrammeIsAuthority
                    ? \\App\\Support\\Loyalty\\LoyaltyProgramme::balanceFor($customerStoreId, (int) $customer->id)
                    : null);""",
        new='                : null;',
        test_file=PANEL,
        filter='test_the_first_party_balance_is_shown_instead_of_the_not_installed_sentence',
    ),
    Mutation(
        name='4. the balance is read for `getCurrentStore()` rather than the customer\'s own store (F169)',
        path=CONTROLLER,
        old="                    ? \\App\\Support\\Loyalty\\LoyaltyProgramme::balanceFor($customerStoreId, (int) $customer->id)",
        new="                    ? \\App\\Support\\Loyalty\\LoyaltyProgramme::balanceFor((int) getCurrentStore(), (int) $customer->id)",
        test_file=PANEL,
        filter='test_the_operator_sees_the_customers_own_stores_balance',
    ),
    Mutation(
        name='5. what the balance is worth is never computed',
        path=CONTROLLER,
        old="""                'worth' => $ssProgrammeIsAuthority && $ssBalance !== null && $ssBalance > 0
                    ? $ssProgramme->valueOf($ssBalance)
                    : null,""",
        new="                'worth' => null,",
        test_file=PANEL,
        filter='test_the_balance_is_shown_with_what_it_is_worth',
    ),
    Mutation(
        name='6. the point count is printed as money (the missing point value)',
        path=CONTROLLER,
        old='                    ? $ssProgramme->valueOf($ssBalance)',
        new='                    ? $ssBalance',
        test_file=PANEL,
        filter='test_the_balance_is_shown_with_what_it_is_worth',
    ),
    Mutation(
        name='7. the vendored reconciliation is asked for in the first-party branch too (a vacuous badge over a contradicting sentence)',
        path=CONTROLLER,
        old="""                'verdict' => $ssVendoredInstalled
                    ? \\App\\Support\\Loyalty\\LoyaltyReconciliation::forCustomer(
                        $customerStoreId,
                        (int) $customer->id
                    )
                    : null,""",
        new="""                'verdict' => \\App\\Support\\Loyalty\\LoyaltyReconciliation::forCustomer(
                    $customerStoreId,
                    (int) $customer->id
                ),""",
        test_file=PANEL,
        filter='test_the_derived_balance_is_explained_rather_than_reconciled',
    ),
    Mutation(
        name='8. a switched-off programme is reported as rewarding',
        path=CONTROLLER,
        old="                'rewarding' => $ssProgramme->rewardsAnything(),",
        new="                'rewarding' => true,",
        test_file=PANEL,
        filter='test_a_switched_off_programme_is_named_in_its_own_words',
    ),
    Mutation(
        name='9. the settings link is offered to everybody (a door the product then refuses)',
        path=CONTROLLER,
        old="                'may_configure' => \\App\\Services\\MarketingScreenAccess::refusal($user, 'Manage Loyalty') === null,",
        new="                'may_configure' => true,",
        test_file=PANEL,
        filter='test_the_loyalty_settings_link_follows_the_permission_that_guards_it',
    ),

    # ---------------------------------------------------------------------------------------------
    # The partial: what a merchant reads
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='10. the money figure and its label are dropped from the screen',
        path=VIEW,
        old="""                                <span class="d-block ss-muted">{{ __('What the balance is worth') }}</span>""",
        new="""                                <span class="d-block ss-muted">{{ __('Current points balance') }}</span>""",
        test_file=PANEL,
        filter='test_the_balance_is_shown_with_what_it_is_worth',
    ),
    Mutation(
        name='11. <bdi> is dropped from the money run (an RTL paragraph then renders the symbol at the wrong end)',
        path=VIEW,
        old='                                    <bdi>{{ currency_format_with_sym($ssLoyaltyWorth, $ssLoyaltyStoreId) }}</bdi>',
        new='                                    {{ currency_format_with_sym($ssLoyaltyWorth, $ssLoyaltyStoreId) }}',
        test_file=PANEL,
        filter='test_the_money_figure_is_bidi_isolated_in_a_right_to_left_store',
    ),
    Mutation(
        name='12. the currency hint is dropped, leaving an unlabelled money figure',
        path=VIEW,
        old="""                                <span class="d-block ss-muted">{{ __('In your shop currency.') }}</span>""",
        new='',
        test_file=PANEL,
        filter='test_the_balance_is_shown_with_what_it_is_worth',
    ),
    Mutation(
        name='13. the derived-balance sentence is dropped (the first-party branch explains nothing)',
        path=VIEW,
        old="                            {{ __('These points are the movements below added up, so the balance and the history cannot disagree.') }}",
        new='',
        test_file=PANEL,
        filter='test_the_derived_balance_is_explained_rather_than_reconciled',
    ),
    Mutation(
        name='14. the switched-off notice is dropped (off and zero become one statement)',
        path=VIEW,
        old="                                {{ __('The loyalty points programme is switched off for this store, so no new points are being earned.') }}",
        new='',
        test_file=PANEL,
        filter='test_a_switched_off_programme_is_named_in_its_own_words',
    ),
    Mutation(
        name='15. the switched-off notice fires for a programme that IS rewarding',
        path=VIEW,
        old='                        @if (! $ssLoyaltyRewarding)',
        new='                        @if ($ssLoyaltyRewarding)',
        test_file=PANEL,
        filter='test_a_switched_off_programme_is_named_in_its_own_words',
    ),
    Mutation(
        name='16. the per-movement cause is read on EARN rows instead of adjusting ones (every reversal reads "Adjustment")',
        path=VIEW,
        old="                                                @if ($ssMovement->kind === 'adjust')",
        new="                                                @if ($ssMovement->kind === 'earn')",
        test_file=PANEL,
        filter='test_an_exchange_adjustment_is_told_apart_from_a_refund_reversal',
    ),
    Mutation(
        name='17. the exchange and refund sentences are swapped (both are still on the page)',
        path=VIEW,
        old="""                                                        @case(\\App\\Support\\Loyalty\\LoyaltyProgramme::CAUSE_EXCHANGE)
                                                            <span class="d-block ss-muted">{{ __('Adjusted for an exchange') }}</span>
                                                            @break
                                                        @case(\\App\\Support\\Loyalty\\LoyaltyProgramme::CAUSE_REFUNDED)
                                                            <span class="d-block ss-muted">{{ __('Taken back because this order was refunded') }}</span>
                                                            @break""",
        new="""                                                        @case(\\App\\Support\\Loyalty\\LoyaltyProgramme::CAUSE_EXCHANGE)
                                                            <span class="d-block ss-muted">{{ __('Taken back because this order was refunded') }}</span>
                                                            @break
                                                        @case(\\App\\Support\\Loyalty\\LoyaltyProgramme::CAUSE_REFUNDED)
                                                            <span class="d-block ss-muted">{{ __('Adjusted for an exchange') }}</span>
                                                            @break""",
        test_file=PANEL,
        filter='test_each_cause_sentence_is_in_the_row_it_describes',
    ),
    Mutation(
        name='18. the partial defaults an unkeyed caller to the first-party branch',
        path=VIEW,
        old="    $ssLoyaltyAuthority = (string) ($loyalty['authority'] ?? ($ssLoyaltyAvailable ? 'vendored' : 'none'));",
        new="    $ssLoyaltyAuthority = (string) ($loyalty['authority'] ?? 'programme');",
        test_file=PANEL,
        filter='test_the_vendored_column_still_takes_precedence_and_keeps_its_reconciliation',
        expected='survives',
    ),

    # ---------------------------------------------------------------------------------------------
    # The cause map
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='19. the cause map compares by equality, so a shortfall note loses the cause',
        path=PROGRAMME,
        old='            if (str_starts_with($reason, $written)) {',
        new='            if ($reason === $written) {',
        test_file=PANEL,
        filter='test_a_shortfall_note_does_not_lose_the_cause',
    ),
    Mutation(
        name='20. the exchange limb is removed from the cause map',
        path=PROGRAMME,
        old="""        if (self::isExchangeReversal($reason)) {
            return self::CAUSE_EXCHANGE;
        }""",
        new='',
        test_file=PANEL,
        filter='test_each_cause_sentence_is_in_the_row_it_describes',
    ),
    Mutation(
        name='21. the refund literal drifts from what OrderRefundObserver writes',
        path=PROGRAMME,
        old="            'This order was refunded' => self::CAUSE_REFUNDED,",
        new="            'This order has been refunded' => self::CAUSE_REFUNDED,",
        test_file=PANEL,
        filter='test_premise_the_cause_map_names_the_reasons_the_real_writers_write',
    ),
    Mutation(
        name='22. every unrecognised reason is reported as a refund',
        path=PROGRAMME,
        old='        return self::CAUSE_OTHER;\n    }',
        new='        return self::CAUSE_REFUNDED;\n    }',
        test_file=PANEL,
        filter='test_premise_the_cause_map_names_the_reasons_the_real_writers_write',
    ),

    # ---------------------------------------------------------------------------------------------
    # The catalogue, and the honest empty state this change moved
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='23. an Arabic entry is replaced by its English key (HTTP 200, right direction, English words)',
        path=ARABIC,
        old='"What the balance is worth": "قيمة الرصيد"',
        new='"What the balance is worth": "What the balance is worth"',
        test_file=PANEL,
        filter='test_the_new_sentences_render_in_arabic',
    ),
    Mutation(
        name='24. the honest empty state is shown where a programme IS present',
        path=VIEW,
        old='                @if (! $ssLoyaltyAvailable)',
        new="                @if (! $ssLoyaltyAvailable || $ssLoyaltyAuthority === 'programme')",
        test_file=PANEL,
        filter='test_the_first_party_balance_is_shown_instead_of_the_not_installed_sentence',
    ),
    Mutation(
        name='25. the honest empty state is lost where there is genuinely NEITHER programme',
        path=VIEW,
        old="                        {{ __('The loyalty points programme is not installed on this store, so there are no points and no history to show.') }}",
        new="                        {{ __('No points movements recorded yet') }}",
        test_file=SCREEN,
        filter='test_with_neither_programme_the_screen_says_the_programme_is_not_installed',
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
