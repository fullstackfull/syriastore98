# AB-11 — Phase 07 "App Builder" Engineering Handoff & Deferred Commercial-Release Checklist

**Product:** Store Syria App Builder — منشئ تطبيقات المتجر (Amendment 04, owner-authorized 2026-12-21).
**This document:** the AB-REQ-11 deliverable — the three-track readiness report with gates documented,
and the enumeration of every decision deferred to the owner. It is engineering reporting only. It makes
no commercial, acceptance or deployment decision; it records which ones remain the owner's.

**What this is NOT (read first — three unrelated things are called "Phase 7" in this repo, CLAUDE.md §4):**
- It is **not** the Lynomia project's Phase 7 (`docs/development/lynomia-integration/PHASE-7-*`). Different phase,
  different subject matter. Do not reconcile the two.
- It is **not** a production-readiness sign-off. A generated ZIP is Flutter **source**, never a production app.
- It is **not** a commercial authorization. Commercial activation, public merchant purchase and source
  redistribution stay **disabled** until the owner establishes rights (Amendment 04 §5).

**Baseline untouched (Amendment 04 §Status):** Phase 07 is additive. It does not alter, renumber or re-count
the original 394-requirement baseline or its per-phase figures. Phase-07 completion is reported here and on
its own ledger (`MASTER-PLAN-EXECUTION-TASKS.md` § Phase 07), never folded into the 394.

---

## 1. Branch state at handoff — nothing merged to main (Amendment 04 §5, hard rule)

| Repo | Component | Branch at handoff | Head | main at registration |
|---|---|---|---|---|
| `fullstackfull/syriastore98` | A — commerce backend; hosts the App Builder service | `claude/phase07-app-builder` | `c8c29aa7f` | `1a4bddd1a` (PR #154) |
| `fullstackfull/StoreSyria_app98` | B — merchant/employee admin app (kept separate) | `claude/focused-shannon-23zfkl` | `0737693` | `5c3b000` (PR #13) |
| `fullstackfull/app-unlock` | C — White-Label customer template + generator | `main` | `88d7123` | `88d7123d` (PR #1) |

**C is on `main` legitimately:** PR #1 merged *before* this phase began; AB-02 was read-only verification of the
existing generator contract and changed no C source, so no Phase-07 commit sits on C's main. All Phase-07
engineering that produced code lives on A's `claude/phase07-app-builder`; the B client work lives on B's
`claude/focused-shannon-23zfkl`. No Phase-07 branch has been merged to any `main`, and no PR has been opened for
merge. Any PR, when opened, stays **draft** per the boundary.

---

## 2. Three tracks, reported separately (Amendment 04 §3 / §6 — never equated)

### Track A — App Builder source-generation readiness: **engineering-complete for the built scope**

A merchant can, through bilingual AR/EN workspace screens in the B app, configure an app identity, branding,
capability toggles, assets (image + Firebase config) and a Firebase platform selection; run a **simulated**
validation preview; and have the configuration persisted tenant-scoped on A. The generation worker, export
state machine and independent export verifier exist on A. The generator itself (C) produces a deterministic,
digest-verified, merchant-neutral source tree + ZIP, proven on two synthetic merchants end-to-end with
cross-tenant isolation.

**Not in Track A scope / owner-gated:** the export/**download** UI and the act of handing merchant source out
(source redistribution) stay disabled; commercial activation stays OFF. Human visual/linguistic acceptance of
the bilingual workspace is a Wave-10 human gate.

### Track B — Customer mobile commerce integration readiness: **measurement done; implementation owner-gated**

The compatibility of the legacy customer Flutter calls against the current Store Syria API has been **measured**
and recorded (`AB-08-CUSTOMER-API-COMPATIBILITY-MATRIX.md`). Building the adapters and completing the approved
customer journeys (AB-09: discovery→auth→profile→catalogue→search→cart→checkout→COD→orders→coupons→loyalty→
notifications) is **not started** and is owner-gated, because it introduces new customer-facing API surface and
touches financial journeys (checkout/COD/coupons/loyalty) — new financial semantics and a public API are outside
the autonomous authorization (CLAUDE.md §2; Amendment 04 §5).

### Track C — Commercial-release readiness: **deferred to the owner in full (§5 below)**

No part of commercial release is engineering-decidable. Enumerated in §5.

---

## 3. Wave dispositions AB-01..AB-11 (from the Phase 07 ledger)

| Wave | Repo | Disposition | Note |
|---|---|---|---|
| AB-01 | A | **DONE** | amendment + roadmap committed; 394 baseline untouched; D-044 retired-key verified in app-unlock source |
| AB-02 | C | **DONE** | generator contract verified end-to-end; two synthetic merchants → distinct verified trees; 0 legacy-identity hard findings (read-only on C `main`) |
| AB-03 | A | **DONE** | tenant-scoped persistence (projects, drafts, immutable revisions, content-addressed assets on a private disk, template-version registry, checks, exports + export-events state machine); ownership enforced; additive dev-only migrations |
| AB-04 | A+B | **PARTIAL** (doors + workspace v1..v5; export/download + commercial owner-gated) | admin-API doors (show/project/draft/assets/validate/capabilities) + bilingual Flutter workspace with prefill, branding, asset upload, simulated preview, capability toggles |
| AB-05 | A | **DONE** (service) | ExportVerifier (independent §5.5 recompute + secret scan), argument-array export runner (no shell), drain + prune commands, short-lived authorized download path; no success reported before artifact verification |
| AB-06 | A | **PARTIAL** (ops done; SaaS activation gate owner-gated, defaults OFF) | operator ops-overview door within existing RBAC/tenant boundaries |
| AB-07 | A+C | **DONE** | two-merchant end-to-end generation + cross-tenant isolation (neither merchant reads the other's manifest/assets/jobs/exports/links) |
| AB-08 | C(+A read-only) | **MEASURED; impl owner-gated** | versioned compatibility matrix vs current `main` recorded; adapters not built |
| AB-09 | C | **TODO; owner-gated** | approved customer commerce journeys; blocked on AB-08 build authorization (new financial semantics + public API) |
| AB-10 | A+B+C | **DONE-partial** | three-repo gates green + integration-gap sweep (§4); customer-commerce-API cross-repo leg blocked on AB-08/AB-09 |
| AB-11 | A | **this document** | three-track readiness report; gates documented; nothing merged to main |

Every independently-executable Phase-07 engineering wave has an evidence-backed disposition. The only TODO
(AB-09) and the only un-exercised AB-10 leg are both blocked on the same owner gate, not on engineering.

---

## 4. Gate evidence (AB-10, authoritative, 2026-12-21)

**A — `syriastore98` @ `89bdefa96` (branch `claude/phase07-app-builder`; `c8c29aa7f` adds only this handoff + the ledger row):**
- Unit suite green.
- Contract suite **326 passed (3298 assertions)**, exit 0 — the shipped Flutter admin API contract.
- Feature suite **23,373 passed (335,039 assertions)** in ~5,100s, with a real summary line and exit markers
  (verified NOT an OOM-truncated run — CLAUDE.md §3 warns a killed run looks like a pass).
- Known-outcome manifest gate **exit 0**: observed outcome set matches `.github/known-test-outcomes.json`
  **exactly** — 0 declared failures, 0 declared skips, 0 errors, nothing undeclared.

**B — `StoreSyria_app98` @ `0737693`:** Flutter 3.47.7 `analyze` 0 errors / 0 warnings / 247 infos; **3,582 passed**.

**C — `app-unlock` @ `88d7123`:** generator + native suites **3,383 passed**.

**Cross-repo contract:** 6/6 shared admin-API endpoints agree against the vendored `flutter-endpoints.json`
manifest.

**Integration-gap sweep (the purpose of AB-10).** Running the *full* Feature suite surfaced 13 red census
assertions across 6 files — App Builder code added in AB-03..AB-06 while `tests/Feature/Tenancy` and
`tests/Feature/Security` sat in no per-slice test set (the drift CLAUDE.md §3 records for those paths). Each was
verified against source as a **legitimate inventory extension, not a defect**: no cross-tenant read, no
unscoped-money path. The 6 census files were **extended with measured evidence** (never relaxed, never added to
the manifest) in `89bdefa96`:

| Census file | Figure moved | Why (verified against source) |
|---|---|---|
| `TenantModelClassificationTest` | models 124→131; tenant-discriminated 85→86; platform-global 37→43 | 7 AppStudio models; `AppStudioProject` is store-scoped (BelongsToStore + `scoped_models`), its 6 child tables are platform-global (no `store_id`, confined by the parent project row) |
| `RawQueryTenancyInventoryTest` | DB:: entry points 598→601; unscoped list +2 | 3 `DB::table('app_studio_*')` sites: one store-named (D-019 cross-store uniqueness probe), two keyed on a parent id (revision/export) and confined by it |
| `BuilderRawQueryVisibilityTest` | builder-raw 162→163; projection 97→98 | `operatorOverview()` `selectRaw('state, count(*) …')` — an operator-gated platform-wide aggregate, no tenant data crosses |
| `StorefrontContextTenantResolutionTest` | BelongsToStore carriers 17→18; allowlisted 11→12 | `AppStudioProject` carries the tenant discriminator |
| `J21CourierReturnDoorCensusTest` | driver-reachable routes 270→278 | 8 app-studio `custom.auth` routes; none touches orders/returns, so the order-writer set did not move |
| `AdminApiCensusVerdictCoverageGateTest` | verdict coverage 62→69 | 7 app-studio paths, each with real door-test methods (verdict/owner/tenancy principals); the operator-overview door is deliberately platform-wide and operator-gated |

Combined re-run of the 6 files: **68 passed / 1,691 assertions**. No production `app/` code was changed by the sweep.

---

## 5. DEFERRED COMMERCIAL-RELEASE CHECKLIST (owner decisions — never self-executed)

Each item is outside the autonomous engineering authorization. Engineering has left each in a safe default
(disabled/OFF/deferred) and recorded what the owner must establish before it can proceed.

1. **Commercial rights to redistribute generated source.** Until the owner establishes the legal right to hand
   merchant-specific Flutter source to merchants, the **export/download UI stays disabled** and source
   redistribution does not ship. Engineering default: download path exists and is authorized/short-lived, but no
   merchant-facing download surface is wired.
2. **SaaS commercial activation gate (AB-06).** Defaults **OFF**. No pricing, quota, licensing-approval or
   entitlement semantics were invented. Turning it on is an owner decision that must be paired with item 1 and
   with item 7.
3. **AB-08/AB-09 customer-commerce API build authorization.** The customer journeys introduce new public API
   surface and touch financial flows (checkout, COD, coupons, loyalty). Owner authorization is required before
   building; the compatibility matrix is ready as the starting point.
4. **H1 — human security review.** New App Builder doors, the export runner (process invocation, archive
   handling, path-traversal/symlink/zip-injection defenses), and the asset/Firebase upload surface should pass a
   human security review before any environment beyond development.
5. **H2 — financial review.** Required before any commercial activation or customer-commerce financial journey
   goes live.
6. **Incident #120 — database dump exposure.** Must remain coordinated independently. **Never import or access
   the dump** in any App Builder work or environment.
7. **APP_KEY / credential rotation.** `APP_KEY` is in git history and unrotated (CLAUDE.md), so encrypted ids are
   encodings, not controls. Rotation is owner-gated and must precede any exposure of the App Builder beyond
   development.
8. **Production migrations.** All Phase-07 migrations are additive and **dev-only**. Production migration is
   deferred and owner-gated.
9. **Live-provider verification.** Any verification that would make a real outbound call to a live provider
   (e.g. Firebase, a payment provider) is owner-gated; tests use refused-before-outbound inputs only.
10. **Human visual & linguistic acceptance.** Bilingual (AR RTL / EN LTR) workspace screens need human design and
    translation acceptance (a Wave-10 gate), measured with `APP_DEBUG` off.
11. **Signing secrets / Firebase Admin private keys.** Never collected or stored by the App Builder. If a
    production signing/publishing pipeline is ever built, secret custody is an owner decision outside this DB.

---

## 6. What a future engineering session can safely do without a new owner decision

- Extend or harden the built App Builder doors/services with the same tenant-authz, census-extension and
  evidence discipline used in AB-03..AB-10 (never weaken a census; extend it with measured evidence).
- Keep the three repos' gates green and the cross-repo contract manifest in sync.
- Improve the bilingual workspace UX within the design system (still subject to the human acceptance gate before
  any non-dev environment).

**What it must NOT do without the owner:** anything in §5 — ship a download/redistribution surface, flip the
commercial activation gate, build AB-08/AB-09, run a production migration, rotate credentials, make a live
provider call, or merge any Phase-07 branch to `main`.

---

*Engineering handoff prepared under the Phase 07 additive authorization. No commercial, acceptance or deployment
decision is made or implied by this document.*
