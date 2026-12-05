<?php

/*
|--------------------------------------------------------------------------
| Business types, and the product templates associated with them
|--------------------------------------------------------------------------
|
| `PRD-002` of the owner-approved Master Product Plan (Phase 04, §04-A
| «المنتجات والكتالوج»), with its clause-mate in §02-E:
|
|   PRD-002  خصائص وقوالب حسب نوع النشاط.
|            Attributes and templates by business type.
|
|   §02-E:166  تُجهّز الواجهة لاستيعاب قوالب المنتجات … بينما ينفذ منطقها
|              التجاري المتقدم ضمن Phase 04.
|              The interface is prepared to accommodate product templates,
|              while their advanced commercial logic is implemented in
|              Phase 04.
|
| THIS FILE CARRIES THE MECHANISM AND NOT THE TAXONOMY, BY AN EXPLICIT OWNER
| RULING. `J61`, 2026-12-02, verbatim:
|
|   "Authorize a configurable business-type allowlist and associated
|    product-template architecture. Do not invent an authoritative market
|    taxonomy. Preserve extensibility and explicit owner configuration."
|
| SO `types` IS EMPTY, AND THE EMPTINESS IS THE DECISION — NOT AN OVERSIGHT
| AND NOT UNFINISHED WORK.
|
| `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `PRD-002` row measured, in both
| directions, that the plan NAMES ZERO BUSINESS TYPES: «نوع النشاط» appears
| exactly once in the whole plan — inside PRD-002 itself — and a grep for it
| and for «قوالب» across both plan texts and the decision register returns the
| requirement sentences and nothing resembling a taxonomy. That claim was
| re-checked on 2026-12-01 rather than taken, because three other Phase 04 rows
| resting on "cannot be recovered from this repository" had each been falsified
| by the 2026-11-16 plan recovery. This one survived.
|
| So the obligation is recoverable from the plan and the CONTENT is not. What
| the business types of a Syrian marketplace are is a market fact about the
| owner's own business — not something readable from this repository, and not
| something engineering may decide. **Do not invent an authoritative market
| taxonomy.**
|
| THE SHAPE IS THE ONE ALREADY APPROVED FOR `kyc.document_kinds` (`J31`): an
| empty owner-supplied allowlist that REFUSES rather than invents. That file's
| header states the rule this one obeys — filling a cell from a plausible
| candidate table "would look like finishing the work and would in fact be
| taking a decision the owner did not take". The hazard is LARGER here, because
| a plausible list of trades is far easier to write than a list of legal
| documents, and a reader who adds «بقالة» and «صيدلية» to be helpful has
| shipped a market taxonomy under the owner's name.
|
| WHAT AN EMPTY LIST DOES, measured rather than described: every reader on
| `App\Support\Catalogue\BusinessTypeRegistry` answers — `[]`, `false`, `''`,
| a reason string — and none of them throws; no business type can be stored
| against a store, because the writer refuses anything not on this list; and
| the product form's template region renders NOTHING.
| `BusinessTypeAllowlistDecisionTest` and `BusinessTypeTemplateSurfaceTest`
| assert all of that in BOTH directions, so the mechanism cannot rot while the
| list is empty and the emptiness cannot be filled quietly.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | The allowlist — OWNER DECISION, DELIBERATELY EMPTY
    |--------------------------------------------------------------------------
    |
    | A key is a machine name matching `[a-z0-9_]{1,64}`; anything else is
    | dropped by the registry rather than served, because the name reaches a
    | translation key (`business_type.<name>`), a form value and a stored
    | setting.
    |
    | The human label is the translation key `business_type.<name>`, with the
    | Arabic and English strings in `resources/lang/{ar,en}.json`.
    | `BusinessTypeRegistry::labelFor()` humanises a name it cannot translate,
    | so a type added here WITHOUT both strings renders as English words on the
    | Arabic product form with no error and no log line — which is why that
    | pairing is a ratchet and not a convention.
    |
    | The ORDER is the owner's and is what a merchant reads down a list.
    |
    | THE SHAPE, for whenever a list arrives. Nothing below is a proposal: the
    | key is deliberately not a trade.
    |
    |   'types' => [
    |       '<machine_name>' => [
    |           'templates' => [
    |               '<template_machine_name>' => [
    |                   'fields' => ['<field_machine_name>', ...],
    |               ],
    |           ],
    |       ],
    |   ],
    |
    | A TEMPLATE IS AN OFFER, NOT A SCHEMA. Its fields name the product
    | attributes a merchant of that type is OFFERED; the mechanism has no
    | required/optional axis and "every product of this type must carry X" is
    | not expressible here. Attributes themselves already exist in three
    | per-store mechanisms — `product_attributes` +
    | `product_attribute_options`, `products.custom_field` /
    | `custom_field_status`, and `packages/workdo/AdditionalCustomFields` —
    | and this file does not replace any of them. It decides which of them a
    | business type SUGGESTS.
    |
    */

    'types' => [
        // `J61`: "Do not invent an authoritative market taxonomy."
        //
        // The owner supplies this list. Until they do it is empty, every value
        // is refused with a reason, and no template is offered anywhere.
    ],

    /*
    |--------------------------------------------------------------------------
    | Where a store's chosen type is kept
    |--------------------------------------------------------------------------
    |
    | A row in the existing per-store `settings` table rather than a new column
    | on `stores`. Three reasons, in order of weight:
    |
    |   1. NO MIGRATION IS NEEDED, so nothing about this decision touches a
    |      live table. `CLAUDE.md` §2 reserves persistent migrations to the
    |      owner, and `J61` authorises an allowlist and a template
    |      architecture — not a schema change.
    |   2. `settings` is already this application's per-store configuration
    |      mechanism, read through `Utility::Setting()` and
    |      `getAdminAllSetting()` everywhere.
    |   3. Every Eloquent write to `settings` passes through
    |      `App\Models\Setting::booted()`, which applies `HostClaims`,
    |      `StoredPathPolicy` and `SettingOwnership::keep()` — so a business
    |      type cannot be written onto another principal's row.
    |
    | The NAME is fixed here rather than in the registry so that an operator
    | reading a `settings` dump can find it, and so that renaming it is one
    | edit.
    |
    */

    'setting_name' => 'business_type',

];
