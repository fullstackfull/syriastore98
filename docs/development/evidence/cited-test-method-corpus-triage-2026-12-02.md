---
title: "The cited-test-method gate read 2% of its corpus — triage of what it could not see"
date: 2026-12-02
gate: tests/Unit/Governance/CitedTestMethodsExistTest.php
instrument: the gate's own detector, driven over a recursive corpus through reflection
---

# 1. The defect in the instrument

`CitedTestMethodsExistTest` exists to catch a documentary citation that names a test method which
does not exist. Its documentary corpus was one `glob()` pattern, `docs/development/*.md`.

**`glob()` is not recursive.** Measured 2026-12-02 on `d881ffdc5`:

| | |
|---|---|
| files that pattern matches | **10** |
| `*.md` files under `docs/` | **505** |
| share of its own subject the gate read | **2.0 %** |

Every document under `phase-1/`, `phase-2/`, `phase-2.5/`, `phase-4/`, `phase-5/`, `phase-6/`,
`lynomia-integration/`, `security/`, `discovery/`, `design-system/`, `integrations/` and `finance/`
was invisible to the gate that exists to check exactly those citations. This is `CLAUDE.md` §3's
recorded hazard at its limit: *a census that cannot see its subject reports a clean result.*

# 2. Re-measurement — method, and why the number here is not the reported one

Measured by driving **the gate's own private `citationsIn()` and `judge()`** over a recursive
`docs/**/*.md` corpus through reflection. No second copy of the scanner: a second brace walk or a
second regex is the hazard `CLAUDE.md` §3 records (85 methods truncated, 157,827 characters never
scanned). `FIXTURE_CLASS_NAMES` and `DECLARED_STALE` were read from the class, not restated.

| | |
|---|---|
| newly visible files read | **495** |
| citations checked in them | **485** |
| **findings** | **60** |
| documents carrying them | **24** |
| already-declared stale citations matched in the new set | **0** |

**The finding lane reported 55 across 20 documents; this run reads 60 across 24.** Both numbers were
produced the same way, so the difference is the tree: this measurement is on the integration tip
`d881ffdc5`, which is later. The figure is therefore quoted with its commit, and not restated
anywhere a test does not check it.

**The resolver's own trap was checked before any finding was believed.** `resolve()` returns null
both for a class nothing declares *and* for a short name **two** classes declare, and those are
opposite facts. All 24 distinct absent class names were grepped across `tests/`, `app/` and
`database/`: every one is genuinely undeclared, 0 ambiguous. No finding here is a resolver artefact.

# 3. The three buckets

| bucket | sites | what it means |
|---|---|---|
| **(a)** the citation rotted | **10** | the case exists under another name, or on another class; the claim is still true |
| **(b)** the method never existed under that name | **36** | a proposal, a retired test, or a former name; the sentence is sound, the citation shape is not |
| **(c)** **the claim is false** | **14** | the document asserts something the code does not do — §6, reported separately and not quietly re-pointed |

## 3.1 Bucket (b) splits in two, and the larger half is not rot at all

**27 of the 36 are PROPOSALS in three dated Phase-1A plan documents** — `03-DATABASE-RECOVERY-PLAN.md`,
`04-INCREMENTAL-IMPLEMENTATION-PLAN.md`, `06-COMPATIBILITY-AND-ROLLBACK.md`, all 2026-10-11, whose own
front matter says *"NOTHING HAS BEEN IMPLEMENTED"* and *"The test suite was NOT run"*. Their column
headings are `Regression test (fails on 41fe2f68)`, `Regression tests (specifications)` and
`Tests that must pass`. A name in those lists is a **specification**, not a citation — a different
speech act, which the detector cannot distinguish and should not try to: any "specification marker"
it learned would be a dangerous-spellings list wearing a safe-set costume, which `CLAUDE.md` §3
records failing twice. The repair is the gate's own second remedy — *take the sentence out of the
citation shape* — and, where the specification demonstrably landed, a real citation of the live case
beside it, so the reader gains something a correct-looking stale name never gave them.

**The remaining 9 are sentences ABOUT a retired or renamed test, under its former name.** Four of the
nine give the successor's real name *on the next line* — the document was already right and only the
shape was wrong.

# 4. Bucket (a) — re-pointed

Class and method are written **apart** in this table on purpose: joined by `::` every row below would
itself be a citation of a method that does not exist, and the gate this document reports on would
report this document. That trap has fired eight times on this project and once inside the gate's own
docblock.

| document | class cited | method cited | the live case |
|---|---|---|---|
| `phase-1/03`, `phase-1/04` | `MigrationHygieneTest` | `test_no_duplicate_migration_basenames` | `test_no_unexpected_duplicate_migration_basenames` |
| `phase-1/04` | `MigrationHygieneTest` | `test_no_migration_conditions_column_type_on_hastable` | `test_plan_id_type_drift_remains_the_only_root_instance` — that method's own message is the column-type-on-`hasTable` concern verbatim |
| `phase-1/06` | `UnauthenticatedRouteBoundaryTest` | `test_no_admin_route_is_reachable_without_auth` | `test_no_administrative_route_is_reachable_without_auth` |
| `phase-1/06` | `AddonInstallTest` | `test_merchant_cannot_install_module` | `test_merchant_cannot_install_a_module` |
| `phase-1/12` | `SettingsRestrictedWriteTest` | `test_premise_the_unrelated_tab_post_reaches_the_domain_branch_for_the_owner` | `test_premise_the_owner_can_make_theme_settings_delete_the_custom_domain`, whose docblock states that premise word for word |
| `phase-2/PHASE-02-TEST-EVIDENCE` | `DeliveryBoyScopeTest` | `test_the_merchants_own_driver_passes_the_guard` | `..._passes_the_guard_and_the_handler_completes` |
| `phase-2/RESUME-POINT-2026-10-27` | `SecretSettingNonSettingStoresTest` | `test_an_empty_box_arrives_as_null` | `..._and_resolve_treats_it_as_absent` |
| `phase-6/PHASE-06-POPULAR-COUPON-...` | `StorelessMerchantDashboardTest` | `test_the_refus` | `test_the_refusal_ends_the_session_itself` |
| `phase-5/evidence/p5-11-stat-hint-...` | `StatHintIsVisibleTest` | `test_twelve_hints_on_this_component_across_seven_files` | `test_the_hint_count_on_this_component_is_the_measured_one_across_ten_files` |

**Three of those are TRUNCATIONS the document wrote with an ellipsis**, and they are worth naming as a
class. A citation cut off at `test_the_refus…` or `test_an_empty_box_arrives_as_null…` is unresolvable
by construction — nobody can run it — so the repair is to write the name whole, not to teach the
detector to forgive an ellipsis. The gate already forgives a *line wrap*; an ellipsis is a choice.

**The fourth row is a figure that rotted out of a method name.** `test_twelve_hints_..._seven_files`
became `..._is_the_measured_one_across_ten_files`: the live test deliberately stopped carrying the
count, because a figure in a method name is a duplicated figure. The document's claim — that the case
pins which surfaces use the component — is still true.

**AND IT HAD NOT ACTUALLY STOPPED CARRYING ONE, WHICH THIS ROW DID NOT NOTICE — 2026-12-16, lane
premium-superadmin.** `..._across_ten_files` is itself a figure in a method name, and it was already
wrong when this triage was written: the file count was eleven by then and the paragraph above reads
as if the duplication had been discharged. It went to fourteen, and `P06-06` slice 4 took it to
seventeen, at which point `CitedTestMethodsExistTest` caught the Phase-5 README citing a method that
no longer existed. The method is now
`test_the_hint_count_on_this_component_is_the_measured_one_across_the_files_that_carry_it` — no
figure at all — and the README citation follows it. **The lesson is this row's own, one step
further: moving a figure from "twelve/seven" to "ten" is not removing it, it is restating it, and a
restated figure rots exactly as fast as the one it replaced.**

# 5. Bucket (b) — specifications and former names, taken out of the citation shape

Where a specification demonstrably landed, the live case is now cited beside it. Thirteen did:

| specified in | as class | as method | shipped as |
|---|---|---|---|
| `03` | `MerchantOrderTotalTest` | `test_merchant_order_rejects_undeclared_total_mismatch` | `OrderTotalReconcilerTest`, same method name |
| `03` | `OrderConcurrencyTest` | `test_order_cannot_oversell_stock` | `OrderStockConcurrencyTest`, same method name |
| `04` | `OrderCurrencySnapshotTest` | `test_order_insert_persists_currency_code_and_symbol` | `MigrationPortabilityTest`, same method name — that class's docblock says it is `04`'s Increment 2 criteria "turned into tests" |
| `04` | `CustomerSoftDeleteTest` | `test_customer_login_succeeds_on_from_zero_schema` | `MigrationPortabilityTest`, as criterion 2 |
| `06` | `AdminListRouteAuthTest` | `test_admin_list_routes_require_authentication` | `AdminApiSurfaceTest`, same method name |
| `06` | `OrderNoteAuthTest` | `test_add_order_note_rejects_anonymous` | `AdminApiSurfaceTest`, `..._and_writes_nothing` |
| `06` | `RouteInventoryTest` | `test_zid_statuses_test_route_no_longer_exists` | `UnauthenticatedRouteBoundaryTest`, same method name |
| `06` | `ApiThrottleTest` | `test_api_group_applies_throttle_middleware` | `AdminApiSurfaceTest`, same method name |
| `06` | `DeliverySyriaStatusAuthTest` | `test_status_webhook_rejects_request_without_platform_header_and_secret` | `DeliverySyriaWebhookTest`, `test_the_webhook_refuses_a_request_with_no_platform_header` |
| `06` | `UserMassAssignmentTest` | `test_password_is_not_mass_assignable` | `UserAuthorizationTest`, same method name |
| `06` | `StoreResetPasswordTest` | `test_merchant_cannot_reset_another_tenants_password` | `UserAuthorizationTest`, same method name |
| `06` | `AdminListEndpointAuthTest` | `test_orderlist_rejects_authenticated_caller_for_a_store_they_do_not_own` | `AdminApiSurfaceTest`, `test_admin_list_routes_reject_a_store_the_caller_does_not_own` |
| `06` | `ChangeStoreOwnershipTest` | `test_merchant_cannot_switch_to_a_store_they_do_not_own` | `TenantSwitchTest`, `test_user_cannot_switch_into_a_store_they_do_not_own` |

**Fourteen specifications were NOT re-pointed, deliberately.** No single live case could be identified
for them without guessing, and the gate's own docblock is explicit that *"guessing would be the wrong
kind of fix, because a wrong citation reads as verified."* They are left as specifications, out of the
citation shape, naming nothing they cannot deliver: the `OrderFinancialWriteTest`, `ModelHasTableTest`,
`CurrencyConversionTest`, `UsersPlanIdTypeTest`, `ApiLogRedactionTest`, `DeliverySyriaRouteInventoryTest`,
`SecretHygieneTest`, `NoHardcodedSecretsTest`, `CheckoutTamperingTest` and `OrderMoneyPrecisionTest`
rows, plus the soft-delete exclusion case and the roll-back notification case.

One near-miss is recorded because rejecting it was the judgement that mattered: `06`'s
`OrderMoneyPrecisionTest` row specifies an **order total at SYP scale round-tripping**, and
`OrderTotalReconcilerTest` carries `test_syp_scale_aggregate_round_trips_exactly`. They are not the
same claim — the live case exercises the reconciler's arithmetic on `99999999999999.9999`, not a
stored `DECIMAL(18,4)` column's round trip, which is what row B20 is about. Re-pointing it would have
put a plausible, checkable, **wrong** citation under a correct sentence.

# 6. Bucket (c) — the fourteen sites where the document asserts the opposite of the code

These are reported in full, with the measurement, in the lane's report. They are **not** repaired by
re-pointing alone: a correct citation under a false sentence sends the reader to real code that
disagrees with the words beside it, which is worse than the stale name. Each is repaired at the
citation **and** at the claim, dated and measured, except where the remaining question is a
disposition this lane does not own — those name the owner and the decision instead.

| # | site | the document says | the code says |
|---|---|---|---|
| c1 | `phase-1/10-NEXT-WORK-PACKAGES` | *"no migration creates either column"*; both driver endpoints *"answer 500 to every caller"*; the holes are *"latent"* | `2026_11_02_000500_add_commission_columns_to_delivery_boys_table.php` creates both, and `CredentialBoundaryTest` carries `test_the_driver_create_endpoint_is_live_and_creates_in_the_callers_own_store`. `CLAUDE.md` §1 already records the dump refuting this file's claim |
| c2 | `phase-2/PHASE-02-TASK-LEDGER` F243 **and** `phase-2/screenshots/p2-wsc-dashboard/README` | *"division restored"*, and names the ratchet as the case that *keeps* the fan-out compensation | the live case is `DashboardFigureHonestyTest::test_the_sales_figure_is_printed_as_real_money_with_no_divisor`: the divisor is **gone** |
| c3 | `phase-2/PHASE-02-TASK-LEDGER` F257 | *"NOT FIXED, BECAUSE IT IS NOT AN ENGINEERING CALL"*, and names a case asserting a cancelled order **is counted** | `DashboardOrderValueTest::test_a_cancelled_order_is_excluded` and `..._is_excluded_for_every_return_status`: the `orWhere` became `where` |
| c4 | `phase-2/PHASE-02-HANDOFF` F240 **and** `phase-2/PHASE-02-TEST-EVIDENCE` | *"**Not fixed.**"* | `PlanCouponRefusalPersistsNothingTest::test_f240_the_free_plan_coupon_is_consumed_only_after_the_plan_activates` — *"the write that F240 removed"* |
| c5 | `phase-4/PHASE-04-GAP-138-...` ×2 | `P5-FIN-6` is *"**NOT** done and **NOT** started"*; `getProductStatus` has *"no `benefit` branch at all"*; the tripwire *"must be rewritten"* by whoever takes it | the branch is there and calls `benefitChargeStatus()` then `claimBenefitCharge()` before `claimGatewayReturn()`; the tripwire **was** rewritten to `GatewayCallbackDestinationTest::test_the_storefront_return_verifies_a_benefit_capture_before_claiming_the_return`; `BenefitCaptureVerificationTest` adds ten behavioural cases |
| c6 | `phase-6/PHASE-06-IAM-FAMILY` | the operator gate's blast radius *"is 57 routes, measured 2026-11-30"* | the live premise case is `PlatformOperatorOnlyPrincipalTest::test_premise_the_measured_blast_radius_matches_the_recorded_partition`. The document's own next sentence says the figure is a copy and dates it for exactly this reason — and it drifted again |
| c7 | `security/P01-ORD-01-COUPON-POLICY-DEFERRAL` ×2 | the pin *"asserts `orders.coupon_price = 0.0` and `final_price = 200.0`"*, and *"fails on purpose"* pending the fix | `OrderTotalCouponTest::test_a_flat_coupon_discounts_the_charged_total` asserts `coupon_price = 50.0`, `product_price = 200.0`, `final_price = 150.0`. The fix landed; the "known bad" case is gone |
| c8 | `phase-6/PHASE-06-POPULAR-COUPON-...` | the plan card's behaviour under rule B *"is covered by"* a named case, *"and was not independently measured here"* | no class of that name has ever existed. The nearest live harness, `OperatorRankingsMirrorF257Test`, asserts the **opposite** rule: `test_a_plan_bought_three_times_unpaid_outranks_one_bought_once_and_paid` |
| c9 | `phase-1/PHASE-01-G1-G2-JOURNEY-EVIDENCE` | the pin *"asserts both directions: 500 without the reset, 200 with it"* | `CustomerJourneyTest::test_premise_the_admin_panel_layout_is_no_longer_shadowed_by_a_theme` asserts the collision is **fixed**. Already `DECLARED_STALE` for the sibling sentence in the gap register, owned by Phase 03 / theme work — this is its second site, and it was invisible |
| c10 | `phase-1/PHASE-01-CLOSURE-EXECUTION` | names a `CodStateMachineTest` case about Gate F and the delivered trigger | no such case. The class carries `test_the_delivered_trigger_is_withdrawn_and_says_so` and `test_the_delivered_trigger_has_not_been_reinstated_anywhere`, and which is meant is a reading of the sentence — `P01-D3`'s owner. Already `DECLARED_STALE` for the same sentence in the traceability matrix; this is its second site |

**c9 and c10 are the argument for this lane in one line.** Both sentences were already declared stale
in `DECLARED_STALE` — at their *other* site, inside the 10 files the gate could see. The gate has
stood over a named, understood, owner-assigned defect at a second site the whole time and could not
see it. A declared entry is not coverage of a claim; it is coverage of one spelling of one line.

# 7. What was NOT done, and why

* **No entry was added to `DECLARED_STALE`.** It is not a parking space, and widening a corpus into an
  exemption list would be the gate's own docblock violated by the change that widened it.
* **No requirement STATUS was rewritten.** c1, c3, c5, c7 and c8 each bear on a requirement row or a
  register disposition (`AUTHZ-16`/`AUTHZ-18`, F257, `P5-FIN-6`/`GAP-138`, `P01-ORD-01`/D1, the
  `Popular Plan` ruling). The citation and the claim are corrected and dated where measured; the
  disposition is named for its owner.
* **Nothing in `.github/known-test-outcomes.json` was touched.**
