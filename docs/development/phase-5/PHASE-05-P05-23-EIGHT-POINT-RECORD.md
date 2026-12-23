# `P05-23` — the per-slice eight-point record

**GENERATED. Do not edit.** `php docs/development/phase-5/tools/render-p0523-eight-point-table.php`
rebuilds it, and `Tests\Unit\Governance\P0523EightPointRecordIsGeneratedTest` fails when the
committed file is not this script's output. Every figure below is derived from where an
identifier is named, never typed.

## What a cell means, and what it does not

This record knows **where each slice's own identifiers appear**. That is checkable and it is
not a verdict: a test naming a class proves somebody drove it, not that the eight points were
met. Read a populated cell as *"there is an artefact to run"*, and an empty one as *"the plan's
own section names nothing this script could map"* — which is a finding, not a pass.

| cell | means |
|---|---|
| `ARTEFACT` | an executable artefact maps to this slice, and is listed below the table |
| `NONE MAPPED` | no artefact maps, by the two narrow rules in the script's docblock |
| `NOTHING NAMED` | the slice's plan section names no `*Test` and no first-party `app/` class, so there was nothing to map from |
| `BLOCKED: env` | cannot be executed in this container — reason stated once, measured |
| `BLOCKED: tree` | cannot be executed on this branch head — reason stated once, measured |
| `RECORD` | not a property of the tree; a documentary fact about who looked or how it was worded |

## Points 5 to 8 are stated ONCE, and that is the shape of the finding

A 16x8 grid would carry FOUR columns of identical text and read as per-slice measurement. It
would not be one. These four points are the same for every slice, for four different reasons:

- **(5) independent review — `RECORD`.** Whether a reviewer with no stake looked at a slice is a
  fact about people, not about the tree, and this script cannot establish it. Reviews are
  recorded in the slices' own `Next action` bullets in
  `docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`, and at least one of those bullets
  records a reviewer whose acceptance *"rests on a green run reported to it"* because its role
  has no shell — so even a recorded review is not an independent execution.
- **(6) real MySQL — `BLOCKED: env`.** Measured in this container, not inherited: no `mysqld`,
  `mariadbd` or `mysql` binary on `PATH`, no `/var/lib/mysql`, `service mariadb status` answers
  *unrecognized service*, and `verify-sec13-migration-on-mysql.php` answers *"Could not reach
  MySQL: SQLSTATE[HY000] [2002] Connection refused"*. So **none** of the harnesses on
  `run-mysql-verifications.sh` can run here. `CLAUDE.md` §3 still describes a real MySQL as
  available; that premise is false in this container and is the reason this point is not a
  blank.
- **(7) the full applicable gates on the final committed tree — `BLOCKED: tree`.** Not an
  environment limit. The blocking Unit suite is RED on this branch head on three inherited
  governance **counter** rows (`GapRegisterConsistencyTest`,
  `MasterPlanTraceabilityCountsTest`, `Phase04FindingDispositionsAreGeneratedTest`), and
  `CLAUDE.md` §3 records that the Feature suite is *skipped entirely if Unit is red*. So the
  full gate cannot be discharged from this lane at all, whatever any slice's own tests do. The
  three are fixed on another lane's branch; this lane must not re-point counters.
- **(8) honest documentation, including every caveat the metric carries — `RECORD`.** A
  judgement about wording. The nearest executable proxy is each slice's own disclosure tests,
  which are already counted under points 1-3, and counting them twice would overstate the
  record.

## Points 1 to 4, per slice

Points 1, 2 and 3 — a demonstrated failing case, a positive control, a negative regression —
all rest on the slice's test bodies, so they share one column: whether there is a test artefact
to run. **That column does not say a failing case was demonstrated before the fix**, which is
historical and lives in the commit messages. Point 4 — falsification — is the one point with
a directly re-executable artefact, which is why it gets its own column.

| slice | title | subjects the plan names | (1)(2)(3) a test names it | (4) a harness names it |
|---|---|---|---|---|
| `P5-1` | Finance ledger surfacing (no new metrics) | **none** | `NOTHING NAMED` | `NOTHING NAMED` |
| `P5-2` | The metric layer — **ENGINEERING COMPLETE (2026-11-17)** | **none** | `NOTHING NAMED` | `NOTHING NAMED` |
| `P5-3` | ReportController predicate replacement | **none** | `NOTHING NAMED` | `NOTHING NAMED` |
| `P5-4` | Merchant analytics dashboard | 8 | `ARTEFACT` (8/8) | `ARTEFACT` (3/8) |
| `P5-5` | Campaign & promotion analytics — **COMPLETE (2026-11-20)** | 2 | `ARTEFACT` (2/2) | `ARTEFACT` (1/2) |
| `P5-6` | Retention and repeat purchase — **COMPLETE (metric 2026-11-17, surface 2026-11-20)** | 1 | `ARTEFACT` (1/1) | `ARTEFACT` (1/1) |
| `P5-7` | Platform/operator reporting — **COMPLETE (2026-11-20)** | 5 | `ARTEFACT` (5/5) | `ARTEFACT` (5/5) |
| `P5-8` | Export — **COMPLETE (half (a) 2026-11-20; half (b) 2026-11-21)** | 1 | `ARTEFACT` (1/1) | `ARTEFACT` (1/1) |
| `P5-9` | Loyalty — **ADDED 2026-11-17. One fix shipped; MKT-006 needs an owner decision** | 5 | `ARTEFACT` (5/5) | `ARTEFACT` (3/5) |
| `P5-10` | `/finance` profit figures — **ADDED AND SHIPPED 2026-11-17** | 1 | `ARTEFACT` (1/1) | `NONE MAPPED` (0/1) |
| `P5-11` | `<x-ss.stat>` could not display a caveat — **SHIPPED 2026-11-17** | 1 | `ARTEFACT` (1/1) | `NONE MAPPED` (0/1) |
| `P5-12` | the vendored reward listener destroys balances on orders that redeemed nothing — **SHIPPED 2026-11-17** | 2 | `ARTEFACT` (2/2) | `NONE MAPPED` (0/2) |
| `P5-13` | D6 server-side redemption eligibility — **STAGE 1 WIRED LOCALLY (quote + WhatsApp writer); GATEWAY RETURNS NOT WIRED — OWNER DECISION (GAP-214); D6 NOT CLOSED** | 6 | `ARTEFACT` (6/6) | `ARTEFACT` (4/6) |
| `P5-14` | the PR #140 deletion audit — **FIXES LANDED LOCALLY; OWNER ITEMS RECORDED, NOT DECIDED** | 2 | `ARTEFACT` (2/2) | `NONE MAPPED` (0/2) |
| `P5-16` | D1 and D2 on `/finance` — **BUILT LOCALLY; THE REPORTS AND EXPORTS ARE NOT DONE** | 6 | `ARTEFACT` (6/6) | `ARTEFACT` (2/6) |
| `P5-15` | D8 first-party consent store — **BUILT LOCALLY, UNWIRED, GAP-200 STAYS OPEN** | 4 | `ARTEFACT` (4/4) | `ARTEFACT` (2/4) |

The two figures are **identifiers covered out of identifiers named**, never files. A file count
measures how popular a support class is: the first form of this script gave one slice 157 and
another 150 that way, and both were counting the whole metric layer's tests.

## What point 4 has no artefact for, which is the actionable half

An identifier its own slice names, with no mutation harness anywhere naming it. This is a
measured absence over a stated search — `tests/Support/bin/mutate-*.py` — and not a verdict
that falsification was skipped: a slice may have been falsified by hand and recorded only in its
commit message, which is exactly the evidence `P05-23` says is not re-runnable.

- **`P5-4`** — `Phase05BilingualAppearanceGateTest`, `CancelledOrders`, `CompletedRefunds`, `CustomerRetention`, `ShippingAndTax`
- **`P5-5`** — `CouponRedemptionCoverage`
- **`P5-9`** — `LoyaltyPanelTest`, `LoyaltyPointActivityMetricTest`
- **`P5-10`** — `FinanceInventoryValuationTest`
- **`P5-11`** — `StatHintIsVisibleTest`
- **`P5-12`** — `RewardRedemptionFlagTest`, `EventServiceProvider`
- **`P5-13`** — `RewardRedemptionCheckoutGateTest`, `RewardRedemptionEligibilityTest`
- **`P5-14`** — `ReturnHandlerPlanInitialiserTest`, `SecondReturnTotalTest`
- **`P5-16`** — `ChartReportsSuiteReachabilityTest`, `CouponValueAppliedDivergenceRecordTest`, `FinanceLedgerFiguresTest`, `LedgerCoverageTest`
- **`P5-15`** — `Phase05BilingualAppearanceGateTest`, `AbandonedMessageDispatch`

## What points 1 to 3 have no test for

The same measured absence over `tests/**/*Test.php`. An identifier here is one the plan names
for a slice and that no test file mentions at all.

- none: every named identifier is mentioned by at least one test.

## The falsification artefacts, by slice

Listed with the identifier that mapped each one, so a reader can check the mapping rather than
trust it. EVERY matching harness is listed, not one per identifier: the selection used to stop at
the first `glob()` hit, which made the list depend on alphabetical order and silently dropped a
roster when a second one matching the same identifier arrived. The TEST column is still one
representative per identifier by design -- a class name can appear in hundreds of test files, and
the cell asks whether there is something to run, not for a bibliography.

- **`P5-4`** — Merchant analytics dashboard
  - `tests/Support/bin/mutate-p05-19-metric-scope-census.py` (mapped by `GrossMerchandiseValue`)
  - `tests/Support/bin/mutate-p0503e-reconciliation-state.py` (mapped by `NetFinancialReceipts`)
  - `tests/Support/bin/mutate-dn35-settlement-figures.py` (mapped by `UnpaidOrders`)
- **`P5-5`** — Campaign & promotion analytics — **COMPLETE (2026-11-20)**
  - `tests/Support/bin/mutate-p0510-coupon-performance.py` (mapped by `CouponRedemption`)
- **`P5-6`** — Retention and repeat purchase — **COMPLETE (metric 2026-11-17, surface 2026-11-20)**
  - `tests/Support/bin/mutate-cust005-verified-purchase-withdrawal.py` (mapped by `OrderObserver`)
  - `tests/Support/bin/mutate-disable-path-actor-census.py` (mapped by `OrderObserver`)
  - `tests/Support/bin/mutate-downgrade-actor-census.py` (mapped by `OrderObserver`)
  - `tests/Support/bin/mutate-j37-referral-rewards.py` (mapped by `OrderObserver`)
  - `tests/Support/bin/mutate-mkt005-loyalty-programme.py` (mapped by `OrderObserver`)
  - `tests/Support/bin/mutate-mkt006-loyalty-refund-reversal.py` (mapped by `OrderObserver`)
  - `tests/Support/bin/mutate-mkt006-reward-point-reversal.py` (mapped by `OrderObserver`)
  - `tests/Support/bin/mutate-p01d2-durable-claim.py` (mapped by `OrderObserver`)
  - `tests/Support/bin/mutate-r08-lost-transactions-and-locks.py` (mapped by `OrderObserver`)
- **`P5-7`** — Platform/operator reporting — **COMPLETE (2026-11-20)**
  - `tests/Support/bin/mutate-catalogue-search-no-script.py` (mapped by `HomeController`)
  - `tests/Support/bin/mutate-cust003-dynamic-facets.py` (mapped by `HomeController`)
  - `tests/Support/bin/mutate-cust003-typeahead-and-price-band.py` (mapped by `HomeController`)
  - `tests/Support/bin/mutate-cust005-storefront-review-list.py` (mapped by `HomeController`)
  - `tests/Support/bin/mutate-d26-catalogue-search-redirect.py` (mapped by `HomeController`)
  - `tests/Support/bin/mutate-gap356-category-listing.py` (mapped by `HomeController`)
  - `tests/Support/bin/mutate-item11-catalogue-filter-panel.py` (mapped by `HomeController`)
  - `tests/Support/bin/mutate-p01-g3-journey-sweep.py` (mapped by `HomeController`)
  - `tests/Support/bin/mutate-p0505-report-chart-currency.py` (mapped by `HomeController`)
  - `tests/Support/bin/mutate-sec26-no-principal-bag.py` (mapped by `HomeController`)
  - `tests/Support/bin/mutate-shopper-favourites-no-script.py` (mapped by `HomeController`)
  - `tests/Support/bin/mutate-iam001.py` (mapped by `PlatformAnalyticsController`)
  - `tests/Support/bin/mutate-p0514-platform-loyalty.py` (mapped by `PlatformAnalyticsController`)
  - `tests/Support/bin/mutate-p0518-handler-depth.py` (mapped by `PlatformAnalyticsController`)
  - `tests/Support/bin/mutate-dn35-settlement-figures.py` (mapped by `PlatformAnalyticsFigures`)
  - `tests/Support/bin/mutate-p0514-cross-tenant.py` (mapped by `PlatformAnalyticsFigures`)
  - `tests/Support/bin/mutate-p0514-figure-parity.py` (mapped by `PlatformAnalyticsFigures`)
  - `tests/Support/bin/mutate-p0514-platform-loyalty.py` (mapped by `PlatformAnalyticsFigures`)
  - `tests/Support/bin/mutate-adm001-operator-navigation-prefix.py` (mapped by `PlatformOperatorOnly`)
  - `tests/Support/bin/mutate-ctrl-operator-screen.py` (mapped by `PlatformOperatorOnly`)
  - `tests/Support/bin/mutate-ctrl003-announcements.py` (mapped by `PlatformOperatorOnly`)
  - `tests/Support/bin/mutate-iam001-governed-door.py` (mapped by `PlatformOperatorOnly`)
  - `tests/Support/bin/mutate-iam001-operator-areas.py` (mapped by `PlatformOperatorOnly`)
  - `tests/Support/bin/mutate-iam001.py` (mapped by `PlatformOperatorOnly`)
  - `tests/Support/bin/mutate-j31-approvers.py` (mapped by `PlatformOperatorOnly`)
  - `tests/Support/bin/mutate-nav004.py` (mapped by `PlatformOperatorOnly`)
  - `tests/Support/bin/mutate-p0518-handler-depth.py` (mapped by `PlatformOperatorOnly`)
  - `tests/Support/bin/mutate-support004-scoped-console.py` (mapped by `PlatformOperatorOnly`)
  - `tests/Support/bin/mutate-ana-001-003-004.py` (mapped by `ReportPermission`)
  - `tests/Support/bin/mutate-p0518-analytics-controller-census.py` (mapped by `ReportPermission`)
- **`P5-8`** — Export — **COMPLETE (half (a) 2026-11-20; half (b) 2026-11-21)**
  - `tests/Support/bin/mutate-p0515-customer-counts.py` (mapped by `ReportCsvHeaderLocalisationTest`)
- **`P5-9`** — Loyalty — **ADDED 2026-11-17. One fix shipped; MKT-006 needs an owner decision**
  - `tests/Support/bin/mutate-ana-001-003-004.py` (mapped by `AnalyticsExportRows`)
  - `tests/Support/bin/mutate-dn35-settlement-figures.py` (mapped by `AnalyticsExportRows`)
  - `tests/Support/bin/mutate-p0510-coupon-performance.py` (mapped by `AnalyticsExportRows`)
  - `tests/Support/bin/mutate-p0511-loyalty-point-figures.py` (mapped by `LoyaltyPointFigures`)
  - `tests/Support/bin/mutate-gap965-merchant-customer-loyalty.py` (mapped by `LoyaltyReconciliation`)
  - `tests/Support/bin/mutate-mkt005-ledger.py` (mapped by `LoyaltyReconciliation`)
- **`P5-13`** — D6 server-side redemption eligibility — **STAGE 1 WIRED LOCALLY (quote + WhatsApp writer); GATEWAY RETURNS NOT WIRED — OWNER DECISION (GAP-214); D6 NOT CLOSED**
  - `tests/Support/bin/mutate-mkt005-ledger.py` (mapped by `NormaliseRewardRedemptionFlag`)
  - `tests/Support/bin/mutate-gap389-relay-channel.py` (mapped by `PaymentController`)
  - `tests/Support/bin/mutate-inv002-stock-holds.py` (mapped by `PaymentController`)
  - `tests/Support/bin/mutate-j4-shared-capture-predicate.py` (mapped by `PaymentController`)
  - `tests/Support/bin/mutate-p01-g4-payment-status-census.py` (mapped by `PaymentController`)
  - `tests/Support/bin/mutate-p4f144-aamarpay-cancel-leg.py` (mapped by `PaymentController`)
  - `tests/Support/bin/mutate-r08-merchant-double-click.py` (mapped by `PaymentController`)
  - `tests/Support/bin/mutate-b2-identity-and-finding4.py` (mapped by `PaymentService`)
  - `tests/Support/bin/mutate-gap280-foreign-cart-line.py` (mapped by `PaymentService`)
  - `tests/Support/bin/mutate-j63-payment-refusal-correlation.py` (mapped by `PaymentService`)
  - `tests/Support/bin/mutate-p4f144-aamarpay-cancel-leg.py` (mapped by `PaymentService`)
  - `tests/Support/bin/mutate-payment-path-logging.py` (mapped by `PaymentService`)
  - `tests/Support/bin/mutate-prd004-order-record.py` (mapped by `PaymentService`)
  - `tests/Support/bin/mutate-r08-merchant-double-click.py` (mapped by `PaymentService`)
  - `tests/Support/bin/mutate-inv003-stock-corrections.py` (mapped by `StockMovement`)
  - `tests/Support/bin/mutate-r08-lost-transactions-and-locks.py` (mapped by `StockMovement`)
- **`P5-16`** — D1 and D2 on `/finance` — **BUILT LOCALLY; THE REPORTS AND EXPORTS ARE NOT DONE**
  - `tests/Support/bin/mutate-gap152.py` (mapped by `StoreRevenueMargin`)
  - `tests/Support/bin/mutate-ana007e-caveat-reach-and-refund-currency.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-audit-reader-store-scope.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-cust005-verified-purchase-withdrawal.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-gap1112-gap1009-per-store-refund-setting.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-gap289-panel-switch-authority.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-gap964-exchange-difference-loyalty.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-gap965-merchant-customer-loyalty.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-j334-refund-record-protection.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-j37-referral-rewards.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-j39-authz-review.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-j39-batch-five.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-mkt005-membership-tier.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-mkt006-exchange-reward-neutrality.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-mkt006-loyalty-refund-reversal.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-mkt006-reward-point-reversal.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-p01-c5-restoration-bound.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-p01-g3-journey-sweep.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-p25c01-order-icon-badges.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-p4f093-refund-notification.py` (mapped by `refund`)
  - `tests/Support/bin/mutate-ret002-return-queue.py` (mapped by `refund`)
- **`P5-15`** — D8 first-party consent store — **BUILT LOCALLY, UNWIRED, GAP-200 STAYS OPEN**
  - `tests/Support/bin/mutate-d1-recovery-activation.py` (mapped by `ConsentLedgerCensusTest`)
  - `tests/Support/bin/mutate-mkt008-consent-evidence.py` (mapped by `Channel`)

## The slices with nothing to map, which is the point of generating this

These slice sections name no `*Test` and no first-party `app/` class, so the plan itself
offers nothing to map an eight-point record onto. That is the gap `P05-23` is about, and it
is the one thing a hand-written table would have hidden by filling the row in from memory:

- `P5-1` — Finance ledger surfacing (no new metrics)
- `P5-2` — The metric layer — **ENGINEERING COMPLETE (2026-11-17)**
- `P5-3` — ReportController predicate replacement
