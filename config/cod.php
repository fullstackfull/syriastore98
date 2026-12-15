<?php

return [

    /*
    |--------------------------------------------------------------------------
    | WHAT MAKES CASH-COLLECTION EVIDENCE *AUTHORITATIVE* — SHIPS UNSET
    |--------------------------------------------------------------------------
    |
    | OWNER RULING `J57`: *"COD payment settlement must not be represented as
    | completed without authoritative cash-collection evidence. ... Do not
    | invent the exact cash-collection event or accounting policy where it is
    | not already approved. Present that narrow decision separately."*
    |
    | WHAT IS ALREADY APPROVED, and therefore enforced in code rather than
    | configured here. The owner's decision of 2026-10-24 (quoted verbatim in
    | App\Services\CodCollectionService) names the event's four fields:
    |
    |     "...recording the collector (merchant, courier or delivery company),
    |      collection amount, time and supporting evidence."
    |
    | So the collector's TYPE and IDENTITY, the AMOUNT, the TIME and the
    | PRESENCE of supporting evidence are all approved and all enforced by
    | `CodCollectionService::rejectionReason()`. Nothing here may loosen them.
    |
    | WHAT IS *NOT* APPROVED, and is the only reason this file exists. The
    | 2026-10-24 decision says supporting evidence must EXIST; it does not say
    | what counts. `CodCollectionService`'s own docblock records the boundary:
    | *"What counts as sufficient is the owner's to define per store; that it
    | EXISTS is enforced here."* `J57` then raised the bar in one word —
    | "authoritative" — without saying which kinds are.
    |
    | SO EVERY CELL SHIPS EMPTY, and an empty cell means **the approved
    | minimum**: the evidence must be present and non-empty, which is exactly
    | the 2026-10-24 wording and not one word more. A cell the owner fills
    | TIGHTENS it: the event's evidence must then name one of the listed kinds
    | for that collector, and an event that names none is recorded as
    | unverifiable instead of settling anything.
    |
    | THIS IS THE `config('kyc.document_kinds')` SHAPE AND THE OPPOSITE DEFAULT,
    | WHICH IS DELIBERATE AND IS THE ONE THING TO READ BEFORE CHANGING IT.
    | `kyc.document_kinds` ships empty and empty means DENY — because there no
    | owner decision existed about collecting identity documents at all, so
    | collecting none was the safe reading. Here a decision DOES exist and it
    | approves presence-checked evidence, so defaulting to deny would withhold
    | something the owner already authorised and would make the whole workflow
    | inert — i.e. the closure-by-disablement `J57` refused. Default-deny on the
    | MONEY is provided instead, and it is not here: it is
    | `App\Services\CodSettlementRule`, which refuses the wallet credit for any
    | COD order with no verified collection event at all.
    |
    | KEYED BY COLLECTOR TYPE because the three collectors are not alike and the
    | owner's decision keeps them apart on purpose ("the collector-liability
    | trail"). A merchant who collects their own cash, a courier holding it, and
    | a delivery company invoicing monthly can reasonably need different
    | evidence, and one flat list could not express that. The three keys are
    | `App\Services\CodCollectionService::COLLECTOR_TYPES` and a fourth is a
    | mistake rather than a new kind of collector — `CodEvidenceDecisionTest`
    | asserts the key set against that constant in both directions.
    |
    | `J270` IS ANSWERED (owner, 2026-12-03) AND THIS ARRAY STILL SHIPS UNSET,
    | WHICH IS NOT AN OVERSIGHT. The ruling named no evidence KINDS -- it refused
    | *arbitrary text*, which is a different requirement and is the
    | `evidence_reference_digits` floor below. It also said *"Do not invent
    | provider-specific evidence identifiers without the actual provider
    | contract"*, so filling a cell here would be exactly the invention it
    | forbids. An empty cell still means what the 2026-10-24 wording said.
    |
    | SO THIS REMAINS THE OWNER'S NARROWING INSTRUMENT, and it is the one that
    | can express "sufficient" where a shape rule cannot. See the floor's own
    | comment for why that distinction is load-bearing.
    |
    | AND THE RULING'S *"Use existing authoritative evidence types where they
    | exist"* WAS LOOKED FOR RATHER THAN ASSUMED AWAY — stated here because a
    | reader checking the ruling clause by clause will look for this one and find
    | no code, and "no code" and "not considered" are indistinguishable unless
    | somebody writes down which it was. Measured 2026-12-03, the four candidates
    | and why none transfers:
    |
    |   `config('kyc.document_kinds')`     a vocabulary of IDENTITY-DOCUMENT
    |                                      kinds per KYC subject and authority
    |                                      (and its two `store_syria` cells are
    |                                      filled, by `J31`). It answers "which
    |                                      papers prove who somebody is", not
    |                                      "what proves cash changed hands".
    |   `order_gateway_references`         `gateway`, `reference`, `capture_state`
    |                                      — PROVIDER capture references, which a
    |                                      cash collection has none of by
    |                                      definition. That is the whole reason
    |                                      COD needed its own mechanism.
    |   `marketing_consent_events.evidence` request metadata about a consent act
    |                                      (form, wording version, locale, IP,
    |                                      user agent). Its `actor_type`/`actor_id`
    |                                      SHAPE is reused for `recorded_by_type`;
    |                                      its evidence kind is not applicable.
    |   uploads                            `PlatformUploadPolicy` is a file-SAFETY
    |                                      policy with no evidence-purpose
    |                                      vocabulary, and there is no refund- or
    |                                      collection-evidence artefact table. So
    |                                      there is no existing upload evidence
    |                                      TYPE to reuse either.
    |
    | A PHOTOGRAPHED RECEIPT WOULD BE STRONGER EVIDENCE THAN A TYPED REFERENCE,
    | and it is named here as the owner's next option rather than built: it needs
    | an upload surface on the driver app and an artefact table, neither of which
    | this ruling authorises, and the ruling's own instruction is not to invent
    | evidence identifiers without a contract. Raise it as a follow-on if the
    | typed reference proves too weak in use.
    |
    */
    'authoritative_evidence' => [
        'merchant' => [],
        'courier' => [],
        'delivery_company' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | THE TRACEABLE-REFERENCE FLOOR — `J270`, OWNER RULING 2026-12-03
    |--------------------------------------------------------------------------
    |
    |     "Do not treat arbitrary non-empty text as sufficient proof of
    |      settlement. Use existing authoritative evidence types where they
    |      exist. ... Authorize necessary development/test implementation of
    |      explicit, configurable collector-specific evidence validation. Do not
    |      invent provider-specific evidence identifiers without the actual
    |      provider contract."
    |
    | A minimum run of consecutive digits in the `evidence` text. `0` disables
    | the floor for that collector. Keyed per collector because the ruling is
    | explicitly *collector-specific*.
    |
    | WHY DIGITS. The owner's own word for the merchant case is a *traceable
    | evidence reference*: something a later reader can look up. A receipt
    | number, a waybill, a signature id and a photo id all carry digits; `paid in
    | cash`, `collected` and `ok` do not. A digit run invents no provider format,
    | which is the half of the ruling that forbids guessing one.
    |
    | WHY THE DEFAULT IS **1** AND NOT 3, WHICH IS A JUDGEMENT AND IS RECORDED AS
    | ONE RATHER THAN AS A MEASUREMENT. A draft of this key shipped 3 with the
    | justification that "the shortest real references this product stores are at
    | least three digits". THAT CLAIM COULD NOT BE VERIFIED AND IS FALSE AS
    | STATED: this platform issues no fixed-width reference at all -- `orders.id`
    | is a bare auto-increment that really is `1` on a new store -- so there was
    | no measurement behind the number. What remains is the asymmetry, and it
    | points down:
    |
    |   - A floor that is too HIGH refuses a merchant whose genuine receipt is
    |     `7`, and this floor is asked at the WRITE door (see
    |     `CodCollectionService::rejectionReason()` for why it has to be), so
    |     such a merchant cannot record their collection at all. *"Preserve
    |     legitimate merchant collection ... workflows"* forbids that.
    |   - A floor that is too LOW admits weak text into the trail, where the
    |     money is still gated by the attribution rule (option D, in
    |     `CodSettlementRule::collectorAuthorityRefusal()`) and by any kinds the
    |     owner declares above.
    |
    | **A DIFFERENCE BETWEEN THESE CELLS DOES NOT DO WHAT IT LOOKS LIKE IT DOES, AND SINCE 2026-12-04
    | IT IS THE STRICTEST OF THEM THAT APPLIES.** `J410` limb 2, owner ruling of that date:
    | *"Caller-selected strings must not determine which security or evidence policy applies."*
    | The merchant door takes `collector_type` from its caller, so raising `courier` to six while
    | `merchant` stays at one used to require six digits of nobody -- the same collection could be
    | labelled `merchant`. `CodSettlementRule::evidencePolicySubjects()` now judges any label the
    | caller chose against EVERY label they could have chosen, so for a self-recorded collection the
    | floor is `max(merchant, courier, delivery_company)`.
    |
    |   - A COURIER'S OWN CONFIRMATION keeps the `courier` cell and nothing else, because nothing
    |     about that event came from its caller (`Api\CodCourierConfirmationController` writes both
    |     the type and the recorder kind as literals). So per-collector keying still means something
    |     exactly where the type is trustworthy -- this is not a global floor.
    |   - **`0` STILL EXEMPTS A STORE, AND IT HAS TO BE SAID ACROSS ALL THREE CELLS** for a
    |     self-recorded collection. Zeroing `merchant` alone exempts nobody, because the strictest
    |     cell is what applies.
    |   - `CodSettlementRule::evidencePolicyAsymmetry()` still reports a lopsided pair and
    |     `CodEvidencePolicyAsymmetryTest` still fails the build on it -- now as configuration
    |     hygiene ("these cells do not say what they look like they say") rather than as the rule.
    |
    | **Raise them together and any floor you like is accepted.** The money outcome of a mislabelled
    | collection is the same either way -- a merchant attesting their own store's collection is
    | authorised -- so what the mislabelling still costs is the accuracy of the collector-liability
    | trail. `CodSettlementRule::evidencePolicySubjects()` carries the full statement; read it
    | before relying on a difference BETWEEN these cells.
    |
    | AND THE HONEST LIMIT OF ANY TEXT RULE, stated so nobody mistakes this for
    | more than it is: **a digit run is not proof.** `x1` passes a floor of 1 and
    | `abc1234` passes a floor of 3; genuineness is not a property of the text.
    | What this floor removes is evidence carrying no reference AT ALL. The
    | controls that actually bear the weight are WHO attested (the ruling's
    | option D) and `authoritative_evidence` above. An owner who wants a stricter
    | shape -- six-digit waybills for a courier, say -- raises the cell, and that
    | is the configurability the ruling authorises.
    |
    */
    'evidence_reference_digits' => [
        'merchant' => 1,
        'courier' => 1,
        'delivery_company' => 1,
    ],

    /*
    |--------------------------------------------------------------------------
    | WHICH COLLECTORS CAN SETTLE AT ALL — `J270`
    |--------------------------------------------------------------------------
    |
    | `delivery_company` SHIPS FALSE, AND THAT IS THE RULING RATHER THAN A
    | DISABLEMENT. The owner requires *"authoritative collection/settlement
    | evidence from the verified company or approved integration"*. There is no
    | `delivery_companies` table in this schema --
    | `CodCollectionService::collectorDoesNotBelongToThisStore()` says so in
    | terms and is pinned by a test that fails the day one appears -- and no
    | provider contract exists. So there is no verified company to attribute
    | evidence to and nothing to integrate with, and settling on such an event
    | would be representing an unconfirmed collection as settled, which the same
    | ruling forbids.
    |
    | THE EVENT IS STILL RECORDABLE, which is the difference between this and the
    | closure-by-disablement `J57` refused: the collection is written, it is in
    | the collector-liability trail, and it reads as PENDING. *"An unconfirmed
    | collection may remain pending, but must not be represented as settled."*
    | The merchant and courier paths are both open, so no legitimate workflow is
    | closed.
    |
    | FLIPPING THIS CELL IS NECESSARY AND **NOT SUFFICIENT**, AND THE SENTENCE
    | THAT USED TO STAND HERE WAS WORSE THAN WRONG -- IT WAS AN INVITATION. It
    | read *"`true` here plus a filled `authoritative_evidence.delivery_company`
    | is the whole change"*, and an independent review (F3, 2026-12-03) showed
    | what following it would have done: `collectorAuthorityRefusal()` fell
    | through to its merchant arm for any type that passed this gate, so `true`
    | here alone would have let a MERCHANT type `collector_type =
    | delivery_company` at their own door, enter a receipt number and credit
    | their own wallet -- on precisely the evidence the owner's ruling requires
    | *"from the verified company or approved integration"*. The arm is now
    | enumerated, so a `delivery_company` event is refused with
    | `REASON_COLLECTOR_CANNOT_SETTLE` whatever this cell says.
    |
    | SO THERE ARE TWO GATES AND BOTH ARE REAL. This cell says the OWNER permits
    | that collector to settle. The enumeration in
    | `CodSettlementRule::collectorAuthorityRefusal()` says CODE EXISTS to decide
    | whether a given event really is that collector's attestation -- which for a
    | delivery company means a verified-company identity to resolve against and a
    | provider contract to read an evidence reference from. Neither exists, so
    | the arm is not written, and a config flip must not stand in for it.
    |
    | TO OPEN IT: set `true` here, fill `authoritative_evidence.delivery_company`,
    | AND add the `delivery_company` arm to `collectorAuthorityRefusal()` beside
    | the courier one, resolving the company the same way the courier arm resolves
    | the assignment. `CodCollectorAuthorityTest` asserts the two-gate behaviour
    | in both directions, so writing only part of that is a red test rather than a
    | silent hole.
    |
    */
    'settling_collectors' => [
        'merchant' => true,
        'courier' => true,
        'delivery_company' => false,
    ],

];
