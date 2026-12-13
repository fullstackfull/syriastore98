<?php

/*
|--------------------------------------------------------------------------
| KYC — verification of individuals and companies
|--------------------------------------------------------------------------
|
| KYC-001 … KYC-003 of the owner-approved Master Product Plan (Phase 06,
| section 06-C "التوثيق والامتثال"). The three approved sentences are:
|
|   KYC-001  توثيق الأفراد والشركات.
|            Verification of individuals and companies.
|   KYC-002  إدارة الوثائق الخاصة والمراجعات والتجديد وسجلات الوصول.
|            Manage private documents, reviews, renewal and access logs.
|   KYC-003  فصل توثيق Store Syria عن توثيق مزودي الدفع والتراخيص الحكومية.
|            Separate Store Syria's verification from payment-provider and
|            government-licence verification.
|
| THIS FILE CARRIES THE MECHANISM'S SETTINGS AND NOT THE POLICY. The three
| sentences state no document list, no validity period, no approver and no
| consequence for a lapse, and those are owner decisions (recorded as
| `D-P6-46` / `J31` in docs/development/OWNER-DECISION-PACKAGE.md).
|
| `J31` IS NOW ANSWERED, AND ONLY HALFWAY ON PURPOSE. The owner ruled on
| 2026-11-30: **"Store Syria cells only, for now."** So of the six cells in
| `document_kinds` — two subject types by three authorities — the TWO
| `store_syria` cells carry the owner's list and the other FOUR remain EMPTY
| ARRAYS. Validity periods, approvers beyond the platform operator, and what a
| lapse costs stay explicitly open in the same answer.
|
| THE EMPTY CELLS ARE THE DECISION AND NOT AN OVERSIGHT, AND THE ORIGINAL
| REASONING STILL GOVERNS THEM. Identity papers are sensitive personal data
| under this project's standing safety boundary, so a mechanism that collects
| them BEFORE anyone has decided which papers are required would be collecting
| data nobody asked for. For `payment_provider` and `government_licence` nobody
| has decided: what a contracted payment provider demands is a CONTRACTUAL
| fact, and what a licence regime requires is a LEGAL one — neither is readable
| from this repository, and
| `docs/development/phase-6/KYC-DOCUMENT-KINDS-FOR-OWNER-DECISION.md` §3 says
| so before it lists the candidates rather than after. An empty list refuses
| every upload for that authority, so those two doors stay built, gated, logged
| — and closed.
|
| SO FILLING ONE OF THOSE FOUR CELLS FROM THAT CANDIDATE TABLE WOULD LOOK LIKE
| FINISHING THE WORK AND WOULD IN FACT BE TAKING A DECISION THE OWNER DID NOT
| TAKE. `KycDocumentKindsDecisionTest` asserts the emptiness in both directions
| — the cell is `[]`, and `KycAuthorityAnswersStayApartTest` drives the real
| store and asserts the resulting refusal reason — so it cannot be filled
| quietly.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | The disk private documents live on
    |--------------------------------------------------------------------------
    |
    | A LOCAL DISK WHOSE ROOT IS NOT ANY PUBLIC PATH, and never the uploads
    | tree. `App\Services\Kyc\KycDocumentStore::assertPrivateRoot()` refuses a
    | root that resolves inside `public/`, `uploads/` or `storage/app/public`,
    | and `KycPrivateStorageTest` executes that refusal in both directions.
    |
    | The disk entry itself is declared in config/filesystems.php and
    | deliberately carries NO `url` key, so `Storage::disk('kyc')->url()`
    | throws rather than minting a public address for an identity document.
    |
    */

    'disk' => env('KYC_DISK', 'kyc'),

    /*
    |--------------------------------------------------------------------------
    | Which documents are collected — OWNER DECISION `J31`, TWO CELLS OF SIX
    |--------------------------------------------------------------------------
    |
    | Keyed by subject type (`individual`, `company`) and then by authority, so
    | KYC-003's separation reaches the document list as well as the record: the
    | papers Store Syria asks for are not the papers a payment provider asks
    | for, and nothing here lets one list stand in for another.
    |
    | A kind is a short machine name (`[a-z0-9_]{1,64}`). The human label is the
    | translation key `kyc.kind.<name>`, which is how the owner's answer named
    | the labels; the Arabic and English strings live in
    | `resources/lang/{ar,en}/kyc.php`. `KycAuthority::kindLabel()` humanises a
    | machine name it cannot translate, so a kind added here WITHOUT both
    | strings renders as English words on the Arabic compliance screen with no
    | error and no log line — which is why that pairing is a ratchet
    | (`KycDocumentKindsDecisionTest`) and not a convention.
    |
    | THE LIST IS BOTH, AND THIS PARAGRAPH SAID IT WAS ONLY THE FIRST UNTIL
    | 2026-12-13. It read: *"THE LIST IS AN ALLOWLIST OF WHAT MAY BE COLLECTED,
    | NOT A CHECKLIST OF WHAT IS REQUIRED […] the mechanism has no
    | required/optional axis — 'every merchant must supply X' is not expressible
    | here and would be separate engineering. So a kind below is PERMITTED, not
    | thereby mandatory."* The first half is true of the UPLOAD door:
    | `KycDocumentStore::refusalFor()` refuses any kind absent from the cell.
    | **The second half is false at the APPROVAL door**, which is where the list
    | decides whether a merchant is ever verified:
    | `KycReview::decideVerification()` calls `missingKinds()` before an approval
    | and refuses while ANY configured kind lacks a current approved document. So
    | every kind below IS mandatory for an approval, and "every merchant must
    | supply X" is not only expressible here — it is what this file already says.
    |
    | THE SHARP EDGE, MEASURED AND NOT ARGUED
    | (`tests/Feature/Kyc/TheShippedDocumentPolicyAdmitsASubmissionTest`): the
    | `individual` cell names `national_id` AND `passport`, and the note below it
    | explains the order as *"the passport is the alternative for a non-national"*
    | — an either/or. Under `missingKinds()` it is an AND, so **a national
    | without a passport can never be approved for Store Syria verification.**
    |
    | NOTHING WAS CHANGED IN THE CODE TO RESOLVE THAT, AND THAT IS DELIBERATE.
    | Which documents are mandatory, and whether two of them are alternatives, is
    | `J31`'s own question — the one the owner answered with a list. Reading the
    | list as merely permitted would let a record be approved with NO documents at
    | all, which is strictly worse; inventing an either/or set would be inventing
    | the half of the answer the owner did not give. So the stale half of the
    | contradiction — this comment — is corrected, the behaviour is pinned by a
    | test that says in its own message not to relax it, and the question goes
    | back as a `J31` follow-up. See `GAP-194`.
    |
    | The ORDER is the owner's and is what a merchant reads down their upload
    | form: `national_id` before `passport` because the passport is the
    | alternative for a non-national, not an alphabetisation.
    |
    | THE FOUR EMPTY CELLS ARE THE OTHER HALF OF THE DECISION. See the header.
    |
    */

    'document_kinds' => [
        'individual' => [
            /*
             | Store Syria's own verification of a person. `selfie_with_id` is
             | the possession check — the paper plus the holder — and
             | `proof_of_address` is the address, not the identity.
             */
            'store_syria' => [
                'national_id',
                'passport',
                'selfie_with_id',
                'proof_of_address',
            ],

            // `J31`: "Store Syria cells only, for now." A contractual fact.
            'payment_provider' => [],

            // `J31`: "Store Syria cells only, for now." A legal fact.
            'government_licence' => [],
        ],
        'company' => [
            /*
             | Store Syria's own verification of a registered business. The
             | signatory limb is two documents on purpose: the person's own
             | identity paper AND the letter that says they may sign for the
             | company, because either alone names a person with no authority or
             | an authority with no person.
             */
            'store_syria' => [
                'commercial_registration',
                'articles_of_association',
                'authorised_signatory_id',
                'authorisation_letter',
                'proof_of_address',
            ],

            // `J31`: "Store Syria cells only, for now." A contractual fact.
            'payment_provider' => [],

            // `J31`: "Store Syria cells only, for now." A legal fact.
            'government_licence' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | What a document file may be
    |--------------------------------------------------------------------------
    |
    | A TECHNICAL SAFETY LIST, NOT A POLICY ONE. These are the formats a
    | reviewer can open and that carry no script on this application's own
    | origin — the same reasoning as `PlatformUploadPolicy::SHOPPER_DENIED`,
    | which is why `svg` is absent. Widening it is a safety change, not a
    | product one.
    |
    */

    'accepted_extensions' => ['pdf', 'jpg', 'jpeg', 'png'],

    'max_kilobytes' => (int) env('KYC_MAX_KILOBYTES', 8192),

    /*
    |--------------------------------------------------------------------------
    | Renewal
    |--------------------------------------------------------------------------
    |
    | `expiry_grace_days` is how long after `expires_on` a document is still
    | treated as current. NOT a validity period: how long a passport or a
    | commercial registration is accepted for is the owner's decision, so a
    | document's own `expires_on` is supplied per document and is never derived
    | from a default here. Zero means "expired the moment it is past".
    |
    | `renewal_notice_days` is how far ahead `KycRenewal::dueForRenewal()`
    | looks when it reports what is about to lapse. It changes what a report
    | SHOWS and never what a gate decides.
    |
    */

    'expiry_grace_days' => 0,

    /*
    |--------------------------------------------------------------------------
    | How long an approval lasts — `J31`'s validity periods, decided 2026-12-06
    |--------------------------------------------------------------------------
    |
    | KEYED BY AUTHORITY, like `restrictions.withdrawals` below, because the
    | merits differ by authority rather than by document. The full argument is
    | in `App\Services\Kyc\KycValidity`; the short form:
    |
    |   store_syria         365. Store Syria performs this check, so it decides
    |                       how long it trusts it. Annual re-verification is the
    |                       ordinary periodic-review cadence and a year is short
    |                       enough to catch a person who has moved or let a
    |                       paper expire within one cycle.
    |   payment_provider    null. Store Syria RECORDS this one and does not
    |                       perform it (`KYC-003`), so a period invented here
    |                       would expire a record whose authority is somebody
    |                       else's while the provider still considers the
    |                       merchant verified.
    |   government_licence  null. The licence carries its own expiry, set by the
    |                       regime that issued it. A different number would
    |                       either expire a valid licence or outlive an invalid
    |                       one, and both are worse than reading the paper.
    |
    | NULL IS A DECISION AND THE SCREENS SAY SO — *"no periodic renewal, the
    | document's own expiry applies"* rather than a blank. A reviewer's own
    | explicit date ALWAYS wins over the period: they are looking at the
    | document, and a default that overrode them would be the product telling a
    | person holding the evidence that it knows better.
    |
    | WHAT THIS CLOSES: `KycVerification::isCurrent()` answers true for an
    | approval whose `expires_on` is NULL, and that column was filled in by
    | whoever remembered to type into an optional field. So an approval with the
    | date left blank was PERMANENT, and `KycRenewal`, the operator's roster
    | and `D-29`'s withdrawal restriction all measured a fact nobody wrote.
    |
    | Zero or a negative reads as null rather than as "expires today": a period
    | of no days is not a policy, and treating a typo as one would restrict
    | every withdrawal for that authority overnight.
    |
    */

    'validity_days' => [
        'store_syria' => 365,
        'payment_provider' => null,
        'government_licence' => null,
    ],

    'renewal_notice_days' => 30,

    /*
    |--------------------------------------------------------------------------
    | What a lapse costs — `D-29`, ruled 2026-12-06
    |--------------------------------------------------------------------------
    |
    | THE RULING, verbatim in its load-bearing part: *a lapsed or expired KYC
    | verification restricts WITHDRAWALS, not selling. Per-authority,
    | configurable, with notice and a grace period.*
    |
    | So a store with a lapsed verification KEEPS TRADING and keeps accruing;
    | money cannot LEAVE the platform until it re-verifies. The reasoning is
    | recorded with the decision: financial correctness is the interest KYC
    | actually serves, while blocking selling would punish the merchant's
    | shoppers for a date on a document.
    |
    | TRUE MEANS RESTRICT, AND ALL THREE SHIP TRUE, WHICH IS THE RULED DEFAULT.
    | A default of "a lapse costs nothing" is the state this feature was found
    | in, and it is the one that makes the operator's roster decoration.
    |
    | **AND THE RESTRICTION BITES ON A LAPSE, NEVER ON AN ABSENCE — without
    | that clause these three `true`s would block EVERY withdrawal on the
    | platform the day they shipped.** Four of the six `document_kinds` cells
    | above are deliberately EMPTY, so no store can ever be verified for
    | `payment_provider` or `government_licence`; if "not verified" counted as
    | a lapse, every merchant would lose withdrawals for a verification nobody
    | has decided to collect. A lapse is a verification that WAS valid and
    | stopped being: `approved` past its expiry, or `expired`. A store with no
    | record, or an `unsubmitted`, `submitted` or `in_review` one, is NOT
    | restricted, because the platform never told it that document was
    | required. `KycWithdrawalRestriction` states this as its central rule and
    | `WithdrawalIsRefusedAfterAVerificationLapsesTest` drives both halves.
    |
    | THE GRACE PERIOD AND THE NOTICE ARE THE TWO SETTINGS BELOW, REUSED AND
    | NOT DUPLICATED. `expiry_grace_days` is the same window the gate
    | (`KycVerification::isCurrent()`) and the operator's roster already read,
    | so the merchant's restriction, the operator's figure and the renewal
    | sweep cannot disagree about which day a verification stopped counting.
    | `renewal_notice_days` is how far ahead the merchant is warned — the
    | ruling's *"notice before the cliff, not at it"*.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | `J32` — ENCRYPTION AT REST, UNDER A KEY THAT IS NOT `APP_KEY`
    |--------------------------------------------------------------------------
    |
    | `J32` is DECIDED and its deny rules are armed; its own closing sentence
    | names what was left: *"encryption at rest under a key separate from the
    | published `APP_KEY` — `APP_KEY` is in git history and unrotated, so it is
    | an encoding, not a control."*
    |
    | THE KEY IS READ FROM THE ENVIRONMENT AND NOWHERE ELSE, and this file ships
    | NO default for it. A default would be a committed key, which is the thing
    | the decision is about. `App\Services\Kyc\KycDocumentCipher` additionally
    | REFUSES a key equal to `APP_KEY` rather than accepting it: a published key
    | would make every screen say "encrypted at rest" truthfully about a cipher
    | nobody has to break. 32 bytes, `base64:` prefixed or raw —
    | `docs/security/KYC-DOCUMENT-ENCRYPTION.md` has the one command.
    |
    | `required` IS THE POSTURE AND IT DEFAULTS TO PRODUCTION-ONLY, which is a
    | decision rather than a convenience. TRUE means the upload door REFUSES
    | while no usable key is configured: storing passports in plaintext because
    | a deployment forgot a variable is not a failure mode this feature may
    | have, and a silent fallback is how a control becomes a claim. FALSE is the
    | development and test posture, where a refusal would make the whole feature
    | untestable for everybody — and it is not silent either: every screen that
    | touches documents says, in both languages, that documents on this
    | installation are stored unencrypted.
    |
    | So an environment stores plaintext only by SAYING SO, and says so to its
    | users as well as in its configuration.
    |
    */

    'encryption' => [

        'key' => env('KYC_DOCUMENT_KEY'),

        'required' => env('KYC_DOCUMENT_ENCRYPTION_REQUIRED', env('APP_ENV') === 'production'),

    ],

    'restrictions' => [

        'withdrawals' => [
            'store_syria' => true,
            'payment_provider' => true,
            'government_licence' => true,
        ],

    ],

];
