# P05-20 — the vendored campaign-module inventory, before P5-5 builds anything

The owner's constraint, quoted verbatim in the Phase 05 plan header: *"Do not create a second
analytics or campaign engine if equivalent functionality already exists."* The plan adds:
*"campaigns — inventory before building. Vendored code must not be edited; a first-party campaign
surface may wrap it but must not fork it."*

`P05-20`'s gap was that inventory. This is it, measured on 2026-12-01, and it is a **measurement
with a reuse-or-wrap verdict** — not a decision about what to build, which is P5-5's.

**Scope, stated so the absence is not read as a finding.** This inventory answers *what is here, what
it stores, what it does, and is it the thing Phase 05 would otherwise build*. It deliberately does
**not** carry security findings about these modules' authenticated routes: those belong to
`P1-SEC-69` / `P1-SEC-76` and the standing rule that a module defect is not described in the open
record until it is fixed. Nothing below is a new finding of that kind.

---

## 1. What is there

Measured over the four modules the plan names, by parsing the tree rather than reading a README.
The layout is `src/app/...`, **not** `src/Models` or `src/Http` — a glob keyed on the latter returns
zero for all four, which is how the first pass of this count was briefly wrong.

| | Campaigns | Marketing | BoostSales | RewardClubPoint |
|---|---|---|---|---|
| declared version | 1.3 | 1.3 | 1.7 | 1.7 |
| php files | 51 | 82 | 14 | 24 |
| models | 2 | 16 | 0 | 1 |
| controllers | 3 | 3 | 1 | 1 |
| listeners | 2 | 1 | 0 | 1 |
| services | 1 | 0 | 0 | 0 |
| datatables | 1 | 2 | 0 | 0 |
| migrations | 2 | 16 | 0 | 2 |
| **tables created** | **2** | **15** | **0** | **1** |
| web route declarations | 22 | 30 | 4 | 4 |
| api route declarations | 0 | 1 | 1 | 0 |
| blade views | 29 | 35 | 5 | 11 |

**None of the four enables itself.** No seeder in any of them writes an `add_on_managers` row, which
is the row that makes a module load and reach a merchant. So on a default install all four are
present on disk and reach nobody — a fact that bears directly on "reuse": a surface no install
enables is not a surface Phase 05 can build on without an operator action first.

---

## 2. What each one actually is

### Campaigns — a **paid placement** product, not a marketing campaign

`Campaigns`'s own model is the whole argument. Its `$fillable` is `name, user, store, product,
start_date, end_date, total_days, total_cost, payment_method, status, approval, created_by`, its two
tables are `campaigns` and `cost_setting`, and it ships a `CampaignsPaymentService` and a
`CampaignPaymentController`. A merchant **pays the platform** to place a product; the operator
prices it, approves or declines it.

**And its "analytics" measures no outcome.** `CampaignsController::productAnalytics()` builds its
chart from exactly three values — the store's name, the campaign's `total_days` and its `total_cost`
— and renders them in `campaigns::analytics`. There is no impression, no click, no view count and no
order anywhere in it. It is a **receipt drawn as a chart**, not a measurement of a campaign.

**Verdict: not an equivalent engine.** Phase 05's campaign requirement is *send something to an
audience and measure what happened*. This module takes a payment for placement and reports what was
paid. The two share a word and nothing else, and `P05-09`'s own row already records that whether
paid landing-page placement counts as "campaign management" is an open owner question (`D-N37`).

### Marketing — a **digital business card and appointments** module

Sixteen models and fifteen tables: `contact_infos`, `store_hours`, `services`, `galleries`,
`marketingTestimonial`, `socials`, `storefields`, `store_qrs`, `card_products`, `appoinments`
(the vendored spelling), `card_payments`, `appointment_deatails` (likewise), `marketing_contacts`,
`vcard_type`, `pixel_fields`. Its controllers are `AppointmentController`, `ContactController` and
`StoreController`.

**The one table that looks like an audience list is not one.** `marketing_contacts` is
`store_id, name, email, phone, message, status (default 'pending'), note` — an **inbound enquiry
inbox**: a contact-form submission with a triage status and an internal note. It is the opposite
direction of travel from an outbound audience.

**Verdict: no overlap with what Phase 05 built.** The first-party outbound machinery is
`MarketingContactState`, `MarketingConsentEvent`, `MarketingUnsubscribeToken`, `MarketingNudgeSend`
and `MarketingRecoveryCandidate` — consent, suppression and send records. Those answer *may we
contact this person, and did we*. `marketing_contacts` answers *who wrote in*. Reusing one for the
other would be a category error, not a saving.

### BoostSales — an **upsell surface whose resource handlers are empty**

One controller, no models, no migrations, no tables. Its real code is `product_cartlist()` (150
lines) and `product_price()` (73), both storefront cross-sell, plus `boostSalesSettings()` (31).
Its six resource methods are **stubs**: `index`, `create`, `show` and `edit` return a view and
nothing else, and `store`, `update` and `destroy` have bodies consisting of `//`.

**Verdict: nothing to reuse and nothing to rival.** It stores no data at all, so there is no engine
here in either direction.

### RewardClubPoint — loyalty, and Phase 05 **already wraps it rather than forking it**

One model, one table `reward_club_points`, one column added to `customers`, and a listener
`AddRewardClubPointLis`.

**This is the one of the four where the constraint has already been honoured in practice, and it is
worth stating as the worked example.** Phase 05 reads it through `LoyaltyPointActivity` /
`LoyaltyPointFigures` and contains a defect in its listener from **first-party code** —
`App\Listeners\NormaliseRewardRedemptionFlag`, registered earlier than the module's provider so it
can normalise the event's shape before the vendored listener reads it. That is *wrap, not fork*: no
vendored file is edited, and the host does not re-implement the earning rule.

**Verdict: reused already.** Nothing to build.

---

## 3. The reuse-or-wrap verdict

| module | is it the engine Phase 05 would build? | disposition |
|---|---|---|
| Campaigns | **No** — paid placement; its analytics charts `total_days` and `total_cost` and no outcome | not a rival; `D-N37` owns whether it counts as campaign management at all |
| Marketing | **No** — vCard, appointments and an inbound enquiry inbox | no overlap with the first-party consent/send machinery |
| BoostSales | **No** — storefront upsell, no tables, resource handlers empty | nothing to reuse |
| RewardClubPoint | **Partly** — it is the loyalty engine | **already wrapped**, not forked; the worked example |

**So the constraint is satisfiable without compromise, and that is the useful conclusion.** A
first-party campaign surface would not duplicate any of these four, because none of them sends to an
audience or measures an outcome. The constraint's real force falls on *analytics*, where
`ReportController` and the P5-2 metric layer already exist and Phase 05 has been building on them.

**What this inventory does NOT decide.** Whether to build a campaign surface, which surface is the
supported one, and whether paid placement is "campaign management" are `P05-09` / `D-N37` and the
owner's. This document supplies the measurement those decisions were supposed to rest on and were
being taken without.

---

## 4. What is ratcheted

`tests/Unit/Modules/VendoredCampaignModuleInventoryTest` asserts the §1 table and the three facts
the verdicts rest on, against the real tree and in both directions:

- the file, model, controller, migration, table and route counts per module;
- that **none of the four writes an `add_on_managers` row** in any seeder;
- that `Campaigns`'s model carries the paid-placement columns and that its analytics view is fed
  only the campaign's own cost and duration;
- that `marketing_contacts` carries the inbound-enquiry columns and no audience or consent column;
- that `BoostSales` still creates no table and that its resource handlers are still empty.

A figure in a document that nothing checks is how this project's per-phase table went stale by 22
requirements and how eleven docblocks carried a wrong model-caching figure. A vendored update that
changes any of the above fails that test, and the verdict above gets re-read instead of being
inherited.
