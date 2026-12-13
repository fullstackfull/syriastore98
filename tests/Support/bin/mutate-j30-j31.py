#!/usr/bin/env python3
"""
MUTATIONS FOR THE TWO OWNER DECISIONS TAKEN ON 2026-11-30 — `J31` (the KYC document list) and
`J30` (the merchant consent screen, measure-don't-enforce).

This project's TDD rule is stricter than the vendored skill's: after the fix, revert it and confirm
the test fails again. The skill's rule catches a test that never ran; ours catches a test that
passes for the wrong reason. Each entry below is ONE behaviour, reverted one way, with the test that
must notice.

Run from the repository root:
    python3 tests/Support/bin/mutate-j30-j31.py
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

MUTATIONS = [
    # -----------------------------------------------------------------------------------------
    #  J31 — the document list, and the four cells the owner left empty
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J31: drop a kind the owner named from the individual store_syria cell",
        path="config/kyc.php",
        old="""            'store_syria' => [
                'national_id',
                'passport',""",
        new="""            'store_syria' => [
                'passport',""",
        test_file="tests/Unit/Kyc/KycDocumentKindsDecisionTest.php",
        filter="test_the_two_store_syria_cells_carry_exactly_the_owners_list",
    ),
    Mutation(
        name="J31: FILL a cell the owner left empty (the decision, quietly taken)",
        path="config/kyc.php",
        old="""            // `J31`: "Store Syria cells only, for now." A contractual fact.
            'payment_provider' => [],

            // `J31`: "Store Syria cells only, for now." A legal fact.
            'government_licence' => [],
        ],
        'company' => [""",
        new="""            // `J31`: "Store Syria cells only, for now." A contractual fact.
            'payment_provider' => ['national_id'],

            // `J31`: "Store Syria cells only, for now." A legal fact.
            'government_licence' => [],
        ],
        'company' => [""",
        test_file="tests/Unit/Kyc/KycDocumentKindsDecisionTest.php",
        filter="test_the_other_four_cells_are_empty_and_present",
    ),
    Mutation(
        name="KYC-003: let one authority's list stand in for another's",
        path="app/Services/Kyc/KycAuthority.php",
        old="$configured = config('kyc.document_kinds.' . $subjectType . '.' . $authority, []);",
        new="$configured = config('kyc.document_kinds.' . $subjectType . '.store_syria', []);",
        test_file="tests/Feature/Kyc/KycAuthorityAnswersStayApartTest.php",
        filter="test_a_store_syria_kind_is_refused_for_the_two_empty_authorities",
    ),
    Mutation(
        name="J31: remove an Arabic label, so the Arabic page reads English words",
        path="resources/lang/ar/kyc.php",
        old="        'national_id' => 'الهوية الشخصية',\n",
        new="",
        test_file="tests/Unit/Kyc/KycDocumentKindsDecisionTest.php",
        filter="test_every_configured_kind_has_an_english_and_an_arabic_label",
    ),
    Mutation(
        # THE SECOND HALF OF THE SAME BEHAVIOUR. The census above asks `Lang::has()`; this one asks
        # whether the VALUE is Arabic. Both must notice a deleted Arabic label, because the first
        # version of the `has()` census did not: `Translator::has()` falls back to English by
        # default, so it answered true with the Arabic entry gone. That survivor is why this entry
        # exists -- one mutation, two assertions, and the pair is the evidence.
        name="J31: remove an Arabic label (the value census must notice it too)",
        path="resources/lang/ar/kyc.php",
        old="        'passport' => 'جواز السفر',\n",
        new="        'passport' => 'Passport',\n",
        test_file="tests/Unit/Kyc/KycDocumentKindsDecisionTest.php",
        filter="test_the_labels_are_real_translations_rather_than_the_machine_name",
    ),

    # -----------------------------------------------------------------------------------------
    #  J30 — the consent screen
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J30: admit any member of the tenant, not only its root",
        path="app/Support/SupportAccess/SupportAccessConsent.php",
        old="return $root !== null && $root === (int) $user->id;",
        new="return $root !== null;",
        test_file="tests/Feature/Support/SupportAccessConsentScreenTest.php",
        filter="test_staff_of_the_tenant_reach_neither_the_screen_nor_the_consent",
    ),
    Mutation(
        name="J30: resolve a grant by its id alone, with no tenant predicate",
        path="app/Support/SupportAccess/SupportAccessConsent.php",
        old="""        return SupportAccessGrant::query()
            ->whereKey($grantId)
            ->whereIn('store_id', $storeIds)
            ->where('merchant_id', (int) $user->id)
            ->first();""",
        new="""        return SupportAccessGrant::query()
            ->whereKey($grantId)
            ->first();""",
        test_file="tests/Feature/Support/SupportAccessConsentScreenTest.php",
        filter="test_another_merchant_cannot_consent_to_my_grant",
    ),
    Mutation(
        name="SUPPORT-005: let consent satisfy an emergency grant",
        path="app/Support/SupportAccess/SupportAccessConsent.php",
        old="""        return ! $grant->isEmergency()
            && ! $grant->isRevoked()""",
        new="""        return ! $grant->isRevoked()""",
        test_file="tests/Feature/Support/SupportAccessConsentScreenTest.php",
        filter="test_an_emergency_grant_is_shown_without_a_consent_control",
    ),
    Mutation(
        name="J30: remove the screen's own gate, admitting the platform operator",
        path="app/Http/Controllers/SupportAccessConsentController.php",
        old="""        $user = Auth::guard('web')->user();

        if (! SupportAccessConsent::permits($user)) {
            abort(403);
        }

        $grants = SupportAccessConsent::grantsFor($user);""",
        new="""        $user = Auth::guard('web')->user();

        $grants = SupportAccessConsent::grantsFor($user);""",
        test_file="tests/Feature/Support/SupportAccessConsentScreenTest.php",
        filter="test_the_operator_cannot_consent_on_the_merchants_behalf",
    ),
    # THIS ANCHOR WAS DEAD FROM 2026-12-12 UNTIL 2026-12-13 AND THE ENTRY PROVED NOTHING.
    #
    # It quoted `'enforce' => env('SUPPORT_ACCESS_ENFORCE', false),` -- the flat default this key
    # shipped with. On 2026-12-12 the ops/admin lane made that default environment-aware
    # (`SupportAccessEnforcement::enforcedByDefaultIn()`: ON in `local`, OFF everywhere else), a
    # correct change that left this entry quoting a line no file contains. `check()` then reported
    # `anchor appears 0 times -- NOT APPLIED, proves nothing`, and because an unapplied mutation
    # changes nothing, its test passes and the ROSTER STILL PRINTS `ALL CAUGHT`. So the single most
    # safety-relevant guard here -- "nobody may switch enforcement on, because the owner's J30
    # answer does not authorise it" -- measured nothing for a day, in the roster that exists to
    # prove that answer is honoured.
    #
    # Two things changed in response, and the second is the durable one: the anchor is re-pointed at
    # the key as it now stands, and `tests/Unit/Support/SupportAccessAndKycMutationRostersAreLiveTest`
    # now calls `check()` on this roster in the Unit suite, so the next rot is reported by a test
    # instead of by whoever happens to run the script by hand.
    #
    # The anchor deliberately quotes the whole `env(...)` expression and not the surrounding line:
    # the key's NAME and its DEFAULT are the two things a change here can move, and both are in it.
    Mutation(
        name="J30: switch enforcement on, which the owner's answer does NOT authorise",
        path="config/support_access.php",
        old=r"env('SUPPORT_ACCESS_ENFORCE', \App\Support\SupportAccess\SupportAccessEnforcement::enforcedByDefaultIn())",
        new="env('SUPPORT_ACCESS_ENFORCE', true)",
        test_file="tests/Feature/Support/SupportAccessConsentScreenTest.php",
        filter="test_enforcement_is_still_off_and_nothing_here_reads_it",
    ),
    Mutation(
        name="J30: drop the stated reason from the consent prompt",
        path="resources/views/support_access/consent.blade.php",
        old="""                        <dt class="col-sm-4">{{ __('Why') }}</dt>
                        <dd class="col-sm-8">{{ $grant->reason }}</dd>
""",
        new="",
        test_file="tests/Feature/Support/SupportAccessConsentScreenTest.php",
        filter="test_the_tenant_root_sees_a_pending_request_in_both_directions",
    ),

    # -----------------------------------------------------------------------------------------
    #  J30 — the measurement
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J30 report: read audit_logs.store_id, which is NULL on every one of these rows",
        path="app/Console/Commands/SupportAccessGapReport.php",
        old="""                        foreach ((array) ($details['stores'] ?? []) as $storeId) {
                            if ((int) $storeId > 0) {
                                $stores[(int) $storeId] = true;
                            }
                        }""",
        new="""                        if ((int) $row->store_id > 0) {
                            $stores[(int) $row->store_id] = true;
                        }""",
        test_file="tests/Feature/Support/SupportAccessGapReportTest.php",
        filter="test_it_counts_the_ungranted_rows_in_the_period_and_names_the_distinct_parties",
    ),
    Mutation(
        name="J30 report: report an inverted window as zero instead of refusing it",
        path="app/Console/Commands/SupportAccessGapReport.php",
        old="return [$since->greaterThan($until) ? null : $since, $until];",
        new="return [$since, $until];",
        test_file="tests/Feature/Support/SupportAccessGapReportTest.php",
        filter="test_an_inverted_window_is_refused",
    ),
]

if __name__ == "__main__":
    # `main()` rather than `run()`: `--check` was accepted and IGNORED here, so a reader asking for
    # the cheap static read got a full 13-mutation run that writes to the working tree -- which is
    # how the dead anchor above went unnoticed for a day. `mutate.main()` gives `--check` the
    # meaning its own docstring states.
    sys.exit(main(MUTATIONS))
