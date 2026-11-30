# `J31` / `D-P6-46` — the KYC document list, for the owner's decision

> ## DECIDED 2026-11-30 — "Store Syria cells only, for now."
>
> **The owner has ruled, and the ruling is HALF of the six cells.** The two `store_syria` cells
> carry a list; `payment_provider` and `government_licence` remain **empty arrays for both subject
> types**, and that emptiness is the decision rather than an unfinished part of it.
>
> | cell | in force since 2026-11-30 |
> |---|---|
> | `individual` / `store_syria` | `national_id`, `passport`, `selfie_with_id`, `proof_of_address` |
> | `company` / `store_syria` | `commercial_registration`, `articles_of_association`, `authorised_signatory_id`, `authorisation_letter`, `proof_of_address` |
> | `individual` / `payment_provider` | **empty** — collects nothing, refuses every upload |
> | `individual` / `government_licence` | **empty** |
> | `company` / `payment_provider` | **empty** |
> | `company` / `government_licence` | **empty** |
>
> **Do not fill one of the four empty cells from §4's candidate table.** §3 of this document states
> why before it lists the candidates: what a contracted payment provider demands is a *contractual*
> fact and what a licence regime requires is a *legal* one, and neither is readable from this
> repository. Filling a cell would look like completing the work and would in fact be taking a
> decision the owner explicitly did not take. `Tests\Unit\Kyc\KycDocumentKindsDecisionTest` asserts
> the emptiness in both directions — the cell is `[]`, **and** the resulting refusal reason is
> `no_kinds` when an upload is attempted — so it cannot be filled quietly.
>
> **Still explicitly open in the same answer**, and unchanged by this work: validity periods
> (a document carries its own `expires_on`, never a default), approvers beyond the platform
> operator, and what a lapse costs.
>
> **What was wired, 2026-11-30.** `config/kyc.php`'s two cells; the labels as the translation keys
> `kyc.kind.<name>` in `resources/lang/en/kyc.php` and `resources/lang/ar/kyc.php` (8 distinct
> kinds, both locales, asserted in both); `accepted_extensions`, the private disk, the access log
> and the review workflow were already built and are unchanged. **No deployment is authorised by
> this answer and none was performed.**
>
> **And `KYC-003`'s evidence, which this answer unblocked.**
> `tests/Feature/Kyc/KycAuthorityAnswersStayApartTest` drives one verification per authority on ONE
> store and asserts the three answers stay apart. The asymmetry the owner's answer creates makes it
> *stronger* than the symmetric case §6 imagined: a `store_syria` document does not satisfy
> `payment_provider`, whose list is empty and therefore refuses every kind — including the very
> kinds Store Syria collects.

**Status (as written, 2026-11-29): AWAITING THE OWNER.** On 2026-11-29 the owner answered `J31`
with *"Send me the document list; I'll wire the rest."* This document is that list. **Nothing below
this line was in force when it was written** — `config('kyc.document_kinds')` shipped empty for all
six cells, which refused every upload. The text is left as it was put to the owner, because it is
the record of what they were asked; the block above records what they answered.

---

## 1. What is actually being decided, which is narrower than it sounds

The config is an **ALLOWLIST OF WHAT MAY BE COLLECTED**, not a checklist of what is required.
`KycDocumentStore` refuses any kind absent from the list, so:

- a kind the owner **omits cannot be uploaded at all**, by anyone, for any store;
- a kind the owner **includes is permitted, not thereby mandatory** — the mechanism has no
  required/optional axis, so "every merchant must supply X" is not expressible here and would be a
  separate piece of engineering if the owner wants it;
- a kind is a machine name (`[a-z0-9_]{1,64}`) whose human label is the translation key
  `kyc.kind.<name>`, so **naming a kind commits the product to no English or Arabic wording** — the
  two translation files are written after the list is approved.

Validity periods are **not** set here. A document carries its own `expires_on`, supplied per
document, deliberately never derived from a default (`config/kyc.php` says so in its own comment).

## 2. The three authorities are separate ON PURPOSE and one list cannot stand in for another

`KYC-003` — *"فصل توثيق Store Syria عن توثيق مزودي الدفع والتراخيص الحكومية"* / *"Separate Store
Syria's verification from payment-provider and government-licence verification"* — reaches the
document list, not only the record. So there are **six cells**, two subject types by three
authorities, and the owner may fill any subset. Leaving a cell empty is a valid answer: it means
that authority collects nothing on this platform yet.

## 3. THE LIMIT OF MY OWN KNOWLEDGE, STATED BEFORE THE LIST RATHER THAN AFTER IT

**I am not asserting what Syrian law requires, and I have not verified what any payment provider
contracted by Store Syria demands.** The candidates below are the document kinds that recur across
ordinary KYC regimes, named so the owner has something concrete to strike out, rename or add to.
Three things only the owner (or their counsel) can settle:

1. whether a Syrian merchant actually holds the paper named — a kind no merchant can produce is a
   door that refuses everybody;
2. what the contracted payment providers require, which is a contractual fact, not a technical one;
3. whether collecting a given document is lawful and proportionate for this business. Identity
   papers are sensitive personal data under this project's standing safety boundary, and the empty
   default exists precisely so that nothing is collected before somebody decides it should be.

## 4. The candidate list

### `individual` — a person verifying themselves

| authority | candidate kinds |
|---|---|
| `store_syria` | `national_id`, `passport` (alternative for a non-national), `selfie_with_id` (possession check), `proof_of_address` |
| `payment_provider` | `national_id`, `bank_account_proof` (statement header or IBAN certificate naming the holder), `tax_number` |
| `government_licence` | `commercial_register_extract` (sole trader), `professional_licence`, `tax_registration_certificate` |

### `company` — a registered business

| authority | candidate kinds |
|---|---|
| `store_syria` | `commercial_registration`, `articles_of_association`, `authorised_signatory_id`, `authorisation_letter` (naming the signatory), `proof_of_address` (the registered address) |
| `payment_provider` | `commercial_registration`, `bank_account_proof` (in the company's name), `tax_registration_certificate`, `beneficial_ownership_declaration`, `authorised_signatory_id` |
| `government_licence` | `commercial_registration`, `tax_registration_certificate`, `sector_licence` (the licence specific to the goods sold), `chamber_of_commerce_membership` |

A kind may appear in more than one cell. That is not duplication in the record: a document is stored
under `<store>/<authority>/` and the `saving` guard on `KycDocument` refuses a row whose authority
disagrees with its verification profile, so the same KIND uploaded for two authorities is two
documents and neither satisfies the other. That is `KYC-003` working.

## 5. What happens the moment a cell is filled

The mechanism is already built, gated, logged and tested — only the list is missing:

- the private disk refuses a root inside `public/`, `uploads/` or `storage/app/public`, and carries
  no `url` key, so `Storage::disk('kyc')->url()` **throws** rather than minting a public address;
- filenames are 32 random bytes with no extension, under `<store>/<authority>/`;
- `accepted_extensions` is `pdf, jpg, jpeg, png` — a **technical** safety list on the same reasoning
  as `PlatformUploadPolicy::SHOPPER_DENIED` (which is why `svg` is absent). Widening it is a safety
  change, not a product one, and is not part of this decision;
- `J32`'s deny rules are armed in the repository's `.htaccess` and the nginx snippet (owner-approved
  2026-11-29, **not deployed**), so a path that leaks is refused by the web server as well.

**One consequence worth stating plainly:** filling a cell is what makes the platform start holding
identity documents. Everything above is why that is safe to do, and none of it is a reason to do it
sooner than the owner wants.

## 6. What this document does NOT decide

`KYC-003`'s row (`KYC-003` in the traceability matrix) needs one verification per authority driven
on the same store, asserting the three answers stay apart — that is evidence engineering owes once a
kind exists, and it is the row's own stated next action. It is not an owner decision and is not
asked for here.

**DELIVERED 2026-11-30**, once the answer above made it buildable:
`tests/Feature/Kyc/KycAuthorityAnswersStayApartTest`. Four tests, and two of them record something
that was not obvious when this paragraph was written:

1. **The asymmetric case is stronger evidence than the symmetric one.** With `payment_provider` and
   `government_licence` collecting nothing, "does one authority's answer leak into another's" is
   asked across a real difference rather than across three identically-configured cells.
2. **A store is a person OR a company, and the unique key encodes it.** `KycReview::recordFor()` is
   idempotent on `(store_id, authority)`, so a test looping both subject types on ONE store gets
   back the record created in the first iteration, carrying the first subject type. The positive
   control caught this: the company run asked for `commercial_registration` against an `individual`
   profile and was refused `unknown_kind`. Measured, not reasoned — and without the control the run
   would have reported a separation it never drove.
3. **An empty cell refuses every UPLOAD and does not block approving the RECORD.**
   `KycReview::missingKinds()` answers `[]` when the authority collects nothing, so an operator can
   record "the payment provider verified this merchant" with no document on file. That is what
   `KycAuthority::PAYMENT_PROVIDER`'s own docblock describes — *"a payment provider's KYC, which
   Store Syria records and does not perform"* — and it is pinned as a measurement rather than left
   to be discovered, because the opposite reading is one line away in the same method and would
   either break the recording path or let a Store Syria record be approved on nothing.
