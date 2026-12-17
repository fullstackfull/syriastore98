# MASTER-PLAN-EXECUTION-TASKS

**The active autonomous execution queue.** This file is the live work queue authorised by the owner
directive "STORE SYRIA — PERSISTENT MASTER PLAN TASK EXECUTION" (2026-12-17). It does **not** replace
the Master Plan, Decision Register, `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` or
`MASTER-PLAN-GAP-REGISTER.md`; it is the queue a session works down, task by task, without waiting
for an owner message between tasks. It must survive session termination, account transfers and
context compaction, so it is committed and pushed with each batch.

**How to resume (next session, read this first):** pick the highest-priority task whose status is
`TODO` and whose dependencies are `DONE`, mark it `IN_PROGRESS`, implement, test, commit+push, record
the commit, mark `DONE`, select the next. A `BLOCKED`/`DEFERRED` task names its exact blocker and is
skipped, not worked. Do not start another broad audit; build new tasks only from existing requirement
evidence (traceability matrix, gap register, approved amendments, the §9 residual report).

**Statuses:** `TODO` · `IN_PROGRESS` · `TESTING` · `DONE` · `BLOCKED` · `DEFERRED`.

**Branch:** `claude/admiring-goldberg-74e7u4` (Laravel `syriastore98`, Flutter `StoreSyria_app98`).
**PRs:** Laravel #154, Flutter #13. Never force-push, never rewrite history.

**Deferred gates (do not attempt, record as the blocker where a task depends on one):** H1 human
security review · H2 independent financial review · human visual/functional acceptance · production
access/deployment/migration · credential rotation · production incident #120 remediation ·
unavailable live-provider verification.

---

## Baseline (historical — read current evidence before changing a status)

394 tracked requirements · 221 VERIFIED COMPLETE · 134 engineering-classified residual · 39
deferred/blocked/owner-decision/out-of-scope · 17 recovered Marketing/Analytics obligations tracked
outside the count. Figures are the 2026-12-17 baseline; re-measure against
`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` before promoting anything.

---

## Workstream index

| WS | Title | Repo(s) | Lead status |
|----|-------|---------|-------------|
| T01 | Merchant returns management | both | IN_PROGRESS |
| T02 | Flutter modernization (safe deprecations) | app | TODO |
| T03 | Phase 02 merchant functionality residuals | both | TODO |
| T04 | Phase 2.5 premium experience | both | TODO |
| T05 | Phase 03 storefront | web | TODO |
| T06 | Official website + bilingual docs center | web | TODO |
| T07 | Phase 04 commerce residuals | both | TODO |
| T08 | Phase 05 marketing | both | TODO |
| T09 | Phase 05 analytics | both | TODO |
| T10 | Phase 06 SaaS | both | TODO |
| T11 | Phase 06 premium super admin | web | TODO |
| T12 | Laravel–Flutter parity | both | TODO |
| T13 | Automated verification residuals | both | TODO |
| T14 | Integration + final engineering closure | both | TODO (do not start prematurely) |

---

## Active tasks

### T01 — Merchant returns management

Evidence: the web merchant panel has a full returns/refund surface
(`OrderReturnQueueController`, `order-return-inspection`, `OrderRefundController` refund-status
workflow), but the shipped Flutter admin app had **no** returns screen and the admin API **no**
returns door — the same full-stack parity gap the exchange journey (RET-003/004) was. Reuse the
existing commercial services (`ReturnInspectionQueue`, `ReturnInspection`, `RefundIntegrityService`);
invent no financial semantics.

| ID | Req | Phase | Objective | Repo | Deps | Acceptance | Status | Evidence/commit |
|----|-----|-------|-----------|------|------|------------|--------|-----------------|
| T01a | RET-002 | 04 | `GET api/admin/order-returns` read door — the return-inspection worklist, reusing `ReturnInspectionQueue::forStore()`; operator-first + `Manage Order` + principal-resolved store; never-401; no money per row | web | — | Feature door test drives merchant/customer/driver tokens + operator + no-store + pagination + tenant isolation; contract test pins the envelope; manifests regenerate | DONE | repo A `fd0dda718`. 9 door + 3 contract cases green |
| T01b | RET-002 | 04 | Flutter returns-inspection worklist screen reading T01a (list orders + returned lines + verdict/condition badges, state filter, pagination), entry from order list/detail | app | T01a | `flutter analyze` 0 errors; widget + model tests pass; contract endpoint test updated | DONE | repo B `5c9aef3` + repo A manifest sync `8b3016b81`. analyze clean; a11y censuses extended |
| T01c | RET-001/002 | 04 | Return-inspection **write** door (`POST api/admin/order-return-inspection`) re-applying `OrderPolicy::updateStatus` as a boolean (never-401); verdict vocabulary/upsert/money boundary stay `ReturnInspection`'s; + Flutter per-line verdict control | both | T01b | door test incl. foreign-order refusal + verdict vocabulary; tenant-authz-reviewer clears it | DONE | repo A `2c30a5596` + repo B `bd45e42`. reviewer: no exploitable finding. 16 door + 5 contract + census/route gates + Flutter ui/a11y/screens green |

### T02 — Flutter modernization (safe deprecations)

Evidence: `flutter analyze` reports 248 infos, 27 `deprecated_member_use`. Only mechanically safe,
appearance- and behaviour-preserving renames are in scope; park anything that could change rendering
or runtime behaviour (visual acceptance is deferred — automated verification only).

| ID | Req | Phase | Objective | Repo | Deps | Acceptance | Status | Evidence/commit |
|----|-----|-------|-----------|------|------|------------|--------|-----------------|
| T02a | — | 2.5 | `MaterialStateProperty`→`WidgetStateProperty` and other pure type/namespace renames with identical semantics | app | — | `flutter analyze` info count falls, 0 errors/0 warnings; full `flutter test` green; ratchet updated to new measured count | TESTING | agent pushed `claude/t02a-flutter-deprecations` (`5e5b4c98`, 1 rename, ceiling 248→247) off `ca41dbc`. **Not yet merged** into `claude/admiring-goldberg-74e7u4`: cherry-pick, then re-measure full `flutter analyze` on the merged tree (T01b/T01c added Dart) before trusting the 247 ceiling |

### T03–T14 — seeded workstreams (expand into concrete tasks on selection, from existing evidence)

Each is a `TODO` placeholder carrying its requirement family and where to read the residuals. Expand
the next unblocked one into concrete tasks using the traceability matrix / gap register when T01 and
T02 are complete — do not pre-expand the whole plan (that is the broad audit the directive forbids).

| ID | Phase | Family / where to read | Status | Blocker if any |
|----|-------|------------------------|--------|----------------|
| T03 | 02 | Merchant experience residuals — `PHASE-02-COVERAGE-AUDIT-2026-10-25.md` (31 missing rows → ledger), `PHASE-02-TASK-LEDGER.md` | TODO | — |
| T04 | 2.5 | Premium UI — `docs/development/phase-2.5/` (34/52 verified); automated visual verification only | TODO | human visual acceptance deferred (implementation + automated checks still in scope) |
| T05 | 03 | Storefront themes/editor/checkout — `PHASE-03-M2-PREMIUM-STOREFRONTS.md`; 23/38 verified | TODO | — |
| T06 | 03 | Official website + bilingual docs center — `DocumentationCorpusLinkTest`, CMS/WorkDo | TODO | — |
| T07 | 04 | Commerce residuals — gap register RET/INV/PRICE families; 28/55 verified | TODO | — |
| T08 | 05 | Marketing — recovered Marketing decision IDs, loyalty/VIP/referral/segmentation/recovery/campaign | TODO | — |
| T09 | 05 | Analytics — merchant-facing reports/filters/exports/mobile; not internal counters | TODO | — |
| T10 | 06 | SaaS subscription/billing/entitlement/plan/platform ops | TODO | — |
| T11 | 06 | Premium super admin — Store 360, platform dashboard, monitoring, marketplace, KYC, support, permissions, feature flags | TODO | — |
| T12 | all | Laravel–Flutter parity — additive backward-compatible contracts; shared Laravel logic | TODO | — |
| T13 | all | Automated verification residuals — safe fixtures, isolated processes, smaller batches | TODO | — |
| T14 | all | Integration + final engineering closure — real GitHub CI; reconcile queue + matrix | TODO | **do not start until no other unblocked task remains** |

---

## Completed (newest first)

- **RET-002 — return-inspection worklist admin journey (full-stack), read + write.** Laravel
  `fd0dda718` (read door), `2c30a5596` (write door); Flutter `5c9aef3` (worklist screen),
  `bd45e42` (verdict control); repo A manifest sync `8b3016b81`. Write door cleared by the
  tenant-authz-reviewer (no exploitable finding). Verified green: Laravel 16 door + 5 contract +
  verdict-coverage/route-coverage/behavioural censuses + ApiContract unit; Flutter analyze clean,
  ui/a11y/screens/controllers/models/contract suites all pass. T01a/T01b/T01c.
- **RET-003/004 — order-exchange admin journey (full-stack).** Laravel `a22c331ab` (door+contract),
  `e59932c95` (manifests), Flutter `ca41dbc` (screen). Accepted by owner 2026-12-17. Verified green.
- **Shared-chrome SRI hardening (Workstream D).** Laravel `7eba47cbe`. Accepted by owner 2026-12-17.

---

## Continuation point

**T01a/T01b/T01c are DONE and pushed** (RET-002 full-stack, read + write; see Completed). The
tenant-authz-reviewer cleared the write door.

**Next unblocked work, in order:**
1. **T02a merge** — cherry-pick `claude/t02a-flutter-deprecations` (`5e5b4c98`) into
   `claude/admiring-goldberg-74e7u4`, then run the FULL `flutter analyze` on the merged tree and
   confirm the project info count is ≤ the ceiling before trusting the agent's 248→247 (T01b/T01c
   added Dart after the agent branched off `ca41dbc`). Adjust the ceiling to the re-measured count
   if needed — never relax it blindly.
2. **Expand the next workstream from existing evidence** (do not pre-expand all): T03 (Phase 02
   merchant residuals) or T07 (Phase 04 commerce residuals) are the strongest full-stack-parity
   candidates given RET momentum. Read the phase's traceability rows first; one coherent slice at a
   time, targeted verification, commit+push, update this queue.

`PROJECT-STATE.md`'s NEXT EXECUTABLE ACTION should point here as the active queue.
