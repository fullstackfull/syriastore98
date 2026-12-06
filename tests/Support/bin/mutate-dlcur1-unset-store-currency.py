#!/usr/bin/env python3
"""
`D-L-CUR-1` -- DOES THE SUITE NOTICE WHEN THE DENOMINATION DISCLOSURE GOES BACK TO SILENCE?

This project's rule is stricter than "write the test first": after the fix, revert it and confirm
the test fails again. Eight of the twelve cases in `UnsetStoreCurrencyDisclosureTest` were red
before the sentence existed -- the two that passed are named here, because both passed for a reason
worth keeping:

  * the PREMISE case passed because it measures what the readers ALREADY did (consult the
    merchant's own `defult_currancy`), and that measurement is what decided this slice adds no
    setting, no form and no route. A premise that is red is a premise that was wrong.
  * the STORELESS case passed because `note()` was already `''` for a non-positive store id, and
    the whole point of `$storeKnown` is that it STAYS `''` once the unconfigured branch exists.
    Entries 7 and 8 below are what make that non-accident.

TWO THINGS THIS ROSTER PINS THAT A READER WOULD NOT EXPECT:

  * THE DECISION IS CENTRAL, SO MOST ENTRIES AIM AT ONE METHOD. `ReportFigureNote::
    denominationSentence()` replaced the same `if/elseif` standing in three places, with the
    configured sentence's key written out in two of them. A roster against the old shape needed a
    mutation per copy and each was covered by the other copy's test; aiming at one method is what
    makes a single red the proof.
  * ONE ENTRY IS DRIVEN BY SOMEBODY ELSE'S RATCHET. Entry 10 removes the export's denomination and
    is detected by `ReportExportsCarryTheScreensCaveatTest`, not by this slice's own file -- that
    ratchet is what FOUND the missing export sentence in the first place, so proving it still bites
    is worth more than a second assertion of my own.

Each mutation removes exactly one thing the slice decided.
"""
import sys, pathlib
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

NOTE = 'app/Support/Reports/ReportFigureNote.php'
NARROW = 'app/Support/Reports/ReportCurrencyNarrowing.php'
DIM = 'app/Support/Reports/DimensionPeriodRevenue.php'
VALUE = 'app/Support/Customers/CustomerOrderValue.php'
VIEW = 'resources/views/customer/index.blade.php'
TEST = 'tests/Feature/Reports/UnsetStoreCurrencyDisclosureTest.php'
EXPORTS = 'tests/Feature/Reports/ReportExportsCarryTheScreensCaveatTest.php'

MUTATIONS = [
    Mutation(
        name='1. the shared sentence is empty, so every surface goes back to silence',
        path=NOTE,
        old="""        return __('Your store currency is not set, so these amounts are counted in :code because that is what your orders recorded, not because it was chosen. Nothing is converted. You can set your store currency in Settings.', [
            'code' => $inferredCode,
        ]);""",
        new="        return '';",
        test_file=TEST,
        filter='test_a_store_whose_currency_is_not_set_is_told_so_rather_than_told_nothing',
    ),
    Mutation(
        name='2. the sentence reuses the phrase reserved for a currency the merchant CHOSE',
        path=NOTE,
        old="return __('Your store currency is not set, so these amounts are counted in :code",
        new="return __('Amounts are counted in :code. Your store currency is not set, so these are in :code",
        test_file=TEST,
        filter='test_the_sentence_never_claims_the_merchant_chose_the_code',
    ),
    Mutation(
        name='3. the one decision never gives the unconfigured answer (the pre-slice behaviour)',
        path=NOTE,
        old="        return $storeKnown ? self::storeCurrencyNotSet($code) : '';",
        new="        return '';",
        test_file=TEST,
        filter='test_a_store_whose_currency_is_not_set_is_told_so_rather_than_told_nothing',
    ),
    Mutation(
        name='4. the decision forgets that no store resolved, and lectures a storeless principal',
        path=NOTE,
        old="        return $storeKnown ? self::storeCurrencyNotSet($code) : '';",
        new="        return self::storeCurrencyNotSet($code);",
        test_file=TEST,
        filter='test_one_decision_covers_all_three_denomination_answers',
    ),
    Mutation(
        name='5. the configured answer is lost, so a store that DID choose is told it did not',
        path=NOTE,
        old="        if ($configured) {\n            return __('Amounts are counted in :code.'",
        new="        if (false) {\n            return __('Amounts are counted in :code.'",
        test_file=TEST,
        filter='test_a_store_that_has_set_its_currency_gets_the_chosen_sentence_and_not_the_unset_one',
    ),
    Mutation(
        name='6. a sentence is composed for a store whose code is not known at all',
        path=NOTE,
        old="        if ($code === '') {\n            return '';\n        }\n",
        new="",
        test_file=TEST,
        filter='test_one_decision_covers_all_three_denomination_answers',
    ),
    Mutation(
        name='7. forStore() calls every store known, so a storeless caller hears about its store',
        path=NARROW,
        old="? new self(OrderCurrencyStamp::DEFAULT_CODE, false, $storeId > 0)",
        new="? new self(OrderCurrencyStamp::DEFAULT_CODE, false, true)",
        test_file=TEST,
        filter='test_a_principal_with_no_store_is_told_nothing_about_a_currency',
    ),
    Mutation(
        name='8. the narrowing class drops the sentence it was handed',
        path=NARROW,
        old="        if ($denomination !== '') {",
        new="        if (false) {",
        test_file=TEST,
        filter='test_a_store_whose_currency_is_not_set_is_told_so_rather_than_told_nothing',
    ),
    Mutation(
        name='9. the sibling class stays silent, so the two surfaces disagree about one store',
        path=DIM,
        old="        $this->storeKnown = $storeKnown;",
        new="        $this->storeKnown = false;",
        test_file=TEST,
        filter='test_the_product_report_discloses_the_code_it_inferred_from_the_data',
    ),
    Mutation(
        name="10. the export drops the denomination -- caught by the ratchet that found it missing",
        path=NOTE,
        old="        return $sentence === '' ? $note : trim($note . ' ' . $sentence);",
        new="        return $note;",
        test_file=EXPORTS,
        filter='test_every_sentence_the_screen_renders_is_in_the_file',
    ),
    Mutation(
        name='11. the export invents a code when it was handed no session at all',
        path=NOTE,
        old="            (string) ($payload['figureCurrency'] ?? ''),",
        new="            (string) ($payload['figureCurrency'] ?? 'USD'),",
        test_file=TEST,
        filter='test_the_export_carries_the_sentence_from_the_screens_own_payload',
    ),
    Mutation(
        name='12. the customer list offers no way to reach the setting',
        path=VIEW,
        old="""                    @unless ($ssCurrencySet)
                        <a href="{{ route('setting.index') }}" class="ss-help__action">{{ __('Set your store currency') }}</a>
                    @endunless""",
        new="",
        test_file=TEST,
        filter='test_the_customer_list_tells_the_merchant_and_links_to_the_setting',
    ),
    Mutation(
        name='13. the link is offered to every store, set or not',
        path=VALUE,
        old="        return $storeId <= 0 || ReportCurrencyNarrowing::forStore($storeId)->isConfigured();",
        new="        return false;",
        test_file=TEST,
        filter='test_the_customer_list_does_not_offer_the_link_when_the_currency_is_set',
    ),
    Mutation(
        name="14. storeCurrencyIsSet() forgets the storeless case -- DECLARED SURVIVOR, and the pair is the record",
        path=VALUE,
        old="        return $storeId <= 0 || ReportCurrencyNarrowing::forStore($storeId)->isConfigured();",
        new="        return ReportCurrencyNarrowing::forStore($storeId)->isConfigured();",
        test_file=TEST,
        filter='test_a_principal_with_no_store_is_told_nothing_about_a_currency',
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
