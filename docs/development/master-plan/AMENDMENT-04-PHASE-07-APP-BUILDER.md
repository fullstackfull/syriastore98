# Amendment 04 — Phase 07: Store Syria App Builder & Customer Mobile Commerce

**Arabic product name:** منشئ تطبيقات المتجر
**Status:** owner-authorized additive extension (2026-12-21). **Additive only** — this amendment adds a
new phase and a new requirement namespace (`AB-REQ-*`). It does **not** alter, renumber, reinterpret
or re-count the original 394-requirement baseline or its per-phase figures
(`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`). Phase-07 completion is reported on its own ledger and is
never folded into the 394 figures.

## 1. Scope and the three components (do not confuse them)

| Component | Repository | Role |
|---|---|---|
| **A — Commerce backend / SaaS / web admin** | `fullstackfull/syriastore98` (Laravel) | Multi-tenant commerce backend; **hosts the new App Builder service** (dashboard, persistence, generation worker, exports, Super Admin ops). |
| **B — Merchant & employee admin app** | `fullstackfull/StoreSyria_app98` (Flutter) | The Store Syria operator/merchant administration app. **Kept separate; not replaced.** |
| **C — White-Label customer app + template** | `fullstackfull/app-unlock` (Flutter) | ONE versioned reusable customer-shopping template + the merchant source generator (`tool/merchant_generator/`). Not per-merchant codebases. |

Live heads at registration: A `main=1a4bddd1a` (PR #154), B `main=5c3b000` (PR #13), C `main=88d7123d` (PR #1).

## 2. What already exists (verified 2026-12-21, do not rebuild)

- **Generator (C):** schema-1 merchant manifest parse, build-plan + release validation, deterministic
  source tree + ZIP, export identity digests, CLI, and the Android/iOS/asset transforms are wired into
  `allTransforms`. Implemented and tested in `tool/merchant_generator/` + `test/generator/`.
- **D-044 Health Tools retirement (C):** `health_tools` is a hard `retiredFeatureKeys → 'D-044'` entry;
  manifest validation refuses enabling it (`runtime_feature_retired`); no active module. **Preserved;
  never re-added, re-gated or offered as a merchant option.**
- **Platform side (A):** only a design document (`app-unlock/docs/architecture/STORE-SYRIA-PLATFORM-INTEGRATION-DESIGN.md`,
  working name "App Studio"). Dashboard, persistence, worker, exports, API = **to build** (AB-03..AB-06).
- **Customer commerce (C↔A):** adapters deferred; the historical finding is 0 of 167 distinct legacy
  Flutter calls compatible with the current Store Syria API. Track B reassesses this against current
  `main` and builds adapters behind existing interfaces.

## 3. Two readiness tracks (reported separately, never equated)

- **Track A — App Builder generation service:** a merchant configures → validates → generates → retrieves
  a verified, independent, merchant-specific Flutter **source** package. A generated ZIP is *source*, not
  a production app.
- **Track B — Customer mobile commerce integration:** a generated app actually talks to the current Store
  Syria backend through contract-tested APIs across the approved customer journeys.

## 4. Requirement namespace `AB-REQ-*` (mapped to execution waves AB-01..AB-11)

| ID | Requirement | Wave | Repo | Acceptance (summary) |
|---|---|---|---|---|
| AB-REQ-01 | Register extension; reconcile original plan; integration prerequisites | AB-01 | A | amendment + roadmap committed; baseline untouched; D-044 verified |
| AB-REQ-02 | Verify generator contract + two-merchant generator-level isolation | AB-02 | C | generator runs; two synthetic merchants produce distinct verified trees; 0 legacy-identity hard findings |
| AB-REQ-03 | Laravel App Builder persistence, tenant authorization, secure storage | AB-03 | A | tenant-scoped models/migrations (additive, dev-only); ownership enforced; private storage |
| AB-REQ-04 | Premium bilingual merchant App Builder workspace (identity, branding, capabilities, Firebase, export) | AB-04 | A | AR/EN RTL/LTR screens on the design system; validation; previews labelled as simulated |
| AB-REQ-05 | Isolated generation worker, jobs, verified private exports | AB-05 | A | async job lifecycle; argument-array process invocation; digests; short-lived authorized download; no success before artifact verification |
| AB-REQ-06 | Super Admin App Builder operations + SaaS activation gate | AB-06 | A | operator visibility within existing RBAC/tenant boundaries; commercial activation gate defaults OFF |
| AB-REQ-07 | Two-merchant end-to-end generation + cross-tenant isolation tests | AB-07 | A+C | two synthetic merchants generate independently; neither can read the other's manifest/assets/jobs/exports/links |
| AB-REQ-08 | Customer commerce API compatibility matrix + essential adapters | AB-08 | C(+A read-only) | versioned contract-tested matrix vs current `main`; adapters behind existing interfaces |
| AB-REQ-09 | Complete approved customer mobile commerce journeys | AB-09 | C | discovery→auth→catalogue→cart→checkout→COD→orders→coupons→loyalty→notifications, tested |
| AB-REQ-10 | Integrated automated verification across all three repositories | AB-10 | A+B+C | each repo's gates green; cross-repo contract tests |
| AB-REQ-11 | Final engineering handoff + deferred commercial-release checklist | AB-11 | A | three-track readiness report; gates documented |

## 5. Boundaries (hard rules carried from the directive)

- No merge to `main` on any repo; no deploy; dedicated feature branches + draft PRs only.
- Additive, reversible **development** migrations only; production migrations deferred.
- Reuse existing auth / tenant identity / RBAC / audit / storage / queue / SaaS entitlement — no competing engines.
- No competing order/inventory/discount/tax/payment/loyalty engine; reuse Store Syria's central services.
- No invented commercial pricing, quotas, licensing approval or financial semantics. Commercial activation,
  public merchant purchase and source redistribution stay **disabled** until the owner establishes rights.
- Never collect production signing secrets or Firebase Admin private keys in the App Builder DB.
- No arbitrary user-controlled shell; safe argument-array invocation; prevent path traversal / symlink escape /
  archive injection / resource exhaustion; no stack traces to merchants.
- `app-unlock` template stays merchant-neutral (D-023); Store Syria repo read-only from C's side.
- Gated and separately tracked: H2 financial review, new security reviews, incident #120, APP_KEY/credential
  rotation, production migrations, human visual/linguistic acceptance, live-provider verification, commercial rights.

## 6. Reporting

Phase-07 progress is reported on its own ledger in `MASTER-PLAN-EXECUTION-TASKS.md` (§ Phase 07) and in
three separated tracks: (1) source-generation readiness, (2) customer-commerce engineering readiness,
(3) commercial-release readiness. A generated ZIP is never reported as a production-ready app.
