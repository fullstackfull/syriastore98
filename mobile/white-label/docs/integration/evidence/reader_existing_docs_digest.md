# Store Syria (syriastore98) — digest of the existing audits, register, CI and velocity

Domain reader: `existing_docs_digest`. Written 2026-10-20 for the app-unlock (customer app) discovery.
Purpose: so the Flutter customer-app project neither repeats nor contradicts what the backend team has
already decided, fixed, deferred or refused.

Evidence labels used throughout:
- **CONFIRMED** = I read it in the working tree at commit `1eebc721` (or ran the quoted git command there).
- **DOC** = stated by one of the digested documents; the document's own evidence label is carried when it has one.
- **INFERRED** = my deduction from CONFIRMED/DOC facts.
- **UNKNOWN** = not determinable from the repository.

No secret value was opened or copied. `.env` was never read.

---

## 0. Exactly what was audited

| Item | Value | Label |
|---|---|---|
| Repo | `/home/user/syriastore98` (GitHub `fullstackfull/syriastore98`), branch `claude/nice-babbage-5zey5s` | CONFIRMED (`git rev-parse HEAD`, `git branch --show-current`) |
| HEAD | `1eebc721463c85aaf527ff7f669371e9fa1d050f` — "Merge pull request #8 from fullstackfull/claude/lynomia-events-ingress-ceiling", **2026-10-19 01:28:30 +0300** | CONFIRMED |
| Working tree | clean (`git status --porcelain` empty) | CONFIRMED |
| Clone shape | **shallow** (`git rev-parse --is-shallow-repository` → `true`); 176 commits reachable, **8 root commits** (`3c39c160` 2026-08-27 "Initial commit 98", plus seven grafted roots dated 2026-10-12..16). Consequence: per-file history is unreliable before the graft — e.g. `git log -- routes/api.php` and `-- app/Http/Middleware/CustomAuth.php` each show only `e71da912` (2026-10-12, a 59,114-file graft root). Do not use `git log -- <file>` in this clone to date a fix. | CONFIRMED |
| Phase 0 audit baseline | `efe05d9f` (2026-10-11, "Chore: Ignore entire storage folder and temporary files") for repo A; `d745ec08` for the merchant Flutter app `StoreSyria_app98` — front-matter of every `docs/discovery/*.md` | CONFIRMED (front-matter `docs/discovery/00-EXECUTIVE-SUMMARY.md:5-6`) |
| Phase 1A plan baseline | `41fe2f68` per `docs/development/phase-1/00-PHASE-1-EXECUTIVE-PLAN.md:5,22`; **that hash is not present in this clone** (`git cat-file -t 41fe2f68` → missing). Discrepancy between the two document sets is unexplained. | CONFIRMED (absence) / UNKNOWN (why) |
| Docs commit date | All of `docs/discovery/*`, `docs/development/phase-1/*` entered this history in `e71da912` (2026-10-12). `docs/STABILIZATION-REGISTER.md` last changed `c6d67165` 2026-10-13. `PRODUCTION-READINESS-BLOCKERS.md` last changed `26b0014e` 2026-10-17. | CONFIRMED (`git log --format=... -- <path>`) |

**Critical framing fact (CONFIRMED, `CONTEXT.md` + doc front-matter):** every prior audit's "Repo B" is
**`StoreSyria_app98`, the merchant admin console** (`https://storesyria.com/api/admin`, tabs
Home/Orders/Products/Categories/More). It is **not** `app-unlock`. No document in this repository has ever
seen the app-unlock codebase. Every "Repo B" finding below is about the merchant app and is quoted only
where it establishes a contract or a pattern our customer app inherits.

---

## 1. Document inventory (what each is, and what it is for us)

| Path | Date / baseline | Scope | What matters for a customer app |
|---|---|---|---|
| `docs/discovery/00-EXECUTIVE-SUMMARY.md` (107 lines) | 2026-10-11 @ efe05d9f | Phase 0 verdicts: **CONDITIONAL GO** for development, **NO-GO** for production launch (`:72-85`) | Lists the 10 CRITICAL findings as of Phase 0 — most now closed (see §4). Owner-item table `:97-107`. |
| `02-SYSTEM-ARCHITECTURE.md` (1,911) | same | As-built architecture | §5.1 slug-path tenant resolution (`:484-556`); §7 "four API boundaries" and five auth schemes (`:900-1040`); §8 repo A↔B contract analysis (`:1039-1172`); A-1/A-8 recommendations (`:1589-1615`, `:1765-1795`). |
| `03-FEATURE-MATRIX.md` (663) | same | Feature-by-feature status | §1.6 Application & API layer rows (`:338-372`) — the row **"Storefront / customer API"** is the closest thing to a prior audit of *our* backend surface; §4 missing features incl. row 22 "A customer-facing mobile app" (`:533-600`). |
| `04-DATABASE-AND-MULTITENANCY.md` (1,093) | same | Tenancy model, missing schema | §2.2 two tenant resolvers (`:49-87`); §6 the 15 undeclared tables (`:481-562`); §13 recommendation = stay on shared DB (`:891-907`). |
| `07-SAAS-GAP-ANALYSIS.md` (892) | same | Commercial gaps | §1 17 capabilities (`:57-99`); §3.1 launch gaps L0–L12 (`:608-661`); §3.2 long-term gaps incl. **G2 "No customer-facing mobile app"** (`:661-687`); §4 WorkDo relationship and licence (`:687-836`). |
| `09-DEVELOPMENT-ROADMAP.md` (1,680) | same | 10-phase roadmap, relative points | Phase 1 (`:220-442`), Phase 7 mobile + integration contract (`:1103-1244`), Phase 9 item **9.15 shopper app** (`:1319-1391`), §15 explicit deferrals (`:1447-1478`). |
| `10-OPEN-QUESTIONS-AND-DECISIONS.md` (364) | same | 18 owner decisions D-00..D-17, 12 info gaps M-01..M-12, 15 deferred architecture decisions A-01..A-15 | **D-06** (Repo B role), **D-07 "Is a customer-facing shopping app also needed?"**, **A-06** API versioning/OpenAPI trigger, **A-07** repo layout, **A-05** storefront rewrite. |
| `docs/STABILIZATION-REGISTER.md` (712 lines, 203 KB) | P1E/P1F closeout, final section dated 2026-10-13 | The master register; top section "P1F CLOSURE — read this section first" is **the current state** and overrides the P1E body (`:3-7`, `:75-77`) | Classification vocabulary (`:8-29`), CI gate (`:52-63`), six authz items (`:64-77`), new findings (`:78-92`), GATE F (`:93-99`), owner decisions carried (`:113-122`), owner actions (`:123-132`), FINAL CLOSURE (`:661-712`). |
| `docs/development/phase-1/00-PHASE-1-EXECUTIVE-PLAN.md` (246) | 2026-10-11 @ 41fe2f68 | 20 increments, 9 gates (0, A–H), 6 work packages | §2 reclassifications of Phase 0 (`:40-62`), §3 WP table (`:104-114`), §4 increments (`:134-155`), §5 gates incl. **GATE A** = `place-order-guest` consumer (`:177-184`), §7 test-isolation canonical definition (`:197-246`). |
| `docs/development/lynomia-integration/PRODUCTION-READINESS-BLOCKERS.md` (572) | status "Phase 5 complete", updated through 2026-10-17 | Store Syria × Lynomia Chat integration blockers A (open, external), B (open, internal), C (closed), **D standing restrictions** | §A2 (secrets handling; details withheld from the public repository (D-023)), §A3 GATE F restated, §D flags default false (`:558-572`). |
| `SECURITY.md` (78) | undated | Disclosure policy + an accepted open secrets-handling risk | Owner decision on that risk; details withheld from the public repository (D-023). |
| `.github/workflows/ci.yml` (1,533) + `.github/scripts/*` + `tests/Support/ApiContract/*` | current | What CI enforces | §6 and §7 below. |
| `docs/GATE-F-SCHEMA-EXPORT.md` (172) | current | DBA read-only export procedure for the six money tables | §3 GATE F. |
| `docs/development/lynomia-integration/CI-REGRESSION-GATE.md` (142) | A2 | Merge-base regression gate rationale | §6. |

Not digested (out of the task's named list): `01`, `05`, `06`, `08`, `11`, `12` discovery docs; phase-1 docs `01`–`08`; the ~25 other Lynomia phase reports; `docs/BUILD-REPRODUCIBILITY.md`; `docs/security/*`, `docs/finance/*`, `docs/integrations/*`.

---

## 2. Stabilization velocity and branch names (git, CONFIRMED)

`git -C /home/user/syriastore98 log --since=2026-10-10 --oneline | wc -l` → **175** of 176 visible commits.

| Day | Commits | What it was |
|---|---|---|
| 2026-10-11 | 5 | The pre-audit "root" chores (`.gitignore` for storage/vendor/uploads) — authored `root`, incl. `efe05d9f` |
| 2026-10-12 | 18 | First fixes on `p1d/*` agent branches (authorization sweeps `ed0de729`, `670af812`; COD state machine OFF by default `e357b0dc`) |
| 2026-10-13 | **86** | P1E batches 1–4, P1F batches 1–4, `x/a1-pay`, `x/a2-authz`, `x/a3-payhere`, `x/a5-ci`, `z/payhere-dep`, `z/provider-surface`, `z/yookassa-off`; **PR #1 `p1b/integration` → main** (`0d2ca628`, parents `efe05d9f` + `c6d67165`) |
| 2026-10-16 | 29 | Lynomia Phases 6/7 prep (`P6A..P6F`, B3.2, B4, B5) |
| 2026-10-17 | 20 | Lynomia Phase 7 live run, L1/L2 fixes, merge `d25e40c2` "Store Syria x Lynomia Chat integration (Phases 1-6 plus hardening)", **PR #2** (`claude/gallant-rubin-gnrmhy`), PR #4 |
| 2026-10-18 | 15 | **PR #5, #6, #7** (`claude/zen-pascal-9mt448`): Lynomia commerce activation review fixes, attestation workflow, rate-limit ceilings |
| 2026-10-19 | 2 | **PR #7, #8** merges (`claude/lynomia-events-ingress-ceiling`) |

Authors: `Claude` 160, `fullstackfull` 7 (all PR merges), `root` 5, `Claude Opus 5` 2, `Agent 5 CI` 1.

Branch-name conventions seen: `p1b/integration`, `p1d/agent{1,2,3}-{tenancy,security,commerce}`,
`p1e/agent{1..5}-*`, `p1f/agent{1..5}-*`, `x/a{1,2,3,5}-*`, `z/*`, and GitHub-era `claude/<adjective>-<name>-<id>`
plus `claude/lynomia-events-ingress-ceiling`. PRs #1–#8 all merged by `fullstackfull` into `main`.

Characterisation (INFERRED): a very high-velocity, agent-driven stabilization — ~175 commits in nine days,
one squash-style landing day (10-13) for the whole Phase 1 programme, then a pivot to the Lynomia Chat
integration (10-16 onward). The register was last updated 2026-10-13; later work tracked its state in the
Lynomia phase reports and `PRODUCTION-READINESS-BLOCKERS.md` instead. **The customer `{slug}` API surface
has not been the focus of any commit subject since 10-13** (subjects since then are `lynomia`, `ci`,
`deployment`, `phase-7`); API behaviour for a shopper client should be treated as "stabilised on 10-13,
not touched since" (INFERRED from subjects; per-file history is unavailable in this shallow clone).

---

## 3. Decisions already taken that constrain us

| # | Constraint | Status / owner | Evidence | Label |
|---|---|---|---|---|
| C1 | **No edits under `packages/workdo/` in any PR** (69 vendored WorkDo modules). Fixes go in the host app (`app/`: Policy, FormRequest, Gate, scope, route middleware). Only exemption: an exact-name allowlist `FIRST_PARTY_MODULES=( LynomiaChat )`. Forking a module is an owner decision. | Enforced in CI `static` job | `.github/scripts/guard-no-workdo-changes.sh:3-29,52-54,56-60`; invoked `ci.yml:462-470`; applied in practice: LandingPage migration bug fixed in host `app/Providers/PackageServiceProvider.php` not in the module (blockers §C23; `.github/known-test-outcomes.json` README) | CONFIRMED |
| C2 | **Laravel 11 stays**: a major framework upgrade is forbidden by the preserve-the-platform restriction. `composer audit --locked` is enforced in CI as a ratchet that "must not grow" (§6). | Owner | register `NEW-AUDIT-03`; `ci.yml:143-151,323-342,384-407` | CONFIRMED (docs + CI) |
| C3 | **Reuse, do not rewrite.** No framework migration/re-platform "indefinitely — not planned"; shared-DB `store_id` tenancy model stays; storefront is Blade and improved in place. | Audit recommendation, followed since | `09-DEVELOPMENT-ROADMAP.md:1447-1478` (§15 table rows 1–2), `:55-101` adjustment 7; `04-DATABASE-AND-MULTITENANCY.md:891-907`; `10-OPEN-QUESTIONS:A-01,A-05` | DOC |
| C4 | **GATE F containment.** Six money tables (`store_wallets`, `store_wallet_transactions`, `store_withdrawals`, `store_order_financials`, `currency_rates`, `delivery_earnings`) are read/written by live code and created by **no** migration. Inventing their schema is **forbidden**; drafts parked as `database/migrations/_gate_f_pending/*.php.draft`; CI fails if any discoverable migration creates them or the drafts disappear. Opens only when the DBA runs `docs/GATE-F-SCHEMA-EXPORT.md` on production. | BLOCKED — EXTERNAL (owner/DBA) | `.github/scripts/guard-gate-f-containment.sh:13-29,36-43,78-90,113-142`; `ci.yml:434-460`; register `:93-99`, `:214-221`, `:706`; blockers §A3 (`:133-148`); the 15-table list `04-DATABASE:481-500` | CONFIRMED |
| C5 | **Secrets handling** — owner decision recorded; details withheld from the public repository (D-023). | ACCEPTED RISK — OWNER DECISION | `SECURITY.md`; `docs/STABILIZATION-REGISTER.md` (line references withheld (D-023)) | CONFIRMED |
| C6 | **Secrets handling** (consequence of C5) — details withheld from the public repository (D-023). | Standing | `SECURITY.md`; blockers §A2 (line references withheld (D-023)) | DOC |
| C7 | **Test isolation is sacred, four layers:** `tests/bootstrap.php` (primary, refuses non-SQLite), `phpunit.xml` with `force="true"` on `DB_CONNECTION=sqlite` / `DB_DATABASE=:memory:`, tracked `.env.testing` with a **fixed fake APP_KEY**, `tests/Support/TestDatabaseGuard.php`. Weakening any fails CI. | Enforced | `.github/scripts/guard-test-isolation.sh:12-21,47-79`; `ci.yml:422-429,655-691`; plan `00-PHASE-1-EXECUTIVE-PLAN.md:205-237` | CONFIRMED |
| C8 | **403-never-401 for authorization denials on `/api`.** 401 = no/invalid credential only (forces logout in the merchant app); valid credential + insufficient authorization = 403; 429 honours `Retry-After`. Any new client must preserve this mapping. | Cross-repo contract | register `:110` (agent4), `REV-A2-01` (`:283`), agent-4 row `NEW-403-NEVER-401-clientside` (`:500`); `app/Http/Middleware/CustomAuth.php:93-105` returns 401 only for missing/invalid token | CONFIRMED (server side) / DOC (client side) |
| C9 | **Tenancy enforcement is a reviewed per-model allowlist, not a global flip.** The all-models flip (`StoreScope::$enabled`) is off; `config/tenancy.php` has `enforcement_enabled` (kill switch, default true) and `scoped_models` (10 classes: Menu, SupportTicket, SupportConversion, FlashSaleCondition, ThemeCustomizeOrder, NotifyUser, OrderRefund, OrderNote, `Customer`, `Cart`). Scope coverage and edge-case behaviour (authorization): details withheld from the public repository (D-023). | Standing constraint (plan WP 1D) | `config/tenancy.php`, `app/Scopes/StoreScope.php` (line references withheld (D-023)); `04-DATABASE-AND-MULTITENANCY.md` §2; register `REV-A1-04` | CONFIRMED |
| C10 | **Global scopes**: details withheld from the public repository (D-023). | Owner | `docs/STABILIZATION-REGISTER.md` (line reference withheld (D-023)) | DOC |
| C11 | **PayHere removed; YooKassa retired (gated, SDK kept).** One authoritative list `app/Payments/RetiredGateways.php` behind seven read sites, incl. the Flutter payment-list API whose response **shape** is unchanged. | Owner decision 2026-10-13 | register `:661-681` | DOC |
| C12 | **Lynomia integration is dark by default:** `LYNOMIA_INTEGRATION_ENABLED=false`, `LYNOMIA_COMMERCE_EVENTS_ENABLED=false` (nothing recorded while off); no provider account connected. | Standing restrictions "not to be resolved" | blockers §D (`:558-572`) | DOC |
| C13 | **A human security-diff checklist is mandatory** for any PR touching `config/`, `routes/`, `Middleware/`, `Policies/`, `Providers/`, `database/migrations/`, `.github/`, anything matching `Permission|Role|Billing|Entitlement|Seat|Plan|Signature|Secret|Credential|Token|RateLimiter|Throttle`, or `packages/workdo/LynomiaChat/src/app/`. The PR body must contain the literal `SECURITY-DIFF-REVIEW: completed`. Runs on `edited` too. | Enforced | `.github/scripts/flag-sensitive-diff.sh:35,55-61`; `.github/workflows/security-attestation.yml:28-30,62-73`; `.github/SECURITY-DIFF-REVIEW.md` | CONFIRMED |
| C14 | **Known-test-outcome SET is asserted in both directions**: an unlisted failure fails CI, and a listed failure that starts passing also fails CI until deleted. Adding to it "to get green" is forbidden. Currently **2 expected failures** and **17 expected skips** (all GATE F / undeclared-table blockers). | Enforced | `.github/known-test-outcomes.json` (README block; parsed counts); `.github/scripts/assert-known-test-outcomes.php`; `ci.yml:804-907`; register `:106-107` | CONFIRMED |
| C15 | **Merchant-app endpoint contract is a blocking CI gate** (paths only — see §7). Renaming a server route the merchant app calls fails the build; the prescribed remedy is "keep the old path as an alias to the new handler", never "update base_api.dart". | Enforced | `tests/Support/ApiContract/bin/check-contract.php:150-164`; `ci.yml:497-504` | CONFIRMED |
| C16 | **Phase 0's recommendation on a customer app was "(a) No customer app for 12 months; fix the storefront, then revisit"** (D-07). It was a *recommendation* awaiting an owner answer; no document records the owner's answer. The roadmap files the shopper app as **Phase 9.15, post-launch, "a new product, not a feature… should be scoped by the owner"**. **Our project contradicts that recommendation by existing**; see §5 for what that triggers. | Recommendation, owner answer UNKNOWN | `10-OPEN-QUESTIONS:77` (D-07), `:252` (A-06), `:273-274`; `09-ROADMAP:1335` (9.15), `:1361-1364`, `:1466` | DOC / UNKNOWN |
| C17 | **Dart package rename is "not planned"** for repo B ("touches the import line of all 198 files for zero user-visible benefit"); the same reasoning is already in our brief for `syriapharmacy`. | Recommendation | `09-ROADMAP:1472` | DOC |
| C18 | **No row data from the money tables ever leaves production**; only `SHOW CREATE TABLE`/`information_schema` reads. | Procedure | `docs/GATE-F-SCHEMA-EXPORT.md:115-136` | DOC |
| C19 | **Register row `GATE-F` (P1E era): "No deployment, no commercial launch, never merge to `main`" — binding owner instruction at the time.** Superseded in practice: PRs #1–#8 have since merged to `main` (git). Deployment/launch halves still stand per blockers §D ("Nothing is merged or deployed" — also stale on the merge half). | Partly superseded | register `:246`; blockers `:570`; `git log --merges` | CONFIRMED (contradiction) |

---

## 4. VERIFIED-fixed vs OPEN, per the register (and what I re-checked in code)

Vocabulary is the register's five-value set (`docs/STABILIZATION-REGISTER.md:8-29`):
`CLOSED -- VERIFIED` · `OPEN -- ACTIONABLE DEFECT` · `BLOCKED -- EXTERNAL EVIDENCE REQUIRED` ·
`ACCEPTED RISK -- OWNER DECISION` · `FAIL-CLOSED -- DISABLED PENDING VERIFICATION`. The P1E body's older
`FIXED BUT NOT FULLY VERIFIED` is "not a closure value" and such rows were re-judged in the top section.

### 4.1 Phase 0's ten CRITICAL findings — where each stands now

| # (00-EXEC-SUMMARY `:33-42`) | Phase 0 finding | Now | Evidence |
|---|---|---|---|
| 1 | `CustomAuth` — authentication on API routes (old behaviour withheld (D-023)) | **FIXED.** Middleware now uses `$request->bearerToken()`, returns 401 when absent, `PersonalAccessToken::findToken()` (timing-safe hash compare), checks `expires_at`, writes `last_used_at`, preserves the `Customer`/`User`/`DeliveryBoy` guard branches. Register: `FIXED BUT NOT FULLY VERIFIED` ("regression test green… not independently re-derived from the middleware source"). | **CONFIRMED in code** `app/Http/Middleware/CustomAuth.php:47-105`; register `:252` |
| 2 | Admin API authentication coverage (old state withheld (D-023)) | **CLOSED — VERIFIED.** Baseline manifest now lists only 3 legitimately-public `/api/admin/*` routes (`adminlogin`, `delivery-login`, `base_url`); `must_be_protected: []`. Pinned by `AdminApiSurfaceTest`. | `tests/Support/ApiContract/manifests/admin-auth-coverage-baseline.json:6-17,18-46`; `tests/Feature/Security/AdminApiSurfaceTest.php:34-53` |
| 3 | authorization — details withheld from the public repository (D-023) | Addressed inside P1E Agent 2 (authorization/routes) — register body; not individually re-verified here. | register `:405-445` (Agent 2 section) — DOC |
| 4 | payment verification — details withheld from the public repository (D-023) | **Partly.** Plan-purchase side: 15 providers fail closed, server-owned price on 8 verified providers (`x/a1-pay`); COD state machine implemented **OFF by default** (`e357b0dc`). Remaining scope: details withheld from the public repository (D-023) (`NEW-PAID-LITERAL-CENSUS`). | register `:156`, `:457`, `:702-705`; git subjects 10-13 — DOC |
| 5 | Route authentication grouping (web; old state withheld (D-023)) | Fixed by Agent 2's `routes/web.php` rewrite (+371/−180); `RouteRegistrationIntegrityTest` green. | register `REV-A2-02/-03` (`:285-287`) — DOC |
| 6 | Repo cannot rebuild its schema (15 tables) | **BLOCKED — GATE F.** Six money tables still undeclared; nine non-money tables of the fifteen: status not individually stated in the top section (two, `newsletters.user_id` and `zid_orders`, appear among the 17 skips as "SCHEMA-01 undeclared tables outside the six"). LandingPage's six stranded migrations fixed in host (C23). | register `:93-99,:147`; blockers §A3; `guard-gate-f-containment.sh` — CONFIRMED (containment) |
| 7 | Phase 0 finding — details withheld from the public repository (D-023) | `ModuleController::enable()` is gated, `CLOSED -- VERIFIED` (permission check + allowlist) — DOC. | register `:122` |
| 8 | authorization (tenant isolation) — details withheld from the public repository (D-023) | a tenant-switch ownership control is covered by a regression test (`TenantSwitchTest`), register status `FIXED BUT NOT FULLY VERIFIED`; `R4-04` (authorization) remains OPEN; `R4-05` (input validation) OPEN; further coverage detail withheld from the public repository (D-023). | register `:253-258` — CONFIRMED/DOC |
| 9 | configuration — details withheld from the public repository (D-023) | Not in the register's top section; the Zid webhook secret check is enforced (`2b0a9fb0`). Remaining configuration status **UNKNOWN** (not re-read; outside this task). | git subject; UNKNOWN |
| 10 | Merchant app release hardening (signing, logging; old state withheld (D-023)) | Repo B: release signing from untracked `key.properties` with Gradle abort guard (`FIXED BUT NOT FULLY VERIFIED`); `AppLog` seam off in release; single Authorization-header site; 401/403/429 mapping. Device-level verification **BLOCKED** (no Android SDK/macOS in that environment). | register `:474-505` — DOC |

### 4.2 Register top-section rows (P1F closure) — verbatim classification

**CLOSED -- VERIFIED:** `NEW-CI-GATE-01/02/03/06` (PHPUnit suites are a required, unconditional gate; set-based
known-outcomes; TeamCity log for skip reasons; "one dead package not three"), `order_approve`,
`plan.order.refund` (`PlatformOperatorOnly` middleware, `routes/web.php:523,643,647`), `ModuleController::enable()`,
`EditProfile` (`resolveManageableUser()`), Chatwoot abandoned-cart routes (inside auth group), `NEW-OWNERSHIP-03`, `NEW-CONTRACT-STALE-01`
(manifests regenerated: **92 app endpoints, 84 resolved, 0 unresolved**), `NEW-ADDON-SCHEMA-03`, GATE F skip
coverage (17/17 named), `p1f/agent1-payments`, `p1f/agent2-tenancy`, `p1f/agent4-flutter`, cross-agent interaction.

**OPEN -- ACTIONABLE DEFECT (as of 2026-10-13; not re-verified by me):**
- `NEW-OWNERSHIP-STAFF-LOCKOUT-01` — details withheld from the public repository (D-023).
- `NEW-OWNERSHIP-SUPERADMIN-500-01` — details withheld from the public repository (D-023).
- `NEW-NULLGUARD-05` — details withheld from the public repository (D-023).
- `NEW-NULLGUARD-03` — details withheld from the public repository (D-023).
- Further open rows, ids only (details withheld from the public repository (D-023)): one row without an id (authorization), `NEW-AUDIT-05` (supply chain), `SEC-CFG-02` (secrets handling), `R4-04` (authorization), `R4-05` (input validation), `REV-COUPLING-01`, `REV-A1-04`, `REV-A2-03`, `REV-A3-01` (P1E body), `NEW-NOTIFYUSER-ONBEHALF-01`, `NEW-LANDINGPAGE-AUTH-API-GUARD-01`, `NEW-LOCK-RESOLUTION-01` (supply chain), `R7-N2` (authorization).
- FINAL CLOSURE "still open, not blocking": payment verification (details withheld from the public repository (D-023)); `owner_menu_settings` (since fixed in host, C23); GATE F.

**BLOCKED -- EXTERNAL EVIDENCE REQUIRED:** `NEW-CI-GATE-04/05` (PayHere — **since resolved**: dependency removed 10-13; `known-test-outcomes.json` README says strict install from lock now succeeds and `tests-degraded`/`lockfile-reproducibility` are "dead weight"), `NEW-OWNERSHIP-04` (availability; details withheld from the public repository (D-023)), `NEW-CONTRACT-STALE-02` (**manifest currency with repo B is undetectable from repo A** — owner action #4: a cross-repo CI job), `NEW-ADDON-SCHEMA-02` (since fixed, C23), `SCHEMA-01`/GATE F, `NEW-VENDOR-DRIFT-01` (supply chain; details withheld from the public repository (D-023)), `p1f/agent3-composer`.

**ACCEPTED RISK -- OWNER DECISION:** secrets handling (`NEW-CI-GATE-07`/`NEW-CI-01`), supply chain, authorization (`R4-02`), transport (repo B `R7-09`) — details withheld from the public repository (D-023); `GATE-F` register row ("no deployment, no launch, never merge to main"); `R7-13` 47 missing `.tr` keys.

**Owner actions still required (register `:123-132`, 2026-10-13):** (1) decide PayHere — **done** (removed); (2) decide `LandingPageServiceProvider.php:28` — **done differently** (host-side loader fix, C23); (3) run `GATE-F-SCHEMA-EXPORT.md` — **not done** ("intact at 8240 bytes and has not been run"); (4) **add a cross-repo CI job regenerating the API-contract manifests with both repos checked out** — not done (no such job in `ci.yml`); (5) fix the open rows (`NEW-OWNERSHIP-STAFF-LOCKOUT-01`, `NEW-NULLGUARD-*`) — **UNKNOWN** (details withheld from the public repository (D-023)).

### 4.3 Lynomia blockers (A–C digest, `PRODUCTION-READINESS-BLOCKERS.md`)

| ID | State | One line |
|---|---|---|
| A1 | OPEN (external) | No run against a live Lynomia deployment by the owner; Phase 7 ran both real apps in one container (found L1, L2) so the *contract* half is retired; DNS for `storesyria.com` etc. **has no record** as of 2026-10-17 (`:62-63`). |
| A2 | OPEN (external) | secrets handling — details withheld from the public repository (D-023). |
| A3 | OPEN (external) | GATE F restated; "not on the Lynomia critical path". |
| A4 | by design | Store Syria is `PRE_UAT` for cart recovery; reported as `recovery_unavailable`. |
| B1 | OPEN low | availability — details withheld from the public repository (D-023). |
| B2, B3 | CLOSED → §C6–C16 | Phase 5 holes; composer consent gate; consent retry ceiling. |
| B4 | mechanism built, population unverified | Merchant phone verification (`users.mobile_verified_at`, OTP via platform workspace); every existing merchant is unverified. |
| B5 | programmatic half closed | `platform_owned` read-back before sending; operator still picks the workspace. |
| B6 | OPEN | logging/privacy — details withheld from the public repository (D-023). |
| B7–B9 | OPEN (owner decision) | authorization / availability — details withheld from the public repository (D-023). |
| B10 | CLOSED in Lynomia repo | Seeding guard corrected. |
| B11 | OPEN low | logging/privacy — details withheld from the public repository (D-023). |
| C1–C23 | CLOSED | incl. C1 (Feature suite silently not running — `storage/installed` sentinel), C22 (L1 suspension deadlock → recovery window), C23 (L2 LandingPage migrations stranded → host loader fix). |
| D | standing | Flags default false; no provider connected; nothing deployed. |

---

## 5. What the audits and roadmap say about the customer-facing API and a customer app

### 5.1 The surface, as the audits described it (pre-fix, Phase 0)

- Four API boundaries (`02-SYSTEM-ARCHITECTURE.md:917-924`): merchant admin `/api/admin/*` (126 routes, client = repo B); **storefront/customer `/api/{slug}/*` (81 routes, client = "none in either repo")**; delivery-rider subset (14); third-party inbound `/api/delivery-syria/*` (3).
- The storefront API is **shaped for exactly a shopper client**: `D-07` — "Repo A's API carries 81 `{slug}/…` routes shaped for exactly such a client, implying either a planned or an already-built third client the audit never saw… **Tell us immediately if (c) is true — it changes the API lock-down plan […]**" (`10-OPEN-QUESTIONS:77`; quote shortened). Dossier 15 UNKNOWN #5 and `:237` likewise name "the identity of the two other API clients the route surface implies… neither of which is in either repo".
- Feature-matrix row **"Storefront / customer API"** (`03-FEATURE-MATRIX.md`): 78 registrations at `routes/api.php:54-131,394`, handled by `app/Http/Controllers/Api/ApiController.php`; `PARTIALLY IMPLEMENTED`, CRITICAL/P0: "Functionally broad (catalogue, cart, wishlist, address, order, coupon, loyalty, payment sheet, reviews, currency)"; remainder of the assessment (authentication and identity): details withheld from the public repository (D-023).
- Row "API authorization and tenancy": details withheld from the public repository (D-023). Whether every item was closed on 10-12/13 is **not** itemised in the register top section; the sweep commits `ed0de729` and `670af812` indicate one — DOC/INFERRED. Route-by-route current state belongs to the `api_surface_auth.md` reader.
- Other customer-API rows of the prior audit: security-relevant rows (authentication, input validation, identity, configuration, availability): details withheld from the public repository (D-023). Non-security rows: the **error envelope returns HTTP 200 with `{"status":0,...}`** (`app/Traits/ApiResponser.php:54`); there is **no versioning**; API docs = stock WorkDo JSON.
- `02-SYSTEM-ARCHITECTURE.md:1014-1037` §7.5: "No versioning, four response envelopes"; A-1: assessment withheld from the public repository (D-023).

### 5.2 The surface at `1eebc721` (CONFIRMED by my reads)

```text
routes/api.php: 210 Route:: registrations (grep -cE); 81 contain '{slug}'
Pre-login surface of the customer API (no bearer token required): POST {slug}/register, the password-reset OTP flow (POST {slug}/forgot-password-send-otp, {slug}/forgot-password-verify-otp, {slug}/forgot-password-save) and POST {slug}/ (ApiController@base_url); every other {slug} route carries 'custom.auth'
ALL 12 '*-guest' routes now carry 'custom.auth'  (:61,:64,:66,:73,:77,:80,:83,:85,:105 place-order-guest,:112,:118,:120)
bootstrap/app.php:23  alias 'custom.auth' => App\Http\Middleware\CustomAuth
bootstrap/app.php:54  $middleware->throttleApi('120,1')      (global API limiter, 120/min)
bootstrap/app.php:47  appendToGroup('web', BulkDeleteTenantGuard)
routes/api.php:394-397  POST /delivery-syria/status  ->middleware(['throttle:60,1'])
app/Traits/ApiResponser.php:54  error($data=[], $message='fail', int $code = 200, $status = 0, ...)   <- default STILL 200
app/Traits/ApiResponser.php:26  success($data=[], $message="successfull", int $code = 200, ...)
```

Consequences for a customer app (INFERRED unless marked):
1. **Every `*-guest` catalogue endpoint now requires a valid Sanctum bearer token** (CONFIRMED: `custom.auth` returns 401 when `bearerToken()` is empty, `CustomAuth.php:56-58`). The Phase 1 plan anticipated exactly this — **GATE A**: "who consumes `place-order-guest`, and reject-mode vs one canary release…" (`00-PHASE-1-EXECUTIVE-PLAN.md:98,179`). The plan's premise was that "the vendor's own API documentation already requires that token on 77 of 79 endpoints, **including all 11 `*-guest` endpoints**" (`:96-98`). **How an anonymous shopper obtains a token for guest browsing is UNKNOWN from these documents** (a guest-token issuing endpoint, if any, is for the `customers_auth.md` reader to establish).
2. The HTTP-200-on-failure envelope is unchanged at the trait level (CONFIRMED signature); a client **must branch on `status` in the body, not only on the HTTP code** (the merchant app's two "reports success on failure" flows were caused by ignoring this — `02:1129-1131`). The 401 from `CustomAuth` is a true 401 (`CustomAuth.php:98-105`).
3. No `/v1` segment exists on the live surface (`02:1014-1018`; CONFIRMED the manifest shows unversioned `/api/{slug}/...`). Our app's 6Valley-style `/api/v1/...` constants (`CONTEXT.md`) do not map to any Store Syria path.
4. Tenancy: every customer call is **slug-addressed** (`/api/{slug}/...`); the server resolves the store from the slug with `getStore()` (`helper.php:2301-2305`; slug-resolution caveats: details withheld from the public repository (D-023)). Customer and Cart are now **scope-allowlisted** models whose predicate "resolves per context" so a slug-resolved storefront store is admissible (register `REV-A1-04`, `:282`).

### 5.3 What the roadmap plans

| Plan item | Says | Cite |
|---|---|---|
| Roadmap Phase 7.7 | Generate OpenAPI from routes, introduce **`/api/v1/admin/...` as an alias and freeze the unversioned paths**; `base_api.dart` is the first thing to document. | `09:1140-1147` |
| Phase 7.8 | **One response envelope, correct HTTP status codes, contract tests in CI on both sides.** | `09:1149-1155` |
| Phase 7.9 | Base URL build-time configurable; minimum-version kill switch via Remote Config. | `09:1157-1161` |
| Phase 7 acceptance 7–9 | OpenAPI covering all app-called endpoints, generated not hand-maintained; contract tests in both pipelines; non-2xx on server failure. | `09:1216-1222` |
| Phase 9.15 | **"A customer-facing shopper app — MISSING — P1 — … This is a product decision, not a defect."** Post-launch; "9.15 is a new product, not a feature, and should be decided as such." | `09:1335`, `:1361-1364`, `:1375-1379` |
| §15 deferral | "A customer-facing shopper app — Phase 9.15, as a product decision — This is a new product, not a feature. The storefront API exists; nothing else does." | `09:1466` |
| A-06 (deferred) | API versioning/OpenAPI/contract tests deferred **until** "(a) the first breaking change to any endpoint Repo B calls, or **(b) a second client appears (customer app per D-07…)**". Default: "a frozen, reviewed endpoint list committed to Repo A plus a smoke test per endpoint". | `10:252` |
| A-07 (deferred) | Two repos + a release contract; "the endpoint list from A-06 as the shared artefact". | `10:253` |
| A-05 (deferred) | Storefront rewrite only after D-07 answers "no separate customer app" among other conditions. | `10:251` |
| D-06 | Repo B stays a merchant console; add `--dart-define` base URL. | `10:76` |
| A-1 rec. | "Check which Repo B screens call `base_url` before login; if any do, leave that one endpoint public" — the same question applies to our app's pre-login calls. | `02:1604-1608` |

**Net:** by the audits' own logic, our app's existence **fires trigger (b) of A-06** — the backend is then
expected to produce a frozen endpoint list/OpenAPI and contract tests for the customer surface, and A-07's
"release contract" between repos applies to us too. Nothing in the repository yet does this for the `{slug}`
surface; the only contract tooling pins the **merchant** app (§7).

---

## 6. What CI enforces (`.github/workflows/ci.yml`, 1,533 lines; CONFIRMED)

Triggers: `pull_request`, `push` to `main`/`master` (`:25-28`); `permissions: contents: read`; concurrency per ref. The header states the pipeline is given **no credentials** (`:19-23`).

| Job (`name`) | Lines | Blocking steps (in order) |
|---|---|---|
| `static` — "Static checks (no vendor needed)" | `:44-523` | refuse root (`:53`); PHP 8.3 (`:65`); `composer validate --strict --no-check-publish` accepting a fixed exception list (`:74-141`); `composer audit --locked` **reported** (`continue-on-error`, `:381-382`) then **"composer audit must not grow"** ratchet (`:384-407`); `guard-test-isolation.sh` (`:422-429`); `guard-no-env-files.sh` (`:431-432`); `guard-gate-f-containment.sh` (`:434-460`); `guard-no-workdo-changes.sh "$base"` (`:462-470`); `php -l` on changed PHP files (`:472-493`); **"Cross-repo API contract - the shipped Flutter app must not be broken"** → `php tests/Support/ApiContract/bin/check-contract.php` (`:497-502`); **"Admin API auth coverage must not regress"** → `check-auth-coverage.php` (`:504-521`). |
| `secrets` — "Secret scan" | `:527-573` | `scan-secrets.sh "$base"` diff screen **blocking** (`:536-545`); gitleaks full history **reported** (`:547-573`, config `.github/gitleaks.toml`). |
| `tests` — "Tests (REQUIRED -- real suites, clean install from composer.lock)" | `:625-910` | refuse root; **hard guard sqlite-only** (`:655`); isolation guard; create `storage/` skeleton (`:693`); clear committed bootstrap cache (`:698`); satisfy installer sentinel `storage/installed` (`:716`, cf. blockers C1); `composer install` from lock (`:728`); **vendor must match composer.lock — BLOCKING** via `guard-composer-lock-integrity.sh` (`:734-754`); assert fake test key present (`:756`); **Unit suite BLOCKING** (`:765`); **Contract suite BLOCKING** (`:783`); **Feature suite BLOCKING on the known-outcome SET** (`:804-907`) using `--log-junit` + `--log-teamcity` and `assert-known-test-outcomes.php`. The former `if: vars.ALLOW_COMPOSER_INSTALL == 'true'` is removed (`:576-579`). |
| `tests-degraded` | `:993-1261` | Same suites with PayHere excluded via `screen-install-failure.php` / `make-degraded-manifest.php`; **declared dead weight** since PayHere was removed from the lock (`known-test-outcomes.json` README). |
| `lockfile-reproducibility` — "Is the PayHere blocker still there? (report)" | `:1308-1414` | report only (`continue-on-error`). |
| `regression-gate` — "Merge-base regression gate (new failures only)" | `:1416-1533`, PR only | Runs Feature suite at HEAD and at merge base from one install; `regression-gate.php` compares failing **identities** (buckets `new_failures` fails; `inherited_unaccepted_drift` warned, never accepted). Documented as temporary in `CI-REGRESSION-GATE.md:35-62,134-142`. |
| `security-attestation.yml` — "Security-sensitive diff: human checklist" | separate workflow | `flag-sensitive-diff.sh <merge-base> /tmp/pr-body.txt`; requires `SECURITY-DIFF-REVIEW: completed` in the PR body when sensitive paths change; triggers on `edited` so a body edit re-evaluates (`:28-30,62-73`). |

Guard scripts not detailed above: `guard-composer-lock-integrity.sh` (exact version-string match vendor↔lock; `--allow-missing=<pkg>` only for the "locked, not installed" category; `:1-70`); `scan-secrets.sh` (regex rules over changed lines only, prints no values; rule detail withheld from the public repository (D-023)); `assert-known-test-outcomes.php`, `regression-gate.php`, `screen-install-failure.php`, `make-degraded-manifest.php` (PHP, not read in full).

Known gaps the CI authors state themselves: manifest freshness with the Flutter repo is unverifiable in a server-only job (`FlutterEndpointManifestTest.php:47-60`; register `NEW-CONTRACT-STALE-02`); the official known-outcome gate was **RED/stale on `main`** as of the A2 write-up (`CI-REGRESSION-GATE.md:5-19`) — the manifest has since been reduced to 2 failures (10-17), current green/red status of `main` on GitHub is **UNKNOWN** from the clone.

---

## 7. How the backend pins the merchant app's endpoints — the pattern our customer app should copy

Location: `tests/Support/ApiContract/` (CONFIRMED, all files read): `FlutterEndpointExtractor.php` (138 lines),
`RouteFileParser.php` (212), `ContractChecker.php` (203), `bin/check-contract.php` (169), `bin/check-auth-coverage.php`
(172), `bin/generate-manifests.php` (93), `manifests/flutter-endpoints.json` (485), `manifests/server-api-routes.json`
(216), `manifests/admin-auth-coverage-baseline.json` (48). Design constraint stated in every header: **runs with
nothing but `php`** — no vendor/, DB or network — because `composer install` could not complete on the runner when
it was written.

**7.1 Extraction (app side).** Source of truth is one Dart file, `StoreSyria_app98/lib/utils/base_api.dart`; every
endpoint is a `static String`/`static const String` on class `API`, requests are `API.baseUrl + API.<x>`. Regex
(`FlutterEndpointExtractor.php:52-54`):
```php
'/^(?<comment>\s*\/\/\s*)?\s*static\s+(?:const\s+)?String\s+(?<field>[A-Za-z_][A-Za-z0-9_]*)\s*=\s*(?<quote>[\'"])(?<value>.*?)\k<quote>\s*;/m'
```
Rules: first **uncommented** `baseUrl` wins (`:65-73`); values starting `?`/`&`, or exactly `/`, are *fragments*
(`:75-92`); values not starting with `/` are ignored; commented-out constants are **captured as `commented: true`**
and reported as "skipped", never silently dropped (`:48-51`). Only the **path** of the base URL is kept —
"the host is deliberately dropped so the manifest carries no environment detail" (`generate-manifests.php:43-44`).

**7.2 Manifest shape** (`manifests/flutter-endpoints.json`, trimmed):
```json
{ "_comment": "GENERATED by tests/Support/ApiContract/bin/generate-manifests.php. ... Do not hand-edit; regenerate.",
  "_source": "StoreSyria_app98/lib/utils/base_api.dart",
  "base_path": "/api/admin",
  "endpoints": [ { "field": "loginUrl", "path": "/adminlogin", "commented": false },
                 { "field": "dashboardUrl", "path": "/dashboard", "commented": false }, ... 92 entries, 8 commented ],
  "fragments": [ "storeIdUrl", "andStoreIdUrl", "andStatusUrl", "andFromDateUrl", "andToDateUrl", "productIdUrl",
                 "orderIdUrl", "mainCategoryUrl", "categoryIdUrl", "couponIdUrl", "shippingIdUrl", "taxIdUrl",
                 "pageUrl", "andPageUrl", "customerIdUrl", "deliveryBoyIdUrl" ] }
```
Server snapshot (`server-api-routes.json`): `{"_comment": "GENERATED. API route paths parsed from routes/api.php. Module route files are resolved at check time, not snapshotted here.", "_source": "routes/api.php", "count": 208, "unsupported": [], "routes": ["/api/admin/AddCustomer", ..., "/api/{slug}/wishlist-list"]}` — it includes all 81 `{slug}` customer routes (lines `:139-215`).

**7.3 Server side.** `RouteFileParser` statically parses `routes/api.php` (top-level `Route::<verb>` and one-level
`Route::prefix(...)->group`), reports constructs it cannot model under `unsupported` rather than under-counting
(`RouteFileParser.php:15-21`). `check-contract.php` additionally globs `packages/workdo/*/src/Routes/api.php`
(`:103-109`).

**7.4 Resolution** (`ContractChecker.php:109-174`): one-way assertion — *every app endpoint must exist on the server*;
server-only routes are informational (`:17-21`). Two match kinds: `exact` (segment-wise, `{param}` matches any one
segment) and `path-id` (server route is exactly one segment longer and the extra segment is a `{param}`; accepted
only because verified call sites append an id — `:115-134`). **Paths only: methods, request bodies and response
shapes are not compared** (CONFIRMED by code; the register's remark that the payment-list "response shape… is
guarded by a blocking cross-repo contract check" (`:676-678`) overstates it — only the path is guarded).

**7.5 Exit codes and message.** 0 all resolve; 1 "CONTRACT BROKEN… Every installed copy of the app gets a 404 on
these… If an endpoint was renamed, keep the old path as an alias to the new handler. Do NOT just update
base_api.dart: phones already have the old binary" (`check-contract.php:150-164`); 2 cannot run.

**7.6 Pinning the manifest itself.** `tests/Unit/ApiContract/FlutterEndpointManifestTest.php` asserts the three
once-lost endpoints by name (`:86-106`), the count **92** (`:108-118`), and a **sha256 of the whole field→path map**
`433efc06fd20dcfba8b98e39261b8a5d2f6c63cde5a88b5792d50a45bb413aa5` (`:124-146`) so a hand-edit reddens and a
regeneration must update the hash "in the SAME commit… with the endpoint delta in the message".

**7.7 Auth-coverage companion.** `check-auth-coverage.php` treats only `custom.auth`, `auth`, `auth:*`, `auth.basic`,
`CustomAuth` as authentication; `AdminApiLog`/`APILog` are logging, "a route that only logs is not a route that
authenticates" (`:48-54`). It fails on any `/api/admin/*` route lacking auth that is not in the shrinking baseline;
`_how_to_shrink_this_file` forbids `--update-baseline` because it would erase the empirical probe evidence
(`admin-auth-coverage-baseline.json:47`). Scope is **`/api/admin/*` only** (`:80`); the `{slug}` customer surface is outside this baseline (see open question 3) (CONFIRMED by code).

**7.8 Known limitation (owner action #4).** "The new guard cannot tell whether the manifest is current with repo B…
Closing it needs a step with both repositories present: `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>` then `git diff --exit-code tests/Support/ApiContract/manifests/`" (register `:136`).

**Applicability to app-unlock (INFERRED):** our constants live in `lib/utill/app_constants.dart` as
`static const String <name> = '/api/v1/...'` plus `baseUrl` (`CONTEXT.md`) — the same lexical shape the extractor
regex matches, so the extractor could be pointed at our file with a different `_source`/`base_path` and a second
manifest (e.g. `customer-endpoints.json`) checked against the `{slug}` routes. Today **none** of our ~150 `/api/v1`
paths would resolve, which is expected; the value is in pinning whatever mapping we adopt. A `{slug}` auth-coverage baseline analogous to §7.7 would be a natural backend ask (open question 3).

---

## 8. Owner decisions from Phase 0 (D-00..D-17) — answered or not, per the repository

| D | Topic | State visible in repo |
|---|---|---|
| D-00/D-14 | Live exposure / containment posture | UNKNOWN. Blockers §A1 (2026-10-17): `storesyria.com`, `store-syria.com`, `syriastore98.com` have **no DNS record**. |
| D-01 | WorkDo/Envato licence & SaaS resale | UNKNOWN; no licence artefact added since (none found under docs/ listing). |
| D-02 | Addon architecture | De facto (c) hybrid: addons pristine by guard; one first-party module `LynomiaChat` added under `packages/workdo/` (allowlisted). |
| D-03 | Tenancy hardening | (a) harden model A — executed as per-model allowlist (C9). |
| D-04/D-05 | Payment rails / subscription billing | Plan activation fail-closed for 15 providers; PayHere/YooKassa retired; `order_approve`/`plan.order.refund` gated; COD state machine built but OFF. |
| D-06 | Repo B role | Merchant console confirmed; hardened in P1E agent 4. |
| **D-07** | **Customer app?** | **Recommendation (a) "no customer app for 12 months"; owner answer not recorded.** |
| D-08 | Custom domains | UNKNOWN. |
| D-09 | Year-1 scale | UNKNOWN. |
| D-10 | Hosting / docroot | UNKNOWN (deployment runbooks exist: `66a66b8d` "a safe update path and a rollback procedure"). |
| D-11 | Secrets handling (rotation authority) | Answered; details withheld from the public repository (D-023) (C5). |
| D-12 | Arabic-first vs bilingual | UNKNOWN from these docs. |
| D-13 | Write access + git workflow | Answered yes: branch/PR workflow in use, CI exists, PRs #1–#8. |
| D-15/D-16/D-17 | Accounts/IP; fulfilment contracts; data-protection | UNKNOWN. |

Phase 1 gates: GATE 1/2 (modify, commit/push) evidently granted; **GATE A** must have been decided since `CustomAuth`
and all `*-guest` routes now reject anonymous calls (INFERRED — the decision record itself was not found in the
digested docs); **GATE F** not opened; GATE E (secrets handling) decided, details withheld (D-023); GATE G (payment provider verification) UNKNOWN.

---

## 9. Cautions and contradictions for our project

1. **Phase 0 docs describe the pre-fix state.** Quoting their security findings as current would be wrong: several are fixed or added since (§4.1, §6; CONFIRMED). Always pair a Phase 0 citation with the register row.
2. **"Repo B" ≠ app-unlock.** Nothing here analysed our app; all Flutter-side fixes (signing, logging seam, 401/403/429, response-shape resilience) are in `StoreSyria_app98` and are *patterns*, not facts about our code.
3. **The customer API's guest endpoints need a bearer token now.** A shopper app that browses before login must have a token-issuance story; the docs do not provide one (open question 1).
4. **Error envelope is still HTTP 200 by default** (`ApiResponser.php:54`); Phase 7.8's "one envelope, real status codes" is unimplemented on the customer surface as far as these documents show.
5. **No versioning** on the live surface; the roadmap's `/api/v1` alias is only proposed for `/admin`. Introducing a versioned customer surface is a backend decision not yet taken.
6. **Contract gate guards paths only.** Do not rely on the register's wording that response shapes are protected.
7. **The register is dated 2026-10-13 and is partially stale**: PayHere resolved, LandingPage fixed, `known-test-outcomes.json` reduced to 2 failures on 10-17; later state lives in Lynomia phase reports. Treat register classifications as "as of 10-13" unless re-measured.
8. **Shallow clone**: per-file `git log` is not evidence of when something changed.
9. **Security-sensitive-diff checklist** applies to any backend PR we might request (routes/, Middleware/, config/, Policies/, Throttle…).
10. **Slug addressing**: a customer app must treat the slug as the tenant key (further caveats: details withheld from the public repository (D-023)).
11. **Store contact data**: the `stores` table has no phone/contact column (DOC), so a store-contact screen needs a backend source; `GAP-123` in `docs/integration/BACKEND-GAP-REGISTER.md` covers the contact form only.

---

## 10. Open questions (for the lead / other readers / the backend owner)

1. How does an **anonymous shopper obtain a Sanctum token** to call the `*-guest` and catalogue endpoints now that `custom.auth` rejects missing bearers? Is there a guest-token or app-token issuance path, or is the intended client flow "register/login first"? (GATE A record not found.)
2. Was Phase 0's **D-07 ever answered** by the owner, and does the backend team know a customer app is being built (A-06 trigger (b))?
3. Will the backend produce a **customer-surface contract manifest + auth-coverage baseline** for `{slug}` routes (owner action #4 analogue), and is a cross-repo CI job acceptable now that both repos are on GitHub?
4. Is a **versioned customer API** (`/api/v1/{slug}/...` alias) planned, or must the client bind to unversioned paths as the merchant app does?
5. Will **`ApiResponser::error()` default to real HTTP codes** on the customer surface (Phase 7.8), or must the client keep parsing `status` in 200 bodies indefinitely?
6. **Which security-relevant customer-API rows of the prior audit (`03-FEATURE-MATRIX.md`) are closed at `1eebc721`** (details withheld from the public repository (D-023))? The register names only `NEW-NOTIFYUSER-ONBEHALF-01` and the sweep commits; a route-by-route re-read is needed (belongs to `api_surface_auth.md` / `customers_auth.md`).
7. Why do the Phase 1 plan (`41fe2f68`) and the Phase 0 docs (`efe05d9f`) cite different audit baselines, and is `41fe2f68` a branch commit that was never pushed?
8. Is `main` currently **green** on GitHub Actions (known-outcome gate reconciled), or still RED as `CI-REGRESSION-GATE.md` reported?
9. GATE F: has the DBA export been scheduled? Until it lands, every wallet/withdrawal/FX feature a customer app might surface is untestable server-side (17 skips).
10. The register's `GATE-F` row says "never merge to `main`" yet eight PRs have merged — is there a newer written owner instruction superseding it (and the "nothing is deployed" line in blockers §D)?
