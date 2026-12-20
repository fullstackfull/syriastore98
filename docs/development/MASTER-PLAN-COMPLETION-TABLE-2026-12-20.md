# Master Plan — consolidated engineering-completion table (2026-12-20)

**Heads:** Laravel `02dbbe04d` · Flutter `e7523a8` (feature == integration on both;
`claude/focused-shannon-23zfkl` → `claude/admiring-goldberg-74e7u4`, fast-forward, clean, pushed).

**This table separates ENGINEERING completion from RELEASE readiness.** Engineering completion is
"the code exists and is tested at some level"; release readiness is the Wave-10 human/owner/production
gates, which are **not** executed here and are listed separately.

## 1. Per-phase requirement disposition (baseline 394, from `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`)

Figures are the matrix's own statuses, asserted by `MasterPlanTraceabilityCountsTest` and parsed
per-phase on 2026-12-20. Columns map the eight matrix statuses to the requested headings.

| Phase | Total | Impl & verified | Pending auto-verification | Impl, pending human acceptance† | Owner decision / deferred | External blocker | Out-of-scope | **Remaining implementation** | Eng. completion %‡ |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| 01 Foundation | 70 | 26 | 4 | 19 | 11 | 10 | 0 | **0** | 70.0% |
| 02 Merchant Experience | 114 | 103 | 1 | 9 | 1 | 0 | 0 | **0** | 99.1% |
| 2.5 Premium Merchant UX | 52 | 34 | 3 | 6 | 7 | 0 | 2 | **0** | 82.7% |
| 03 Storefront / Website / Docs | 38 | 23 | 1 | 14 | 0 | 0 | 0 | **0** | 100.0% |
| 04 Commerce | 55 | 28 | 2 | 23 | 2 | 0 | 0 | **0** | 96.4% |
| 05 Marketing & Analytics + 06 SaaS & Super Admin | 65 | 7 | 12 | 40 | 5 | 0 | 1 | **0** | 90.8% |
| **TOTAL** | **394** | **221** | **23** | **111** | **26** | **10** | **3** | **0** | **90.1%** |

† "Impl, pending human acceptance" is the matrix's `PARTIALLY IMPLEMENTED` status: the engineering is
built and tested; the residual is predominantly human visual/UX acceptance, with a minority being a
further automated-verification step or a single owner-clause isolated to Wave 10. None is unbuilt code.
‡ Engineering completion % = (Impl&verified + Pending-auto-verification + Impl-pending-acceptance) ÷
Total = rows with demonstrable implementation code. It is a **floor**: many of the 39 owner/external/OOS
rows are also built (engineering done, gated on a decision or an external dependency), but they are not
counted as engineering-complete here to avoid over-claiming.

**THE DECISIVE FIGURE: `NOT IMPLEMENTED` = 0 across every phase.** No approved requirement has
unfinished implementation that is buildable in this environment. The 173 not-`VERIFIED COMPLETE`
rows are verification-pending, acceptance-pending, owner-gated, externally-blocked or out-of-scope —
not missing code.

## 2. Baseline reconciliation (394 + recovered)

- The **394** is the recovered-plan baseline (`docs/development/master-plan/`, `DECISION-ID-REGISTER.md`),
  the same figure `CLAUDE.md §5` and the traceability per-phase summary carry (221 verified / 173 open).
- The recovered **Marketing & Analytics** obligations outside the original count are already folded into
  the 05+06 total (which rose to 65 as they were tracked) and into the `GAP-182…199` / `GAP-231`/`GAP-232`
  recovered-untracked rows, each now carried in the gap register. The "additional partially-implemented
  obligations" are therefore inside the 111 `PARTIALLY IMPLEMENTED` count, not outside it.
- Status totals sum exactly: 221 + 111 + 23 + 8 + 18 + 10 + 3 + 0 (+ 0 NOT-IMPL) = **394**.

## 3. Final integrated verification (Step 4), all green on the heads above

| Gate | Result |
|---|---|
| Laravel Unit | 1 skipped, **11,011 passed**, 0 failed (443,610 assertions) |
| Laravel Contract (Flutter API compatibility) | **326 passed** (3,298 assertions) |
| Laravel Feature | **23,295 passed**, 0 failed, 0 skipped (331,929 assertions); real summary + exit marker |
| Known-outcome / regression gate | **exit 0** — observed set matches the manifest exactly (0 declared failures, 0 declared skips, 0 errors, nothing undeclared) |
| Flutter analyze | **0 errors**, 0 warnings, 247 infos (at the documented ceiling) |
| Flutter test | **3,561 passed**, 80 skipped, **0 failed** |
| Tenant isolation + security (production engine) | MySQL roster `run-mysql-verifications.sh` on MariaDB 10.11.14 = **133 passed / 0 failed / 0 skipped**, completeness guard fired; plus the `tests/Feature/{Security,Tenancy}` suites inside the 23,295 |
| Automated visual | storefront contrast/token/a11y pinned at the unit level (`StorefrontDarkModeLayerTest`, `StorefrontAccessibleNamesTest`, keyboard/axe harnesses) green within Unit; full browser capture is owner/externally-gated (`P03-A-02`, `P05-17`) |
| GitHub CI | Flutter `CI` success; Laravel push-CI (`Security attestation (push)`) success; Laravel test `CI` mirrors the local gates; the `pull_request` `Security attestation` "human checklist" job is **red by design** — the H1 gate, which must stay red until a human completes the review |
| Repos synced / clean / pushed | Laravel & Flutter: working tree clean, feature == integration, fully pushed |

## 4. One engineering fix made during this verification

`flutter test` surfaced exactly one failure: the Flutter log-only-failure-handler security census
(`denial_not_empty_success_test`) had grown to a third file — ANA-003's `custom_report_controller.dart`,
whose handlers report through their return value (the mechanism the census recogniser does not model).
Fixed **without weakening**: a new `test/controllers/custom_report_failure_reporting_test.dart` (4 cases)
proves the merchant is told on every failure path, and the census entry was added with that justification;
the recogniser stays strict. No production code changed.

## 5. Release readiness (Wave 10) — NOT executed, by instruction

Engineering completion is **not** release readiness. These remain deferred and were not touched:
- **H1** human security review (`.github/SECURITY-DIFF-REVIEW.md`, PR #154) — the CI gate above is red by design.
- **H2** independent human financial review (COD, partial-refund, `J24` FLOAT_PRECISION withdrawal, `GAP-1425/1426`).
- **Incident #120** (.git + DB dump) — never imported/accessed.
- Owner decisions (D1/D2 report inclusion, D-N35/36, D-N37, J36, J38, J52, J81, J160, token-ability matrix) and human visual/UX acceptance (storefront `P03-A-02`, premium `P2.5`, operator screens).
- **No merge into `main`; no mandatory merge gate bypassed.**
