<?php

/*
|--------------------------------------------------------------------------
| KYC — the document-kind labels. `J31`, decided 2026-11-30.
|--------------------------------------------------------------------------
|
| THE OWNER'S ANSWER NAMED THE LABELS AS THESE KEYS. `J31` fills the two
| `store_syria` cells of `config('kyc.document_kinds')` and says the human
| label of a kind is `kyc.kind.<machine name>`. This file is the English half;
| `resources/lang/ar/kyc.php` is the Arabic one.
|
| WHY BOTH FILES MUST MOVE TOGETHER. `KycAuthority::kindLabel()` falls back to
| HUMANISING the machine name when no translation exists, so a kind configured
| without an entry here renders `National id` — plausible English, on an Arabic
| page, with HTTP 200, no error and no log line. That is the quietest failure
| in this feature, so `KycDocumentKindsDecisionTest` asserts an entry in BOTH
| locales for every configured kind rather than trusting the convention.
|
| ONLY THE KINDS THE OWNER ACTUALLY NAMED ARE HERE. The candidate table in
| `docs/development/phase-6/KYC-DOCUMENT-KINDS-FOR-OWNER-DECISION.md` lists
| more; translating one of those would put a label in the product for a
| document nobody has decided to collect, which reads as a decision taken.
|
| The ENGLISH is not simply the humanised machine name — `National ID`, not
| `National id` — because the humanised form is the fallback and a reader
| cannot tell a translated label from an untranslated one if they are equal.
|
*/

return [

    'kind' => [

        /* `individual` — Store Syria's own verification of a person. */
        'national_id' => 'National ID',
        'passport' => 'Passport',
        'selfie_with_id' => 'Selfie with ID',

        /* In both cells: the address, which is not the identity. */
        'proof_of_address' => 'Proof of address',

        /* `company` — Store Syria's own verification of a registered business. */
        'commercial_registration' => 'Commercial registration',
        'articles_of_association' => 'Articles of association',
        'authorised_signatory_id' => "Authorised signatory's ID",
        'authorisation_letter' => 'Authorisation letter',

    ],

    /*
    |----------------------------------------------------------------------
    | The status vocabulary, in the reader's language.
    |----------------------------------------------------------------------
    |
    | Added 2026-12-06. The review queue printed the machine value raw, so an
    | Arabic operator read `approved` on an otherwise Arabic page.
    |
    | THESE TWO VOCABULARIES ARE CLOSED CONSTANT LISTS, unlike the kinds above:
    | `KycVerification::STATUSES` (6) and `KycDocument::STATUSES` (5) overlap in
    | three values, for 8 distinct. So completeness is ASSERTABLE, and
    | `OperatorSeesTheVerifiedPopulationTest` asserts it in BOTH locales against the constants rather
    | than against this list — a status constant added without a label here
    | fails that test instead of reaching a screen untranslated.
    |
    | `KycRoster::statusLabel()` falls back to the MACHINE NAME unchanged and
    | deliberately does not humanise it: a humanised fallback is invisible to an
    | English reader, which is the trap this file's own header records for kinds.
    |
    | THE WORDS ARE THE OPERATOR'S, NOT THE SCHEMA'S. `unsubmitted` is what the
    | merchant has not sent yet; `superseded` is a document replaced by a newer
    | one of the same kind, which is not a refusal and must not read like one.
    |
    */
    'status' => [

        /* `KycVerification` */
        'unsubmitted' => 'Not submitted',
        'submitted' => 'Submitted',
        'in_review' => 'In review',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'expired' => 'Expired',

        /* `KycDocument` adds these two. */
        'pending' => 'Awaiting review',
        'superseded' => 'Replaced by a newer file',

    ],

];
