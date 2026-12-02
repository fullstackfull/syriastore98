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
    | THE OPEN OWNER QUESTION IS `J270`. Until it is answered this array stays
    | as it is; filling a cell here without that answer would be engineering
    | inventing collection policy, which `J57` forbids in terms.
    |
    */
    'authoritative_evidence' => [
        'merchant' => [],
        'courier' => [],
        'delivery_company' => [],
    ],

];
