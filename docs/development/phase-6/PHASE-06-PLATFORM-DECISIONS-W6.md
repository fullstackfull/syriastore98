# Phase 06 — the platform-and-operator rulings, as built (`J45` `J46` `J47` `J53` `I10`/`I19`)

> **Scope.** This document records what one lane built against five owner rulings of 2026-12-02,
> what each ruling overruled, and the two genuine owner questions the work surfaced. It is a lane
> record, not a status document: statuses live in the traceability matrix and the gap register.
>
> **Nothing here is authorised for production.** Every migration named below is approved for
> development and isolated database testing only, by the rulings' own words — *"development and test
> implementation only. No production access, production migration, production deployment or merge
> into main is authorized."*

---

## 1. What each ruling overruled, and what was built instead

Three of the five overruled an engineering recommendation. Recording that is the point of this
section: a reader who finds the old reasoning still in the code needs to know it was superseded on
purpose and not forgotten.

| ruling | the recommendation | what the owner ruled | what was built |
|---|---|---|---|
| `J45` | *"Keep announcements platform-wide with no audience targeting"* | *"Support platform-wide maintenance announcements **and authorized audience targeting**. Preserve tenant boundaries and auditability."* | `platform_maintenance_announcements` gains `audience_type`/`audience_key` on `CTRL-001`'s three axes (plan, store, pilot group), matched by `AnnouncementAudience` against axes derived from the reader's own store |
| `J46` | *"Keep the operator's-record reading and **do not** add merchant-readable release notes"* | *"Preserve an operator audit-oriented change record **and** provide a separate merchant-readable release-notes surface… **Do not describe a mutable table as immutable.**"* | `platform_release_notes` as a second store, with an operator editor and a merchant screen; and the immutability overclaim found and corrected (§3) |
| `J47` | *"Keep the shipped posture — nothing merchant-facing was built"* | *"Keep internal pilot membership details private **unless explicitly intended for merchant disclosure**. Merchants should receive accurate explanations of their available features without exposing internal operational targeting."* | four opt-in merchant-facing columns on `platform_feature_flags`, and `my-features` with a **two-sentence** explanation vocabulary |
| `J53` | authorise the table (the recommendation agreed) | *"Authorize development/test implementation of account-scoped workspace preferences that follow the employee across devices. Preserve independent staff identities and existing responsive behaviour."* | `merchant_workspace_preferences`, keyed `(user_id, store_id, name)` |
| `I10`/`I19` | the mechanism was built; the permission was *"deliberately NOT added"* | *"Implement the documentation editorial workflow, role-based reviewer permissions, delegation and version history. The owner will assign actual people later. **Do not invent named personnel.**"* | two seeded permissions, `documentation_reviewers` (delegation), `documentation_review_records` (version history), and a gate that is a **conjunction** |

**The superseded reasoning is left unedited wherever it was written down** — in
`2026_11_26_000300_create_platform_maintenance_announcements_table`'s docblock, in
`MerchantAnnouncements`', in `WorkspacePreferences`' and in `DocumentationEditorialController`'s —
with a dated note beside it saying the ruling arrived. Deleting a correct argument because its
conclusion was overruled loses the reason the product was ever shaped that way.

---

## 2. The one design decision that is load-bearing and easy to miss

**`I19`'s two halves are interdependent, and the interdependence is the security control.**

The workflow document's reason for gating the editorial screen on identity rather than on a
permission is still true: *"A merchant creates their own roles through the product, so any
permission name is substantially self-assignable."* `Utility::addNewData()` creates the `Permission`
row on every login and the role editor is a merchant-facing screen, so a merchant can mint a role,
tick `Review Documentation` and grant it to themselves.

So seeding that permission and gating on it **alone** would have handed every merchant on the
platform the right to read the platform's unreleased content — the opposite of what seeding it was
for. The gate is therefore:

```
a delegated reviewer  =  holds `Review Documentation`  AND  has an unrevoked row in documentation_reviewers
```

A merchant can give themselves the first. **Only the platform operator can write the second**, and
that table has no merchant-facing writer anywhere in the application.
`DocumentationDelegationTest` drives all **four** combinations, not the two that look interesting:
the two middle cases — permission alone, delegation alone — are the test, because a test of only
"both" and "neither" passes for an implementation that checks either one.

`Approve Documentation` is the second permission and gates the one write a reviewer can make, so a
delegate can be given reading without the authority to sign anything off — §3.1's reviewer and
approver are different rows.

---

## 3. `J46`'s second sentence: where the "immutable" claim was

> *"Do not describe a mutable table as immutable."*

**The claim was in the product, in both languages, on two operator screens.**

```
platform/maintenance.blade.php    "What was written, published and withdrawn, and by whom.
                                   These entries are kept and cannot be edited or removed."
platform/feature_control.blade.php "What was switched, when, and by whom.
                                   These entries are kept and cannot be edited or removed."
```

and in Arabic, *"تُحفظ هذه القيود ولا يمكن تعديلها أو حذفها"* — the same unqualified claim.

**It is false, and this repository already knew it was false.** `PlatformControlChange`'s own
docblock says so in capitals — nothing in the database refuses an `UPDATE` or a `DELETE`, a raw
query-builder delete empties the table — and `PlatformChangeLogTest` has a case asserting exactly
that limit. The code, the model and the test were all careful. **The one place an operator actually
reads the claim was the one place it was overstated**, and the audience is somebody deciding after an
incident what they can rely on.

Both screens and both language files now say what is true: *the platform only ever adds entries
here: no screen edits or deletes one. That is a record the platform keeps, not a guarantee the
database itself enforces.* The **true** half is pinned as well as the false half removed, so the
correction cannot be satisfied by deleting the note.

### The second instance, found by looking for the first

`PHASE-03-M3-THEME-VERSIONING.md` labelled `theme_versions` *"immutable payload once published"* and
`payload_hash` *"immutability evidence"*. Both are **measured false** by
`ImmutabilityIsNotClaimedTest`:

- a **published** version's payload is rewritable through plain Eloquent — `ThemeVersion` registers
  no `updating` or `deleting` guard, unlike `PlatformControlChange` and `LoyaltyPointTransaction`
  which both throw;
- `hashIsIntact()` still answers **true** afterwards, because the hash lives in the row it vouches
  for. `ThemeConfigurationService::updateDraft()`'s own docblock already admitted that — *"the hash
  is rewritten with it"* — five directories from the claim.

What is true, and is kept rather than deleted with the false half: the **editor** refuses to revise
anything but a draft, and the same test asserts that guard is still there so the correction cannot
overshoot into "a published version is freely editable through the product". It is not.

---

## 4. What `J47` can and cannot hide, said plainly

**Removed, and asserted removed:** the axis, the group name, the membership list, the rollout
percentage and the store's bucket. Every unavailable feature gets the **same** sentence, so the four
internal reasons `FeatureControl::decide()` can refuse for — a kill switch, a deny target, no allow
target, falling outside the rollout — are indistinguishable to a merchant.

**Not removable by any implementation:** a merchant who has a feature and whose neighbour does not
can still infer that *some* rule separates them. That inference is inherent in per-store
availability. The operator is told so at the point of writing merchant-facing copy, because the
person who should know is the one choosing to disclose.

**One residual channel, reported rather than silently fixed or ignored.**
`FeatureControl::decide()` returns at step 2 for a flag whose kill switch is off, and resolves the
subject and the flag's targets for a `limited` one. So the render time of `my-features` differs
slightly between those two cases. What it could reveal is a property of the FLAG (*"this feature is
in a staged rollout rather than switched off"*), not of the merchant's membership; the subject is
memoised per request, so the cost is shared across flags; and it is a couple of indexed queries
inside a full Blade render. **Classification: speculative, hardening not a hole.** A constant-time
feature-flag resolver is a disproportionate remedy and is not proposed.

---

## 5. Two genuine owner questions

Both are product or commercial choices that engineering should not make. Neither blocks what is
built: the shipped behaviour in each case is the conservative one.

### `J345` — may a release note be aimed at a subset of merchants, as an announcement now can?

`J45` gave `platform_maintenance_announcements` a plan/store/pilot audience. `platform_release_notes`
deliberately has **none**, and that was an engineering reading of `J47` rather than an owner
decision:

- a maintenance announcement says what is **happening to the platform**, so *"only the stores on the
  affected shard"* is a real audience;
- a release note says what the **product now does**, and one shown to some merchants and not others
  tells its recipients that a feature exists for a subset — internal operational targeting leaking
  through a publication channel.

**The cost of the shipped answer:** an operator who releases a feature to a pilot group cannot write
a release note for that group, so either every merchant reads about a feature most of them do not
have, or nobody reads about it at all. `J45`'s own entry records the same shape as *"a staged feature
rollout has no staged notice to go with it"*.

**Options.** (a) Leave it platform-wide — nothing is foreclosed, adding the axis later is one column
and a resolver, and the `J47` posture stays simple. (b) Add the same three axes, accepting that a
targeted release note is a disclosure channel and that `my-features` already tells a merchant what
they have. (c) Allow a `plan` axis only, which is commercially ordinary (a merchant knows their own
plan) while keeping store and pilot out.

**Recommendation: (a)**, on the ground that `J47` was ruled nine words after `J46` and the two read
together favour the conservative publication channel. **It is the owner's, not engineering's**, and
it is raised rather than deferred because the shipped answer was chosen by a lane.

### `J346` — may the feature screen tell a merchant that a feature is on a higher plan?

`my-features` gives every unavailable feature the same sentence, *"Not available on your account
yet."* That is deliberate (§4) and it is also **commercially blunt**: when the only thing excluding a
merchant is their **plan**, that is not internal targeting at all — the merchant already knows their
plan, and the sentence *"included from the Growth plan"* is an upsell the product currently refuses
to make.

**Why engineering may not decide this.** It is a pricing-adjacent surface: it changes what the
product says about what a merchant could buy. It is also not free of risk — a plan-specific sentence
distinguishes one internal reason from the other three, which is precisely the distinction §4 was
built to hide, so a merchant comparing notes with a neighbour on the same plan learns that something
else is separating them.

**Options.** (a) Keep one sentence for everything — simplest, and no inference is possible beyond
the inherent one. (b) Add a plan sentence **only** when the plan axis is the *sole* reason, leaving
the uniform sentence for every other case; this needs `decide()` to report which rule refused, which
is a real change to a control plane and would need its own review. (c) Say nothing on this screen and
put plan entitlements on the subscription screen instead, where a merchant expects to read about
their plan.

**Recommendation: (c)**, which gets the commercial benefit without teaching the availability screen
to distinguish reasons. **Monetary and product; the owner's.**

---

## 6. For the integrator: one trade-off worth a decision

`ReleaseNotes`, `DocumentationEditorialAccess`, `DocumentationReviewHistory` and
`WorkspacePreferences` are query-builder services with **no Eloquent model**, chosen on the merits —
no relationship, no route-model binding, no model event, and one door per table, which removes the
raw-write/Eloquent-read divergence CLAUDE.md records as three measured false readings — and with the
model-caching census recorded as the second reason, which is one of the two responses CLAUDE.md names
as acceptable.

**The cost is real and is now visible:** that choice added **nineteen** raw query-builder entry
points, which moved four ratchets in `tests/Feature/Tenancy` (the entry-point total 288 → 307, the
per-table map, the unscoped total 109 → 112, and the service-layer census 120 → 122). Every one is
declared with its argument table by table.

**Four Eloquent models would remove all nineteen** from a census whose whole purpose is to track raw
statements as a tenancy hazard, at the cost of four files in `app/Models/` and **one edit to
CLAUDE.md's model-caching paragraph**, which no workstream may make alone. That is a defensible
follow-up and it is the integrator's call; it was not done here because it is a large late change to
working, tested code, and because the brief reserves the CLAUDE.md edit.
