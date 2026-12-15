#!/usr/bin/env python3
"""
MUTATIONS FOR `J31`'s SHIPPED DOCUMENT POLICY — THE LIST A MERCHANT ACTUALLY MEETS.

`TheShippedDocumentPolicyAdmitsASubmissionTest` exists because every other KYC case replaces
`config('kyc.document_kinds')` with a fixture, so the whole suite would pass byte-identically if the
shipped cells were empty or misspelled. A test written for that reason has to be shown to catch
exactly those two faults, and `--check` keeps its anchors live.

TWO OF THESE MUTATE CONFIGURATION RATHER THAN CODE, deliberately: the fault class this file guards
is a POLICY fault, and a roster that could only mutate `app/` would be measuring the mechanism
again — which is the thing that was already covered.

 M1  The `individual` cell emptied. This is the exact state `GAP-379` was parked in and the state
     `J31` released on 2026-11-30, so the premise case must notice: an empty cell makes every other
     case in the file pass vacuously AND makes the merchant's header entry point advertise a
     feature nobody can use.
 M2  ONE KIND MISSPELLED, by the one character that separates the shipped
     `commercial_registration` from `KycDoorsTest`'s fixture `commercial_register`. **THIS
     MUTATION SURVIVED THE UPLOAD CASE AND THE SURVIVAL IS THE POINT, so it is aimed at the test
     that really catches it rather than relaxed or deleted.** The upload case reads the kinds from
     the configuration and the door validates against the same configuration, so the two are
     self-consistent under ANY spelling: a typo in the policy is not detectable from inside the
     mechanism at all, because the list IS the policy and nothing in `app/` holds a second copy of
     it to disagree with. What catches it is an assertion against the OWNER'S recorded answer --
     `KycDocumentKindsDecisionTest::test_the_two_store_syria_cells_carry_exactly_the_owners_list`,
     with `test_every_configured_kind_has_an_english_and_an_arabic_label` behind it, since a
     misspelled kind also has no `kyc.kind.<name>` entry in either language file. That is where the
     mutation is pointed. The lesson for a reader of the upload case: it proves the shipped list is
     ACCEPTED end to end, and it can never prove the list is the RIGHT one.
 M3  `missingKinds()` always empty. The contradiction case is pinned on the CURRENT behaviour --
     every configured kind is mandatory for an approval -- so it has to be the thing that goes red
     if that behaviour changes, rather than a sentence that agrees with either.
 M4  The outstanding-documents guard removed at the decision. Same property, mutated at the OTHER
     layer, so the roster does not depend on which of the two somebody edits.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

CONFIG = 'config/kyc.php'
REVIEW = 'app/Services/Kyc/KycReview.php'
TEST = 'tests/Feature/Kyc/TheShippedDocumentPolicyAdmitsASubmissionTest.php'
KINDS_DECISION = 'tests/Unit/Kyc/KycDocumentKindsDecisionTest.php'

INDIVIDUAL_CELL = """            'store_syria' => [
                'national_id',
                'passport',
                'selfie_with_id',
                'proof_of_address',
            ],"""

MUTATIONS = [
    Mutation(
        name='M1 the individual store_syria cell is emptied again',
        path=CONFIG,
        old=INDIVIDUAL_CELL,
        new="            'store_syria' => [],",
        test_file=TEST,
        filter='test_premise_this_file_never_overrides_the_shipped_document_kinds',
    ),
    Mutation(
        name="M2 a shipped kind is misspelled by one character (caught by the owner's list, not"
             ' by the upload case -- see the docstring)',
        path=CONFIG,
        old="                'commercial_registration',",
        new="                'commercial_register',",
        test_file=KINDS_DECISION,
        filter='test_the_two_store_syria_cells_carry_exactly_the_owners_list',
    ),
    Mutation(
        name='M3 missingKinds() reports nothing outstanding, ever',
        path=REVIEW,
        old='        return array_values(array_diff($required, $satisfied));',
        new='        return [];',
        test_file=TEST,
        filter='test_an_approval_requires_every_kind_the_individual_cell_names',
    ),
    Mutation(
        name='M4 the outstanding-documents guard is removed at the decision',
        path=REVIEW,
        old='            if ($missing !== []) {',
        new='            if (false) {',
        test_file=TEST,
        filter='test_an_approval_requires_every_kind_the_individual_cell_names',
    ),
]


if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
