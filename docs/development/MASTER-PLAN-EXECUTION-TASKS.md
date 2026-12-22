# MASTER-PLAN-EXECUTION-TASKS

**THE COMPLETION ROADMAP (governing, owner directive 2026-12-19).** This file is the comprehensive,
dependency-driven completion roadmap for the ENTIRE approved Master Plan. The objective is PRODUCT
COMPLETION, not discovery of small improvements. It supersedes the opportunistic queue strategy
(pick-lowest-risk, one-requirement-at-a-time, prefer-a-web-surface-missing-a-read-door,
hunt-another-small-slice-after-each-task — all REVOKED as the governing strategy; CLAUDE.md §2
"COMPLETION-ROADMAP EXECUTION STRATEGY" is the persisted directive). It does **not** replace the
Master Plan, Decision Register, `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` (the authoritative
status-of-record) or `MASTER-PLAN-GAP-REGISTER.md`; it organises their open items into executable
waves. It must survive session termination, account transfers and context compaction, so it is
committed and pushed with each batch. **The roadmap proper is the "## COMPLETION ROADMAP" section
below; everything under "## Historical completion evidence (preserved)" is the prior opportunistic
queue's record, kept verbatim as evidence and no longer the governing strategy.**

**How to resume (next session, read this first):** read the "## COMPLETION ROADMAP" section; work
the current wave's `IMPL`/`VERIFY` rows in the stated execution order (critical path first,
parallelisable streams in parallel), each row IMPLEMENT→TEST→REVIEW→COMMIT→PUSH→INTEGRATE→UPDATE
ROADMAP→NEXT; **grep the live tree (view/route/controller/test) before acting on any row — the
registers' rows go stale and a prior lane may already have built the thing.** A `GATED` row names its
exact blocker and is NOT worked (it lives in Wave 10); if only one clause of a requirement is gated,
isolate that clause to Wave 10 and implement the rest. Never ask which task to pick while an
executable `IMPL`/`VERIFY` row remains.

**Statuses:** `IMPL` (executable engineering now) · `VERIFY` (built; needs a test/re-measure/
re-attest only) · `GATED:<reason>` (Wave 10; human/owner/production gate) · `DONE`.

**Branch:** `claude/admiring-goldberg-74e7u4` (Laravel `syriastore98`, Flutter `StoreSyria_app98`).
**PRs:** Laravel #154, Flutter #13. Never force-push, never rewrite history.

**Deferred gates (do not attempt, record as the blocker where a task depends on one):** H1 human
security review · H2 independent financial review · human visual/functional acceptance · production
access/deployment/migration · credential rotation · production incident #120 remediation ·
unavailable live-provider verification.

---

## COMPLETION ROADMAP

### 0. Overall status (from `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`, the status-of-record)

**394 approved requirements · 221 VERIFIED COMPLETE (56%) · 173 open.** Plus **18 recovered
Marketing/Analytics obligations** (`P05-MKT-ANA` group row — the 10 `MKT-*` + 10 `ANA-*` decision
texts minus `MKT-005`/`MKT-006`; 17 PARTIAL, `ANA-010` a machine-verified prohibition), tracked
OUTSIDE the controlled 394 denominator. *(A legacy note said "17 recovered obligations"; the matrix
aggregate is 18 — the reconciled figure.)*

**The decisive fact that shapes this roadmap:** of the 173 open requirements, the matrix records the
ENGINEERING as discharged for the large majority and the residual as an owner/human/production gate.
The genuinely executable set is small:

| Class | Count | Meaning |
|---|---|---|
| **IMPL** | ~12 | executable engineering now (code/tests) |
| **VERIFY** | ~19 | built; needs a test / re-measure / re-attest only |
| **GATED** | ~139 | blocked on a human/owner/production gate → Wave 10, NOT engineering's to take |
| **OOS** | 3 | accepted out of scope (resolved disposition) |

So "product completion" of the remaining engineering is ~31 rows of work (IMPL + VERIFY) plus the
executable half of the gap-register backlog; everything else is Wave-10 deferred and requires a human
decision, production access, a restored data copy, a payment-provider sandbox credential, or human
acceptance. **Registers go stale — grep the live tree before acting on any row; a prior lane may
already have built it.**

**VERIFICATION FINDING (2026-12-19, direct tree-measurement of the first IMPL candidates).** Every
"IMPL" row sampled was, on measurement, ALREADY BUILT or owner-gated — the registers lag the code:
- `GAP-227(a)` (orders-by-sales-channel figure) → **already built** (`MerchantAnalyticsFigures::1849`, ANA-004, `groupBy('order_source')`).
- `P05-04` (trustworthy-analytics figure definition) → **owner-gated only**: the sole residual is the FLOAT_PRECISION caveat withdrawal (`GAP-287`/`J24`), not engineering's.
- `P05-02(1)` (lift 30 inline `+= (float)` money accumulations into the metric layer) → **already refactored**: comment-stripped ReportController has **zero** live `+= (float)` / `+= …final_price` accumulations; the matrix's 2026-12-13 clause-(1) text is stale.
- `GAP-1045` (merchant-release-notes + my-features) → **already built full-stack**, doors + both Flutter screens.
So the executable implementation backlog is even smaller than "~31": the bulk of the IMPL list is
**VERIFY** in truth (re-attest the register row against the shipped code), and the genuinely-unbuilt
substantial items are owner-gated (channel WRITES behind `OperatorCatalogueWrite`/F206; gateway-refund
execution is an H2 money rail). **The correct remaining engineering disposition is register
re-attestation (close stale PARTIAL rows against the code) + Wave-10 gates — not new building.**
Measure each row before treating it as open.

**BATCH TREE-VERIFICATION of the ~45 implementable-now gap-register items (2026-12-19).** Most were
already DONE (registers lag): storefront scoping `GAP-233/234/235/238/241` done, `GAP-280` closed;
latent-500s `GAP-267/523/1399/1430/1431/1438` done; `GAP-642` (AR keys) done; `GAP-227/219/1189`
done; `GAP-1434/1085/P05-23` done. GATED: `GAP-318` (route-contract owner), `GAP-063` (token
lifetime owner), `P05-05`/`P05-09` (owner ledger/D-N37). **The GENUINELY-OPEN executable set
(evidence-backed), by value:**
`GAP-408` **DONE** (`802701472` — checkout_js now reads `payfast_mode` store-scoped;
`CheckoutJsReadsSettingsStoreScopedTest` red→green);
`GAP-841` **DONE** (`e81956a04` — Cashfree & Mollie now `attachOrder` on the successful-assignPlan
branch; `PlanIntentBindingBackfillsOrderTest` one-directional census red→green; tenant-authz review
CLEAN/certain — unique `reference` + ownership proven at `consumeForPlanBinding` + `whereNull`);
`GAP-762` **DONE** (`014f1fec5` — swept the doubled `public/` from the 10 first-party payment
hand-off originals, 31 occ; every corrected path verified on disk; `PublicAssetPathDoublingTest`
census lowered 109→78 occ / 23→13 files, vendor overrides untouched);
`GAP-386` **→ WAVE 10 (human financial review, owner-reserved)** — the remedy is to give the LIVE
`PaymentService::getProductStatus()` order-writer a stock give-back on the pre-transaction window;
both the gap register and `REMAINING-ACTION-REGISTER` state it "is a payment-path change and
therefore the owner's", "needs the independent review and none should be bundled", and (unlike
`GAP-380`, which the owner approved by scope) it carries NO recorded owner authorization. The
governing directive still defers human financial review and escalates material payment/stock
changes, so this is isolated to Wave 10 and NOT self-shipped. `PreTransactionStockGiveBackTest`
already holds the record. `GAP-901`/`GAP-923` (net-new bundle line-item / Woo write client — XL, the Woo
LIVE test needs a sandbox cred but the client build is unblocked);
`GAP-1080` **DONE** (`a395c08` Flutter — orders & products list headings given the 20.w leading-edge
gutter at the call site; `flutter analyze` clean, `fixed_header_above_list_shape_test` +
`semantics_breadth_census_test` green 45);
`GAP-221` **DONE per its own register row** — re-verified 2026-12-19: all five filterable +
suite-reachable report screens carry a period filter, the three chart handlers were rewritten to
**zero** MySQL-only constructs (comment-stripped count 0, asserted by
`InlineMoneyAccumulationCensusTest::test_no_handler_in_the_controller_carries_a_mysql_only_construct`,
2 passed), the MySQL-harness disposition is discharged, and the 11 unfiltered views are the
legitimately-excluded classes (point-in-time stock reports with no date dimension, AJAX fragments
whose parent carries the filter, one partial). The "8/24 today" line was the stale register-lag the
completion directive warns about.
`P05-19` **gap (2) DONE** (`95681e902` — the one-pass `tenant-authz-reviewer` review of the whole
metric layer came back CLEAN/certain: the layer holds by construction via `Metric`'s four `final`
store-bound accessors and `MetricScope` throwing on empty; H2 fixed — `Metric`'s raw-query
enumeration docblock now names the fourth producer `CouponRedemptionsByCoupon::forStore`, proved by
delete-and-red. gap (3) is human acceptance → Wave 10);
`GAP-002` **DONE** (`764742612` — A3 queue_refs: the eleven empty rows each originate a queue entry,
dispositioned + asserted by `Phase01QueueRefDispositionTest`, 4 passed);
`GAP-840` **DONE per its own register row** — re-verified 2026-12-19. The roadmap's "clear module
caches in the activating class teardown" framing is the REFUTED mechanism: the register's 2026-12-02
correction proves the cause was irreversible process-global Composer `ClassLoader` `addPsr4()`
pollution (not module cache / `rememberForever`), so a cache flush "could not have worked". It was
repaired schema-side via `tests/Support/ModuleSchemaInvariant`, and the reproduction
`DigitalProductOwnershipTest` + `ShippingQuoteForeignProductTest` now runs **21 passed / 124
assertions** (the register's documented "polluted 21" figure) with no 500 — i.e. the cross-tenant
shipping-quote predicate IS measured in the combined run. Do NOT implement the module-cache flush.
Citation hygiene `GAP-359/304/327/332/1400`; doc re-assessments `GAP-008/017/002`.
**OUT OF APPROVED SCOPE:** `GAP-640/641/643/644/647/648` are ja/fr/de button-grammar fixes in the
vendored lang JSON — the approved product is AR/EN only, so these carry no approved product value
and are not worked.

**INTEGRATION-TREE REPAIR THIS SESSION (not a backlog row, recorded because it blocked Wave 09).**
The shipping-zones / inventory / price-lists / merchant-analytics admin-API doors several lanes
merged left THREE tenancy censuses red on `claude/admiring-goldberg-74e7u4`, because
`tests/Feature/Tenancy` is in no lane's per-slice set (the drift CLAUDE.md records). Reconciled
2026-12-19 (`3d60e5f02` + `6a115a010`), every new site verified store-safe by the `P05-19` pass and
NOT relaxed: `RawQueryTenancyInventoryTest` (6 new raw `DB::table` entry points — 2 `product_variants`,
`price_lists`, `shipping_zones`, `shipping_methods` via its zones, 1 variable reference read),
`BuilderRawQueryVisibilityTest` (one `OrderStatusAnalytics` grouped-count projection over a
store-scoped query), and `AnalyticsEloquentTenancyCensusTest` + `AnalyticsTenancyCensus` (watch
`TaxMethod`; +3 principal reads; the merchant-analytics admin-API door as a third
`MerchantAnalyticsFigures::forStore()` caller). **Full `tests/Feature/Tenancy` now 514 passed / 0
failed.**

**CONTINUATION POINT (updated 2026-12-20).** The four blocking gates are now CERTIFIED GREEN on the
integration head (`8b9bc8893`; see the WAVE 09 record below), and the last non-gated candidate family
was verified rather than assumed: the storefront cross-tenant read-scoping set (`GAP-233`/`GAP-234`
product-detail + sub-category, `GAP-238`/`GAP-280` closed earlier, and the `GAP-335`/`GAP-335-R1`
reviewer-email disclosure) is fixed AND tested — `StorefrontProductDetailTenancyTest`,
`StorefrontSubCategoryTenancyTest`, `StorefrontProductDetailVariantCrashTest`,
`Gap335ReviewAuthorTenancyTest`, `Gap335R1ReviewAuthorDisclosureTest` and `Gap244StorefrontProductPayloadTest`
= **63 passed / 703 assertions** on the integration head. The safely-autonomous quick-OPEN set is
exhausted: everything above is DONE/integrated or has an evidence-backed disposition. What remains is
genuinely gated:
`GAP-008`/`GAP-017` (re-state the C5/E4 A–H acceptance verdicts — the engineering closing evidence
is green, `ReturnRestoresExactlyWhatWasTakenTest` et al. 81 passed, but the A–H refresh is the
Phase-01 **human-acceptance** artifact → Wave 10); `GAP-386` (payment-path stock give-back →
Wave 10 human financial review); `GAP-332`/`GAP-327`/`GAP-304` (citation re-derivation where the
register says a guess is worse than the status quo → owning-workstream, not autonomous); and
`GAP-901`/`GAP-923` (XL net-new Woo write client; live test needs a provider sandbox). The next
substantial product work is the wave-scale features (Wave 05 storefront/visual-editor/official-site/
docs-centre, Wave 06 marketing/analytics, Wave 07 SaaS/super-admin), each a large multi-file journey
best begun in a fresh focused session rather than at the tail of this one.

**WAVE 05 STOREFRONT — RE-VERIFIED 2026-12-20 AT THE OWNER'S REQUEST ("start storefront wave"), AND
THE ENGINEERING IS COMPLETE AND GREEN; THE 15 OPEN ROWS ARE WHOLLY OWNER-GATED OR INTEGRATOR-MERGE.**
Verify-first over every concrete storefront engineering candidate, all found already built, fixed or
pinned on the integration head: cross-tenant read scoping (`GAP-233/234/238/280/286`) fixed+tested;
the latent storefront/report 500s (`GAP-1399/1430/1431/1438`) all CLOSED 2026-12-17; the greentic
theme token/contrast double-declaration fixed and pinned (`StorefrontDarkModeLayerTest` +
`StorefrontAccessibleNamesTest`, 46 passed); the product/checkout a11y+keyboard work (`P03-A-03`/`P03-A-04`)
landed — 232 axe loads / 0 nodes, keyboard set reduced to the `J15`-ruled two-tone ring, pinned; the
dead-cart-writer (`GAP-299`) pinned. `PHASE-03-BLOCKED-DISPOSITIONS.md` classifies the 15 open rows:
**A (4)** engineering done/landing — integrator merges & reconciles the matrix (a document may not
self-promote another row); **B (4)** owner content/judgement (`P03-C-03` contact+legal, `P03-D-03`
native-Arabic review, `P03-D-07` human a11y review, `P03-A-02` visual acceptance); **C (5)** owner
product decisions (front door `P03-C-02`→already a switch, CMS path, SEO receiving phase, reorder-UI
fate, review rule); **D (1)** `CUST-003` — the `GAP-356` defect is CLOSED and dynamic facets built;
the remainder is owner decisions `J36` (the 26 other unfiltered `products` reads, held by a `<=24`
bound) and `J38` (the curated Arabic synonym dictionary «مرادفات» + the Persian/Urdu letter ruling —
a content/product decision, not autonomous); **E (1)** `P03-M0-01` owner ratification of the three M0
decisions. Also open but already ruled/sized: `J160` (INP, a field metric — engineering recommendation
to defer, owner's to accept). **No independently-executable storefront ENGINEERING slice remains; the
wave is blocked on owner input, not on build work.**

**WAVE 09 — INTEGRATED GATES, PARTIAL RUN (2026-12-19).** Ran the Unit gate on the integration head
`ed5d78f7c`: **10 census/governance failures surfaced — the integration head was NOT green** (the
accumulated out-of-slice drift CLAUDE.md §3 predicts: `tests/Unit/Governance`, `tests/Unit/Payments`
etc. are in no lane's per-slice set). **9 fixed and integrated** (`97c459adc`), none relaxed:
`CitedMethodsExistTest` (two of this session's census notes cited non-existent methods —
`countsByStatus`→`countsFor`, `marketPriceListCounts`→`priceCounts`); `PlanIntentAttachmentCensusTest`
×2 (GAP-841 — Cashfree/Mollie moved to the attach set, Tap residual docblock updated);
`GapRegisterConsistencyTest` ×2 (GAP-002 used a non-vocabulary status term and a 5-cell row; restored
to a 6-cell `VERIFIED COMPLETE` row + resynced the summary table 26→27 / 99→98);
`Phase05BilingualAppearanceGateTest` (declared `CustomReportDefinitionApiController` as an ANA-003
metric-layer reader); `ContextualHelpTest` (mapped the four new doc articles to the orders/customers
surfaces); `MutationHarnessAnchorsResolveTest` ×2 (re-pointed `mutate-g1` bladeFiles 1466→1467 and
`mutate-p0514` loyalty heading h2→h3, both drifted by other lanes' later merges). **The tenth —
the `ClaudeConfigurationTest` CLAUDE.md-length ratchet — was FOLDED, not raised** (`41c8a6cb3`): the
owner's three overlapping 2026-12-19 directives (COMPLETION-ROADMAP, CONTINUOUS EXECUTION MODE,
Autonomous-execution) were consolidated into one GOVERNING paragraph with every clause preserved,
312→308 lines, `ClaudeConfigurationTest` 78 passed. The owner's 2026-12-19 instruction
(*"لا تتوقف في شي ليس له داعي"* — don't stall on something unnecessary) authorised resolving the
length tension rather than parking it; no directive meaning was dropped.

**WAVE 09 — FEATURE GATE, 2026-12-19.** With Unit green (11,011 passed) and Contract green (326
passed) on `41c8a6cb3`, the full Feature suite was run: **8 failures, every one PRE-EXISTING** (git
log: last touched 2026-12-05/06/13, none from this session) and every one an instrument defect, not
a product defect — the product proved correct in each case. **All 8 fixed and integrated, none
relaxed:**
- **4 out-of-slice census drift** (`25ce93180`), the `tests/Feature/{Tenancy,Security,Seo}` /
  `Reports` drift CLAUDE.md §3 predicts: `OrderDocumentRouteResolutionTest` (subscription-invoice
  routes added to the exempt set), `AnalyticsRouteAuthorizationCensusTest` (on-disk scan scoped past
  `Http/Controllers/Api/`), `J21CourierReturnDoorCensusTest` (declared driver-route count 223→270
  after merged doors), `ReportMoneyDisclosesCancellationsTest` (re-read: the delivered-status
  disclosure moved from `ReportController` to `OrderStatusAnalytics`; assertion follows it).
- **4 date-rotted analytics screen tests** (`c5d78eeb0`), the ANA-005 hazard: `CouponPerformance`
  ×3 and `DeviceByChannelCrossTab` ×1 seed fixtures two days before a FIXED `now()` of 2026-11-20,
  then drive the real `/analytics` screen+export which read the LIVE clock — so as the wall clock
  passed 30 days beyond the seed the rows fell out of "last 30 days" and vanished. **The product was
  never at fault**: the operator-heading case and every figure-level case already passed, and both
  the merchant and operator views already render the coupon-performance panel and the
  device-by-referring-page cross-tab via the shared `x-ss.breakdown` component. Fixed test-only by
  freezing the global clock to each file's own `now()` in `setUp` (`travelBack` in tearDown); this
  also makes the coupon withheld-state case empty for its REAL reason (incomplete records) rather
  than by accident of the date. **This corrected the earlier read that these were four "genuine
  analytics-panel gaps": they were not — no controller, view, figure or export was touched.**

All 8 verified green together (46 cases) on the integration head `c5d78eeb0`. **FINAL CERTIFICATION
RUN — ALL FOUR GATES GREEN (2026-12-20, head `c5d78eeb0`/`8b9bc8893`, docs-only delta between them):**
- **Unit** — 1 skipped, 11,011 passed, 0 failed, 443,610 assertions, 721s, exit 0.
- **Contract** — 326 passed, 3,298 assertions, 43s, exit 0.
- **Feature** — 23,295 passed, 0 failed, 0 skipped, 331,929 assertions, 4,744s, exit 0 (real `Tests:`
  summary and exit marker present — not a memory-killed run).
- **Outcome-set gate** (`assert-known-test-outcomes.php` over junit+teamcity) — exit 0: *"the observed
  outcome set matches the manifest exactly — 0 declared failures, 0 declared skips, 0 errors, and
  nothing undeclared."* Both declared sets in `.github/known-test-outcomes.json` are empty.

Run whole in the main checkout with nothing merging in and one `php artisan test` process at a time
(the worktree route hit a path-rooted `CitedMethodsExistTest` corpus premise that only resolves in
the primary checkout, so the whole gate was serialised in main instead). **WAVE 09 ENGINEERING
VERIFICATION IS COMPLETE AND EVIDENCE-BACKED.** This is CI-green evidence, not a release decision:
Phase-01 human acceptance, the #120 incident, and the Wave-10 owner gates remain separately tracked
and are not self-executed.

### 1. The ten waves and their schedule

| Wave | Scope (phase) | Reqs | Done | IMPL | VERIFY | →W10 gated | Exit criterion |
|---|---|---|---|---|---|---|---|
| **01** Foundation prerequisites | Phase 01 | 70 | 26 | ~1 (`GAP-840` cache flush) | 3 (`P01-D2/G9/G10`) | ~40 | every open row is either DONE or a dated Wave-10 gate (most already are) |
| **02** Merchant completion | Phase 02 | 114 | 103 | 1 (`P02-B4`) | 1 (`P02-XC-05`) | ~9 | merchant journeys complete; residual is golden-image/API-contract owner gates |
| **03** Commerce | Phase 04 | 55 | 28 | ~6 (`CHAN-001..004`/`P04-CH-01`, `P04-P6-04/05`, `INV-006` shopper slice) | 3 (`P04-FL-02/P2-03/P7-01`) | ~18 | sales-channel family + gateway-refund execution built & tested; money/stock/migration residuals in W10 |
| **04** Premium merchant UX | Phase 2.5 | 52 | 34 | 0 | 1 (`P2.5-F-03`) | ~17 | all premium surfaces built (they are); residual is human visual acceptance |
| **05** Storefront & public ecosystem | Phase 03 | 38 | 23 | storefront gap-backlog (scoping below) | 2 (`P03-C-02/MP-01`) | ~11 | themes/editor/CMS/docs built; residual is human a11y/visual/content gates |
| **06** Marketing & Analytics | Phase 05 | (of 66) | — | ~6 (`P05-02/04/05/09/19/23`, `GAP-227a`) | 3 (`P05-03/17/18`) | rest | analytics metric layer trustworthy & tested; MKT/ANA acceptance in W10 |
| **07** SaaS & Premium Super Admin | Phase 06 | (of 66) | 7 (P05+P06) | `GAP-1045` 2 doors | ~6 (`P06-01/03/04/05`,`SAAS-005`,`CTRL-004`) | rest | operator surfaces built & re-keyed; residual human acceptance |
| **08** Laravel↔Flutter integration | cross-cutting | — | — | the Flutter halves of W02–W07 + `P02-K17`/`GAP-063` ability enforcement | — | — | runs ALONGSIDE each product wave, not after; approved mobile scope only |
| **09** Integrated engineering verification | cross-cutting | — | — | — | **four blocking gates GREEN (2026-12-20, `8b9bc8893`)**; VERIFY rows remain | — | Unit 11,011 + Contract 326 + Feature 23,295 + outcome-gate all green on the integration head; per-wave VERIFY rows (human acceptance) stay in W10 |
| **10** Deferred release readiness | all phases | — | — | — | — | ~139 | **NOT executed here** — human reviews, production ops, owner decisions; a separate register (§4) |

### 2. Critical path and parallel streams

**Critical path (the only substantial NEW build work):** Wave 03 commerce → the **sales-channels
family** (`CHAN-001..004`: catalogue visibility/pricing per channel, two-way sync, conflict
detection, order import) and the **gateway-refund execution path** (`P04-P6-05`/`P6-04`), then Wave 06
the **analytics metric layer** (`P05-02/04/05/09/19/23`: inline-money extraction into the metric
layer, predicate repointing, campaign-management inventory). These are the rows that are both IMPL
and non-trivial; everything else is small or gated.

**Parallelisable now (independent, safe in separate worktrees / agents):**
- Stream A (Laravel commerce): Wave 03 IMPL rows.
- Stream B (Laravel analytics): Wave 06 IMPL rows (ReportController metric layer — note MySQL-only constructs already removed, re-measure).
- Stream C (Flutter parity, Wave 08): the mobile halves of A/B as their doors land.
- Stream D (docs/i18n/governance hygiene): `GAP-642`/`640`/`641` key coverage, citation→symbol conversions, census hardening — zero cross-dependency.
- Stream E (storefront, Wave 05): tenant-scoping of storefront reads (`GAP-233/234/235/238/280`), latent-500 fixes (`GAP-1399/1430/1431/1438`) — verify-first, many reported fixed.

**Serialisation constraints:** one `php artisan test` process per worktree; never merge into a worktree mid-run; integrate to `claude/admiring-goldberg-74e7u4` as fast-forward only.

### 3. The executable backlog (IMPL + VERIFY) — worked in wave order

Each row: `ID | phase | status | what-is-missing | subtasks | deps | repo/surface | effort | acceptance`.
**Verify the live tree first (many are stale / already landed by a lane).**

```
# WAVE 01 (foundation)
GAP-840     | 01 | IMPL   | flush module caches between tests before candidate freeze | add cache flush in test teardown/helper | none | laravel/tests | S | module-dependent tests deterministic
P01-D2      | 01 | VERIFY | idempotency re-assessment across 16 writers (found nothing absent) | re-run assessment, record | none | docs | S | disposition recorded
P01-G9/G10  | 01 | ROSTER GREEN 2026-12-20 (acceptance re-attest stays W10) | re-run MySQL roster + re-attest green at the acceptance commit | **DONE (roster half): full `run-mysql-verifications.sh` on MariaDB 10.11.14 at head `5072e6dc0` = passed 133 / failed 0 / skipped 0, completeness guard fired.** Evidence `docs/development/phase-1/evidence/MYSQL-ROSTER-2026-12-20.md`. The "acceptance commit" re-attest is the human acceptance artifact → W10 | W09 | docs/tests | S | **roster 0-fail on the head (met); acceptance sign-off W10** 

# WAVE 02 (merchant)
P02-B4      | 02 | IMPL   | admin header styling not on design-system tokens | move header to ss-* tokens; contrast RTL/LTR+dark | none | laravel/blade | M | header on DS tokens, contrast AA both dirs
P02-XC-05   | 02 | VERIFY | capability-level claim no route census can establish | drive capability test | none | laravel/tests | S | capability asserted by a driven test

# WAVE 03 (commerce) — CRITICAL PATH
# VERIFIED 2026-12-19: tests/Feature/Commerce = 4932 passed / 0 failed / 88,065 assertions (845s),
#   junit 0 failing testcases — the commerce surface is green on the integration head, no drift.
#   Tree-verified the critical path is BUILT, not unbuilt: CHAN-001..004 (13 app/Support/Channels/
#   classes + MerchantChannelController on 10 routes + 14 suites, 223 passed / 5,581 assertions — all
#   five 04-G obligations; residual is the outward leg against a REAL provider (sandbox) + owner
#   scoping of obligations 1&2 + human acceptance, all W10); P04-P6-05 Stripe refund rail built &
#   driven (more of the ~50 rails need provider creds; execution release-gated by H2, human);
#   P04-P6-04/GAP-261 negative-total clamp already FIXED (re-verified both directions); INV-006
#   shopper pre-order handled by the vendored PreOrder module (not first-party; GAP-182 assessed &
#   built). So Wave 03's residual is sandbox verification + owner/human gates, not autonomous build.
P04-CH-01 / CHAN-001..004 | 04 | IMPL | 4/5 channel obligations: per-channel catalogue visibility+pricing, two-way sync, conflict detection, order import | build each against existing channel services; WooCommerce outbound client (GAP-923) may be net-new; full-stack doors + Flutter | none (own services) | both | XL | each obligation has a tested door + screen; tenant-authz CLEAN; no new money semantics
P04-P6-05   | 04 | IMPL   | gateway-refund execution path (in scope, no sandbox cred needed) | wire execution onto existing refund rails | P04-P6-04 | laravel | L | refund executes through approved rail; H2 still required for release
P04-P6-04   | 04 | IMPL   | promote refund work; GAP-261 negative-total residual | fix negative-total; promote | none | laravel | M | negative-total guarded + tested
INV-006     | 04 | IMPL   | shopper-facing pre-order date storefront slice (merchant half done) | surface promised date on storefront product/cart | none | laravel/storefront | M | date shown; no oversell reader reads it
P04-FL-02   | 04 | VERIFY | shared-writer transition rules (covered by P4-03) | confirm + record | none | docs | S | recorded
P04-P2-03   | 04 | VERIFY | 7/7 pricing questions decided+implemented+tested | re-attest | none | docs | S | re-attested
P04-P7-01   | 04 | VERIFY | per-ungated-verdict dispositions (prose mostly done) | finish prose | none | docs | S | dispositions complete

# WAVE 05 (storefront) — verify-first; many reported fixed
# VERIFIED 2026-12-19: full tests/Feature/{Storefront,Theme,Seo} run = 1283 passed, 2 reds triaged.
#   (1) tests/Feature/Seo/UntranslatedArticleLanguageVersionsTest paired-corpus ratchet drifted
#       75->80 when this session's/batch's Phase 02/03 doc pairs landed out-of-slice — REAL, fixed
#       + integrated (dacd6fa07), re-derived from files (0 unpaired).
#   (2) tests/Feature/Storefront/StorefrontEmptyImageSrcTest premise — CONTAINER ARTIFACT, not a
#       code/test defect: a manual dev symlink public/themes -> ../themes (created Dec 18, gitignored
#       at /public/themes, documented in StorefrontImageSizes.php as `ln -sfn ../themes public/themes`
#       for a local `artisan serve` image-measurement run) made public_path('themes/...') resolve and
#       broke the premise that the asset is root-only. Absent on a clean CI checkout, so CI is green;
#       removed the stray symlink locally (untracked, no commit) and the test passes (5). Committed
#       code/tests untouched. The storefront wave's engineering is built (Group A integrator-promote,
#       Group B/C owner acceptance per PHASE-03-BLOCKED-DISPOSITIONS); this pass confirms it is green.
GAP-233/234/235/238/280 | 03/04 | IMPL | storefront-API reads not scoped to slug-resolved store | drive failing-first (customer+merchant+driver token); scope to slug store; refuse missing ids | none | laravel/storefront | M each | cross-tenant read refused by a driven test
GAP-1399/1430/1431/1438 | 03/05 | VERIFY | latent storefront/report 500s (reported fixed) | reproduce, confirm fix or redo | none | laravel | S each | route green under a test
P03-C-02    | 03 | VERIFY | front-door operator choice (answered; default unchanged) | record | none | docs | S | recorded
P03-MP-01   | 03 | VERIFY | SEO scope item built/dispositioned | re-attest | none | docs | S | re-attested

# WAVE 06 (marketing & analytics)   [tree-verified 2026-12-19 — see corrections]
P05-02(1)   | 05 | DONE   | **CORRECTED 2026-12-20: already built — the row was stale (census-reads-comments).** The `+= (float)` money accumulations are gone from both chart handlers; they read `App\Support\Reports\OrderChartMoneySeries::accumulate()` + `ReportCurrencyNarrowing::forStore()` + `CouponRedemption`, and the only live `+=` in the handlers are item-quantity counts. The `+= (float)` grep hits are all in docblocks recording the extraction ("…by `OrderChartMoneySeries` since `P05-02`(1)"). Pinned by `ChartMoneyAgreesWithTheMetricLayerTest`/`OrderChartMoneyCharacterisationTest`/`OrderReportChartsCoverOneOrderSetTest`/`OrderReportChartsCurrencyTest` (28 passed) and re-attested on MariaDB by `verify-p0502-inline-chart-money-on-mysql` (111 checks, 0 failed, 2026-12-20) | — | — | — | — (no work)
P05-02(2)/P05-04 clause(b)(d), J81, currency-align | 05 | GATED | inclusion rules §9/§10 (D-N36), 5 metrics with no surface (D-N35→owner labels), ranking-rule narrowing (J81), currency-misalignment | — | — | — | W10 owner-decision
P05-04      | 05 | GATED  | **CORRECTED: not IMPL.** Only remaining item is the FLOAT_PRECISION caveat withdrawal, which is the owner's (GAP-287/J24) | — | — | docs | — | W10 owner-decision
P05-05      | 05 | IMPL   | continue ReportController predicate repoint (53 wait on D1/D2 owner — isolate those) | repoint the non-gated predicates | D1/D2 rows→W10 | laravel | M | non-gated predicates repointed+tested
P05-09      | 05 | IMPL   | campaign management: guard module defects, finish inventory | guard + inventory (D-N37 owner clause→W10) | D-N37→W10 | laravel | M | module defects guarded; inventory complete
P05-19      | 05 | IMPL   | one-pass metric tenancy review over 2 wide controllers | tenancy sweep + tests | none | laravel | M | tenancy asserted on both controllers
P05-23      | 05 | MEASUREMENT HALF DONE 2026-12-20 | CI-wiring half still owner-gated | **the real-MySQL measurement half is DONE** — 11 analytics harnesses on MariaDB 10.11.14, 303 checks / 0 failed (evidence file above, `ANALYTICS-MYSQL-ROSTER-2026-12-20.md`); wiring the runner into CI as a service is the owner's CI-MySQL decision → W10 | CI-MySQL owner decision for CI half→W10 | laravel/tests | M | roster runs; 5 measurements recorded
GAP-227(a)  | 05 | DONE   | **CORRECTED: already built** — `MerchantAnalyticsFigures::1849` (ANA-004 orders-by-channel, groupBy order_source). Agent-B "buildable now" was stale | — | — | — | — | — (no work)
P05-03/17/18| 05 | VERIFY — MySQL EVIDENCE DONE 2026-12-20 | MySQL DECIMAL/GROUP-BY evidence RECORDED; chart capture + acceptance residual remain | ran the analytics roster on MariaDB 10.11.14 (strict ONLY_FULL_GROUP_BY): 11 report/analytics harnesses, **303 checks, 0 failed** — dialect equivalence, chart bodies, sales-collection, top-five, dashboard, window-boundary, D-N35, coupon coverage, null-store, P05-02 money. Evidence: `docs/development/phase-5/evidence/ANALYTICS-MYSQL-ROSTER-2026-12-20.md`. Residual: chart CAPTURE (browser) + human acceptance → W10 | env | laravel/tests | S | **MySQL evidence recorded (done); capture+acceptance in W10** 

# WAVE 07 (SaaS & Super Admin)
GAP-1045    | 06 | DONE   | **CORRECTED: already built full-stack** — `merchant-release-notes`+`my-features` admin-API doors (`routes/api.php:736/739`) AND Flutter `release_notes_screen`/`my_features_screen`. Agent-B "2 of 3 doors remaining" was stale | — | — | — | — | — (no work)
P06-01/03/04/05 | 06 | VERIFY (surfaces green 2026-12-20) | re-key / claim-now-false / SUPPORT+CTRL/OPS rows exist | re-attest the keying | none | docs | S | re-attested; the release-notes + maintenance-announcement surfaces pass in the Wave-07 Feature run (926 passed / 0 failed, `tests/Feature/{Saas,Control}` + `DisablePathActorCensusTest` + `tests/Unit/Saas`, 2026-12-20)
SAAS-005    | 06 | ATTESTED 2026-12-20 | reactivation funnel built; residual verification | drive a test | none | laravel/tests | S | **`tests/Feature/Saas/ReactivationFunnelTest` green inside the 926-passed Wave-07 run (2026-12-20)** — funnel asserted
CTRL-004    | 06 | VERIFY — **§3 residual was STALE; no MySQL run owed** | disable-path done; the "MySQL FK-cascade verification remaining" claim is REFUTED by CTRL-004's own traceability row | **no FK-cascade run owed**: all four platform-control migrations create ZERO foreign keys and nothing references those five tables in one (measured), so there is no cascade for MySQL to expose; `DisablePathActorCensusTest` (8 tests / 2,499 assertions, exactly two removers, both availability-only) + `DisablingAvailabilityNeverDeletesDataTest` (9) + `FeatureControlSafeDisableTest` (7) attest the prohibition on SQLite, all green in the 2026-12-20 Wave-07 run. Residual is **human acceptance** (shares the `CTRL-001`/`CTRL-002` screen) → W10 | none | laravel/tests | S | **prohibition attested; FK-cascade not owed (measured); human acceptance W10** 

# WAVE 08 (Flutter integration) — runs alongside W03/W06/W07
P02-K17 / GAP-063 | 02 | OWNER-GATED (corrected 2026-12-20; was mislabelled IMPL) | wire imported-but-inert CheckAbilities ability middleware | **NOT autonomous.** GAP-063's traceability row (re-measured 2026-12-01) is explicit: *"Owner action, not engineering."* The five `createToken` sites already name specific abilities (`['merchant']`, `['storefront']`×3, `['delivery']` — NOT `['*']`), so abilities are RECORDED; CheckAbilities is imported in `routes/api.php` and enforced on NO route. Wiring it would (a) impose a route→ability enforcement matrix that does not exist today — a permission-model change the directive forbids self-executing — and (b) risk a 401 on a path the shipped Flutter app calls, which force-logs-out via THREE code paths (network.dart + profile/category controllers). The lifetime figure needs a production `tokens:inventory` run no container can measure, and the refresh path needs a new `api/admin` route. → W10 owner | token-lifetime + enforcement matrix→W10 | laravel | M | owner decides the enforcement matrix, lifetime figure and refresh path
(+ the Flutter half of every W03/W06/W07 door as it lands)

# DOCS / I18N / GOVERNANCE HYGIENE (Stream D, any wave, zero cross-dependency)
GAP-642           | 02/03 | DONE (verified 2026-12-20) | **CLOSED 2026-12-16 in the register (re-measured at 34, NOT 251 — the stale figure had escalated an owner decision); the first-party key symmetry census is GREEN.** `tests/Unit/Localisation` (incl. `FirstPartyKeysAreDeclaredInBothFilesTest`) = part of 210 passed / 0 failed on the integration head. No residue. | — | — | — | — (no work)
GAP-640/641/643/644/647/648/1189 | 02/03 | OUT OF SCOPE / owner | action-label register / per-locale wording | ja/fr/de button-grammar in vendored JSON are OUT OF APPROVED SCOPE (AR/EN only); native-AR wording is owner acceptance → W10 | native-AR acceptance→W10 | laravel | S each | keys declared both files
GAP-304/327/332/359/1400 | 01 | DONE | convert file:line citations to method/symbol names | completed earlier this session (task #56) | none | docs/laravel | S each | citations are symbols
GAP-1434 + §3.8e 55 files/110 ids | 01 | DONE (verified 2026-12-20) | **FIXED 2026-12-17 in the register; `DocumentationTablesReachTheReaderTest` + `EveryRowSaysWhoOwnsItTest` GREEN** (part of 210 passed / 0 failed). id rows parse. No genuine defect remains. | — | — | — | — (no work)
```

### 4. Wave 10 — DEFERRED release-readiness register (NOT executed; each names its exact gate)

These ~139 requirements have their engineering discharged (or genuinely cannot be built here); the
remaining step is a human/owner/production action. **No row here is self-executed.** Grouped by gate
(IDs from the traceability matrix + gap/remaining-action registers). **An actionable handoff of this
register — owner, scope, evidence base, exact artifact and the action required per gate — is
`WAVE-10-HUMAN-REVIEW-HANDOFF-2026-12-20.md`.**

- **Human security review (H1):** the `.github/SECURITY-DIFF-REVIEW.md` 18-item pack → PR #154.
- **Independent human financial review (H2):** incl. `P04-COD-01`, `P04-P6-03` partial-refund, `GAP-1425/1426`, the `J24` FLOAT_PRECISION withdrawal.
- **Incident #120 / .git+DB dump (never import/access):** `GOV-120`/`P1-SEC-40`, `P02-XC-04`, `P2.5-K-02`, `GAP-091`, `P01-RP-0`.
- **APP_KEY / credential / secret rotation (owner auth + prod):** `GAP-030/050`, `P01-RP-2`, `P01-LEDGER-ORD-09`, `GAP-034/036/040/041/048`.
- **Production reads / restored replica / business facts:** `P04-FIN-03/FIN-04`, `P01-G6/RP-5`, `PRD-005`, `P05-GATE-01`, `P01-LEDGER-*` (~11 read-only operator observations), `GAP-123/124/045/031`.
- **Persistent/production migration:** `P01-D3` (`cod_collection_events`/GATE F), `ORD-008`, `CTRL-001`.
- **Payment-provider sandbox credentials (externally blocked):** `P01-D4/G2/G3/G5/RP-3`, `P04-P5-02` (~42 types), `P2.5-J-02` (Shopify/Woo), `GAP-051/137/011/483/088`.
- **Human visual / linguistic acceptance:** ~30 rows incl. `P02-K15/XC-02`, `P2.5-H-03/H-04/I-02/A-04/F-02`, `P03-A-02/A-04/B-06/D-03/D-07`, `P04-P4-03/P8-02/P9-02/GOV-01`, `P05-06/15/16`, `P05-MKT-ANA` group, `P06-06`, `ADM-001/002`, `SAAS-002/007`, `KYC-001/003`, `OPS-001`, `CTRL-002`, `SUPPORT-002`.
- **Owner product/money/pricing/scope decisions (~65):** e.g. `P01-C1/C2/G4` cutover, `P04-P4-02` (INV-007 J170), `P04-P8-03` (F074/F078), `P04-P9-01` (5 journey names), `PRICE-001` (engine consolidation), `P05-07/08/10/11/13/14/20`, `SAAS-001`, `OPS-003`, `CTRL-003`, `MARKET-001/002/003/005`, `SUPPORT-001/003/004/005`, the field-help coverage targets `P02-D9/I2/I4/I5`, `P03-C-03/C-05` content.
- **CI MySQL service decision:** `P05-03`(CI half)/`P05-GATE-01`/`GAP-151`.
- **Owner-approved deferred (later phase / nothing owed now):** `P2.5-I-03/I-04/J-01/J-03/J-04`, `GOV-137`, `P05-22`.

Wave 10 is maintained as the standing deferred register; when the owner clears a gate, the row moves
to the relevant product wave.

### 5. Progress reporting contract

Report against this roadmap: overall requirement completion (221/394 + 18 recovered), current wave,
rows completed this checkpoint, rows remaining in the current wave, blocked (Wave-10) rows touched,
and the next executable `IMPL`/`VERIFY` row — never merely commit/endpoint/file/test counts, and
never ask which row to pick while an executable one remains.

---

## Historical completion evidence (preserved)

*Everything below is the record of the prior opportunistic queue (the "standing priority order"
table, session logs and continuation points). It is kept verbatim as completion evidence and is
**no longer the governing execution strategy** — the "## COMPLETION ROADMAP" above governs. Commit
hashes, DONE rows and the 54 shipped doors/screens recorded here remain the authoritative record of
what was built.*

### Owner directive 2026-12-17 (expanded) — standing priority order

The owner widened the mandate: do not stop at any single read-door, and do not spend another
extended cycle exclusively on T07. Execute independent tasks across all Master Plan phases in
parallel where safe. **Do not limit implementation to GET endpoints / read-only screens** — where
the approved plan requires management functionality, deliver the complete authorised journey (list,
details, create, edit, delete/deactivate, validation, authorisation, error handling, Laravel+Flutter
parity where required), reusing existing business rules and services. Financially-related
engineering is authorised within previously-approved owner decisions; H2 remains mandatory for
release but does not block approved implementation and automated testing. Loop every batch:
TEST → COMMIT → PUSH → UPDATE TASKS → NEXT.

| # | Priority | Status | Notes |
|---|----------|--------|-------|
| 1 | Fix the two existing Flutter `fixed_header` test failures without weakening assertions | **DONE** | Root cause was NOT the body header/list shape (already repaired) but a horizontal app-bar overflow: the order screen is the first `simpleAppBar` caller with both a `new_order` label pill AND three `actions` icons (ORD-009/RET-002/ANA-002), and at text scale 2.0 on 320dp the pill+icons were 3.4dp wider than the row. Fix made the label pill `Flexible` (loose, ellipsizing) in `common_appbar_widget.dart` so it yields width as a last resort; title `Expanded` still ellipsizes first; the other 27 callers unchanged at natural width. Repo B `d5211ae`. No assertion changed. Full `flutter test` = **3530 passed / 80 skipped / 0 failed** (count rose by exactly the 2 formerly-failing cases); a11y+ui 884 green; analyze clean |
| 2 | Warehouse + inventory WRITE-operation parity (full CRUD journeys) | **DONE** | **Warehouse-PLACE CRUD delivered full-stack** this session (`INV-001` write half): `WarehouseApiController::storePlace` (`POST warehouses`), `updatePlace` (`POST warehouses/{warehouse}`, rename), `destroyPlace` (`DELETE warehouses/{warehouse}`) — twins of the web `WarehouseController` store/update/destroy, both onto the shared `WarehouseInventory` service (`createWarehouse`/`updateWarehouse`/`deleteWarehouse`, first-warehouse auto-default, default-while-others lock). Flutter add/edit/remove on `warehouse_screen.dart`: app-bar add action, per-card edit+remove row, `_PlaceForm` bottom sheet (name/code/address/priority + active/make-default switches, local validation), confirm-then-remove dialog, re-reads stock after a remove moves allocations. The stock ALLOCATE/TRANSFER and stocktake/adjustment write doors shipped earlier (`INV-001`/`INV-003`); this closes the remaining PLACE (warehouse-record) CRUD. Admin-API WRITE convention: `AdminApiStore::forPrincipal` ownership (operator-first, else own tenant, else refused 200 `{status:0}`), `WarehouseController::permits` on `Manage Products`, target id from the ROUTE param only (`strictInt`+`ownsWarehouse`, never body), NEVER 401. `Warehouse` is in no `scoped_models` list so explicit `->where('store_id',…)`+`ownsWarehouse` is the whole tenancy control; NO money travels. tenant-authz-reviewer CLEAN on all six questions. Doors latent in production until the migration lands (`available()` arm). `WarehousePlaceWriteDoorTest` (17 cases) + verdict census entry + `WarehouseApiDoorTest`/`WarehouseApiWriteDoorTest` premises re-narrowed + `Inv001WarehouseApiContractTest` (+3 cases); server manifest 257→258, flutter 135→136 (`warehousePlaceUrl`), count+hash+changelog + `PHASE-02-WEB-FLUTTER-PARITY.md` §2 (135→136) reconciled. Full `flutter test` 3530 passed/80 skipped; repo A Contract 292 passed; ApiContract Unit 19 passed; both census gates green |
| 3 | Tax-management WRITE operations (class + method CRUD) | **DONE** | **Tax-METHOD (rate) CRUD delivered full-stack** this session: `DashboardController::AddTaxMethod`/`UpdateTaxMethod`/`DeleteTaxMethod` write doors (repo A `0af02a8fb`, 14 door cases + verdict census + manifests) and the Flutter create/edit/delete rate form on the existing tax-rates screen (repo B this session). The read door now round-trips `country_id`/`state_id`/`city_id` so an edit cannot silently reset a regional rate to "everywhere" (money-path data loss). Doors reuse the admin-API WRITE convention (`resolveOwnedStore`, `callerMayActInStore`, F263 `tax_id`-through-store, AUD-4 jurisdiction); `Tax`/`TaxMethod` unscoped so explicit `store_id` + ownership is the whole tenancy control; tenant-authz-reviewer CLEAN on the write doors and the read-door id addition. **Region PICKER DELIVERED** (TAX-RATES(b), this session, repo B `fc42c89` + repo A `5d75c267a`): the tax-method form now offers a country→state→city picker (seeded on edit from the rate's stored ids, reset top-down on parent change, an "Anywhere/Any" sentinel), so a rate's jurisdiction can be SET in-app, not just preserved. Client-only — the three geo READ doors and the write doors already enforce AUD-4 + F263 server-side; new `geo_region_model`/`geo_repository`, flutter manifest 140→142 (+getCountries/getCities) / fragments 20→21 (+countryQuery), server routes unchanged (doors pre-existed), parity §2 reconciled to 142/141/1, full `flutter test` green. **Tax CLASS CRUD is ALSO already delivered full-stack** (base_api `addTaxUrl`/`updateTaxUrl`/`deleteTaxUrl` + the Flutter `tax_screen`/`add_tax_bottomsheet`/`tax_controller`, with the `addtax`/`updatetax`/`deletetax` admin-API doors), so the whole tax-management workflow (classes + methods/rates + region picker) is complete on both surfaces — this row is effectively DONE; an earlier "tax CLASS CRUD remains" note here was stale |
| 4 | Remaining approved pricing / shipping / commerce functionality | **IN_PROGRESS** | **PRICE-002 WRITE delivered full-stack** this session: `PriceListApiController::store`/`update`/`destroy` (`POST api/admin/price-lists`, `POST`/`DELETE api/admin/price-lists/{priceList}`) reuse the web `PriceListController`'s own store-scoped `PriceListDirectory::create/update/delete` and its product/segment/market ownership checks; the Flutter price-list screen gained add (product picker + market picker), re-price/edit and remove, reusing the existing `ProductPickerBottomSheet` and `StoreMarketController`. The money rules are carried verbatim: `unit_price` rounded to 2 dp before storing, and `market_id` read with `has()` so a present-but-empty value clears the market and an absent key leaves it. Target row id from the ROUTE only; `price_lists` unscoped so the writer's `where('store_id')` is the whole tenancy control; NEVER 401. Customer-segment targeting stays on web (no segment catalogue on the admin API), so an app-created row is every-customer — stated, not faked. `PriceListApiWriteDoorTest` (20 cases) + verdict census entry (`price-lists/{priceList}`, create-POST note on `price-lists`) + `PriceListApiContractTest` (+3 write cases); server manifest 258→259, flutter 136→137 (`priceListRowUrl`), count+hash+changelog + parity §2 (136→137) updated; tenant-authz-reviewer run before commit. Repo B full `flutter test` 3530 passed/80 skipped; repo A Contract 295 passed; ApiContract Unit 19 passed; both census gates green. **RET-02 WRITE also delivered full-stack** this session: `ReturnPolicyApiController::update` (`POST api/admin/return-policy`) mirrors the web Refund-tab twin (`ReturnPolicySettingController::update`, Owner Decision 10) — same store-UNAWARE `StoreSettingsAccess::permits()` gate checked FIRST, same `integer|min:0|max:365` validator (expressed as a parse: `invalid_window` on absent/non-integer/decimal/negative/over-ceiling, 0 and 365 storable), same `Setting::updateOrCreate` keyed on `(name, store_id)` the one authority `ReturnWindowPolicy::configuredDaysFor` reads back; store from `AdminApiStore::forPrincipal` (query only — a body `store_id` writes nothing), NEVER a body id, NEVER 401; success answers the read envelope with `outcome: saved`. The Flutter return-policy screen gained an edit form (number field, local 0..max validation, save/cancel, server-sentence flash) reusing the read screen; `index()` refactored onto a shared `policyPayload()` (behaviour-preserving). `ReturnPolicyApiWriteDoorTest` (20 cases) + the shared `return-policy` verdict-census entry extended for the POST + `Ret02ReturnPolicyApiContractTest` (+3 write cases) + Flutter `return_policy_write_test` (4 cases). Manifests UNCHANGED (259/137 — the write shares the deduped path and the existing `returnPolicyUrl`), so no parity-doc edit. SHARES path+verb precedent with price-lists/stock-holds/warehouses. **INV-006 WRITE also delivered full-stack** this session: `BackorderPolicyApiController::storeDefault`/`promise` (`POST api/admin/backorder-policy/default`, `POST api/admin/backorder-policy/products/{product}/promise`) reuse the web twin's own `Edit Products`-gated `BackorderPromises::rememberDefault`/`rememberPromise` whole — the store default applies to future products only (no existing `stock_order_status` touched) and a promised date is information not permission (neither oversell reader reads it), so NOT the stock-rule change CLAUDE.md §2 reserves to the owner. Store from `AdminApiStore::forPrincipal` (query only — a body `store_id` writes nothing); the product id is the ROUTE param (`whereNumber`), never a body key, and `rememberPromise` re-checks the product's store (foreign→`product_not_in_store`, unknown→`unknown_product`); operator-first `Edit Products` gate; NEVER 401. `index()` refactored onto shared `resolve()`/`policyPayload()`/`saved()` (behaviour-preserving). The Flutter backorder screen gained a choice selector (store default, `RadioGroup`) and a per-product date picker (set/clear), reusing the existing controller/repository/screen. `BackorderPolicyApiWriteDoorTest` (19 cases) + TWO verdict-census entries (`backorder-policy/default`, `backorder-policy/products/{product}/promise`) + `BackorderPolicyApiContractTest` (+4 write cases) + Flutter `backorder_policy_write_test` (6 cases). Server manifest 259→261 (two NEW paths), flutter 137→139 (`backorderPolicyDefaultUrl`, `backorderPolicyPromiseUrl` — the promise carries a `{product}` placeholder resolved via `.replaceFirst`, the `membership_tier` idiom); ApiContract count+hash+changelog + parity §2 (137→139) updated; repo B `endpoint_contract_test` count 136→138 + mirror + client-endpoints.json; tenant-authz-reviewer CLEAN on all seven points (one low/theoretical product-id existence oracle, reused verbatim from the web twin, no change needed). **CHAN write is OUT** — writes stay behind `OperatorCatalogueWrite` (owner decision F206). **SHIP-ZONES write is deferred** — the web twin has no reusable service and its `shipping_zones.shipping_method` CSV is polymorphic (create writes method NAMES, edit writes IDs; the read door reads IDs), so a faithful write door would create rows the read door renders empty; "fixing" it would invent a business rule (re-confirmed 2026-12-18, not reversed). **ORD-005 note-EDIT WRITE delivered full-stack** this session: `Api\DashboardController::UpdateOrderNote` (`POST api/admin/orders/notes/update`), the EDIT twin of the existing create/delete note doors (the app could add and remove a note but not correct one, so a typo in a `to_customer` note meant delete + re-post, changing the timestamp and re-showing it to the shopper). Reproduces `OrderNotePolicy::update()` whole: author-only (the operator INCLUDED — the cross-store hatch does not extend to rewriting a merchant's words), both `Create` AND `Delete Order Note` (each its own `callerMayActInStore` `allowsAny` call; owner short-circuits both), a generated note (`created_by` NULL) uneditable, the note the caller's resolved store's. Only the `notes` text column is written — `note_type`/`order_id`/`store_id`/`created_by` are NOT accepted, so a private note cannot be silently disclosed by an edit. Store from the body via `resolveOwnedStore` (the sibling convention), note id from the body but looked up with the store predicate; every denial 403 (never 401). The Flutter order-detail screen gained a per-note edit affordance (text-only bottom sheet, `save` gated on `isUpdatingOrderNote`) beside the existing delete; `editOrderNoteUrl` endpoint, `order_repository.updateNote`, `OrderController.updateOrderNote`, 3 en/ar keys. `OrderNoteAuthorizationTest` (+8 API edit cases incl. operator-own-note admit) + `AdminApiRouteBehaviouralCensus4Test` behavioural case (verdict gate satisfied, no verdict entry) + repo B `order_note_update_write_test` (3 cases). Server manifest 261→262 (one new path), flutter 139→140 (`editOrderNoteUrl`, a plain endpoint — store rides the body, so `fragments` unmoved); ApiContract count+hash+changelog + parity §2 (139→140); repo B `endpoint_contract_test` count 138→139 + mirror + client-endpoints.json. tenant-authz-reviewer CLEAN on all six points (author asymmetry, no oracle, 403-never-401, route unshadowed, owner short-circuit confirmed as the established GAP-142 convention). NO money travels (a note is free text). **Next P4 slice:** P4's clean WRITE parity is now largely delivered (PRICE-002, RET-02, INV-006, TAX, ORD-005) with SHIP-ZONES and CHAN soundly out; the remaining commerce writes touch money/stock (owner-gated) — so the next unblocked slice is a P5 premium-surface or another no-money order-management write |
| 5 | Premium merchant + Super Admin interface (T04/T11) | **IN_PROGRESS** | Phase 2.5 merchant scope is engineering-REACHED (closure report 2026-11-10); remaining P5 work is the waves-4+ polish worklist and Super Admin (T11). **Shell hygiene slice delivered this session (P2.5-WAVE-4, super-admin footer):** `partision/footer.blade.php` — the footer of the SUPER-ADMIN layout (`layouts/main.blade.php:62`, the nine operator screens) — still shipped the vendored WorkDo demo copyright line (a frozen year + a demo author) and four inert `href="javascript:"` links, visible on every operator screen while the merchant footer (`footerlink.blade.php`) had already been de-branded. Rewritten to the one-brand pattern footerlink/guest already use: the operator's own `footer_text` setting when set, else `config('platform.brand_name')`, with a `&copy;` only when the custom text carries none; the load-bearing `store-syria-nav.js` tail (P2-01-11) preserved verbatim. Source ratchet `SuperAdminFooterBrandTest` (6 cases: vendor-text absent, no dead `javascript:` links, brand fallback, footer_text honoured, layout-include premise, markup+nav-tail anti-vacuity); pre-fix run failed 4/6 on the real defect assertions (the bite). Pure presentational branding — no auth/tenancy/route/order/payment/request-id — so no tenant-authz review needed. The worklist's sibling finding (`footerlink.blade.php:16` E-CommerceGo fallback) is already-fixed/STALE (now `config('app.name','Store Syria')`, documented D-40 rationale) — left as is. Blade compiles (`BladeViewsCompileTest`), shell suite green (20 passed incl. `MerchantFooterBrandTest`/`MerchantShellDesignSystemTest`/`SlotLayoutViewsRenderTest`). **Super-admin head 404 slice also delivered this session (P2.5-WAVE-4):** `partision/head.blade.php` (the `<head>` of the super-admin layout, `layouts/main.blade.php:9`) requested `asset('css/custome.css')` — a misspelling; `public/css/custome.css` does not exist, so every operator page fired a 404 and loaded none of the overrides, while the real sheet `public/css/custom.css` (which the merchant head loads in every branch) never reached an operator screen. Corrected to `css/custom.css`; ratchet `SuperAdminHeadStylesheetTest` (3 cases, two file-existence premises + layout-include premise) so it cannot pass by naming another missing path; pre-fix run failed on the 404 assertion (the bite); Blade compiles. **Reachability note:** `layouts/includes/alerts.blade.php` (the misspelled `'Falied!'` toast) has NO includer anywhere in `resources/views`/`packages` and no `@push`/`@stack` — a dead orphaned partial (confirms the worklist's refutation), so it is a deletion decision, not a design edit; left untouched. **Next P5 slice:** the super-admin head's stylesheet MATRIX (lines 53-64 still emit `<link href="" id="main-style-link">` in the `@else`, and RTL-light loads `style-rtl.css` without the base `style.css`) — adopt the merchant head's proven four-branch matrix, but that changes which sheet paints each RTL/dark combination so it needs a four-combination render. **RENDER-GATE reached (2026-12-18):** the remaining WAVE-4+ premium findings all share one shape — high blast radius (every screen) and a correctness claim (contrast, which stylesheet paints, a JS consent-modal that must still run) that a source ratchet cannot establish and only a four-combination render can. Measured this session: the live harness (`docs/development/phase-2.5/tools/serve-dev.sh`) needs the **gitignored `database/p2dev.sqlite` fixture, which is ABSENT** in this container; rebuilding it is the documented fragile path (`database/seed-p2dev.php` → cache clear → interaction seeders → delete the two preview-owner rows → `grant-dev-harness-permissions.sh`), with multiple recorded multi-hour incidents and a suite-run footgun that empties the fixture. Concrete render-gated findings queued: (1) cookie_consent.blade.php i18n — `current_lang: 'en'` hard-coded with an English-only language object and ~12 hard-coded UI labels, so the consent modal is English on an Arabic admin (plus a dead first `<script>` block of placeholder scaffolding at lines 7-47); fixing it adds keys that must satisfy `FirstPartyKeysAreDeclaredInBothFilesTest`/`EnglishValueInventoryRatchetTest` and must keep the JS object shape valid (node --check the compiled output); (2) the head stylesheet matrix above; (3) the WAVE-4 contrast findings (`global-pagination.blade.php` pager fill ~1.28:1 in dark; the `custom-color.css` focus-ring rgb at :91 and 4%-magenta tint at :226; the `custom.css` `#922c88` sites). **RENDER HARNESS REBUILT THIS SESSION (2026-12-18):** `database/p2dev.sqlite` recreated from `database/seed-p2dev.php` via `artisan tinker` (merchant=2, store=1, products=32, orders=7, notes=56, + operator/platform rows), preview-owner rows cleared, `grant-dev-harness-permissions.sh` run (14/14 permissions), and `serve-dev.sh` brought up on **PORT=8947** (not the default 8899 — the documented collision trap); `render-matrix.cjs` smoke-tested green on `/dashboard` in all four combinations (premises ok, dark theme really applied). **With the harness up, the first magenta site was fixed and LIVE-verified:** the active/hover sidebar-item glow (`custom-color.css` active-item rule) was frozen at the WorkDo pre-rebrand magenta `rgba(146,44,136,0.3)` on every merchant screen while the item background correctly uses the store's `--color-customColor` (which may be a gradient, so it cannot feed an rgba) — replaced with the design system's hueless, dark-mode-aware `var(--ss-shadow-md)`. Ratchet `SidebarActiveItemGlowIsBrandNeutralTest` (4 cases, DS-token + store-colour-background premises); pre-fix 2/4 red; a Playwright computed-style probe against the running server reads the active item's `box-shadow` as the DS neutral elevation (`rgba(0,0,0,0.45)...`) with the background still the store blue `rgb(51,93,168)` — no magenta. The button FOCUS RING was then also retired, and live verification earned its keep: custom-color.css declared the ring in TWO blocks (`.btn-outline-primary` `146,44,136` and `.btn-primary` `162,76,154`, both pre-rebrand), and after fixing only the first a Playwright computed-style probe read a real `.btn-primary` ring as `162,76,154` — so the second block, the one that paints the primary CTA, was still off-brand. Both now carry the DS logo blue `--ss-blue-600 = #335da8 = rgb(51,93,168)`; `MerchantButtonFocusRingIsBrandTest` asserts EVERY `--bs-btn-focus-shadow-rgb` in the sheet is that value (not just "magenta absent"), and the live probe now reads `51,93,168`. The remaining magenta findings were then CLOSED or REFUTED this session (2026-12-18, harness still up on :8947). **(a) code-block stripe FIXED** — `custom-color.css:226` tinted Prism code blocks with `rgba(146,44,136,0.04)` (4% pre-rebrand magenta) on every merchant screen; this is a decorative element (like the glow) and the store colour cannot feed an alpha stop, so it became a hueless `rgba(0,0,0,0.04)` at the same alpha. Ratchet `MerchantCodeBlockStripeIsBrandNeutralTest` (4 cases incl. a DURABLE whole-sheet census that strips CSS comments then asserts no declaration carries the magenta in either spelling); pre-fix 2/4 red (the bite). A 4%-alpha change is imperceptible so a source ratchet is the guard, no render needed. Commit `b8e4720fa`. **(b) `custom.css` `#922c88` sites REFUTED** — all 12 are scoped to `body.theme-7`, one of ten WorkDo colour PRESETS (theme-1 `#EF9F44`, theme-4 `#145388`, theme-7 `#922c88`, …), each defining its own identity colour; the brand/default surface is `body.custom-color`, which already uses `var(--color-customColor)`. Rewriting theme-7's magenta to brand blue would destroy a user-selectable preset (and collide it with theme-4's blue), a material change to a WorkDo feature — OUT OF SCOPE, left untouched. **(c) dark-mode pager fill FIXED (render-verified)** — the queued "~1.28:1 pager fill" re-measured LIVE on `/order` in dark mode: the active page pill's white label is 6.418:1 on the brand fill (fine), but the pill's FILL-vs-page boundary is only 2.221:1 (< WCAG 1.4.11's 3:1) because the dark-ish store colour blends into the dark page. Store-colour-independent fix: a hueless neutral ring (`box-shadow 0 0 0 1px var(--ss-grey-400)`, no layout shift), dark-mode only, which clears 3:1 on both dark page grounds (4.221:1 / 4.673:1). Carried in BOTH `custom.css` and `rtl-custom.css` — the RTL sheet replaces custom.css in RTL, and a live probe proved a single copy left Arabic dark mode borderless. Ratchet `MerchantActivePagerPillHasDarkRingTest` (6 cases, both sheets via data provider); pre-fix red; live probe reads ring 4.221:1 in dark-en AND dark-ar. Commit `815eca048`. `tests/Unit/Ui` green (2784 passed). **COOKIE-CONSENT MODAL LOCALISED (render-verified, commit `b6efe39b7`)** — `layouts/cookie_consent.blade.php` (merchant shell + guest + landing/marketplace) pinned `current_lang: 'en'` with an English-only label map and carried a dead first `<script>` of placeholder scaffolding; an Arabic admin saw an English consent banner. Now keys its single `languages` entry on `app()->getLocale()` with `current_lang` the same value, every label through `__()` (JSON-encoded via `@json`, which also fixes the apostrophe-breaks-the-JS-string hazard on the operator's cookie text). 7 new labels declared in both `en.json`/`ar.json` with real Arabic. ALSO closed a pre-existing gap: `'Order note updated successfully.'` from the earlier ORD-005(c) door had no translation (flagged by `FirstPartyKeysAreDeclaredInBothFiles` + `RefusalReasonsAreTranslated`, a census outside that slice's set — Arabic merchants saw the English toast) — declared in both files. Ratchet `CookieConsentModalIsLocalisedTest` (5 cases); `tests/Unit/Localisation` green (202); `BladeViewsCompileTest` green; compiled `<script>` parses in both locales; LIVE the Arabic session shows the modal with Arabic buttons (قبول الكل / رفض الكل / دعني أختار). Hit and recorded the CLAUDE.md Blade trap (an `@json` inside a JS `//` comment compiled to PHP). **SUPER-ADMIN HEAD THEME MATRIX FIXED (commit `0e92228e5`)** — `partision/head.blade.php`'s `@else` emitted `<link href="" id="main-style-link">` (empty href → browser loads the HTML page as a stylesheet) whenever RTL or dark was on, and RTL-light loaded only the additive `style-rtl.css` with no base `style.css`. Replaced with the merchant head's proven mutually-exclusive four-branch matrix: exactly one `#main-style-link`, always a complete variant (`rtl-style-dark.css`/`style-dark.css`/`style-rtl.css`/`style.css`). Ratchet `SuperAdminHeadStylesheetMatrixTest` (4 cases); rendered all four combos — each emits one `#main-style-link` at the right file, none empty. **SIX safely-source-verifiable + render-verified P5 shell-hygiene fixes delivered this session (super-admin footer de-brand, head 404, code-block stripe, dark pager ring, cookie-consent i18n, head theme matrix); glow + focus-ring earlier. ALL queued render-gated P5 shell-hygiene sub-slices are now CLOSED or REFUTED.** The remaining P5 scope is Super Admin premium surfaces (T11 beyond the KYC-roster and footer/head already done) and any further waves-4+ polish findings — next session continues there. P6 docs are at full EN/AR parity (76=76) with shipped features documented; P7 write halves (loyalty config, recovery-queue actions) are owner-gated business-rule/money changes. |
| 6 | Storefront themes / visual editor / official website / docs center (T05/T06) | TODO | continue bilingual article pairs + storefront journeys |
| 7 | Marketing / Analytics / SaaS workstreams (T08/T09/T10) | TODO | continue read/write halves per family |

---

## CONTINUATION POINT — 2026-12-19 (resume here)

This session shipped full-stack and integrated to goldberg: segment create/delete, segment member
management, referral read door, marketing-campaigns list; confirmed tax CRUD complete; persisted
Continuous Execution Mode to CLAUDE.md §2. Both repos clean, heads == goldberg. Priority rows #1–#4
are DONE; the customer-segment workflow and the three marketing READ surfaces (loyalty, referral,
campaigns) are whole on the phone.

**UPDATE (2026-12-19, continuous run, both repos integrated to goldberg):**
- **Membership-tiers Documentation Center article pair** (EN+AR, `07-customers/04-membership-tiers.md`)
  — shipped-but-undocumented feature. Docs corpus suite 982 passed. Laravel `2426473dc`.
- **ANA-003 custom report DEFINITIONS, full-stack** — the admin-API twin of the web
  `analytics/reports` journey (GET list + vocabulary, POST save/replace, DELETE by name), reusing
  `CustomReportDefinition`/`CustomReportDefinitions`; metadata only, no money/PII; gate
  `ReportAccess::permits(..,'Manage Reports')`, store from principal. Flutter: model/repo/controller
  + list-and-build-sheet-and-delete screen, reached from the Settings hub. Tenant-authz reviewed
  CLEAN. Tests: door (15), contract (4); verdict-coverage gate extended with the ANA-003 path plus
  **five earlier marketing doors** (MKT-004 segment destroy/members, MKT-005 referral, MKT-camp
  campaigns) that had merged past that out-of-slice gate. Manifests regenerated + pins updated.
  Laravel `783fe5706`, Flutter `f3a0efb`.
- Phase 2.5 premium recomposition confirmed COMPLETE (every `superadmin/` + `platform/` register
  measured at raw-bootstrap ≈ 0); the earlier `grep -L store-syria-ds` instrument was the
  one-spelling trap (the DS classes are `ss-*` and the stylesheet is in the layout). No recompose
  rows remain.
- **ANA-003 run door — the JOURNEY COMPLETION (build → run → see results).** `GET
  api/admin/analytics-custom-report-run?report=<name>` runs a saved definition through
  `CustomReportRun::compute` (the SAME computation the web screen and export run). THE ONE door of
  this family that carries money, as a server-composed STRING never a float (counts as ints);
  columns/rows/totals + partial-bucket flag + caveats/notes/population, rendered in the request's
  language. Flutter: tapping a saved report opens a result-table sheet. Tenant-authz reviewed CLEAN.
  Door test +5, contract test +2; verdict gate + manifests + pins updated. Laravel `94db86d83`,
  Flutter `38488f2`. **ANA-003 is now a complete approved journey on the phone.**
- **STAFF-001 store-staff roster — full-stack, and a REAL SECURITY DEFECT CAUGHT BY THE REVIEW.**
  `GET api/admin/store-staff` lists the merchant's own team (name + role names + type + status,
  NO contact PII); Flutter "My team" screen from the Settings hub. The mandatory tenant-authz review
  found the first draft admitted the PLATFORM OPERATOR: `super admin` holds `Manage User` via
  `Utility.php` seeding, so the permission limb let them in, and `AdminApiStore`'s unscoped operator
  branch then exposed any tenant's owner-admin row by `?store_id=` (the `created_by = 1`
  anti-pattern). Fixed by refusing the operator up front (`UserPolicy::isOperator`); the door test
  was hardened to seed the operator WITH `Manage User` + a store so it fails without the guard
  (verified red on revert). This is the review discipline working as intended — a false-green fixture
  hid the defect until the review. Laravel `3774f64e5`, Flutter `65a5289`. **Staff WRITES (invite,
  role assignment, enable login) are NOT done and should be ESCALATED, not self-executed** — they are
  exactly the role/user-creation surface the demotion-to-1 account-takeover history makes sensitive.
- **Two more Documentation Center pairs** (Phase 03, zero-risk, corpus suite green): order **exchanges**
  (RET-003/004/J41 — swap a delivered item; the original order is never reopened; price difference via
  real rails) and **picking/packing/dispatch** (ORD-008 fulfilment stages + INV-008 recorded shipments
  — the two-track model, documents/label/invoice/barcode, parcels as independent records, the
  "waiting to go out" view). Both written from the handlers, not invented. Laravel `2400f18cd`,
  `f2f8c37fa`. Docs gaps are now thin (reserved-stock sub-feature is the main one left; most probes
  return false positives from one-spelling matching).
- **ROLE-001 store-roles roster — full-stack.** `GET api/admin/store-roles` lists the tenant's roles
  with the permission names each grants (companion to STAFF-001: who is on the team vs what each role
  may do). READ ONLY, NO PII. Same operator-safe discipline as STAFF-001 (operator refused up front
  via `UserPolicy::isOperator`; `super admin` role excluded by name; scoped `created_by =
  creatorId()`). Tenant-authz reviewed CLEAN. Flutter "Roles & permissions" screen from Settings hub.
  Laravel `6cb713afd`, Flutter `134fcd8`. **The team-and-permissions picture is now complete on the
  phone (STAFF-001 roster + ROLE-001 permissions), both READ ONLY — writes stay escalated.**

**Next candidate batch (verify each is still unblocked before starting; none needs an owner gate):**

1. **MKT-overview (read, full-stack).** `GET api/admin/marketing-overview` — the marketing hub KPI
   tiles (`MarketingOverviewController::index` via `MarketingSection`), gate `Manage Marketing`
   operator-first no-owner-pass, the loyalty/referral door shape. Flutter hub screen. No money/PII.
2. **Phase 2.5 premium recomposition (web, breadth).** Recompose a named unstyled merchant/operator
   Blade screen onto `store-syria-ds.css` + the premium tile grid, the pattern of T04 P2.5-F-02
   (`warehouses/index`) and T11 P06-06 (KYC roster). Verify with the contrast/semantics censuses
   **APP_DEBUG off**, RTL/LTR + dark/light. Pick from `docs/development/phase-2.5/`'s unverified rows.
3. **Phase 03 storefront / docs.** Another bilingual AR+EN docs article pair (`DocumentationCorpusLinkTest`
   governs) or a storefront journey from `PHASE-03-M2-PREMIUM-STOREFRONTS.md`.
4. **ANA (analytics) read parity.** A merchant-facing report/filter surface from T09's "Next" note,
   no internal counters, no money beyond server-composed strings.

**Known-blocked (record, do NOT work — owner/human gates):** P01-SEC-13 (migration window + APP_KEY
rotation, `GAP-050`/`GAP-030`), partial-refund mutation (`GAP-139`), eSewa failure callback
(`GAP-282`, owner URI decision), conversion-basis (`GAP-155` `D-N32`), LandingPage 37 routes
(`GAP-319` owner `J22`), payment-gateway enrolment (`GAP-011`, needs sandbox credentials), and every
row marked OWNER DECISION / OWNER-APPROVED DEFERRED in `MASTER-PLAN-GAP-REGISTER.md`. Human
security/financial review, acceptance and production ops stay deferred.

---

## Session log — 2026-12-18 integration + stabilization

Resumed under the permanent autonomous directive (CLAUDE.md §2 extension). Non-feature work this
session, recorded for continuity:

- **Integration (both repos).** `claude/admiring-goldberg-74e7u4` fast-forwarded to
  `claude/focused-shannon-23zfkl`'s head — repo A to `c74dc4289`, repo B to `3d0cb19af` — after
  verifying strict-ancestor (`git merge-base --is-ancestor`). Non-destructive; no force-push, no
  history rewrite, no merge to `main`. Both branches now carry the full warehouse/price-list/
  backorder/return-policy/order-note write-door batch and the P5 shell-hygiene sweep.
- **Six out-of-slice census reds fixed** on the integrated head (the CLAUDE.md §3 hazard — censuses
  outside a slice's own test set). Each extended/corrected the census; none weakened: `Phase05`
  bilingual-appearance gate (declared the `ANA-SUMMARY` API door as a metric reader, `b38a34212`);
  then `ClaudeConfigurationTest` (CLAUDE.md over its 310-line ceiling — the §2.1 policy folded into
  §2, file back to 308, ceiling not raised), `Ord004Ord005OrderEditContractTest` (note-edit API
  half now built → repointed to a positive ratchet), `ConsentLedgerCensusTest`
  (`RecoveryQueueApiController` added to `GATE_MODE_READERS`), `ProductLineKeySpellingCensusTest`
  (`product_id` 222→228, `variant_id` 106→111 re-measured in both quoting files),
  `ContextualHelpTest` (CHAN-001 article mapped onto the `channels` help surface) — all in
  `c74dc4289`.
- **Both blocking gates green on `c74dc4289`:** Unit 10,973 passed / 1 skipped / 0 failed
  (441,481 assertions), Contract 302 passed. Flutter `pub get --enforce-lockfile` clean.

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
| T03 | Phase 02 merchant functionality residuals | both | TODO (scoped: E14 cancel-door stock-restore census) |
| T04 | Phase 2.5 premium experience | both | DONE (P2.5-F-02 warehouses/index premium tile-grid recompose) |
| T05 | Phase 03 storefront | web | DONE (CUST-005 no-script review + question submission) |
| T06 | Official website + bilingual docs center | web | DONE (P03-D-02 bilingual article pair) |
| T07 | Phase 04 commerce residuals | both | IN_PROGRESS (PRICE-006, INV-006 backorder-policy, PRICE-002 price-lists/store-markets, INV-009 stock-levels, INV-003 stock-history, ORD-009 follow-up centre, RET-02 return-policy, CHAN-001 sales-channels, TAX-RATES tax classes+rates all full-stack; next: another INV/PRICE read-door or a warehouse WRITE surface's parity) |
| T08 | Phase 05 marketing | both | DONE (MKT-007 recovery-queue full-stack) |
| T09 | Phase 05 analytics | both | **DONE** (ANA-002 order-status full-stack) |
| T10 | Phase 06 SaaS | both | DONE (SAAS-001 subscription-invoices full-stack) |
| T11 | Phase 06 premium super admin | web | DONE (P06-06 verification-queue register recompose) |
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
| T02a | — | 2.5 | `MaterialStateProperty`→`WidgetStateProperty` and other pure type/namespace renames with identical semantics | app | — | `flutter analyze` info count falls, 0 errors/0 warnings; full `flutter test` green; ratchet updated to new measured count | DONE | repo B `daf07bd` (cherry-picked the agent's `5e5b4c98`). Full `flutter analyze` on the MERGED tree = 247 issues / 0 errors / 0 warnings (matches ceiling 248→247); golden+screens 638 pass → identical rendering confirmed. Only the 1 safe rename applied; 26 remaining deprecations are visual/behavioural and parked pending acceptance |

### T09 — Phase 05 analytics (DONE)

Evidence: the web merchant panel has the order-status report (`ReportController::showOrderStatusReport`,
`ANA-002`) — a count of the store's orders by `delivered_status`, with an opt-in period — but the
admin API had no door and the Flutter app no screen. Full-stack parity gap in the RET shape. Reuse the
web screen's own aggregation (no second engine); no money travels (a status is an operational fact).

| ID | Req | Phase | Objective | Repo | Deps | Acceptance | Status | Evidence/commit |
|----|-----|-------|-----------|------|------|------------|--------|-----------------|
| T09a | ANA-002 | 05 | Shared reader `OrderStatusAnalytics::countsFor()` (web `showOrderStatusReport` delegates to it = one engine); `GET api/admin/order-status-report` authorising with the web report's own `ReportAccess::permits()` (operator→owner→`Manage Order Reports`); store from principal; opt-in period; never-401; no money | web | — | door test (owner, tenant-owner-without-permission parity, staff, foreign, operator no-store, shopper/driver tokens, opt-in period, other-bucket, no-money) + contract test; verdict-coverage census; manifests; tenant-authz-reviewer clears it | DONE | repo A `dab0bd196`. 16 door+contract green; reviewer CLEAN (switched to `ReportAccess::permits` for true web parity on its note) |
| T09b | ANA-002 | 05 | Flutter order-status screen reading T09a: counts-by-status (app's own `StatusBadgeHelper` label map), total, opt-in period selector, `-1` other bucket, fails closed; app-bar entry on `Manage Order Reports` | app | T09a | model+contract+screen-state(collection,45)+a11y(semantics-breadth, fixed-header 17) censuses; `flutter analyze` clean; affected suite 2114 passed; manifest sync | DONE | repo B `385ffe6` + repo A manifest sync `451205b13`. analyze clean; 2114 affected tests pass |
| T09c | ANA-SUMMARY | 05 | `GET api/admin/merchant-analytics` summary door onto the SAME `MerchantAnalyticsFigures::forStore()` reader the web `/analytics` screen uses; surface the five OPERATIONAL KPIs only (orders/visits/conversion/customers/retention) as `{value,caveats,authoritative}`; money tiles (`payments`/`profit`) NOT projected (deferred H2); caveats as machine keys not web prose; authorise with the web report's own `ReportAccess::permits('Manage Reports')`; store from principal; opt-in `ss_period`; never-401; no money | web | — | 11-case door (3 census legs) + 4-case contract (`max_price===0` on raw body, no money in data) + verdict census + route-coverage; tenant-authz-reviewer clears it | DONE | repo A (this session). 15 door+contract+census green (99+68 assertions); reviewer CLEAN all six; server manifest 252→253 |
| T09d | ANA-SUMMARY | 05 | Flutter merchant-analytics screen reading T09c: five KPI cards with a "Qualified" marker when `!authoritative`/caveats present, opt-in period card, read-only note, fails closed; Settings-hub `Manage Reports` tile; app owns labels (caveats are keys) | app | T09c | model+repository+controller+screen; contract+screen-state(form,59)+a11y(+1)+parser-handoff+`.tr`-dynamic(15) censuses; `flutter analyze` clean; manifest sync | DONE | repo B (this session) + repo A manifest sync (flutter 130→131, count+hash+changelog). analyze clean; affected suite green |

### T03–T14 — seeded workstreams (expand into concrete tasks on selection, from existing evidence)

Each is a `TODO` placeholder carrying its requirement family and where to read the residuals. Expand
the next unblocked one into concrete tasks using the traceability matrix / gap register when T01 and
T02 are complete — do not pre-expand the whole plan (that is the broad audit the directive forbids).

| ID | Phase | Family / where to read | Status | Scoped next slice / blocker |
|----|-------|------------------------|--------|----------------|
| T03 | 02→04 | Merchant/commerce residuals — `PHASE-02-COVERAGE-AUDIT-2026-10-25.md`, gap register RET/INV | TODO | ~~E14 stock-restore census~~ **PIVOTED OFF** — measured 2026-12-17: the cancel path routes most handlers through `Order::order_status_change()` (one `delivered_status=2` write at `Order.php:1112`) with two direct-write branches in `DashboardController` (`:9262`/`:9280`, each paired with a restore call `:9264`/`:9282`); a robust set-census would need method-level brace-walking (the documented census trap) for low value, and the money path is already pinned by `MerchantCancelRestockTest`, `CancellationLedgerSemanticsTest`, the trait's marker design and `OrderReplacementTest` (`LINE_STOCK_CARRIED` sole producer). **Next T03 slice: pick a surface-bearing merchant residual from the audit's 31 missing rows** |
| T04 | 2.5 | Premium UI — `docs/development/phase-2.5/` (34/52 verified); automated visual verification only | **DONE** | **P2.5-F-02** `warehouses/index.blade.php` recomposed from an `ss-table` into the premium tile grid (`.ssp-tiles`/`.ssp-tile`, reusing `store-syria-premium-merchant.css` — no new CSS): one card per place, name a real link to edit, `is_active`-keyed in-use badge, `ss-deflist` facts, `<x-ss.empty>` empty state. Preserved the `@if (! $installed)` notice (P04 roster arm #24), the destroy confirm contract, the add form + required marker, the hidden `is_active`, every `__()` string (+2 new, en/ar). New `WarehouseIndexCompositionTest` (7 methods); 10 mutations added to `mutate-p25-f02-premium-merchant.py` (roster 31→41, all ALL CAUGHT), surface added to the stylesheet-scope include list. **Also repaired a T11 fallout**: the KYC-queue recompose had moved anchors in `mutate-kyc-roster.py` (M7) and `mutate-j31-approvers.py` (A11); both re-pointed at the current markup and re-verified ALL CAUGHT, restoring `MutationHarnessAnchorsResolveTest` (81). Human visual acceptance deferred; automated checks in scope. Next T04 slice: another merchant surface (shipping twin or warehouses/stock) |
| T05 | 03 | Storefront themes/editor/checkout — `PHASE-03-M2-PREMIUM-STOREFRONTS.md`; 23/38 verified | **DONE** | **CUST-005** no-script review + question submission — `ProductReviewController` forwarding-door → `Api\ApiController::add_review()`; server review form in `reviews.blade.php`; server question form in `theme_common_table.blade.php`; `product_question()` hardened (store-not-found guard + `products.store_id` predicate, cross-tenant/500 fix); en/ar; `ShopperReviewsAndQuestionsWithoutJavascriptTest` (16 cases). tenant-authz review CLEAN. Next T05 slice: no-JS review LIST paging or another storefront journey |
| T06 | 03 | Official website + bilingual docs center — `DocumentationCorpusLinkTest`, CMS/WorkDo | **DONE** | **P03-D-02** bilingual AR+EN article pair `02-keeping-your-channels-in-step` in `15-other-sales-channels` — `fe957fcad`, full docs suite green (622). Next T06 slice: another bilingual article pair in a non-money category |
| T07 | 04 | Commerce residuals — gap register RET/INV/PRICE families; 28/55 verified | **DONE** | **INV-006(a)** `GET api/admin/backorder-policy` read door — `505441a37`, twin of the web `BackorderPolicyController`, both read `BackorderPromises`; tenant-authz-reviewer CLEAN; server-route manifest 242→243. PRICE-006 full-stack done (`5407023c5` + `806477d`). Also `b31f23493`: declared the ANA-002 + PRICE-006 unscoped-model reads in the three tenancy censuses they had left red (AnalyticsEloquent, BareKeyProductRead/Resolution). **PRICE-002(a)** `GET api/admin/price-lists` read door this session — twin of the web `PriceListController::index`, both onto `PriceListDirectory::forStore()`; tenant-authz-reviewer CLEAN; server-route manifest 243→244. **INV-003** `GET api/admin/inventory-history` product stock-movement history full-stack — Laravel `5c385a24a`, Flutter `1d07118`, a second method on `InventoryApiController` onto the web `history()`'s `StockHistory::forProduct` reader; NO balance/total/money; tenant-authz-reviewer CLEAN; server manifest 248→249. **ORD-009** `GET api/admin/order-follow-up` the "needs follow-up" centre full-stack — Laravel `68a58dc80`, Flutter `23216df`, twin of the web `OrderFollowUpController::index` onto the same `OrderFollowUp::reasonsFor` authority; NO money; a review found and the fix closed an intra-tenant widening (store-scoped `MerchantPermissions::allows` not the store-unaware `isAbleTo`, resolving the store first); server manifest 249→250, flutter 127→128. **RET-02** `GET api/admin/return-policy` the return-window READ door full-stack — Laravel `eac7c2716`, Flutter `b6cc0f3`, the READ twin of the web Refund-tab panel (`ReturnPolicySettingController::update`, Owner Decision 10) onto the same `ReturnWindowPolicy` authority the storefront refund gate uses; NO money; STORE-UNAWARE gate (`StoreSettingsAccess::permits`) in faithful parity with the web twin — the opposite of ORD-009's store-scoped gate, a door-test case pins the one-parameter premise; tenant-authz-reviewer CLEAN on all five questions; server manifest 250→251, flutter 128→129. **CHAN-001** `GET api/admin/sales-channels` the store's sales-channel list full-stack — Laravel `7935330cb`, Flutter `f52b63a`, twin of the web `MerchantChannelController::index` reusing `MerchantChannelAccess` whole (store-unaware gate in faithful parity); `available:false` is a success with empty lists, NO money, read-only (writes stay behind `OperatorCatalogueWrite`); tenant-authz-reviewer CLEAN on all six; server manifest 251→252, flutter 129→130. **ANA-SUMMARY** `GET api/admin/merchant-analytics` the five operational KPIs full-stack — Laravel `84d320896`, Flutter `8e8634c`, twin of the web `/analytics` onto `MerchantAnalyticsFigures::forStore` gated by `ReportAccess::permits('Manage Reports')`; NO money (payments/profit tiles deferred to H2), caveats as machine keys; tenant-authz CLEAN all six; server manifest 252→253, flutter 130→131. **TAX-RATES** `GET api/admin/tax-rates` the store's tax classes+rates full-stack this session — twin of the web `taxes.index`+`taxes.show` onto the store-scoped `taxes`/`tax_methods` tables (`Tax`/`TaxMethod` unscoped, so an explicit `store_id` from the principal is the whole tenancy control, method query mirrors `TaxMethodDataTable::query()` strictly); NO money (a rate is a percentage); gate `Manage Tax` operator-first; tenant-authz CLEAN all six; server manifest 253→254, flutter 131→132. **TAX-RATES(b)** the tax-method (rate) WRITE half full-stack this session — Laravel `DashboardController::AddTaxMethod`/`UpdateTaxMethod`/`DeleteTaxMethod` (`0af02a8fb`, 14 door cases + verdict census + server manifest 254→257) and Flutter create/edit/delete rate form on the existing tax-rates screen (bottom-sheet with name/rate/priority/shipping toggle, confirm-then-delete, `isSaving` guard; re-reads after every write so the screen shows the server's state). The read door now also round-trips `country_id`/`state_id`/`city_id` so an edit cannot silently reset a regional rate to "everywhere" (money-path data loss). **Region PICKER since delivered** (TAX-RATES(b) region half, repo B `fc42c89`, repo A `5d75c267a`): country→state→city dropdowns on the form, client-only against the pre-existing geo READ doors, so a rate's jurisdiction is now SET in-app; flutter manifest 140→142, fragments 20→21, parity §2 142/141/1. Doors reuse the admin-API WRITE convention (`resolveOwnedStore` ownership, `callerMayActInStore` on `Manage Tax`/`Create|Edit|Delete Tax Method`, F263 `tax_id`-through-store on create, AUD-4 jurisdiction, no store_id/tax_id reassignment on update); NO money (a rate is a percentage); tenant-authz-reviewer CLEAN on the write doors AND the read-door id addition. flutter manifest 132→135 (+3 write endpoints, +1 `taxMethodIdUrl` fragment), count+hash+changelog updated, `PHASE-02-WEB-FLUTTER-PARITY.md` §2 reconciled 119→135 (it had drifted across prior read-door slices; `FlutterParityDocumentIsNotStaleTest` had been red on the branch). Repo B full `flutter test` 3530 passed/80 skipped/0 failed; analyze clean. Next T07 slice: tax CLASS CRUD + region picker, or a warehouse WRITE surface's Flutter parity |
| T08 | 05 | Marketing — recovered Marketing decision IDs, loyalty/VIP/referral/segmentation/recovery/campaign | **DONE** | **MKT-005(a)** loyalty-programme read full-stack — Laravel `c0bfaf4e1`, Flutter `27a69f7` (prior: **MKT-007** recovery-queue — Laravel `978f4341f` + manifest-sync `d5e91bd00`, Flutter `3971959`). **MKT-004** customer-segment CREATE + DELETE write doors full-stack this session — Laravel `737d549fd` (POST `customer-segments` upsert + DELETE `customer-segments/{id}` on `CustomerSegmentTierApiController::store`/`destroy`, faithful ports of the web `CustomerSegmentController`; `Manage Customer` operator-first, `AdminApiStore::forPrincipal`, `forStore()` the whole isolation, store_id/created_by never fillable, NO money, never 401; door test +11 / contract +5 / server manifest 262→263; tenant-authz-reviewer CLEAN all 7 items) and Flutter `b5d68f4` (create sheet + per-card delete-confirm on the membership-tier screen; static-only create — the app has no rule-builder; flutter manifest 142→143 `customerSegmentUrl`, repo A `d43a36b4d`). The segment lifecycle (list, tier read/write, create, delete) is now whole on the phone; rule-based segments stay on web. **MKT-005(ref)** referral-programme READ door full-stack this session — Laravel `c5e9fbf38` (GET `api/admin/referral-programme`, sibling of the loyalty door, reusing `ReferralProgramme::summaryFor`; MarketingScreenAccess gate operator-first + `Manage Referrals`, NO owner pass; SUMMARY ONLY — no ledger row; money as strings; never 401; door +10 / contract +5 / server manifest 263→264; tenant-authz-reviewer CLEAN all 5) and Flutter `afbec40` (read screen off the Settings hub, sibling of the loyalty screen; flutter manifest 143→144, repo A `cefb2f300`; also fixed an out-of-slice `semantics_breadth` miss from MKT-004(b) — the segment create sheet had no disposition). **MKT-004 member management** full-stack this session — Laravel `7462f1fc3` (GET/POST `customer-segments/{id}/members` + DELETE `.../{customer}` on `CustomerSegmentTierApiController::members`/`addMember`/`removeMember`, faithful ports of the web controller; customer resolved IN-store so a foreign id is "not found"; dynamic segment refuses hand-edits; idempotent add; NO money / NO email — id+name only; door +7 / contract +4 / server manifest 264→266; tenant-authz-reviewer CLEAN all 7) and Flutter `fb6a8f8` (segment-members screen reached from the membership-tier card menu for static segments: list + add via the shared customer picker + remove; flutter manifest 144→146 with two parameterised constants, repo A `a3dc556e1`). **The customer-segment management workflow is now complete end-to-end** (list, tier read/write, create, delete, member list/add/remove). **MKT-camp** marketing-campaigns LIST read door full-stack (2026-12-19) — Laravel `1d8ba7328` (GET `api/admin/marketing-campaigns`, third marketing read door, reusing `Campaigns::page` + `CampaignStatus`; `Manage Campaigns` operator-first, no owner pass; READ ONLY — sending stays web, consent-gated — no body, no money, status as machine key+label; door +10 / contract +4 / server manifest 266→267; tenant-authz CLEAN all 6) and Flutter `97d00dd` (campaigns list screen off the Settings hub; flutter manifest 146→147, repo A `3a3cd22cb`). The three marketing READ surfaces (loyalty, referral, campaigns) + the full segment management workflow are now on the phone. Next T08 slice: marketing-overview read, or a Marketing WRITE surface (loyalty config, owner-gated money) |
| T09 | 05 | Analytics — merchant-facing reports/filters/exports/mobile; not internal counters | **DONE** | ANA-002 order-status full-stack (see §T09 above). Next: ANA report-export or filter-preset parity |
| T10 | 06 | SaaS subscription/billing/entitlement/plan/platform ops | **DONE** | **SAAS-001** subscription-invoices full-stack (list + single read doors) — Laravel `d7754f06e`, Flutter `6f6b5c8`. Next T10 slice: a SaaS read surface (entitlement/usage) or its Flutter half |
| T11 | 06 | Premium super admin — Store 360, platform dashboard, monitoring, marketplace, KYC, support, permissions, feature flags | **DONE** | **P06-06** support-access grant queue (`/platform/support-access`) recomposed onto the premium operator register shell this session (`e3a0502f5`) — the fifth operator register, after verification (`51172374f`), host-claims, security-log and incidents. Design-system layer then premium layer, a page subtitle, a judgement-free three-count band (waiting/open/finished, each from the collections the controller already hands the view), a work column (ask form + three grant groups) beside a "What this screen is for" margin rail carrying the two teaching paragraphs demoted from the top, and the one hand-written `.ss-card` (the ask form) converted to `<x-ss.card>`. Every `__()` string, data-handle (`data-ss-support-access-*`), required marker and the enforcement-neutral census wording preserved; 6 new strings in both `en.json`/`ar.json`. Registered in `OperatorRegisterCompositionTest` (VIEWS+RAIL_HEADING; red on all six limbs before, green after); out-of-slice `StatHintIsVisibleTest` extended 51→54 hits / 18→19 files (pure rise, every new tile a definition-hinted count). Localisation/render/required-marker/escaping/bilingual-refusal/help-panel/contrast-surface green. Presentational only — no auth/tenancy/route/order/payment/request-id, so no tenant-authz review. Web-only (no Flutter half). **`platform_operations` and `platform_resources` are deliberately OUT of this recompose set**: both are under a strict "nothing here measures, formats, rounds or judges" design (`PlatformOperationsScreenTest`) that a stats band would fight. **operator-access** (`/platform/operator-access`, the IAM-001 fine-grained operator-area screen) recomposed this session (`bc040e7bd`) as the sixth register: subtitle, a judgement-free three-count band (accounts/limited/full off the `$restrictions` map), the list grouped by state into two captioned sections (limited first), teaching copy demoted to the rail, and the per-account card extracted to `iam/partials/operator-access-card` so the two section loops share one markup. The `$areaLabels` map kept at the indentation `OperatorAreaCensusTest`'s regex anchors on; restrict/lift journey untouched (authz unchanged). 10 new en/ar strings; `StatHintIsVisibleTest` 54→57/19→20; Ui+Governance+Feature/Iam+operator-contrast green (3091 tests). **operator_staff** (`/platform/staff`, the IAM-001 operator-staff + delegated-capabilities register — 424 lines) recomposed this session as the SEVENTH register: subtitle, a judgement-free FOUR-count band (accounts/full/scoped/withdrawn, read off the `$rows` the controller already ordered — four not three because the staff register has a WITHDRAWN state the operator-access screen does not), the add-member form and the "who holds what" list each wrapped in a captioned `<section>`, teaching copy demoted to the rail, and the one hand-written `.ss-card` (the add form) converted to `<x-ss.card>`. The add form, every per-member capability/revoke/restore form, all `data-ss-operator-staff-*` handles, required markers, the delegation accessors and the role-template `<script>` (with its CLAUDE.md Blade-in-script warning) preserved verbatim — authz/forms/routes unchanged, so presentational only and no tenant-authz review. 7 new en/ar strings; `OperatorRegisterCompositionTest` +1 (VIEWS+RAIL_HEADING); `StatHintIsVisibleTest` 57→61/20→21. **Also fixed a carried-over out-of-slice census**: the operator-access slice's new partial `iam/partials/operator-access-card.blade.php` had moved `UnescapedOutputCensusTest`'s `bladeFiles` 1,466→1,467 and that slice ran `tests/Unit/Ui`+`Localisation`+composition, not `tests/Unit/Security`, so it reached the branch red; extended the census (test docblock + history comment + the J43 report row) with a dated note, zero-raw-print verified both ways. 153 render/door/bilingual Feature tests green (OperatorCapabilityDelegation, OperatorStaffPermissionGranularity, OperatorPlanDeletionApproval, PlatformOperatorOnlyPrincipal, TenantRootIsNotThePlatform, OperatorPlatformNavigation, OperatorPlatformScreensAreBilingual, OperatorContrastSurfaceCensus, HostUtilityCensusPopulation, KycReviewerDelegation, Ord005NoteEdit); UnescapedOutputCensus green. Web-only. **platform_revenue** (`/platform/revenue`, GAP-192/SAAS-007 — the platform's own MRR/ARR revenue kept apart from merchant sales) recomposed this session as the EIGHTH register, presentational only: subtitle, the three recurring-revenue figures as the ruled band (MRR/ARR/paying-merchants, each tile's `$figures[...]` value, period and hint untouched), the four record sections (where the figures come from, every subscription by kind, plan payments received, payments left out) in the work column, and the separation statement + the cross-link to `platform.analytics` demoted to the rail. NOT ONE `$figures[...]` reference, period, hint, source line, bucket row, receipts table, caption or caveat changed — H2-adjacent money figures left exactly as `SaasRevenueFigures` renders them. Ordering preserved so `PlatformRevenueScreenTest`'s `between('Every subscription, by kind', 'Plan payments received')` region slice still finds the kinds (the source `dl` carries the literal "Plan payments received" in its `<dt>`s, so it is kept FIRST). No hand-written `.ss-card` (the screen's surfaces are DS tables and definition lists). 2 new en/ar strings (subtitle + the bare "Plan payments received" section heading; the windowed headings and the separation paragraph already existed); `OperatorRegisterCompositionTest` +1; StatHint and UnescapedOutputCensus UNMOVED (no new file, same three tiles). 95 render/door/table Feature tests green (PlatformRevenueScreen, PlatformRevenueFiguresStateTheirSource, PlatformRevenueSeparationIsTwoSided, PlatformRevenueFigures, AnalyticsFiguresStateTheirSource, DashboardTablesCannotOverflowThePage, MerchantAndPlatformFigureParity, OperatorContrastSurfaceCensus, HostUtilityCensusPopulation) + EveryTableIsOnATableVehicle. Presentational only — no tenant-authz review. **platform/analytics** (`/platform/analytics`, P5-7/ANA-001 — the cross-tenant operator analytics screen, 583 lines) recomposed this session as the NINTH register, presentational only: subtitle, the six always-available counts as the ruled band, three captioned sections (money across every store · traffic and channels · loyalty) in the work column, block headings demoted `<h2>`→`<h3>` under the section captions, and the intro + SAAS-007 separation statement + the `platform.revenue` cross-link + the operator-only scope line demoted to a "What this screen is for" rail. **The band's six tiles stay `<x-ss.figure>` carriers** (GAP-152 — a figure and its caveats cannot be separated on the way to the screen; converting them back to `<x-ss.stat>` would reopen the hole the carrier closes), so `OperatorRegisterCompositionTest`'s band limb was EXTENDED (not relaxed) to accept a `<x-ss.figure ... :figure=/>` band tile beside a `<x-ss.stat ... :period=/>` one: `components/ss/figure.blade.php` renders THROUGH `<x-ss.stat>` passing `:period="$figure->period()"`/`:hint="$figure->hint()"` off a `CaveatedFigure` it refuses to do without, so a carrier tile guarantees the period BY CONSTRUCTION — a stronger guarantee than the `:period=` the case checks on a hand-written stat. NOT ONE `$figures[...]` reference, period, hint, caption, currency-block, breakdown, table, caveat or the CSV export changed; "Payments collected", "NOT Store Syria", "MRR and ARR" and the `platform.revenue` link preserved so `PlatformRevenueSeparationIsTwoSidedTest` finds every side, and "Orders by channel" kept its heading so `PlatformAnalyticsScreenTest`'s `section()` slice still bounds it (a demoted-to-h3 neighbour only widens the slice, which still contains the Point-of-sale row + the "ORDERS, not visits" disclosure). 7 new en/ar strings (subtitle, 3 section titles, 3 captions; `What this screen is for`/`About this screen`/`Across all stores`/`Loyalty points` reused). `OperatorRegisterCompositionTest` +1; StatHint and UnescapedOutputCensus UNMOVED (no `<x-ss.stat>`/`:hint=` added, no raw-output site, no new file — `sites()` counts only `{!!`/`{{{`/`<?=`). 142 render/door/parity/bilingual/contrast/host/table Feature tests green (PlatformAnalyticsScreen, PlatformRevenueSeparationIsTwoSided, PlatformAnalyticsHandlerDepth, MerchantAndPlatformFigureParity, AnalyticsFiguresStateTheirSource, DashboardTablesCannotOverflowThePage, OperatorContrastSurfaceCensus, HostUtilityCensusPopulation, OperatorDashboardCardLabels, OperatorPlatformScreensAreBilingual, EveryTableIsOnATableVehicle). Presentational only — no tenant-authz review. Web-only (no Flutter half). Next T11 slice: survey the remaining operator surfaces that are genuine registers (marketplace, feature-flags, monitoring/platform dashboard) for an unstyled stack and pick the lowest-risk. Avoid `platform_operations`/`platform_resources` (no-judgement design) |
| T12 | all | Laravel–Flutter parity — additive backward-compatible contracts; shared Laravel logic | ONGOING | run alongside each full-stack slice (T08/T10 carry a Flutter half); manifest sync + client-endpoints census each time |
| T13 | all | Automated verification residuals — safe fixtures, isolated processes, smaller batches | TODO | — |
| T14 | all | Integration + final engineering closure — real GitHub CI; reconcile queue + matrix | TODO | **do not start until no other unblocked task remains** |

---

## Completed (newest first)

- **T07 (INV-003) — product stock-movement history read (full-stack).** Laravel `5c385a24a`,
  Flutter `1d07118`. `GET api/admin/inventory-history?product=<id>` is the admin-API twin of the web
  `InventoryController::history` onto the SAME `StockHistory::forProduct` reader — the time-ordered
  answer to *"why is this 7 and not 9"*, what orders TOOK and GAVE BACK (`StockMovement`) interleaved
  with what a person or an import SET (`StockCorrections`). Added as a second method on the existing
  `InventoryApiController`, so authz is `index()`'s exactly (operator / tenant-owner / `Manage
  Products`). The product is read WITHOUT a store filter and its `store_id` compared — the
  `stock-holds` family convention — so `not_found` and `foreign_product` are different sentences and
  no cross-tenant history leaks. **Design carried from the twin:** NO balance and NO total (D-15),
  absence reported as absence (`records_available`'s three-state reader), movements and corrections
  kept distinguishable, and the variant ids read (`store_id`+`product_id` filtered) and passed so a
  variant product's history is not empty. **NO money travels; read-only.** Door 12 + contract 4 +
  verdict census; **tenant-authz-reviewer CLEAN**. Flutter: a read-only time-ordered screen reached
  from a stock-levels product card ("view history"), loading + a two-sentence empty state + error,
  dark + RTL; `flutter analyze` clean, 102 affected tests pass (contract 125→126, a11y breadth +1,
  screen-state census classes it a **collection**, navigable 54→55, 15+15 tr keys). Manifests: server
  248→249, flutter 126→127; `FlutterEndpointManifestTest` count + map hash updated.
- **T08/T12 (MKT-005(a)) — first-party loyalty-programme read (full-stack).** Laravel `c0bfaf4e1`,
  Flutter `27a69f7`. `GET api/admin/loyalty-programme` is the admin-API twin of the web loyalty
  screen onto the SAME first-party `LoyaltyProgramme` authority (`::forStore` rules + `::summaryFor`
  totals — no second engine). Authz is operator-first then `isAbleTo('Manage Loyalty')` with **NO
  tenant-owner pass**, mirroring the web twin's `MarketingScreenAccess` exactly (the owner decision
  pinned by `SavedViewPolicy`: admitting a marketing screen's own owner would make configuring more
  permissive than seeing). Store resolved from the principal via `AdminApiStore::forPrincipal`; a
  foreign `?store_id=` resolves to `no_store`, never a fallback. Envelope: a `programme` block
  (configured flag, points-per-unit, point value, redemption rules) and a `summary` block (members,
  earned/redeemed/outstanding and the outstanding balance's value) plus an `availability` word.
  **H2-safe:** no per-shopper balance and no ledger row travels; the only money (point value,
  outstanding value) is a server-composed STRING. A GET writes NOTHING (asserted). Never-401. Door
  11 + contract 5 + verdict/route/surface/manifest census gates = 76 passed / 20433 assertions;
  **tenant-authz-reviewer CLEAN** (one documented within-tenant widening, shared by the warehouse and
  dashboard doors, recorded not a hole). Flutter: read-only rules card + summary stat tiles under a
  status banner (off/active/vendored/unavailable in words), loading + error-with-retry, dark + RTL,
  `Permissions.manageLoyalty` settings tile (fails open); `flutter analyze` clean, 102 affected tests
  pass (contract 124→125, a11y breadth +1, screen-state census classifies it a **form** — a single
  record with no list to be empty of — navigable 53→54, 20+20 tr keys). Manifests: server 247→248,
  flutter 125→126; `FlutterEndpointManifestTest` count + map hash updated with a changelog entry.
- **T06 (P03-D-02) — bilingual docs article pair.** `fe957fcad`. A second article in the
  `15-other-sales-channels` category (order 2), English and Arabic, same slug
  `02-keeping-your-channels-in-step`: the reconciliation routine after connecting another shop —
  which three things drift (stock, price, for-sale state), a rhythm to keep, which copy wins a
  disagreement, and why to log changes. Complements article 1 via `related`; no inline links (only
  resolving `related` ids), no new money or API. Full documentation suite green — **622 passed**,
  including `every_related_id_names_a_real_article`, `the_two_languages_carry_the_same_articles`, the
  audience/locale-parity census and the DOM corpus-link check.
- **T10 (SAAS-001) — subscription invoices read-only (full-stack).** Laravel `d7754f06e`, Flutter
  `6f6b5c8`. `GET api/admin/subscription-invoices` (list) and `GET api/admin/subscription-invoice?number=`
  (one in full) are the admin-API twin of the web billing screen (`SubscriptionController::index`/
  `invoice`), onto the SAME immutable `SubscriptionInvoices` repository. USER/OWNER-anchored (subject
  is the tenant root via `User::creatorId()`; the owner `user_id` predicate inside the service is the
  whole tenancy control, `plan_invoices` having no global scope); operator-first then the seeded
  `Manage Plan` (no new name). A GET writes NOTHING — `issueMissing:false`, asserted by seeding an
  uninvoiced `plan_orders` row and proving `plan_invoices` stays empty, because a read must not mint a
  financial document. The single door refuses the operator (`operator_use_store_360`) as the web
  `invoice()` does, and reports `not_found` for a number outside the caller's account rather than
  leaking it. Money IS present (an invoice is a statement), quoted to two exact places as a string,
  reaching only the owner. Never-401. Door 15 + contract 4 + verdict/route/never-401/state-GET
  censuses + manifest + parity = 52 passed / 20733 assertions; **tenant-authz-reviewer CLEAN** (one
  theoretical inherited `tenantRoot()` property recorded in the docblock for shared-path hardening).
  Flutter: list + full-invoice sheet (loading/error-retry/empty), `Permissions.managePlan` entry
  gated in settings; `flutter analyze` clean, 101 affected tests pass (models + contract 116→118 +
  screen-state 46→47 + semantics-covered + tr-key census unchanged). Manifests: server 240→242,
  flutter 117→119, parity doc §2 117→119 declared / 116→118 called.
- **T08 (MKT-007) — recovery-queue read-only panel (full-stack).** Laravel `978f4341f` + Flutter
  endpoint-manifest sync `d5e91bd00`; Flutter `3971959`. `GET api/admin/recovery-queue` is the
  admin-API twin of the web `RecoveryQueueController::index` abandoned-cart panel: operator-first →
  tenant owner (`creatorId()===id`) → `isAbleTo('Abandon Cart')`, store from
  `AdminApiStore::forPrincipal` (an unowned explicit `store_id` is REFUSED `no_store`, not fallen
  back), lists `MarketingRecoveryCandidate::forStore()->orderByDesc(detected_at, id)` with
  `limit`/`offset` (default 50, ceiling 100), reports `sending` {enabled:false, consent_enforced,
  cadence_configured} via method-injected `MarketingSendGate`/`NudgeThrottle`. NO send control, NO
  money column on the model or envelope, never-401. Door 12 + contract 4 + verdict-coverage census +
  route-coverage + never-401 + manifest = 42 passed / 20633 assertions; **tenant-authz-reviewer
  CLEAN.** Flutter: read-only screen (loading/error-retry/empty/list, persistent "nothing is sent"
  banner, header Semantics, both locales), `Permissions.abandonCart` entry gated in settings,
  fail-closed model; `flutter analyze` clean, 101 affected tests pass (models + contract 115→116 +
  screen-state 45→46 + semantics-covered + tr-key census unchanged). Manifests: server 239→240,
  flutter 116→117, parity doc §2 116→117 declared / 115→116 called.
- **T07 (PRICE-006) — price-explanation preview admin-API read door.** Laravel `5407023c5`
  (integrated from worktree agent `a7e425fb503c32822`'s `cbf274409`): `GET
  api/admin/product-price-explanation` mirroring the web `product-price-explanation/{id}` preview,
  reusing `PriceExplanation::forProduct()` verbatim — operator-first → `Manage Products` → store
  from principal → the product's own `store_id` predicate (Product/ProductVariant carry no scope),
  strict `filter_var` id, variant-belongs-to-product check, never-401, no money written. Read door
  10 + contract 4 + verdict-coverage census + 50 route/behavioural/never-401 censuses green on the
  merged tree; manifests regenerated (server 238→239, flutter stays 116 — no Flutter constant this
  slice). **tenant-authz-reviewer CLEAN point-by-point.**
- **T07 (PRICE-006(b)) — price-explanation Flutter half (completes the full-stack slice).** Repo B
  `806477d`: `PriceExplanationScreen` reading `GET api/admin/product-price-explanation` (the door
  above) — model/repository/GetX controller + an "explain the price" entry on product detail gated
  on `Manage Products`. Parses through `jsonMap()`/`jsonList()` (no raw subscript cast), draws its
  own AppBar with `Semantics(header: true)`, owns loading/empty/error, dark+RTL; it is the one read
  screen that shows the money (a breakdown with figures stripped explains nothing). `base_api`
  `priceExplanationUrl`, 15 en/ar keys. Contract bumped 118→119 (new caller of an existing door);
  a11y-covered + screen-state 47→48 censuses registered. Repo A `4983a0959`: flutter manifest
  119→120, `FlutterEndpointManifestTest` count+hash — server-api-routes.json unchanged (new caller,
  not a new surface). No backend authz/tenancy change this slice, so no re-review triggered.
  Verified green: `flutter test` full suite 3530 pass / 0 fail; repo A Contract 238 pass earlier on
  the door, manifest unit re-pinned.
- **T07 (INV-006(a)) — backorder-policy admin-API read door.** Laravel `505441a37`: `GET
  api/admin/backorder-policy`, the admin twin of the web `BackorderPolicyController`, both reading
  `App\Services\Commerce\BackorderPromises` (one engine). Lists the store's backorder-choice
  products (`notify_customer`/`allow`) with promised-restock dates, the store default and the choice
  vocabulary. Operator-first → `Manage Products` → store from principal; `products.store_id`
  predicate is the whole control (Product unscoped); read-only (no `stock_order_status`/settings
  write); never-401; per_page/page clamped. Feature door test (owner, foreign-merchant isolation,
  unpermissioned staff, operator no-store, shopper+driver tokens, pagination, writes-no-row) +
  Contract test (envelope + choice vocabulary + `max_price` constant) + verdict-coverage census;
  34-test bundle green (door+contract+both admin-API gates+route-dup). Server-route manifest 242→243;
  flutter manifest unchanged (no client caller yet). **tenant-authz-reviewer CLEAN point-by-point.**
  Next: INV-006(b) Flutter backorder screen (a new caller → flutter manifest 120→121, repo B contract).
- **T07 (PRICE-002(a)) — price-lists admin-API read door.** Laravel: `GET api/admin/price-lists`
  ({@see App\Http\Controllers\Api\PriceListApiController}), the admin twin of the web
  `PriceListController::index`, both onto the SAME single-table store-scoped reader
  `PriceListDirectory::forStore()` — the store's per-product base prices with their segment, market,
  priority, active flag and a trimmed `unit_price` string, each name resolved through the store's own
  catalogue (Product/CustomerSegment/MarketDirectory, all store-scoped so a foreign id renders
  blank). Mirrors the web twin's three limbs exactly: operator-first → type-`admin` tenant owner
  (`creatorId()===id`) → `Manage Product` (singular, the web twin's seeded name; no new row). Store
  from principal via `AdminApiStore::forPrincipal` (takes **no `market_id`/segment id from the
  request** — the channel-boundary property PRICE-002's traceability row protects); `price_lists` is
  unscoped so the reader's own `store_id` predicate is the whole control. READ ONLY (no
  create/update/delete referenced; `PriceListReader` does not read it); never-401; per_page/page
  clamped. Feature door test (11 cases: owner-as-tenant-owner positive control, staff-with-permission
  admitted, unpermissioned-staff refused, foreign-merchant isolation, foreign `store_id` resolves
  nothing, operator no-store, shopper+driver tokens, foreign segment/market renders blank, pagination,
  writes-no-row) + Contract test (envelope/row keys, trimmed `unit_price`, `max_price` constant,
  refusal outcome/never-401) + verdict-coverage census entry; 15-case door+contract bundle green, both
  admin-API gates + FlutterEndpointManifest green (20 tests / 20,515 assertions). Server-route manifest
  243→244 (new surface); flutter manifest unchanged at 121 (no client caller yet — that is PRICE-002(b)).
  `tests/Unit/Tenancy`+`tests/Feature/Tenancy` 555 pass (the new scoped Eloquent reads disturb no
  census). PRICE-002 traceability row's stale *"no price-list route at all"* parity clause corrected.
  **tenant-authz-reviewer CLEAN on all five questions** (no cross-tenant hole, no caller-id widening,
  no token crossing, no write, no 401). Next: PRICE-002(b) Flutter price-lists screen.
- **Census corrections `b31f23493` (preserving mandatory verification).** Two already-merged slices
  on this branch each added one unscoped-model read without the matching tenancy-census disposition,
  leaving three ratchets red since `dab0bd196` (ANA-002) and `5407023c5` (PRICE-006) — found when the
  proactive `tests/Unit/Tenancy`+`tests/Feature/Tenancy` run before the INV-006 commit showed 6 red
  (confirmed pre-existing by removing the INV-006 files and re-running; INV-006 itself trips nothing).
  ANA-002 moved ReportController's principal-derived status aggregation into the shared
  `OrderStatusAnalytics::countsFor()` reader, so `AnalyticsEloquentTenancyCensusTest` sees it as a
  `parameter` site (principal 161→160, parameter 16→17, vouched 106→107, TOTAL_SITES unchanged; both
  callers derive the store from the principal → VOUCHED). PRICE-006's `show()` does a bare
  `Product::find` then a principal-derived `store_id` refusal (`HANDLER_STORE_PREDICATE`, the web
  twin's own tag), so both `BareKeyProductRead/ResolutionCensus` go 148→149. No code changed; test
  dispositions only. `tests/Unit/Tenancy`+`tests/Feature/Tenancy`: 555 passed.
- **T09 (ANA-002) — order-status analytics admin journey (full-stack).** Laravel `dab0bd196`
  (shared reader `OrderStatusAnalytics::countsFor()` that the web `showOrderStatusReport` now
  delegates to — one engine — plus `GET api/admin/order-status-report` authorising with the web
  report's own `ReportAccess::permits()`, store-from-principal, opt-in period, never-401, no money);
  Flutter `385ffe6` (order-status screen, app's own `StatusBadgeHelper` labels, `-1` other bucket,
  fails closed, app-bar entry on `Manage Order Reports`); repo A manifest sync `451205b13`.
  tenant-authz-reviewer CLEAN (switched the door to `ReportAccess::permits` for true web parity on
  its note). Verified green: Laravel door 16 / contract 4 / verdict-coverage 10 + route-coverage/4
  behavioural censuses 153 + PII-catalogue/ApiContract 47 + StateChangingGet/Never401 10; Flutter
  analyze clean, affected suite 2114 passed; ApiContract unit 19 (count 116, hash, parity doc).
- **T02a — safe Flutter deprecation rename.** Repo B `daf07bd` (cherry-pick of the isolated-worktree
  agent's `5e5b4c98`): the one mechanically-identical `MaterialStateProperty`→`WidgetStateProperty`
  rename. Full `flutter analyze` on the merged tree = 247 / 0 errors / 0 warnings (ceiling lowered
  248→247); golden + screens suites (638) pass, confirming identical rendering. 26 remaining
  deprecations are visual/behavioural and stay parked pending human visual acceptance (deferred gate).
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

**DONE and pushed:** T01 (RET-002 full-stack read+write), T02a (safe Flutter rename), **T09
(ANA-002 order-status full-stack)**, **T07 (PRICE-006 price-explanation FULL-STACK — read door `5407023c5` + Flutter screen `806477d`/manifest `4983a0959`; INV-006(a) backorder-policy read door `505441a37`)**,
**T08 (MKT-007 recovery-queue full-stack, Laravel `978f4341f`+`d5e91bd00`, Flutter `3971959`)**,
**T10 (SAAS-001 subscription-invoices full-stack, Laravel `d7754f06e`, Flutter `6f6b5c8`)**, plus
**census corrections `b31f23493`** (declared the ANA-002 + PRICE-006 unscoped-model reads the three
tenancy ratchets had been left red on — test dispositions only, no code; `tests/Unit/Tenancy`+
`tests/Feature/Tenancy` 555 pass).
Both repos are pushed to `claude/admiring-goldberg-74e7u4`; the Flutter manifest is synced (121
endpoints, server now 244 after PRICE-002(a)).

**INV-006 is FULL-STACK:** read door `505441a37` + Flutter screen (repo B `a7ff644`) + repo A
manifest sync `d469a44ae` (flutter 120→121, server unchanged at 243, contract 243 pass, repo B
flutter test 3530 pass).

**PRICE-002 is now FULL-STACK** (this session): Laravel read door `baa796b87` (`GET
api/admin/price-lists` + 11-case Feature door test + 4-case Contract test + verdict-coverage census +
traceability parity-clause correction; server manifest 243→244; tenant-authz-reviewer CLEAN; both
authz + store-from-principal guards proven load-bearing by revert-and-confirm-fails) + Flutter screen
repo B `a176e54` (model/repository/controller/screen, settings tile on `Manage Products`, en+ar, dark
+RTL; contract 120→121, a11y + screen-state censuses 49→50; analyze 247; contract/a11y/screen-state/
parser-handoff/translations/localization/setting-gate suites green) + repo A manifest sync
`<this commit>` (flutter-endpoints.json 121→122, FlutterEndpointManifestTest count+hash+changelog;
server unchanged at 244; Contract suite 247 pass).

**PRICE-002(c) — store-markets admin-API read door (this session, Laravel half):** `GET
api/admin/store-markets` (`StoreMarketApiController`), twin of the web `StoreMarketController::index`,
both onto `MarketDirectory::forStore()`; markets + default_market_id + per-market price count (scoped
to this store's own `price_lists` rows) + pagination; takes **no `market_id` from the request**;
reads nothing a shopper is charged; three-limb authz (operator-first / tenant-owner / `Manage
Product`) mirroring the web twin. 11-case Feature door test + 4-case Contract test + verdict-coverage
census entry + traceability row extended; server manifest 244→245; tenant-authz-reviewer CLEAN; both
authz + store-from-principal guards proven load-bearing by revert-and-confirm-fails (mutation A reds
the permission test, B reds the foreign-store-id test).

**PRICE-002(c) is now FULL-STACK** (this session): Laravel read door `089fcb95b` (`GET
api/admin/store-markets` + 11-case Feature door test + 4-case Contract test + verdict-coverage census
+ traceability row extended; server manifest 244→245; tenant-authz-reviewer CLEAN) + Flutter screen
repo B `5ac5433` (model/repository/controller/screen, settings tile on `Manage Products`, 10 en+ar
keys, dark+RTL; contract 121→122, a11y breadth + screen-state censuses navigable 50→51; analyze clean;
contract/a11y/screen-state/parser-handoff/translations/localization/setting-gate suites green) + repo
A manifest sync `9cdf892a4` (flutter-endpoints.json 122→123 + FlutterEndpointManifestTest count+hash+
changelog; server unchanged at 245 — it moved with the Laravel half; Contract suite 251 pass).
**All three PRICE-002 admin-API axes a merchant can SEE are now on the phone** (price-lists rows,
PRICE-002(a/b); store-markets, PRICE-002(c)); the write half of every axis stays with the web
screen's `Manage Product`-gated handlers.

**INV-009(a) — stock-levels catalogue, now FULL-STACK** (this session): Laravel read door
`2e349839a` (`GET api/admin/inventory`, `InventoryApiController::index`, the admin-app twin of the
web stock-levels screen onto the SAME figure engine the stock-holds door reads — `InventoryFigures`
/ `InventoryQuantities` / `StockHolds` / `BackorderPromises`; per product a `StockHoldPayload::line()`
product line + its variant lines + `promised_until`; `Product` is unscoped so an explicit
`where('store_id', …)` is the whole tenant control, variants confined through parent `store_id` +
`product_id`; three-limb authz operator-first / tenant-owner / `Manage Products`; store resolved from
the principal, never from request input; writes no stock column; 12-case Feature door test + 5-case
Contract test + verdict-coverage census; server manifest 245→246; tenant-authz-reviewer CLEAN; both
authz + store-from-principal guards proven load-bearing by revert-and-confirm-fails) + Flutter screen
repo B `a810f9c` (model/repository/controller/screen REUSING the existing `StockHoldLine` parser not a
second one, settings tile on `Manage Products`, 15 en+ar keys, dark+RTL; contract 122→123, a11y
breadth + screen-state censuses navigable 51→52; analyze clean; contract/a11y/screen-state/
parser-handoff/translations/setting-gate suites green) + repo A manifest sync `55638221a`
(flutter-endpoints.json 123→124 + FlutterEndpointManifestTest count+hash+changelog; server unchanged
at 246 — it moved with the Laravel half; Contract suite 256 pass). **The stock-levels CATALOGUE now
joins the reserved-stock ledger (INV-002) on the phone** — a merchant holding only the app can read
the whole recorded/held/available picture a reorder decision needs, not just what is reserved; the
stocktake and hold WRITE surfaces stay their own screens.

**SHIP-ZONES(a) — shipping-zones configuration, now FULL-STACK** (this session, T07/T12): Laravel
read door `78d7a2bcc` (`GET api/admin/shipping-zones`, `ShippingZoneApiController::index`, the
admin-app twin of the web shipping-zone screen the WorkDo base has shown since launch; a paged
`DB::table('shipping_zones')->where('store_id', …)->orderBy('id')`, each zone carrying its name, a
resolved country/state region, the `method_names` list in CSV order and a `method_count`; method
names confined through the store's OWN zone ids (`shipping_methods.zone_id IN (store's zone ids)`)
not the nullable `shipping_methods.store_id`, so a foreign zone's method name cannot leak;
`shipping_zones`/`shipping_methods` are unscoped so the explicit `where('store_id', …)` is the whole
tenant control; three-limb authz operator-first / tenant-owner / seeded `Manage Shipping Zone`; store
resolved from the principal, never request input; NO MONEY read or emitted (a zone is a name, a
region and a list of method NAMES; no `cost` column touched); writes no zone row; 11-case Feature
door test + 4-case Contract test + verdict-coverage census; server manifest 246→247;
tenant-authz-reviewer CLEAN) + Flutter screen repo B `4fd07ae` (model/repository/controller/screen,
`ShippingZonePage` fail-closed, `API.shippingZonesUrl`, new `Permissions.manageShippingZone`
constant + settings tile, 9 en+ar keys, dark+RTL; contract 123→124, a11y breadth + screen-state
censuses navigable 52→53; analyze clean; contract/a11y/screen-state/parser-handoff/translations/
setting-gate suites 102 pass) + repo A manifest sync `844b43620` (flutter-endpoints.json 124→125 +
FlutterEndpointManifestTest count+hash+changelog; server unchanged at 247 — it moved with the Laravel
half; Contract suite 260 pass). **A merchant holding only the app can now read which zones and
methods their store ships to**; the zone/method WRITE surfaces stay their `Manage Shipping Zone`-gated
web handlers. Traceability: dated bullet on `P04-P8-03` (parity gap, moves none of the six defect
rows' verdicts; no counted figure moves).

**MKT-005(a) — first-party loyalty programme, now FULL-STACK** (this session, T08/T12): Laravel read
door `c0bfaf4e1` (`GET api/admin/loyalty-programme`, `LoyaltyProgrammeApiController::index`, the
admin-app twin of the web loyalty screen onto the SAME first-party `LoyaltyProgramme` authority —
`::forStore` rules + `::summaryFor` totals, no second engine; authz operator-first then
`isAbleTo('Manage Loyalty')` with **NO tenant-owner pass**, mirroring the web twin's
`MarketingScreenAccess` — the owner decision pinned by `SavedViewPolicy`; store resolved from the
principal, a foreign `?store_id=` → `no_store`; envelope a `programme` block + a `summary` block + an
`availability` word; **H2-safe** — no per-shopper balance, no ledger row, the only money a
server-composed string; writes nothing; 11-case door + 5-case contract + verdict census; server
manifest 247→248; tenant-authz-reviewer CLEAN) + Flutter screen repo B `27a69f7`
(model/repository/controller/screen fail-closed, `API.loyaltyProgrammeUrl`, new
`Permissions.manageLoyalty` constant + settings tile, 20 en+ar keys, dark+RTL; contract 124→125, a11y
breadth +1, screen-state census classes it a **form** — single record, no list to be empty of —
navigable 53→54; analyze clean; 102 affected tests pass) + repo A manifest sync folded into
`c0bfaf4e1` (flutter-endpoints.json 125→126 + FlutterEndpointManifestTest count+hash+changelog;
Contract suite 265 pass). **A merchant holding only the app can now read their loyalty rules and
performance summary**; the loyalty CONFIG write surface stays its `Manage Loyalty`-gated web handler.

**INV-003(a) — product stock-movement history, now FULL-STACK** (this session, T07): Laravel read
door `5c385a24a` (`GET api/admin/inventory-history?product=<id>`, a second method on
`InventoryApiController` so authz is `index()`'s exactly; the admin-app twin of the web
`InventoryController::history()` onto the SAME `StockHistory::forProduct` reader — the time-ordered
answer to *"why is this 7 and not 9"*; the product is read WITHOUT a store filter and its `store_id`
compared, so `not_found` and `foreign_product` are different sentences; NO balance / NO total (D-15),
absence reported as absence via `records_available`, movements and corrections kept distinguishable,
variant ids read and passed; NO MONEY; 12-case door + 4-case contract + verdict census; server
manifest 248→249; tenant-authz-reviewer CLEAN) + Flutter screen repo B `1d07118`
(model/repository/controller/screen fail-closed, `API.inventoryHistoryUrl`, a "view history"
drill-down on each stock-levels product card, 15 en+ar keys, dark+RTL; contract 125→126, a11y breadth
+1, screen-state census classes it a collection, navigable 54→55; analyze clean; 102 affected tests
pass) + repo A manifest sync folded into `5c385a24a` (flutter-endpoints.json 126→127 +
FlutterEndpointManifestTest count+hash+changelog; Contract suite 269 pass). **A merchant holding only
the app can now read a product's stock-movement history**; the stocktake and hold WRITE surfaces stay
their own `Edit Products`-gated screens.

**ORD-009(a) — the "needs follow-up" centre, now FULL-STACK** (this session, T07): Laravel read door
`68a58dc80` (`GET api/admin/order-follow-up`, the admin-app twin of the web `OrderFollowUpController::
index` onto the SAME `App\Support\Orders\OrderFollowUp::reasonsFor` authority over the web
controller's own `candidates()` superset query — every order waiting on the merchant grouped by the
reason each one is; no age threshold and no `payment_status` normalisation invented on this surface,
both being owner decisions the engine refuses; NO MONEY — a reason is a fact about `delivered_status`/
`return_status`; reason headings and next steps composed and translated server-side keyed on `?lang=`;
13-case door + 4-case contract + verdict census; server manifest 249→250). **An independent
tenant-authz review found and the fix closed an intra-tenant widening**: limb 3 first used the
store-unaware `isAbleTo()` (as the sibling inventory/stock-hold doors do) where the web twin's
`permits()` is store-scoped — so a staff member permissioned in one of a multi-store merchant's shops
could read another of that merchant's shops. Resolved by resolving the store FIRST and checking
`MerchantPermissions::allows($principal, 'Manage Order', $storeId)` exactly as the web twin does
(the P2-07-13 control); a new door-test case pins it (admit via `isAbleTo` premise, refuse via the
store-scoped grant). Reviewer otherwise CLEAN on all seven questions. + Flutter screen repo B
`23216df` (model/repository/controller/screen fail-closed, `API.orderFollowUpUrl`, an orders app-bar
"needs follow-up" action, 7 en+ar keys, dark+RTL, a collection grouped by reason in the server's
urgency order with loading/empty/error; contract 126→127, a11y breadth +1, screen-state navigable
55→56; analyze clean; affected suites pass) + repo A manifest sync folded into `68a58dc80`
(flutter-endpoints.json 127→128 + FlutterEndpointManifestTest count+hash+changelog; Contract suite
273 pass). **A merchant holding only the app can now see which orders need a human and what to do
about each**; the order status/return WRITE controls stay on the order itself.

**RET-02(a) — the return window, now FULL-STACK READ** (this session, T07): Laravel read door
`eac7c2716` (`GET api/admin/return-policy`, the admin-app READ twin of the web Refund-tab panel
`ReturnPolicySettingController::update`, Owner Decision 10) onto the SAME `App\Services\ReturnWindowPolicy`
authority the storefront refund gate uses — `window_days` is `configuredDaysFor()` (the authorised
default already applied, never a second parse here), plus `default_window_days`/`max_window_days`/
`basis`/`terms_version` and the statutory carve-out (`PROTECTED_REASONS`, the exact stored strings).
NO MONEY — a window is a number of days and a policy; the door writes nothing. **Authorization is the
web twin's gate called DIRECTLY, `StoreSettingsAccess::permits()` (operator-first / `creatorId()===id` /
`Manage Setting`), deliberately STORE-UNAWARE because the web twin is itself store-unaware** — faithful
parity, the exact OPPOSITE of ORD-009 whose web twin is store-scoped; a dedicated door-test case
asserts `permits()` takes one parameter so a later divergence of one surface reddens CI. The store
still comes from the principal (`AdminApiStore::forPrincipal`), never request input; a non-User token
(shopper/driver) is refused first; every refusal is HTTP 200 + `status:0` keyed on `data.outcome`,
never a 401. **tenant-authz-reviewer CLEAN on all five questions plus the guard-class and routing
checks** (no findings). 14-case door + 4-case contract + verdict census; server manifest 250→251.
+ Flutter screen repo B `b6cc0f3` (model/repository/controller/screen fail-closed, `API.returnPolicyUrl`,
a returns-worklist app-bar "return policy" action gated on a new `Permissions.manageSetting` constant,
11 en+ar keys with the Arabic refund term following the web glossary, dark+RTL, a single-record form —
loading + error-with-retry, no empty state; a11y breadth +1, screen-state form 56→57, client contract
127→128) + repo A manifest sync folded into `eac7c2716` (flutter-endpoints.json 128→129 +
FlutterEndpointManifestTest count+hash+changelog; Contract suite 277 pass). **A merchant holding only
the app can now see the window a shopper's return is measured against and the rights it can never
remove**; the window WRITE stays on the web Refund-tab panel.

**RET-02(b) — the return window, now FULL-STACK WRITE** (this session, T07): Laravel write door
`POST api/admin/return-policy` (`ReturnPolicyApiController::update`), the admin-app WRITE twin of the
same web Refund-tab panel. It invents NO rule: the gate is the SAME `StoreSettingsAccess::permits()`
(store-UNAWARE, checked FIRST, exactly as the web twin orders it), the validator is the web twin's own
`required|integer|min:0|max:365` expressed as a parse (`validWindow()` → `invalid_window` on an absent,
non-integer, decimal, negative or over-ceiling value; 0 and 365 storable; never silently clamped), and
the write is the same `Setting::updateOrCreate` keyed on `(name, store_id)` that
`ReturnWindowPolicy::configuredDaysFor()` reads back through Eloquent (model cache flushed). The store
is `AdminApiStore::forPrincipal()` — **query only, so a POST-body `store_id` is ignored and a foreign
one writes nothing** — a non-User token (shopper/driver) is refused before any write, and every refusal
is HTTP 200 + `status:0` keyed on `data.outcome`, never a 401 (the one 401 is `custom.auth`'s
missing-token case). Success answers the SAME `return_policy` envelope the read door does, read back
through the one authority, with `outcome: saved`, so the client adopts the authoritative figure rather
than echoing the posted value. It CANNOT remove the statutory carve-out (a constant consulted before
any window) nor move an order already placed (terms snapshotted at creation). `index()` was refactored
onto a shared `policyPayload()` (behaviour-preserving; read door still green). **tenant-authz-reviewer
run before commit.** `ReturnPolicyApiWriteDoorTest` (20 cases: the guard-state trap handled driver-first
+ `forgetGuards`, foreign/body `store_id` write-nothing, the full validator both directions, the token
traps) + the shared `return-policy` verdict-census entry extended for the POST (shared-path precedent
with price-lists/stock-holds/warehouses) + `Ret02ReturnPolicyApiContractTest` (+3 write cases) +
3 new en/ar phrase translations. **Manifests UNCHANGED (259 server / 137 flutter)** — the write shares
the deduped `return-policy` path and the existing `returnPolicyUrl` endpoint, so no manifest or
parity-doc edit. + Flutter repo B: `return_policy_repository.updateReturnWindow`, a `save()` on the
controller (write state kept apart from the read's loading/error; `fold<bool>` pinned so the async
context does not widen it to a Future), and an edit form on the screen (app-bar-free OutlinedButton →
`_EditWindowDialog` number field with local 0..max validation, save/cancel, a server-sentence snackbar
flash), 5 en+ar keys, analyze clean; `return_policy_write_test` (4 cases, real repo + `ApiStub`) green;
screen-state census comment corrected from "read only" (the kind stays `form`). Repo A Contract suite
298 passed (+3). **A merchant holding only the app can now SET the return window, not only read it.**

**INV-006(c) — the backorder policy, now FULL-STACK WRITE** (this session, T07): two Laravel write doors
`POST api/admin/backorder-policy/default` (`storeDefault`) and
`POST api/admin/backorder-policy/products/{product}/promise` (`promise`), the admin-app WRITE twins of the
web `Edit Products`-gated backorder screen. They invent NO rule: both reuse
`BackorderPromises::rememberDefault`/`rememberPromise` whole — the store default applies to products
CREATED FROM HERE ON (no existing `stock_order_status` touched) and a promised date is INFORMATION about an
already-permitted sale, never a permission (the two oversell readers, `ProductStockService::mustNotOversell`
and `PaymentController::assertStockAvailable`, read neither the list nor this document), so NEITHER door is
the live stock-rule change CLAUDE.md §2 reserves to the owner. The gate is the shared `resolve()`:
`instanceof User` first (a shopper/driver token that passed `custom.auth` is refused), then operator-first
`isAbleTo('Edit Products')`, then `AdminApiStore::forPrincipal()` (query only, intersected with the
principal's own stores — a body `store_id` writes nothing and an operator naming no store gets `no_store`,
never literal store 1). **The product id is the ROUTE param (`whereNumber`), never a body key** —
`rememberPromise` re-checks the product's own store (`Product` is unscoped, so the `withoutGlobalScopes`
lookup + `store_id` equality is the whole control; foreign→`product_not_in_store`, unknown→`unknown_product`),
and an empty date CLEARS the promise. Every refusal is HTTP 200 + `status:0` keyed on `data.outcome`, never a
401; a success answers the refreshed read envelope with `outcome: saved`, so the client adopts the
authoritative state. `index()` refactored onto shared `resolve()`/`policyPayload()`/`saved()`
(behaviour-preserving; read door still green). **tenant-authz-reviewer CLEAN on all seven points** (store
from principal never body; product id from route; operator-first gate with no literal-1; non-User refused
first; never 401; unscoped-model explicit predicates; no oversell-permission change) — one low/theoretical
product-id existence oracle, reused verbatim from the web twin and gated behind `Edit Products`, flagged for
completeness, no change needed. `BackorderPolicyApiWriteDoorTest` (19 cases) + TWO verdict-census entries
(both NEW paths) + `BackorderPolicyApiContractTest` (+4 write cases). The two WRITE phrases a merchant can
actually hit (`'...change the backorder policy.'`, `'Choose one of the backorder options.'`) were added to
`resources/lang/{en,ar}.json` (2 keys each), matching the RET-02 precedent exactly: the WRITE not-authorised
and the invalid-choice phrases are translated, while the read-only `'...view the backorder policy.'` and the
`'Choose a store first.'` shared across all 11 admin-API doors stay English by that standing convention
(`phraseFor` → `trans()` returns the English string unchanged when no key exists). **Server
manifest 259→261** (two new paths) **and flutter 137→139** (`backorderPolicyDefaultUrl`,
`backorderPolicyPromiseUrl` — the promise carries a `{product}` placeholder resolved via `.replaceFirst`, the
`membership_tier` idiom, so the call site contributes no path text); ApiContract count+hash+changelog + parity
§2 (137→139) updated; repo B `endpoint_contract_test` count 136→138 + API mirror + `client-endpoints.json`. +
Flutter repo B: `backorder_policy_repository.setDefault`/`promiseDate`, a shared `_write()` on the controller
(write state kept apart from the read's; `fold<bool>` pinned), and on the screen a `RadioGroup` choice dialog
for the store default + a per-product date-picker dialog (set/clear), 5 en+ar keys, model exposes a public
`backorderChoiceLabel` so the selector labels through the one map; analyze clean (`RadioGroup`, not the
deprecated `RadioListTile.groupValue`); `backorder_policy_write_test` (6 cases, real repo + `ApiStub` keyed by
method) green. Repo A Contract suite 302 passed (+4); ApiContract Unit 19 passed; both census gates green.
**A merchant holding only the app can now SET the store backorder default and PROMISE a restock date, not
only read them.**

**CHAN-001(a) — the store's sales channels, now FULL-STACK READ** (this session, T07): Laravel read door
`7935330cb` (`GET api/admin/sales-channels`, the admin-app READ twin of the web
`MerchantChannelController::index` screen) onto the SAME channel services through
`App\Support\Channels\MerchantChannelAccess` — a `channels` list (id/code/name/is_enabled/is_ready/
catalogue_authority/default_publication/rule_count and a `sync` tally {synced,failed,refused}), an
`imports` ledger projected to the web table's five columns (channel_code/channel_store_id/
external_order_id/first/last seen), and the server's own `authorities`/`publication_states`/`sync_states`
vocabularies so the app lays out badges without a second copy of a set that could drift. **`available:false`
(channel tables not installed) is a SUCCESS with empty lists, a stated absence, not an error.** NO MONEY —
a channel is a code, two switches, an authority and a tally; the door writes nothing (every channel write
stays on the web panel behind `OperatorCatalogueWrite`). **Authorization reuses `MerchantChannelAccess`
whole (`refusalFor` + `storeIdFor`): principal-type refused first, then the permission limb operator-first
on `Manage Products`, then the store resolved from the principal's owned set (the attacker-writable
`current_store` only CHOOSES within owned stores, never widens), never request input; STORE-UNAWARE in
faithful parity with the web twin's own gate.** Every refusal is HTTP 200 + `status:0` keyed on
`data.outcome`, never a 401. **tenant-authz-reviewer CLEAN on all six questions** (no findings; one noted
by-design operator READ reach matching the F206-preserved boundary, read-only so no write boundary
crossed). 11-case door + 4-case contract + verdict census + route-coverage gate; server manifest 251→252.
+ Flutter screen repo B `f52b63a` (model/repository/controller/screen fail-closed, `API.salesChannelsUrl`,
a Settings-hub `Manage Products` tile → `SalesChannelScreen`, 17 en+ar keys, dark+RTL, a collection —
loading + error-with-retry + a two-sentence empty state (no channel connected vs tables not installed),
per-channel enabled/ready chips and a three-way sync tally; a11y breadth +1, screen-state collection
57→58, client contract 128→129; `json['sync']` wrapped in `jsonMap()` for the parser-handoff ratchet)
+ repo A manifest sync folded into `7935330cb` (flutter-endpoints.json 129→130 +
FlutterEndpointManifestTest count+hash+changelog). **A merchant holding only the app can now see which
channels are in step or failing and the external orders claimed**; all channel writes stay on the web panel.

**ANA-SUMMARY(a) — the merchant analytics summary, now FULL-STACK READ** (this session, T09): Laravel read
door (`GET api/admin/merchant-analytics`, the admin-app READ twin of the web `/analytics` summary) onto the
SAME `App\Support\Analytics\MerchantAnalyticsFigures::forStore()` reader the web screen uses — a `kpis` block
of the five OPERATIONAL figures (orders, visits, conversion, customers, retention), each a
`{value, caveats, authoritative}` projection of the web reader's `CaveatedFigure`, plus a `period` block
(key/from/to/days/was_asked_for/clamped) and `store_id`/`locale`. **The period is opt-in**: with no
`?ss_period=` the door answers the default 30-day window (`was_asked_for:false`); `AnalyticsPeriod::fromRequest`
parses it only when present, and a clamp is REPORTED (`clamped:true`) not hidden. **NO MONEY** — the web
reader's `payments`/`profit` money tiles are deliberately NOT projected (the H2 financial-review gate is
deferred, and surfacing a figure is not the same as acting on it); the five surfaced figures are counts and
ratios. **Caveats travel as machine KEYS** (`array_values($figure->caveats())`), not the web reader's locale
prose `hint`/`period`, so the app owns its own labels and no SetLocate runs on this door. **Authorization reuses
the report gate whole**: `App\Services\ReportAccess::permits($principal, 'Manage Reports')` — the EXACT predicate
the `ReportPermission` middleware enforces for the web `/analytics` route (null→false, operator→true, tenant
owner→true, else `isAbleTo('Manage Reports')`) — after refusing a non-`User` principal first (a shopper/driver
token passes `custom.auth` but `auth('web')` is null); STORE-UNAWARE in faithful parity with the web gate, and
the store resolved from the authenticated principal via `AdminApiStore::forPrincipal` (the attacker-writable
`current_store` only CHOOSES within owned stores), never request input. Every refusal is HTTP 200 + `status:0`
keyed on `data.outcome`, never a 401. **tenant-authz-reviewer CLEAN on all six questions** (no findings; the one
nuance — `ApiResponser::success()` stamps a `max_price:0` constant on every envelope — is already pinned by the
contract test on the RAW body, not scoped to `data`). 11-case door (99 assertions, incl. the three census legs:
owning-merchant-reads, staff-without-permission-refused, foreign-merchant-resolves-own-store) + 4-case contract
(68 assertions, `max_price===0` pinned on the raw body + no money key in `data`) + verdict census +
route-coverage gate; server manifest 252→253.
+ Flutter screen repo B (model/repository/controller/screen fail-closed, `API.merchantAnalyticsUrl`,
`MerchantPermissions.manageReports` constant, a Settings-hub `Manage Reports` tile → `MerchantAnalyticsScreen`,
12 en+ar keys, dark+RTL, a FORM screen — loading + error-with-retry + a period card + a read-only note + five KPI
cards each marking "Qualified" when `!authoritative` or caveats are present; a11y breadth +1, screen-state form
navigable 58→59, client contract 129→130, `kpis['orders']` etc. wrapped in `jsonMap()` for the parser-handoff
ratchet, `.tr` dynamic-sites ratchet 14→15 for the five label keys)
+ repo A manifest sync (flutter-endpoints.json 130→131 + FlutterEndpointManifestTest count 130→131 + new hash
`ac357f418…` + changelog). **A merchant holding only the app can now read their store's operational KPIs**; the
money tiles stay on the web analytics screen behind the deferred H2 gate.

**TAX-RATES(a) — the store's tax classes and their rates, now FULL-STACK READ** (this session, T07): Laravel
read door (`GET api/admin/tax-rates`, the admin-app READ twin of the web `taxes.index` + `taxes.show` screens
rendered in ONE list) onto the SAME store-scoped `taxes`/`tax_methods` tables — a `classes` list each carrying
its `methods` (the rate as a trimmed percentage string, the priority, a `shipping_taxed` flag, and the
country/state/city jurisdiction resolved from the GLOBAL reference tables, null = applies everywhere), plus a
`tax_enabled` flag read from the store setting. The admin API exposed only the bare class NAMES (`taxlist`) and
never the rates, so a merchant on a phone saw a "VAT" class existed and not what percentage it charges or where.
**TENANCY IS THE EXPLICIT `store_id` PREDICATE, STATED BECAUSE IT HAS TO BE: `Tax` and `TaxMethod` register NO
global scope and are absent from `config/tenancy.php`'s `scoped_models`** (the cross-tenant leak
`TaxController::callerOwnsTax()` and the F263 docblock on `TaxMethod::tax_methods()` both record), so BOTH queries
carry `->where('store_id', $storeId)` with `$storeId` from the principal (`AdminApiStore::forPrincipal`), never
request input; the method query mirrors `TaxMethodDataTable::query()` exactly (strict `store_id`, so a null-store
legacy row or an F263-injected foreign row the web screen does not show never travels). **NO MONEY** — a tax rate
is a percentage, a policy parameter, not a currency amount; no price, order total or computed-tax figure is
surfaced, the contract pins `max_price===0` plus a regex that no money-shaped key rode into `data`. **Authorization
is the web `TaxController::index()` gate, three limbs** (operator-first via `UserPolicy::isOperator`, then the
type-`admin` tenant owner, then `isAbleTo('Manage Tax')` — a seeded name, no new row), after refusing a non-`User`
principal first (a shopper/driver token passes `custom.auth` but `auth('web')` is null); no literal-store-1 hazard
(`forPrincipal` refuses an operator who named no store). Every refusal is HTTP 200 + `status:0` keyed on
`data.outcome`, never a 401. **tenant-authz-reviewer CLEAN on all six questions** (certain on each; recommended
for commit as-is). 12-case door (72 assertions, incl. the three census legs + a rogue foreign-store method row
dropped + the `tax_enabled` flag + pagination) + 4-case contract (`max_price===0` + money-key regex) + verdict
census + route-coverage gate; server manifest 253→254.
+ Flutter screen repo B (model/repository/controller/screen fail-closed, `API.taxRatesUrl`,
`MerchantPermissions.manageTax` (pre-existing constant), a Settings-hub `Manage Tax` tile → `TaxRateScreen`,
13 en+ar keys, dark+RTL, a COLLECTION screen — loading + a readable-but-empty state (no class configured) +
error-with-retry + a tax-off notice + per-class cards listing each rate method with its percentage, jurisdiction,
priority and a shipping chip; a11y breadth +1, screen-state collection navigable 59→60, client contract 130→131;
no parser-handoff or `.tr`-dynamic ratchet move — the methods list is iterated with `jsonList`, all `.tr` keys are
literals)
+ repo A manifest sync (flutter-endpoints.json 131→132 + FlutterEndpointManifestTest count 131→132 + new hash
`c218fa39…` + changelog). **A merchant holding only the app can now see what each tax class charges and where**;
every tax write stays on the web panel.

**IMMEDIATE NEXT:** another T07 Phase-04 commerce residual with a shipped web surface but no admin-API
door / Flutter screen (the RET/INV/PRICE/ORD/CHAN pattern) — pick one not-yet-verified requirement from the
Phase-04 traceability rows.

**Then the next unblocked slices, each scoped in the T03–T11 table above** (pick by lowest risk /
readiness, do not pre-expand all): the read-door family (T07/T08/T09/T10) is worked through, so the
next slices are the UI recompositions **T04** (merchant surface) / **T11** (operator KYC roster),
which need no API, and **T06** P03-D-02 (bilingual docs article pair) / **T05** CUST-005 (no-script
storefront review submission), which are storefront/docs. Further read doors remain (a second
Marketing/SaaS/Analytics surface, each with a Flutter half via T12 parity). (T03's E14 stock-restore
census was PIVOTED OFF —
low product value against the documented method-brace-walk census trap; money path already pinned by
`MerchantCancelRestockTest`/`CancellationLedgerSemanticsTest`. Next T03 effort → a surface-bearing
merchant residual from the Phase-02 audit's 31 missing rows.)

Method, each slice: read the phase's `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` rows, pick ONE
coherent not-yet-verified requirement whose web surface exists but whose admin-API door / Flutter
screen does not (the RET/ANA shape); implement reusing the existing service (no second engine); drive
with a door + contract test; register in the admin-API censuses; regenerate manifests; run the
tenant-authz-reviewer on any input-id/order/payment handler BEFORE commit; then the Flutter half;
commit+push both and update this queue. One `php artisan test` process per worktree; watch the cgroup
memory (`memory.usage_in_bytes` vs `limit_in_bytes`), not `free`; scratchpad is shared (stdin heredoc
for commit messages). Do not stop after each slice to ask — continue the next unblocked one.

`PROJECT-STATE.md`'s NEXT EXECUTABLE ACTION should point here as the active queue.

---

# PHASE 07 — STORE SYRIA APP BUILDER & CUSTOMER MOBILE COMMERCE (Amendment 04, 2026-12-21)

Owner-authorized **additive** extension (منشئ تطبيقات المتجر). Scope, components, requirement IDs
(`AB-REQ-*`) and boundaries: `docs/development/master-plan/AMENDMENT-04-PHASE-07-APP-BUILDER.md`.
**This section is reported on its own ledger and is NOT folded into the 394 baseline figures.**
Three repos: A `syriastore98` (Laravel, hosts the App Builder service), B `StoreSyria_app98` (merchant
admin Flutter, kept separate), C `app-unlock` (White-Label customer template + generator; since
2026-12-22 that template lives in A under `mobile/white-label/`, and C is its backup and history).

**Two tracks, reported separately, never equated:** A = generation service (config→validate→generate→
verified source package); B = customer commerce integration (generated app talks to current Store Syria
via contract-tested APIs). A generated ZIP is source, not a production app.

Each row: `WAVE | status | objective | deps | repo | acceptance`.

```
AB-01 | DONE (this session) | register amendment + roadmap; reconcile baseline; verify D-044; feature branches | none | A | amendment+roadmap committed, baseline untouched, D-044 retired-key verified in app-unlock source
AB-02 | DONE (2026-12-21) | verify generator contract end-to-end; two-merchant generator-level isolation + 0 legacy-identity findings | AB-01 | C | EVIDENCE: app-unlock HEAD 88d7123d — test/generator + test/native all pass (1,462 + the git-history provenance census passes once the clone is de-shallowed; the single failure on a --depth 1 clone is an environment artifact, not a generator defect); scan_legacy_identity 0 hard / 322 soft over 1,610 files; generator's own two-synthetic-merchant isolation+determinism+non-mutation tests green; android/ios/asset transforms wired in allTransforms
AB-03 | DONE (2026-12-21) | Laravel App Builder persistence + tenant authorization + private storage | AB-01 | A | slices 1/2a/2b/2c-i/2c-ii: projects+drafts, immutable revisions (I-1), content-addressed assets + private disk (§4.3/§4.4 Firebase-secret refusal, D-019), template-version registry (I-6) + checks, export request/result machine (I-3 dedupe, I-4 once-only). Ownership enforced by explicit 403 (scope never sole check); 6 new tenancy test files all green; each slice tenant-authz-reviewed CLEAN. Residuals recorded (D-019 TOCTOU, double-finish/export concurrency — real-MySQL concerns; HTTP-door abort translation)
AB-04 | PARTIAL (doors + workspace v1..v5; rest owner-gated; 2026-12-21) | premium bilingual merchant App Builder workspace (identity/branding/capabilities/Firebase/export) | AB-03 | A | DONE: slice 1 admin-API doors (show/project/draft, tenant-authz CLEAN) + the Flutter workspace v1 in StoreSyria_app98 (`claude/focused-shannon-23zfkl` @ 071bd60) — repository/model/controller/screen consuming the doors, bilingual AR/EN RTL/LTR, create + save-config with optimistic-lock conflict handling, no store id sent, refusals 200-not-401. `app_studio_write_test` 6 + `app_studio_screen_test` 4 passed; registered in screen-state/semantics censuses + endpoint contract (150->153); analyze clean on flutter 3.47.7. v2 (2026-12-21, Laravel 463b57e57 + Flutter b6d5449): the show door now returns the decoded secret-free `data.draft.form` (echoed through the store-authorised projectPayload — no cross-tenant/secret surface, saveDraft stores exactly the posted config) so the editor PREFILLS, and the Flutter editor gained a short-description and a brand-colour (hex) field that round-trip (prefill proven in app_studio_screen_test; 10 Flutter tests + 7 Laravel door tests green). v3 (2026-12-21, Laravel d5f6f5edf + Flutter 184bdd3): the merchant ASSET UPLOAD surface — GET/POST `api/admin/app-studio/assets` wiring AppStudioAssetService (image byte-sniffed, Firebase file refused if it carries server creds + summarised without its key, D-019 cross-store collision, all refusals 200 status:0 with data.code), and the Flutter workspace assets section with an image picker + a Firebase file picker (.json/.plist) and the uploaded-file list. 12 Laravel door tests + 9 Flutter controller + 4 screen tests green; tenant-authz CLEAN (no-path-from-filename, secret-refusal-before-store, cross-tenant isolation); contract endpoints 153→154. v4 (2026-12-21): the SIMULATED VALIDATION PREVIEW — GET `api/admin/app-studio/validate` runs a platform-side `AppStudioDraftValidator` over the store's saved draft form + asset kinds (NO generator, persists nothing) and answers `{simulated:true, ok, issues}`, each issue carrying code/field/severity only (no form value, no asset bytes); rules = app_name_required/primary_color_invalid (error), short_description_long/no_app_icon (warning), firebase_one_platform (info). The Flutter workspace gained a "Preview check" card with a run button and a bilingual issue list coloured by severity (localised per `app_studio_issue_<code>`, raw-code fallback). 8 validator unit + 15 Laravel door tests + 12 Flutter controller + 5 screen tests green; tenant-authz CLEAN (store from principal, withoutGlobalScopes+explicit store predicate, secret-free result, operator cross-tenant by-design-only); contract endpoints 154→155; declared in the translation dynamic-key census (15→16) and the fixed-header shape census (map-built Column, harmless). v5 (2026-12-21): CAPABILITY TOGGLES — an additive `capabilities` column on the PLATFORM template-version registry (operator-declared `{key,default,locked,label_en,label_ar}`, no capability invented here), a read door GET `api/admin/app-studio/capabilities` composing the menu with the merchant's saved choices (`AppStudioCapabilitySchema`, store from principal, locked pinned to default, secret-free), and the Flutter workspace "Features" card with a bilingual switch per capability saved through the EXISTING draft-save door (`form.capabilities`, merged to preserve identity). 8 composer unit + 6 door tests (28 door-file total) + 3 Flutter controller + 1 screen test green; tenant-authz CLEAN; Unit/Ci+Governance 554 green; contract endpoints 155→156; shape census second map-built Column (same file, still one entry). REMAINING (next slices, non-redistribution): none independent — the EXPORT/DOWNLOAD UI and commercial activation stay owner-gated (Wave 10). Cross-repo manifest sync (vendored flutter-endpoints.json) is an AB-10 step. No Health Tools (D-044)
AB-05 | DONE (service; 2026-12-21) | isolated generation worker + jobs + verified private exports | AB-03 | A | ExportVerifier (§5.5 independent recompute + secret scan), AppStudioExportRunner (argument-array invoke no shell; verify-before-store; scratch cleanup), app-studio:run-exports drain (fairness + lease recovery), app-studio:prune-exports retention. All tenant-authz-reviewed (one prod config-key defect caught+fixed). OWNER-GATED, not built: merchant export request/download doors (handing source to a merchant = source redistribution, disabled pending owner rights) — behind the AB-06 activation gate (OFF). Real Dart invocation + §5.5 byte-parity shared fixture (GAP-160) are infra/cross-repo follow-ups
AB-06 | PARTIAL (ops done; gate owner-gated; 2026-12-21) | Super Admin App Builder ops + SaaS activation gate | AB-03,AB-05 | A | OPERATOR OPS VISIBILITY DONE: `GET api/admin/app-studio/operator/overview` (operator-only via UserPolicy::isOperator, operator-first; refuses merchant/customer/driver 200-not-401; platform-wide cross-tenant read by role; secret-free ids/store_key/state/counts) + operatorOverview() service + AppStudioOperatorDoorTest 4 passed (operator sees cross-tenant overview; merchant/customer/driver each refused 200-not-401), route censuses green, tenant-authz-reviewed CLEAN (only a real super-admin reaches the cross-tenant data; secret-free payload; no route shadowing; driver case added per the review's one LOW note). ACTIVATION GATE owner-gated (Wave 10): it guards the merchant export/download doors which are source redistribution, disabled pending owner rights, so building it now has no non-gated consumer and would be speculative commercial plumbing. No new commercial permission invented
AB-07 | DONE (2026-12-21) | two-merchant end-to-end generation + cross-tenant isolation tests | AB-05 | A+C | `AppStudioTwoMerchantE2ETest` 3 passed: two synthetic merchants run the full pipeline (project→asset→draft→freeze→request→drain→succeeded) via the real services + fake generator; distinct per-project archive dirs + distinct tree hashes; B cannot read A's export (403)/revision(403)/assets(403), cross-project export id 404; idempotency (same revision→same export, I-3); platform-failure retry → fresh export. Generator process faked (no Dart); every Laravel tenancy boundary real. Expired-download-link test deferred with the owner-gated download door
AB-08 | DONE (2026-12-21; impl authorized by owner, superseding the measured-only gate; built the additive versioned api/v1 customer API reusing existing Laravel engines + the config-selected app-unlock adapters — scope reconciled to the AB-09 approved journeys, not all 171 legacy 6amMart calls; see B-FINAL block below) | customer commerce API compatibility matrix + essential adapters | AB-01 | A+C | MEASUREMENT DONE (`docs/development/master-plan/AB-08-CUSTOMER-API-COMPATIBILITY-MATRIX.md`): the app-unlock customer template calls a 6amMart-style `/api/v1/…` API — 171 distinct endpoints across ~30 domains, 0 served by syriastore98 main (0%). The plan's "adapters behind existing interfaces (no parallel engines)" premise is refuted — there is no Store Syria customer API to adapt to. IMPLEMENTATION owner-gated: building it introduces new order/cart/checkout/payment/wallet financial semantics + a public `/api/v1/` contract + an architecture choice (build a customer API vs re-platform the app's data layer) — all escalation-required per Phase-02 rules. Track B reported separately from Track A; blocked on owner decision. **SERVER SIDE DONE (Stream A, 2026-12-21):** architecture chosen = build a thin additive versioned `api/v1/{slug}/…` FACADE over the existing engines (not all 171 legacy calls — scope = the AB-09 approved journeys). Delivered + tested (`tests/Feature/Api/V1`, 51 passed / 239 assertions): A0 foundation (shared StorefrontCustomerResolver single-sourced with the legacy resolver; v1.store + v1.customer middlewares; store-from-route, customer-from-principal; refusals 200-not-401), A1 config, A2 auth (store-scoped register/login — closes the legacy global-email match — logout, reused forgot-password), A3 profile+addresses (per-customer ownership), A4 catalogue (store-scoped; detail-by-id where(store_id)+where(id)), A5 wishlist+reviews. Money path (A6 cart, A7 coupon, A8 shipping/payment, A9 checkout COD, A10 orders, A11 loyalty) DELEGATES to the existing hardened handlers behind custom.auth+v1.store+v1.customer — no competing engine, no new financial semantics, no live payment. Commits 48d661e1b→4de934236. Negative tests bite-checked; tenant-authz-reviewer clean on A0/A2/A3. REMAINING: the app-unlock Flutter client (Stream B, AB-09) consumes this; cross-repo re-verification (AB-10/Stream E)
AB-09 | DONE (COD journey, 2026-12-21; impl authorized by owner; both halves built and tested — see B-FINAL block below; live digital payment stays owner-gated) | complete approved customer mobile commerce journeys | AB-08 | C | discovery→auth→profile→catalogue→search→cart→checkout→COD→orders→coupons→loyalty→notifications; config-selected app-unlock adapters (B01..B11) against the api/v1 contract; no amounts sent (server-authoritative totals), no new financial semantics, no live financial txns (digital-payment adapters sandbox/fake)
AB-10 | DONE (2026-12-21; full integrated verification across all three repos after Stream A/B implementation — prior DONE-partial superseded; see B-FINAL block below) | integrated automated verification across all three repos | AB-07,AB-09 | A+B+C | each repo gates green; cross-repo contract tests; tenant isolation + security. EVIDENCE (@ Laravel 89bdefa96 on `claude/phase07-app-builder`): **A (syriastore98)** — Unit green; Contract 326 passed (3298 assertions, exit 0); authoritative **Feature 23373 passed (335039 assertions, 5100s) WITH a real summary line + markers** (not an OOM-truncated run), then the known-outcome manifest gate exit 0 — observed outcome set matches the manifest EXACTLY (0 declared failures, 0 declared skips, 0 errors, nothing undeclared). **B (StoreSyria_app98 @ 0737693)** — flutter 3.47.7 analyze 0 errors / 0 warnings / 247 infos + 3582 passed. **C (app-unlock)** — 3383 passed. **Cross-repo contract** — 6/6 shared admin-API endpoints agree against the vendored `flutter-endpoints.json` manifest. **INTEGRATION-GAP SWEEP (the point of AB-10):** running the FULL Feature suite surfaced 13 red census assertions across 6 files — App Builder code added in AB-03..AB-06 while `tests/Feature/Tenancy` and `tests/Feature/Security` sat in no per-slice test set (the drift CLAUDE.md §3 records for those paths). Every one verified against source as a legitimate inventory extension, NOT a cross-tenant/unscoped-money defect: 6 files EXTENDED with measured evidence (model partition 124→131; DB:: raw entry points 598→601 with 3 parent-confined/store-named sites; builder-raw projection 162→163 operator-gated; storefront BelongsToStore carriers 17→18; courier-door routes 270→278, order-writer set unmoved; admin-API verdict coverage 62→69 with each app-studio path redirecting to its door test's 3 principals) — never relaxed, never added to the manifest. 68 passed / 1691 assertions; committed 89bdefa96. **BLOCKED LEG (Wave 10, owner-gated):** the C customer-commerce-API cross-repo verification depends on AB-08/AB-09 (new financial semantics + public customer API), which are not built and stay owner-gated; nothing merged to main
AB-11 | DONE (2026-12-21) | final engineering handoff + deferred commercial-release checklist | AB-10 | A | DELIVERABLE: `docs/development/master-plan/AB-11-PHASE-07-ENGINEERING-HANDOFF.md` — the three-track readiness report (A source-generation engineering-complete for built scope; B customer-commerce measured + impl owner-gated; C commercial-release deferred to owner in full), wave dispositions AB-01..AB-11, the AB-10 gate evidence (A Contract 326 / Feature 23373 + manifest gate exit 0; B flutter 3.47.7 analyze 0/0/247 + 3582; C generator 3383; cross-repo 6/6) with the 6-file integration-gap sweep table, and the 11-item DEFERRED COMMERCIAL-RELEASE CHECKLIST (commercial rights/redistribution, SaaS activation gate OFF, AB-08/AB-09 build authorization, H1 security + H2 financial reviews, incident #120, APP_KEY rotation, production migrations, live-provider verification, human visual/linguistic acceptance, signing-secret custody). Branch state recorded: A `claude/phase07-app-builder`, B `claude/focused-shannon-23zfkl`, C `app-unlock main` (AB-02 read-only); nothing merged to main; clearly namespaced to avoid the three-"Phase 7" collision (CLAUDE.md §4). No commercial/acceptance/deploy decision made or implied
```

**PHASE 07 CONTINUATION POINT (owner full-engineering authorization, 2026-12-21).** The owner authorized completing AB-04/06/08/09/10. Progress:
- **DONE + pushed (syriastore98 `claude/phase07-app-builder`, heads up to `e3d12c4ad`):** the ENTIRE Laravel `api/v1` customer commerce API (Stream A). A0 foundation (`StorefrontCustomerResolver` shared with the legacy resolver; `v1.store`/`v1.customer` middlewares; store-from-route, customer-from-principal; refusals 200-not-401), A1 config, A2 auth (store-scoped register/login/logout + reused OTP recovery), A3 profile+addresses, A4 catalogue, A5 wishlist+reviews, A6 cart, A7 coupon, A8 shipping/payment, A9 checkout (COD), A10 orders, A11 loyalty. Money path DELEGATES to existing hardened handlers. `tests/Feature/Api/V1` 51 passed / 239 assertions; `tests/Contract/CustomerApiV1ContractTest` 4 / 78 (contract pinned). tenant-authz-reviewer clean on foundation/auth/profile and the whole money-path wiring. No new financial semantics; no merge to main.
- **NEXT — Stream B (app-unlock, branch `claude/phase07-customer-commerce` already created off main @ 88d7123).** MUST FOLLOW THAT REPO'S OWN GOVERNANCE (its CLAUDE.md + `.claude/rules/backend-integration.md`), discovered 2026-12-21 — do NOT shortcut it: (1) run its session-start protocol (read `docs/project/PROJECT-STATE.md`, `SESSION-HANDOFF.md`; Store Syria drift check); (2) record the new `api/v1` endpoints in `docs/integration/API-CONTRACT-MATRIX.md` as EXISTS_COMPATIBLE at the recorded syriastore98 commit (`e3d12c4ad`, branch `claude/phase07-app-builder`) WITH the contract-test reference (`tests/Contract/CustomerApiV1ContractTest`) — the rule forbids hard-coding Store Syria endpoint shapes until the matrix marks them compatible with a contract test; (3) build the client as a CONFIG-SELECTED ADAPTER behind the existing per-feature repository/service INTERFACES (separate impls, not edits to the legacy 6amMart repos; legacy `LegacyEndpoints` + its golden `test/goldens/legacy_endpoints.txt` stay untouched); (4) prefer the opaque store key (`MerchantRuntimeConfig.storeKey`) over slug where possible — note the api/v1 contract is slug-based, record that in the matrix/`BACKEND-GAP-REGISTER.md`; (5) then the approved AB-09 journeys; (6) update that repo's PROJECT-STATE/SESSION-HANDOFF/CHANGELOG/OPEN-ISSUES and push. Seam: `lib/core/config/merchant_runtime_config.dart` carries `storeSlug`+`apiBaseUrl`. Toolchain: Flutter 3.47.7 at `/opt/flutter-sdk/flutter/bin` (installed this session; `flutter pub get --enforce-lockfile` already run, exit 0). Contract spec = `CustomerApiV1ContractTest` + the `v1/{slug}` route group. (A premature hard-coded client drafted this session was REMOVED for violating rule (3)/(2); start from the matrix entry.) **IN PROGRESS (app-unlock `claude/phase07-customer-commerce`, head `99f137e`):** rule (2) done (api/v1 recorded EXISTS_COMPATIBLE in `API-CONTRACT-MATRIX.md` at syriastore98 `claude/phase07-app-builder` with the contract-test ref); rule (3) foundation = `lib/core/store_syria_v1/` config-selected adapters behind the existing per-feature interfaces, selected only when the merchant manifest `api.backend == "store_syria_v1"`, legacy 6amMart adapters stay registered + default, no hard-coded host/slug (`StoreSyriaV1Client` reads `MerchantRuntimeConfig`). Delivered + tested: auth (register/login/logout/recovery, 5 tests) and profile (read + UPDATE via `PUT api/v1/profile`, 5 tests) — 10 adapter tests pass, analyze clean on 3.47.7. Backend gaps recorded in that repo's `BACKEND-GAP-REGISTER.md` §14 (GAP-V1-01 profile image upload, GAP-V1-02 signed-in password change, GAP-V1-03 address geo lookups — v1 carries numeric ids, no name/picker lookups; write half of addresses deferred on GAP-V1-03). NEXT: catalogue adapter (keystone — unblocks wishlist/cart/checkout which all parse `Product.fromJson`), then wishlist+reviews, cart+coupon, shipping+payment, checkout(COD), orders, loyalty. **UPDATE 2026-12-21 (owner authorised the financial engineering; B01–B11 schedule registered):** the full B01–B11 schedule is in the task queue. **B01 (backend) DONE on this branch `254a51ff2`:** additive api/v1 reads `GET products/by-slug/{slug}` (GAP-V1-05) + `geo/{countries,states,cities}` (GAP-V1-03), contract-tested, no census moved, not merged. **Stream B (app-unlock `claude/phase07-customer-commerce`, head `e160e3b`) — the full COD purchase journey is CONNECTED:** catalogue browse, search, wishlist, reviews, cart (money keystone, WorkDo→CartModel mapping, mutation-verified), coupon (server-authoritative), shipping, address read, checkout+COD — all config-selected, 49 adapter tests green, NO amounts sent (server-authoritative totals), no new financial semantics. Remaining Stream B: B08 payment-methods list, B09 orders+tracking, B10 loyalty+referrals, B11 reconcile + product-detail (now unblocked by `254a51ff2`), then B-FINAL (reopen AB-10 full gate across the three repos). 9 backend gaps recorded in app-unlock BACKEND-GAP-REGISTER §14 (GAP-V1-01..09; V1-03/05 backend-closed by B01).
- **DONE + merged (Stream C, AB-04 finish):** Laravel generation-request + job-progress + export-detail/checksum + INTERNAL download doors (synthetic fixtures; redistribution stays OFF) and the merchant workspace UI. Integrated into `claude/phase07-app-builder` via merge `9b98c8b55`.
- **DONE + merged (Stream D, AB-06 finish):** super-admin ops (template versions/worker/queue/job history/failure diagnostics/artifact lifecycle/audit) + a SERVER-SIDE enforceable commercial-activation gate, OFF by default (no invented pricing/quotas). Integrated into `claude/phase07-app-builder` via merge `9b98c8b55`.
- **DONE (Stream E, AB-10 re-run), head `3385d0fe1`:** full integrated gate GREEN on the merged tree (A0 Stream A api/v1 + merged C + D). UNIT 11044 passed / 1 skipped (450502 assertions, 749s, exit 0); CONTRACT 330 passed (3376 assertions, 47s, exit 0); FEATURE 23473 passed (337229 assertions, 5420s, exit 0); known-outcome MANIFEST gate exit 0 — observed outcome set matches `.github/known-test-outcomes.json` EXACTLY (0 declared failures, 0 declared skips, 0 errors, nothing undeclared). The integration-gap sweep (the point of AB-10) surfaced 11 red census assertions across 11 files — api/v1 + App Builder code added while `tests/Feature/Tenancy`, `tests/Feature/Security` and the Unit censuses sat in no per-slice set (the CLAUDE.md §3 drift). Every one verified against source as a legitimate inventory EXTENSION, not a cross-tenant/unscoped-money defect (operator audit-reader gated defense-in-depth, v1 token mints `['storefront']` not `['*']`, v1 review author = authenticated `$c->id`, order_detail self-scopes via resolveViewableOrder, 21 api/v1 i18n keys added en+ar, forgot-password 3→6, relay-channel v1 checkout uri, product-line figures, g1 mutation-harness anchors) — never relaxed, never added to the manifest. tenant-authz-reviewer CLEAN on the two production changes. Commits `5a8781347` + `3385d0fe1`. No merge to main.
- **B-FINAL — integrated verification COMPLETE across all three repos (2026-12-21). AB-08/09/10 DONE; AB-11 + this roadmap updated with the tested commits. Exact tested heads:**
  - **A `syriastore98` @ `f98383ffc`** (branch `claude/phase07-app-builder`): UNIT **11,041 passed / 1 skipped**, exit 0; CONTRACT **332 passed (3,420 assertions)**, exit 0 (admin API + the new `api/v1` customer surface, re-measured on this head); FEATURE **23,483 passed (337,394 assertions)** in 5,716s with a real summary line + exit markers (NOT OOM-truncated; worktree held quiet, nothing merging in, single `php artisan test` process); known-outcome MANIFEST gate **exit 0** — 23,483 testcases observed, outcome set matches `.github/known-test-outcomes.json` EXACTLY (0 declared failures, 0 declared skips, 0 errors, nothing undeclared). The two-merchant App Builder generation + cross-tenant isolation (AB-07) and the App Builder journey ride inside this Feature run.
  - **B `StoreSyria_app98` @ `0737693`** (branch `claude/focused-shannon-23zfkl`): flutter 3.47.7 `analyze` 0 errors / 247 infos; `flutter test` **3,582 passed / ~80 skipped**, exit 0 (AB-10 baseline).
  - **C `app-unlock` @ `9df6334`** (branch `claude/phase07-customer-commerce`): flutter 3.47.7 `flutter test` **3,447 passed**, exit 0 (incl. the 16 Store Syria v1 adapter MockClient suites + `test/generator` + `test/native`); `analyze` 0 errors (145 info + 70 warning inherited baseline); `dart run tool/scan_legacy_identity.dart` **0 hard findings** (322 soft baseline — template carries no real merchant identity, D-023); CI supply-chain/format gate green (`lib/core/store_syria_v1` in the format path list, `dart format`-clean).
  - **Cross-repo:** shared admin-API endpoints agree against the vendored `flutter-endpoints.json` manifest; the customer-commerce leg is exercised by the `api/v1` Contract cases (A) against the config-selected adapter MockClient suites (C). The full COD journey is wired end-to-end: config → catalogue → product detail (by-slug) → cart → coupon → shipping → address → checkout → COD → orders → loyalty. Money invariants preserved: no amounts sent (server-authoritative totals/tax/discount/shipping), prices parsed not re-rounded, duplicate order submission server-guarded, coupon/loyalty decided by the Laravel engines. 9 backend gaps recorded (app-unlock `BACKEND-GAP-REGISTER.md` §14, GAP-V1-01..09), none a money-correctness gap.
  - **Still owner-gated (Track C / AB-11 §5):** live digital payment (only COD wired; digital-payment adapters sandbox/fake), live-provider calls, H1 security + H2 financial reviews, commercial activation + source redistribution, APP_KEY rotation, production migrations, human acceptance. NO merge to main on any repo; all three on feature branches.
- **Still owner-gated (never self-execute):** commercial activation/redistribution, live payments, H1/H2, incident #120, APP_KEY rotation, production migration/deploy, human acceptance.

**Hard boundaries (Amendment 04 §5):** no merge to main / no deploy; additive reversible dev migrations
only; reuse existing auth/tenant/RBAC/audit/storage/queue/SaaS; no competing commerce engines; no
invented commercial/financial semantics; commercial activation + public purchase + source redistribution
stay DISABLED; never store production signing secrets or Firebase Admin keys; safe argument-array
process invocation only; D-044 Health Tools stay retired; app-unlock template stays merchant-neutral;
Store Syria read-only from C's side. Gated/separate: H2, new security reviews, #120, APP_KEY rotation,
production migrations, human visual/linguistic acceptance, live-provider verification, commercial rights.

**Continuation point (Phase 07, updated 2026-12-21).** TRACK-A GENERATION BACKEND COMPLETE and pushed on
`claude/phase07-app-builder` (head `b323df691`): AB-01, AB-02, **AB-03** (persistence, 5 slices), **AB-05**
(service: ExportVerifier + runner + drain + prune), **AB-06 ops** (operator overview), **AB-07** (two-merchant
isolation E2E), and **AB-04 slice 1** (merchant admin-API doors). Every slice tenant-authz-reviewed CLEAN
(one real production config-key defect caught + fixed). 161 App Studio + census/config tests green.

NEXT EXECUTABLE (independent, not gated), mostly in OTHER repos/families:
- **AB-08** (Track B): re-measure the customer-app ↔ Store Syria customer-API compatibility matrix
  (app-unlock customer template vs current `syriastore98` main), produce a versioned contract-tested matrix.
- **AB-04 remainder**: the premium bilingual (AR/EN RTL/LTR) merchant App Builder workspace UI consuming
  the AB-04 doors — the non-redistribution config surface (identity/branding/capabilities/Firebase upload,
  draft, freeze, check status). The merchant EXPORT/DOWNLOAD UI is owner-gated (below).
- **AB-09** (after AB-08), **AB-10** (integrated 3-repo verification), **AB-11** (handoff).

OWNER-GATED, NOT self-executed (isolated, Wave 10): the merchant export **request/download** doors and the
**commercial-activation gate** — handing generated source to a merchant is source redistribution, disabled
until the owner establishes rights. AB-05's service generates and privately holds source; exposing it to
merchants is the owner's commercial decision. Also gated: H1/H2 reviews, real-Dart invocation wiring +
§5.5 byte-parity shared fixture (GAP-160), production migrations, no merge to main.

## PHASE 07 — AB-03 continuation brief (next executable, 2026-12-21)

**Blueprint:** `app-unlock/docs/architecture/STORE-SYRIA-PLATFORM-INTEGRATION-DESIGN.md` §4 (data model)
gives the full `app_studio_*` schema, columns, constraints, immutability rules (I-1..I-8),
content-addressed assets (§4.3), Firebase handling (§4.4, refuse admin/private-key material at upload),
audit via `AuditLog::record` with the `app_studio.` action prefix (§4.5), and tenancy (§4.6).

**Verified live Laravel conventions (2026-12-21, main 1a4bddd1a):**
- `app/Models/Concerns/BelongsToStore.php` exists; adds `StoreScope`; **does NOT auto-populate
  `store_id` on create**; controllers MUST still `abort_unless($model->isOwnedByStore($id) && $callerOwns($id), 403)`.
  `StoreScope::apply()` filters `current_store ∪ {stores whose created_by = creatorId()}` (merchant root).
- `config/tenancy.php` `scoped_models` is the allow-list; `null_tenant => 'open'` means the scope adds
  NO predicate when no tenant resolves — never rely on the scope alone (per-controller 403 is mandatory).
- `AuditLog::record($action, $subject, $old, $new)` exists (`app/Models/AuditLog.php`); old/new carry
  ids/hashes/field-names only, never secrets/manifest content.

**AB-03 first slice (do this first):** migration `app_studio_projects` + `app_studio_drafts` (additive,
dev-only, idempotent `Schema::hasTable` guards, no GATE-F names, no money columns); models
`AppStudioProject` (BelongsToStore; `store_key` = `st_`+ULID, immutable; unique `store_id`; only `state`
+ `template_pin` mutable) and `AppStudioDraft` (unique `project_id`, `row_version` optimistic lock);
add both to `scoped_models`; a tenant-scoped service with explicit 403 ownership checks; a cross-tenant
denial Feature test (store A cannot read/mutate store B's project/draft) driving customer+merchant+driver
principals per CLAUDE.md §1; run via `php artisan test`.

**KNOWN RATCHET COST (CLAUDE.md), handle up front or the build goes red out-of-slice:**
adding files under `app/Models/` is asserted against `glob('app/Models/*.php')` by
`tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest` (the "most models Cachable" totals) and the
scoped-models table by `ClaudeMdScopedModelClaimTest`. Update the CLAUDE.md model-caching paragraph
totals and the scoped-model table **in the same commit** as the new models (the integrator-approved
way; do NOT make a new model `Cachable` to dodge the exception list, and do NOT hide it in a
subdirectory). New App-Builder models are NOT `Cachable` (they are operational/audited like
`AuditLog`), so they join the exception list. Run `tenant-authz-reviewer` before committing (new
multi-tenant tables holding merchant Firebase config + export links = exactly the sensitive surface).

**Then:** AB-04 (dashboard), AB-05 (worker/exports), AB-06 (super admin), in Track A; AB-08/AB-09 Track B
(re-measure the 167-call customer API matrix vs current main, build adapters behind existing interfaces).
Branch `claude/phase07-app-builder` (Laravel) off main 1a4bddd1a; app-unlock clone de-shallowed at 88d7123d.

**AB-03 slice 1 — DONE + tenant-authz reviewed (2026-12-21).** `app_studio_projects` + `app_studio_drafts`
migration (additive, hasTable-guarded), `AppStudioProject` (BelongsToStore, on `scoped_models`, store_key
`st_`+ULID minted once) + `AppStudioDraft` (reached only via its project), `AppStudioProjectService`
(explicit 403 ownership via `withoutGlobalScopes()`+compare, no request-input ids, optimistic-lock 409),
`AppStudioProjectTenancyTest` (5 passed). CLAUDE.md model-census updated (124→126 / 46→48 exceptions /
scoped table +AppStudioProject / ELEVEN→TWELVE); `tests/Unit/Tenancy` 41 passed; config gates green.
tenant-authz-reviewer: **CLEAN** for cross-tenant/ caller-input/ isolation. Carried residuals:
(a) `findForStore` returns 404 for absent vs 403 for foreign — a low-severity id existence oracle (public
identity is the opaque `store_key`, not the sequential id; design §4.6 specifies the explicit 403); the
controller slice may collapse both to 404 if it prefers. (b) **CONTROLLER FORWARD-DEPENDENCY (AB-04,
must get its own tenant-authz review):** the whole isolation guarantee rests on the controller passing the
**authenticated principal's own** store id as `$callerStoreId`/`$storeId` — NEVER `$request->store_id` or
a query value (the guard-class trap, CLAUDE.md §1); derive it via the resolved session/owned-store check,
carry the full guard stack, and a tenancy denial must be **403 not 401** (401 force-logs-out the Flutter
app). (c) `base_revision_id` kept out of `AppStudioDraft::$fillable`; the revision slice sets it by
property after validating same-project/store ownership.

**AB-04 slice 1 — App Studio admin-API doors (2026-12-21, tenant-authz review CLEAN).**
`app/Http/Controllers/Api/AppStudioApiController.php` (GET `app-studio` show, POST `app-studio/project`
create idempotent, POST `app-studio/draft` save), three routes in the `api/admin` group
(`custom.auth`+`AdminApiLog`). Store resolved from the authenticated principal via
`AdminApiStore::forPrincipal` (never request input); non-User token refused 200 `status:0` (never 401);
no approved fine-grained permission invented (gate = User principal + owned store, operators pass);
payload is secret-free (ids/store_key/state/versions). `AppStudioApiDoorTest` 7 passed (merchant
journey + idempotent create + optimistic-lock 409 conflict + cross-tenant isolation + caller-supplied
foreign `?store_id` refused via `AdminApiStore` limb 1 + customer/driver refused 200-not-401 +
operator-no-store). Route censuses 90+ passed; Contract+routing green. The reviewer's two
non-blocking hardening items were applied: dead `refuse()` params trimmed, and the explicit
foreign-`store_id` limb-1 case added. The Flutter client half (the mobile App Builder screen consuming
these doors) is the AB-04 remainder, with the full premium bilingual dashboard UI; the
revisions/assets/exports tables are AB-03 slice 2.

**AB-03 slice 2a — immutable revisions (freeze layer, 2026-12-21).** `app_studio_revisions` migration
(additive, hasTable-guarded, NO `updated_at` per I-1, no money/GATE-F names), `AppStudioRevision` model
(NOT Cachable; `booted` guard throws on update/delete — §4.2 I-1 append-only; `$timestamps=false`;
`$guarded=['*']` — immutable, no caller-fillable field), `App\Support\AppStudio\CanonicalManifest` (the
canonical manifest text + SHA-256 the revision identity is taken over — I-7; byte-equality with the Dart
generator is GAP-160, deferred to the export-integrity slice), and three service methods on
`AppStudioProjectService`: `freezeRevisionForStore` (authorise project → decode draft → canonicalise →
allocate per-project `revision_no` with the previous as `parent_revision_id` → set draft
`base_revision_id` by property on the owned draft, the slice-1 residual (c); refuses an empty draft 422),
`revisionForStore` (403 for a foreign/cross-project revision id), `revisionsForStore`. Tests:
`AppStudioRevisionTenancyTest` 5 passed (freeze+chain, empty-draft 422, cross-tenant 403 freeze/read/list,
cross-project revision-id 404, I-1 mutation+deletion refused), `CanonicalManifestTest` 4 passed (sorted
keys / 2-space / trailing-newline / order-independent digest). CLAUDE.md model-census 126→127 / 48→49
exceptions / +`AppStudioRevision`; `tests/Unit/Tenancy` 41 passed, `ClaudeConfiguration` 78 passed,
CLAUDE.md 308 lines. tenant-authz-reviewer: **CLEAN** (cross-tenant isolation, revision confinement,
`base_revision_id` property-write, I-1 immutability, no request-input, CanonicalManifest all verified);
one LOW id-existence-oracle note applied — `revisionForStore` now scopes the lookup to the authorised
project so a cross-project revision id is a single 404 (no platform-wide existence oracle), test updated.
Next: AB-03 slice 2b (content-addressed
`app_studio_assets` + `app_studio_revision_assets` binding + private disk), then slice 2c
(`app_studio_exports` + `app_studio_export_events` + `app_studio_template_versions` + `app_studio_checks`).

**AB-03 slice 2b — content-addressed assets + private disk (2026-12-21).** `app_studio_assets` +
`app_studio_revision_assets` migration (additive, hasTable-guarded, no money/GATE-F names; assets unique
per project on `(project_id, sha256, kind)`, §4.3 per-project addressing; revision_assets binding table
`unique(revision_id, slot)` — schema only, populated when the draft→slot contract lands with the
template-contract/UI slice, NOT invented here), `AppStudioAsset` model (NOT Cachable; `booted` guard
throws on update/delete — §4.2 I-5 immutable; `$timestamps=false`; `$guarded=['*']`), a private
`app_studio` disk in `config/filesystems.php` (local driver, `visibility=private`, DELIBERATELY no `url`
key — the `kyc` pattern), and `AppStudioAssetService`: `recordImageAsset` (PNG/WebP sniffed from BYTES
not extension, 2 MiB cap, content-addressed upsert — same bytes return the same asset, one blob),
`recordFirebaseAsset` (§4.4: refuses server-credential material BEFORE storing anything —
`firebase_admin_credentials_present`, bytes discarded; `meta` keeps only the non-secret summary, NEVER
the client API key; D-019 cross-store `client_app_id` collision refused 409
`firebase_app_already_registered` without naming the other store), `assetsForStore`. Storage path is
`app-studio/{project_id}/assets/{sha[0:2]}/{sha}` — built from project id + digest only; `original_name`
is sanitised display text and never part of a path. Every method authorises the project first (slice-1
403); no id from request input. Tests: `AppStudioAssetTenancyTest` 7 passed (content-address + dedupe,
non-image byte-sniff refusal, Firebase summary without API key, server-credential refusal with nothing
stored, D-019 cross-store 409, cross-tenant 403 record/list, I-5 mutation+deletion refused). CLAUDE.md
model-census 127→128 / 49→50 exceptions / +`AppStudioAsset`; census + config ratchets green, CLAUDE.md
308 lines. tenant-authz-reviewer: **CLEAN** (isolation, Firebase secret-refusal-before-persist,
no-API-key-in-meta allowlist, path safety, I-5 immutability, private disk all verified). Two LOW
hardening notes recorded as residuals, NEITHER a tenant/secret defect: (i) **D-019 is a TOCTOU check,
not a constraint** — `client_app_id` has a plain index, not a global unique, so two stores could race
past `->exists()` and both register the same Firebase app; unexercisable on SQLite; any enforcement
wants a real-MySQL harness and a locking read on the indexed side (CLAUDE.md §1 warns a lock before a
plain count can be *worse* than none under InnoDB REPEATABLE READ), deferred to the worker/export slice
or an owner decision. (ii) a malformed Firebase file parses `client_app_id = null`, so D-019 does not
engage for it (nothing to collide) — acceptable, noted. Next: AB-03 slice 2c (exports + export_events +
template_versions + checks).

**AB-03 slice 2c-i — template-version registry + draft `--check` results (2026-12-21).**
`app_studio_template_versions` (platform registry, unique `template_id+version`, additive) +
`app_studio_checks` (project-scoped `--check` result, index `project_id+draft_sha256`) migration
(hasTable-guarded, no money/GATE-F names). `AppStudioTemplateVersion` model (NOT Cachable; `booted`
guard enforces forward-only status `draft`→`supported`→`deprecated`→`withdrawn` and freezes
`tree_sha256`/`generator_version`/`image_ref` once supported — §4.2 I-6, reproducibility; a draft is
still editable; platform-level, no store, no merchant write). `AppStudioCheck` model (NOT Cachable;
immutable once `finished_at` set; `project_id`/`requested_by` not fillable). `AppStudioBuildService`:
`openCheck`/`finishCheck`/`latestCheckForStore`/`checksForStore` (all authorise the project first via the
slice-1 403; `finishCheck` scopes the lookup to the authorised project so a cross-project check id is a
404; issues sanitised to code/field/severity only, §4.5 — extra free text dropped) and
`usableTemplateVersion` (platform read, serves only supported/deprecated). Tests:
`AppStudioCheckTenancyTest` 4 passed (open→finish+sanitise, immutable-once-finished, cross-tenant 403
open/finish/list, cross-project check-id 404), `AppStudioTemplateVersionTest` 4 passed (forward-only,
frozen-once-supported, draft editable, registry serves only usable). CLAUDE.md model-census 128→130 /
50→52 exceptions / +`AppStudioCheck`,`AppStudioTemplateVersion`; census + config ratchets green,
CLAUDE.md 308 lines. tenant-authz-reviewer: **CLEAN** on all six points (check cross-tenant isolation,
finishCheck project-scoped lookup → cross-project 404, issue key-shape sanitisation, check
immutable-once-finished + non-fillable identity, template forward-only/frozen-once-supported, no
request-input). One LOW note applied — `finishCheck` now validates `$state` against the enum (422),
closing an inconsistent-verdict + MySQL-truncation gap (`AppStudioCheckTenancyTest` +1 = 5 passed). Three
notes deferred to the 2c-ii HTTP door as residuals (NONE a tenant/secret defect): RuntimeException guards
want an `abort()` translation at the controller; double-finish has no DB-level concurrency control
(`lockForUpdate` is a SQLite no-op — real-MySQL concern); `app_studio_checks.project_id` has an index but
no FK (service always constrains by authorised project, so no isolation impact). Next: AB-03 slice 2c-ii
(`app_studio_exports` + `app_studio_export_events` — the generation request/result machine with I-3 dedupe
idempotency and I-4 once-only result writes), which completes AB-03 persistence and unblocks AB-05 (the
isolated worker).

**AB-03 slice 2c-ii — export request/result machine (2026-12-21, COMPLETES AB-03 persistence).**
`app_studio_exports` + `app_studio_export_events` migration (additive, hasTable-guarded, no money/GATE-F
names; `dedupe_key` nullable unique, pending-scan index `(state,deliver_after,id)` + `(project_id,id)`;
export_events a plain append table). `AppStudioExport` model (NOT Cachable; `booted` guard makes identity
`project_id`/`revision_id`/`template_version`/`generator_version` immutable (I-3) and the four result
hashes write-once (I-4); `$guarded=['*']`; `dedupeKey()` helper). `AppStudioBuildService` export methods:
`requestExport` (authorises BOTH the project AND the revision via `revisionForStore` — an export can never
be minted against another tenant's revision; idempotent — a live export with the same
`(revision,template,generator)` dedupe_key is returned, a failed/expired one carries NULL dedupe_key and
never blocks a retry), `exportForStore`/`exportsForStore` (project-scoped, cross-project export id → 404),
and the worker transitions `claimExport`/`startExport`/`succeedExport`/`failExport`/`expireExport`
(platform-queue ops by export id — the worker is trusted infra, NOT reachable from a merchant door; each
enforces the allowed state machine and appends an event (I-8); fail/expire clear dedupe_key (I-3); succeed
writes result hashes once (I-4)). No secret is ever stored — hashes/sizes/private path/state only.
Tests: `AppStudioExportTenancyTest` 7 passed (idempotent-while-live, failed-releases-dedupe-key→fresh
retry, result-hash write-once, identity immutable, invalid-transition refused, cross-tenant 403
request/read/list + cross-project revision 404, cross-project export-id 404). CLAUDE.md model-census
130→131 / 52→53 exceptions / +`AppStudioExport`; census + config ratchets green, CLAUDE.md 308 lines.
tenant-authz-reviewer: **CLEAN** — the two novel surfaces verified safe: the GLOBAL `dedupe_key` lookup
cannot cross tenants because the key is computed only AFTER `revisionForStore` authorises the revision to
the caller and `revision_id` (single-tenant, globally unique) dominates the key, so a store can only ever
compute/match its OWN export's key; and the untenanted worker transitions are unreachable from any
merchant method and gated by the state machine. Two LOW hardening notes recorded as AB-05 forward
requirements (neither a defect now, neither SQLite-exercisable): (i) bind/validate
`template_version`/`generator_version` (or resolve via `usableTemplateVersion()`) at the worker/HTTP door
to avoid MySQL 16-char truncation, mirroring `finishCheck`'s state check; (ii) the dedupe read-then-insert
has no row lock — catch the duplicate-key violation and re-read when concurrent requests become reachable.
**AND A STANDING REQUIREMENT FOR AB-05: the worker transitions have no ownership predicate by design, so
when a worker route lands it must sit behind worker/platform auth and take the export id from the trusted
queue claim, NEVER from a merchant request body** — a merchant reaching `claimExport`/`succeedExport`/
`failExport` with an attacker-chosen id would be a cross-tenant state-machine write. **AB-03 (Laravel App Builder persistence + tenant authorization
+ private storage) is now COMPLETE across slices 1, 2a, 2b, 2c-i, 2c-ii.** Next on the critical path:
AB-05 (isolated generation worker + jobs + verified private exports) which consumes this machine, and the
AB-04 remainder (Flutter client + premium bilingual dashboard UI) in parallel.

**AB-05a — independent archive verifier (§5.5, 2026-12-21).** `App\Services\AppStudio\ExportVerifier`
(+`ExportVerification` value object) — the pure-PHP "no success before artifact verification" keystone.
Given a generated ZIP and the expected identity it: refuses an unreadable/empty/oversized archive or one
over 20,000 entries (platform_error); refuses an unsafe entry path (`..`/absolute/backslash — archive
injection); parses `merchant-export.json` and checks `template.{id,version,tree_sha256}`,
`manifest.sha256` (I-7) and `generator.version` against the registry/revision; RECOMPUTES
`source_tree_sha256` independently from the entries with the generator's published rule (SHA-256 over
sorted `path \0 (x|-) \0 sha256hex(content) \n`, excluding `merchant-export.json`, exec bit from the ZIP
external attributes) and requires it to equal the archive's claim and any recorded prior-generation hash
(§5.4 reproducibility); refuses a platform secret (PEM private-key block, `service_account`/`private_key`
JSON, `key.properties`, keystore magic `FE ED FE ED`, `.jks/.keystore/.p12/.pfx/.bcfks`) or a template
`never_export` match. Returns a failure_class (`integrity_mismatch`/`platform_error`) + short code only —
never archive content, a secret or a stack trace (§5.7). Streams entry hashing so a large file is not
held whole. Tests: `ExportVerifierTest` 13 passed on crafted real ZIPs built with the SAME rule (valid
pass + recomputed-hash return, tampered-file hash mismatch, missing required file, unsafe path, key.properties,
PEM content, keystore magic, manifest/registry mismatch, non-reproducible rebuild, never_export, missing
archive, executable-bit-affects-identity). No model/census change; no tenancy or request-input surface
(handed an archive path by the orchestrator). Byte-equality with the Dart generator is GAP-160, to be
nailed by a shared-fixture test in AB-05b alongside the orchestration job (which claims exports and WILL
get the tenant-authz review). Next: AB-05b (generation job + safe argument-array invoker, faked in tests,
+ drain command + cleanup, consuming the 2c-ii machine and this verifier).

**AB-05b-i — export generation runner + safe invoker (2026-12-21).** `Generator\GeneratorInvoker`
(interface — the orchestrator/generator boundary, so OQ-2 web-host-vs-worker stays open and the whole
runner is testable without Dart), `GeneratorRequest`/`GeneratorRunResult` (carry only exit code, timeout,
and a truncated code-only stderr digest — never message text, §5.7), `ProcessGeneratorInvoker` (production
invocation: Symfony `Process` with an ARGUMENT ARRAY — no shell, so untrusted scratch paths can't be
word-split/globbed; minimal allow-list env (PATH + config), NOT inherited, so no secret leaks to the
child; wall-clock timeout → platform_error; base command + cwd from config, inert by default), and
`AppStudioExportRunner` — drives a CLAIMED export: start→running, materialise `in/merchant.manifest.json`
(the revision's canonical text) + `in/bundle/` (bound assets, `isSafeRelative`-guarded against path
escape) + empty `out/`, invoke, map the outcome (§5.3: timeout/exit≠0/missing output → platform_error;
exit 1 → input_invalid; exit 0 → verify), VERIFY with `ExportVerifier` before accepting anything, store
the archive + `merchant-export.json` on the private disk at `app-studio/{project_id}/exports/{export_id}/`
(path from immutable ints only, never merchant text), succeed with the result hashes (I-4) — and clean up
the scratch dir in `finally` on every path. On any exception it fails `platform_error`/`runner_exception`
with no message leaked (§5.7). `config/app-studio.php` (non-secret, inert defaults) + `tests/Support/
AppStudio/FakeGeneratorInvoker`. Tests: `AppStudioExportRunnerTest` 6 passed (verified success stores the
archive privately + file_count; input error→input_invalid + dedupe released; timeout→platform_error;
missing output→platform_error; verification fail→integrity_mismatch with NOTHING stored; missing template
version→platform_error) + a premise test asserting the config file resolves under the `app_studio` key
(reads keys `setUp` does not override; verified red when mis-named). No model/census change.
tenant-authz-reviewer: six of seven surfaces CLEAN (no command injection — argument array, no shell; no
env inheritance; no bundle-path escape; archive path from immutable ints only; private disk; verify
strictly before store; scratch cleanup in `finally`; worker transitions unreachable from any merchant
door — no route added). One MEDIUM defect FIXED: the config file was committed as `config/app-studio.php`
(hyphen) while every read uses `config('app_studio.*')`, so in production the slice was inert
(template_unavailable for every export) and the test couldn't catch it (it set the keys in-process) —
renamed to `config/app_studio.php` and added the premise assertion above. One LOW hardening note recorded
as a residual: `ProcessGeneratorInvoker::digest()` extracts the first lowercase token per stderr line
(code-only in practice; the char class already excludes uppercase/leading-digit/punctuation), so a bare
all-lowercase token could pass — tighten to a known-code allow-list when the generator's `--report-json`
lands; not a live leak (no secret takes that shape, and the exception path stores only `runner_exception`).
Next: AB-05b-ii (drain command `app-studio:run-exports` with
fairness + `withoutOverlapping`, lease-expiry requeue, retention prune, and the signed download door — the
one merchant-facing surface, which gets its own review), then the AB-04 Flutter/dashboard remainder.

**AB-05b-ii-A — drain command + fairness + lease requeue (2026-12-21).** `AppStudioBuildService`:
`claimNext(workerId)` (the shared claim routine — oldest queued whose `deliver_after` has arrived and
whose project has NO claimed/running export, then `claimExport`; one running export per project, §5.1
fairness; true atomicity is a MySQL concern, `lockForUpdate` a SQLite no-op), `requeueExpiredLeases()`
(a stuck claimed/running export past its lease returns to `queued` with a backoff `deliver_after` while
`attempts < 3`, else fails `platform_error`/`lease_exhausted`), and a new `RUNNING→QUEUED` transition for
lease recovery (identity and result hashes untouched; dedupe_key kept — a requeued export stays live).
`app/Console/Commands/RunAppStudioExports.php` (`app-studio:run-exports`, scheduled `everyMinute()`
`withoutOverlapping()` in routes/console.php, the `zid:process-events` precedent): requeue expired leases,
then claim+run up to `--max` via `AppStudioExportRunner`, each to a terminal state. `AppServiceProvider`
binds `GeneratorInvoker → ProcessGeneratorInvoker` (a test binds the fake over it). Tests:
`AppStudioExportDrainTest` 4 passed (command drains two tenants' exports to succeeded + archive stored;
claimNext skips an in-flight project; expired lease requeued with attempts preserved + dedupe kept;
attempt-ceiling fails `lease_exhausted` releasing dedupe). No model/census change; platform-worker code,
no HTTP route, no merchant-reachable path. tenant-authz-reviewer: **CLEAN** (drain/claim/requeue reachable
only from the command + runner + schedule + tests, confirmed by repo-wide grep; `RUNNING→QUEUED` driven
only by `requeueExpiredLeases` actor `system`, never merchant-reachable, and identity/result-hash
immutability is enforced at the model layer regardless; a stale re-claimed runner's `succeedExport` is
refused by the state machine; attempt ceiling bounded 1→2→3→fail; no request input). Non-blocking note:
the schedule needs `schedule:run` in the server crontab (same caveat as the sibling scheduled commands).
Next: AB-05b-ii-B.

**AB-05b-ii-B — export-archive retention prune (§6.2, 2026-12-21).** `AppStudioBuildService::
pruneExpiredExports($keepPerProject=2)` — succeeded exports past `expires_at` have their archive bytes
deleted (the export row, with its ids/hashes/history, is KEPT as `expired` via the reviewed
`expireExport`), EXCEPT the latest N successful per project, which are always kept; `deleteArchive`
removes only the export's own `exports/{id}/` directory on the private disk (path from immutable ints).
`app/Console/Commands/PruneAppStudioExports.php` (`app-studio:prune-exports`, scheduled `daily()`
`withoutOverlapping()`). Platform/retention operation, not merchant-reachable, no new state transition.
Tests: `AppStudioExportPruneTest` 2 passed (prunes a stale non-latest-two archive, keeps fresh + the
latest two + a project's sole export). No model/census change. Reuses the already-CLEAN `expireExport`;
deletion is scoped to the export's own directory and the design treats archives as reproducible from
their revision.

**AB-05 Track-A generation SERVICE is now complete and authorised-engineering-done: verifier (AB-05a),
runner + safe invoker (AB-05b-i), drain + fairness + lease recovery (AB-05b-ii-A), retention prune
(AB-05b-ii-B).** **OWNER-GATED, NOT BUILT (Wave 10 / behind the commercial-activation gate): the
merchant-facing export REQUEST and DOWNLOAD doors.** Handing a generated source ZIP to a merchant is
*source redistribution*, which Amendment 04 keeps DISABLED until the owner establishes rights; the
platform may generate and privately hold source (done), but exposing request/download to merchants is a
commercial-activation decision. These doors belong behind the AB-06 activation gate (default OFF,
refusing) and are recorded here as gated rather than self-executed. Next executable (independent, not
gated): AB-07 (two-merchant end-to-end generation via the service + cross-tenant isolation across
manifest/assets/exports/storage), and AB-06's activation-gate MECHANISM in its OFF default. The AB-04
Flutter/dashboard remainder (the merchant workspace reads/draft UI — the non-redistribution parts) runs
in parallel.

---

# FINAL REVIEW WAVES R01–R12 (owner directive 2026-12-22)

Evidence record: `docs/development/R-FINAL-REVIEW-2026-12-22.md`. Boundaries: no APP_KEY rotation,
no incident #120, no history rewrite, no production, no live financial, no commercial activation;
human H1/H2 gates never self-attested; blocked merges stay PR-ready.

**R11 INTEGRATION MAP (syriastore98), measured 2026-12-22**

| Branch | Purpose | Head | Base | Unique vs base | Disposition |
|---|---|---|---|---|---|
| `claude/focused-shannon-23zfkl` | Master Plan line + R-review fixes (integration candidate) | `8acb6723f` | `e6c1ae744` | MP sweep + Lynomia fix + decisions + Phase07 merge + Stripe/COD fixes | **active integration branch** |
| `claude/phase07-app-builder` | Phase 07 App Builder + api/v1 (50 commits) | `0f6e23f9b` | `e6c1ae744` | App Studio, api/v1, Geo, i18n | **MERGED into focused-shannon @ `8505fd0e0`** (zero-conflict) |
| `claude/admiring-goldberg-74e7u4` | pre-Phase-07 integration line | `e6c1ae744` (origin) | — | — | base; superseded by focused-shannon |
| `claude/affectionate-mendel-298yrd` | PR #144 Laravel-12 consolidation | `16428c50a` | `main` | L12 consolidation | **merge to `main` BLOCKED on 2 human gates** (SECURITY-DIFF-REVIEW, independent financial review) — not self-attestable |
| `origin/main` | — | `1a4bddd1a` | — | — | protected; no autonomous merge |

**Merge readiness:** focused-shannon is the consolidated engineering candidate (Phase 07 + MP + the
three R-fixes). A merge of it to `main` is NOT performed: the project's standing gate is that `main`
integration goes through PR #144's two human gates (H1 security-diff + H2 financial), which are the
owner's and cannot be self-attested. Left PR-ready. Nothing merged to `main` this session.

```
# R-WAVES
R01 | requirement review | 394 baseline / 221 verified / 173 open re-confirmed; open set is Wave-10 owner/human-gated (verify-first sweep 2026-12-21 + this review). No NOT-IMPLEMENTED=0 assumption; partials revisited.
R02 | architecture/dead-code | DONE (agent + verify): Stripe 3-decimal FIXED; timezone/created_by/USD/dead-imports recorded (known/deferred). No silent-middleware-drop.
R03 | adversarial security | DONE (agent, independent): api/v1 + App Studio + Lynomia CLEAN; 1 pre-existing latent note (null-store_id customer) recorded.
R04 | financial/commerce | DONE (agent + verify): money paths hardened; POS clamp H2-deferred (in-code); ordersave parity owed (observability).
R05 | feature/journey review | PARTIAL: covered by R03/R04/R08 + prior MP sweep (storefront/INV-006/campaigns/analytics green). Full per-journey UX pass = Wave-10 human acceptance.
R06 | premium UI/UX | NOT STARTED this session (browser/Flutter visual pass; APP_DEBUG off) — continuation point; human visual acceptance is Wave-10.
R07 | import white-label into syriastore98 (mobile/white-label/) + rewire App Builder | DONE 2026-12-22: imported byte-identical, refused at the web root, App Builder compiles the merchant's form into the generator's manifest and builds from the bundled template; a real build from the real generator is proven by `tests/Support/AppStudio/RealGenerationProof.php`; CI workflow `white-label.yml`; order history, order page, tracking and cancel run on api/v1. app-unlock stays as backup and history.
R08 | cross-system compatibility and simultaneous requests | DONE for what was found: COD-500, customer cancel (GAP-V1-10), store currency in the app, and the races in orders, refunds, rewards, checkout, coupons, plans, currency, drivers and plan limits. List, owner questions and H2 items: `R-FINAL-REVIEW-2026-12-22.md`, second round.
R09 | server/hosting compatibility | NOT STARTED — deployment manifests/env templates/worker config. Continuation point.
R10 | integrated testing | IN PROGRESS: governance+appstudio+tenancy+money+v1 slices green on the merged tree; full Unit/Contract/Feature gate = next.
R11 | main-branch integration | Phase07↔MP merged (8505fd0e0); map above; main merge human-gated (PR #144). 
R12 | server-ready package | NOT STARTED — depends on R07/R09. Continuation point.
```
