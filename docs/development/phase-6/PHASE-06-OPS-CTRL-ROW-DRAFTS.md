# `OPS-001`…`003` and `CTRL-001`…`004` — seven measured row drafts

**DRAFT ONLY. Nothing here is spliced into `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` by this
document, and no Status below is settled.**

> **THE SPLICE HAS SINCE HAPPENED, so read the matrix and not this file for any row's current
> text.** `CTRL-001`…`CTRL-004` and `OPS-001`…`003` now have their own rows in
> `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`, and those rows have moved on: `CTRL-001`'s and
> `CTRL-002`'s contrast caveat — *"nobody has run the compositing contrast harness"* — was
> discharged on 2026-12-01 by `evidence/control-views-contrast-2026-12-01/`, and the Gap and Next
> action bullets below still carry the pre-measurement wording. They are left unedited because this
> is the historical draft; CLAUDE.md's rule is that a duplicated figure is only safe if something
> checks it, and nothing checks this copy, which is precisely why it must not be read as current. Written 2026-12-01 by the SAAS lane on the integrator's
instruction, which split the work deliberately: *the measurement is mine, the judgement is theirs*,
because creating seven rows moves ratcheted per-phase figures and that reconciliation has to be
consistent in one hand.

This is `GAP-174`'s next action, specified **2026-11-25** and never run. It is not an undiscovered
tracking gap — it is a **known, specified, unexecuted** one, stated in the matrix itself.

---

## 0. Before splicing: four things to get right

### 0.1 THE RE-KEY SOURCE IS `P06-04`, NOT `P06-05` — correcting my own misattribution

I reported the keying-gap text as `P06-05`'s. **It is `P06-04`'s.** Measured: `P06-04` spans the
section headed *"Phase 06 — scope (derived)"* whose Requirement field is `"controls, operations"`,
and it is that row whose Gap says:

> *"**So the real gap is that `OPS-001`…`003` and `CTRL-001`…`004` have no rows of their own in this
> matrix** — their work is tracked under this derived number instead, which is the same class as the
> 20 recovered-and-untracked requirements."*

and whose Next action specifies the re-key. **`P06-05` is a different row**: its Requirement is
`"platform admin"`, it maps to §06-A `ADM-001`/`ADM-002`, and both of those **already have rows** —
so `P06-05` is a duplicate-of-tracked-requirements problem, not this one. Splicing against `P06-05`
would re-key the wrong row.

### 0.2 WHICH EXISTING ROW CLAIMS WHAT, so the splice is a RE-KEY and not a duplicate

| built thing | the row that claims it today |
|---|---|
| `/platform/operations`, `/platform/resources`, `/platform/incidents`, feature control, maintenance | **`P06-04`** ("controls, operations") — Status `NOT IMPLEMENTED`, body already corrected to say every original factual claim in it was false |
| the operator's navigation entries for all of the above | `ADM-001` (the navigation census) |
| `store_360` | **`ADM-002`** — not this family's, and the support lane's |
| `/platform/revenue`, `/platform/analytics` | `SAAS-007`, `ANA-*` |
| the five public policies' editor and public page | **`P06-04`** today; `CTRL-003` below is where they belong |

**So all seven drafts below re-key work currently certified under `P06-04`.** Nothing below should
create a row beside a surviving `P06-04` claim on the same surface: `P06-04`'s own Next action says
to *"retire the `P06-NN` number from the certification claim"*, and if both stand the same surface is
counted twice in the per-phase figures.

### 0.3 THE ORDERED-READING CAVEAT APPLIES TO ALL SEVEN

`DECISION-ID-REGISTER.md` marks both families **COUNT-MATCHED** — `OPS` 3 ids / 3 texts, `CTRL` 4
ids / 4 texts — and says plainly: *"The per-id order below is the source's own bullet order — the
plan does not number the bullets, so the pairing is an ordered reading, not a stated mapping."*
Every Status below therefore rests on an ordered reading that **no test can resolve**, exactly as
the `SAAS`, `SUPPORT` and `KYC` rows record. It belongs in each row's Gap and is written there once
per row rather than assumed.

### 0.4 WHAT MOVES WHEN THIS IS SPLICED

- the Phase 05+06 verified/total pair in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s per-phase rows,
  which **`MasterPlanTraceabilityCountsTest::test_the_instruction_file_quotes_the_per_phase_figures`
  asserts against CLAUDE.md §4's table**;
- the 379/193/186 totals in CLAUDE.md §5's first row;
- `MASTER-PLAN-GAP-REGISTER.md`'s `GAP-174` disposition, and `GAP-195`'s `OPS-002` keying;
- **and this very file takes `docs/development/phase-6/` from 29 markdown files to 30**, which the
  same test globs and compares against CLAUDE.md §4. That one digit is edited in the same commit as
  this file, because leaving it would hand the integrator a red required gate.

---

## 1. `OPS-001` — monitor servers, databases, queues and integrations

### `OPS-001` — OPS. Operations and monitoring

**Status (draft): PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «مراقبة الخوادم وقواعد البيانات والطوابير والتكاملات.» — *Monitor servers, databases, queues and integrations*. **Per-id text is COUNT-MATCHED** (3 ids, 3 texts); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §06-D, the OPS table, row 1; currently certified under the derived row P06-04`
- **Owner decisions:** None required for the clause. `GAP-367` raises one the owner alone can answer — *what does production actually run for `SESSION_DRIVER`* — which is a question about the deployment, not about this requirement.
- **Expected behaviour:** An operator can see the state of the servers, the database, the queues and the integrations the platform depends on.
- **Actual behaviour (measured 2026-12-01 by executing the named tests, not by reading):** **Three of the four nouns are measured; the fourth reports CONFIGURATION rather than HEALTH, and that is the gap.** `GET /platform/operations` ships behind `PlatformOperatorOnly` (`SuperAdminOperationsController`), and `SaasOperationsProbe` exposes **25 measurement methods**, enumerated: database — `databaseConnectionName`, `databaseDriver`, `databaseName`, `databaseServerVersion`, `databaseSizeBytes`, `databaseTableCount`, `databaseReachability`, `databaseConnectionsInUse`; queues — `queueConnectionName`, `queueDriver`, `queueTable`, `queuedJobs`, `failedJobs`, `failedJobsTable`, `failedJobsState`; cache and session — `cacheDriver`, `cacheStoreName`, `cacheState`, `cacheRowCount`, `sessionDriver`, `sessionState`, `sessionRowCount`; integrations — `paymentGatewayEnablement`, `mailTransport`, `otpIntegrations`. **The integration methods answer "is it switched on and configured", not "did it fail"** — which is `GAP-368`, and the screen says so in its own words rather than implying its list is complete. `GAP-367` is distinguished **by name** on the same screen (`table_absent`, not `not_database`) with a premise test asserting the `sessions` table really is absent, so the day a migration lands the test says so.
- **Implementation:** `app/Services/SaasOperationsProbe.php`, `app/Services/SaasPlatformOperations.php`; `app/Http/Controllers/SuperAdminOperationsController.php`; `resources/views/superadmin/platform_operations.blade.php`; `routes/web.php` (`platform/operations`, `PlatformOperatorOnly`); the operator navigation entry in `app/Listeners/SuperAdminMenuListener.php`
- **Evidence (executed 2026-12-01):** `tests/Feature/Saas/PlatformOperationsScreenTest.php` — **18 passed, 55 assertions**; `tests/Unit/Saas/PlatformOperationsMeasurementTest.php` — **35 passed, 426 assertions**; `tests/Unit/Operations/OperationalFigureProvenanceCensusTest.php` — **4 passed, 2,692 assertions** (the both-directions census that no figure on the surface is invented); `tests/Support/Security/bin/verify-ops-measurements-on-mysql.php` (registered on `run-mysql-verifications.sh`); `GAP-367` and `GAP-368` in `MASTER-PLAN-GAP-REGISTER.md`
- **Gap:** **(a) Missing functionality — the integrations limb.** `GAP-368`: **no payment gateway, mail transport or SMS provider records a failure anywhere**, so *"which integrations recently failed"* is unanswerable. `PaymentVerificationService::recordVerification()` writes to the **session**, which is gone at end of request; every other integration path logs and continues. Not built deliberately and for scope rather than difficulty — it means editing the five `*PaymentController` return points, the highest-risk area in this codebase. The design is handed over in `GAP-368`: a `platform_integration_failures` table written by a host-side observer, keyed on gateway + store + timestamp + a **redacted** reason, never the provider payload. **(b) Missing verification:** none for what is built. **(c) Owner decision:** `GAP-367`'s question about the deployed `SESSION_DRIVER` — the shipped configuration does not describe the running one, and only the operator can say which. **(d) Human acceptance:** absent — nobody has looked at the screen in either language. **(e) The ordered-reading caveat** in §0.3, which no test can resolve.
- **Responsible:** Phase 06 (the integration-failure record); owner (`GAP-367`'s question, and acceptance)
- **Next action:** Build `GAP-368`'s `platform_integration_failures` record so the integrations noun means health rather than configuration — it is the one clause of this requirement with no mechanism behind it. Do **not** treat the enablement report as the integrations limb; the screen already declines to.

---

## 2. `OPS-002` — real resource measurements

### `OPS-002` — OPS. Operations and monitoring

**Status (draft): IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** «قياسات موارد حقيقية.» — *Real resource measurements*. **Per-id text is COUNT-MATCHED** (3 ids, 3 texts); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §06-D, the OPS table, row 2; carried as GAP-195, currently certified under the derived row P06-04`
- **Owner decisions:** None required.
- **Expected behaviour:** The figures an operator reads about the platform's resources are measured from the machine, not estimated or invented.
- **Actual behaviour (measured 2026-12-01):** **Built, and the word that matters — «حقيقية», *real* — is asserted as a census in both directions rather than claimed.** `GET /platform/resources` ships behind `PlatformOperatorOnly` (`SuperAdminResourcesController`), and `SaasResourceProbe` uses **five real PHP measurement primitives**, enumerated from its source: `sys_get_loadavg`, `disk_free_space`, `disk_total_space`, `memory_get_usage`, `memory_get_peak_usage`. **`GAP-369` is the inversion worth reading:** the requirement's wording reads as an accusation that some figure is invented, and measured, **none is** — so the defect was ABSENCE, not invention, and that negative is now `OperationalFigureProvenanceCensusTest`, asserted in both directions so it cannot decay into a claim.
- **Implementation:** `app/Services/SaasResourceProbe.php`, `app/Services/SaasPlatformResources.php`; `app/Http/Controllers/SuperAdminResourcesController.php`; `resources/views/superadmin/platform_resources.blade.php`; `routes/web.php` (`platform/resources`, `PlatformOperatorOnly`)
- **Evidence (executed 2026-12-01):** `tests/Feature/Saas/PlatformResourcesScreenTest.php` — **12 passed, 37 assertions**; `tests/Unit/Saas/PlatformResourceMessagesAreDeclaredTest.php` — **3 passed, 147 assertions** (every printed key declared in English *and* Arabic, and the Arabic declarations asserted not to be the English sentence); `tests/Unit/Operations/OperationalFigureProvenanceCensusTest.php` — **4 passed, 2,692 assertions**; `GAP-195` and `GAP-369` in `MASTER-PLAN-GAP-REGISTER.md`
- **Gap:** **(a) Missing functionality:** none against this clause's own words. **(b) A NAMED LIMIT, EXTERNALLY BLOCKED AND NOT A DEFERRAL:** `/platform/resources` measures **the one host serving the request**. Fleet-wide health needs the production host list or an agent per node, which is the same measurement `P1-PLT-02` is blocked on from Phase 01 — *an environment observation nobody can make from a container*. The clause says "real resource measurements" and names no fleet, so this is recorded as a limit rather than as a gap against the text; the cross-reference stands and is unaffected. **(c) Owner decision:** none. **(d) Human acceptance:** absent. **(e) The ordered-reading caveat** in §0.3.
- **Responsible:** Phase 06 (acceptance); externally blocked (the fleet half, with `P1-PLT-02`)
- **Next action:** Human acceptance of `/platform/resources` in Arabic and English. No further engineering is owed for the clause as written; do not read the one-host limit as an open requirement without first deciding whether «قياسات موارد حقيقية» means the fleet, which is a scope question and not a measurement.

---

## 3. `OPS-003` — incident, alert and diagnostics management

### `OPS-003` — OPS. Operations and monitoring

**Status (draft): PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «إدارة الحوادث والتنبيهات والتشخيص.» — *Incident, alert and diagnostics management*. **Per-id text is COUNT-MATCHED** (3 ids, 3 texts); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §06-D, the OPS table, row 3; currently certified under the derived row P06-04`
- **Owner decisions:** None lodged. **What each severity level OBLIGES is undecided**, and the screen says so rather than implying a response time.
- **Expected behaviour:** The platform can record an incident, raise an alert and support diagnosis.
- **Actual behaviour (measured 2026-12-01):** **One of the three limbs is built, one is absent BY DESIGN AND SAYS SO IN ITS OWN SOURCE, and one is partly covered by its neighbour.** *Incidents*: `GET/POST platform/incidents` plus `show`, `transition` and `note` — **five routes, all behind `PlatformOperatorOnly`, and the first WRITING routes behind that gate**, with `PlatformIncident`, `PlatformIncidentEvent`, a four-state machine (`open`, `acknowledged`, `mitigated`, `resolved`) and four severities (`critical`, `major`, `minor`, `informational`). *Alerts*: **absent, and the controller's own docblock states it** — *"THE ALERT HALF IS NOT HERE AND IS NOT COMING BY ACCIDENT. Nothing in this controller reads a figure, compares it with a threshold or notifies anybody"*. Measured independently: **no `PlatformIncident::create` call exists outside the controller**, so nothing opens an incident by itself and the whole log is written by hand. *Diagnostics*: the figures an operator would diagnose from are on `/platform/operations` and `/platform/resources` (`OPS-001`, `OPS-002`), and the incident captures what was measured at the moment it was recorded — so the incident keeps the figures as they were rather than as they are when somebody reads it later.
- **Implementation:** `app/Models/PlatformIncident.php`, `app/Models/PlatformIncidentEvent.php`; `app/Support/Operations/IncidentState.php`, `IncidentSeverity.php`, `PlatformIncidentPolicy.php`; `app/Http/Controllers/SuperAdminIncidentsController.php`; `resources/views/superadmin/platform_incidents/` (`index`, `show`, `_table`); `routes/web.php` (five `platform/incidents` declarations, `PlatformOperatorOnly`)
- **Evidence (executed 2026-12-01):** `tests/Feature/Operations/PlatformIncidentsScreenTest.php` — **29 passed, 106 assertions**, including `test_every_action_refuses_a_non_operator_with_the_route_gate_removed`, which is the `GAP-307` pattern and the precedent other Phase 06 slices cite; `tests/Feature/Operations/PlatformIncidentLogTest.php` — **19 passed, 129 assertions**; `tests/Unit/Operations/IncidentStateMachineTest.php` — **23 passed, 219 assertions**
- **Gap:** **(a) Missing functionality — the alert limb, entire.** Nothing reads a figure, compares it with a threshold, or notifies anybody, and no incident is opened automatically. This is not a defect of the incident log; it is a clause of the requirement with no mechanism. **It also depends on `OPS-001`'s gap**: an alert on integration health cannot exist while no integration records a failure (`GAP-368`). **(b) Owner decision:** what a severity level OBLIGES — a response time, a notification target, an escalation. Alerting cannot be designed without it, so (a) is **blocked on (b)** rather than merely unbuilt. **(c) Missing verification:** none for what is built. **(d) Human acceptance:** absent. **(e) The ordered-reading caveat** in §0.3.
- **Responsible:** owner (what a severity obliges); then Phase 06 (alerting); Phase 06 (`GAP-368`, as `OPS-001`)
- **Next action:** Put to the owner what each severity level obliges — a notification target and a response expectation — because that is the input alerting needs and inventing it would be inventing an operations policy. Do not build threshold alerting before it is answered; the incident log is deliberately hand-written and must not quietly become an automatic one.

---

## 4. `CTRL-001` — feature enablement by plan, store and pilot group

### `CTRL-001` — CTRL. Platform control

**Status (draft): IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** «تفعيل الميزات حسب الباقات والمتاجر والمجموعات التجريبية.» — *Feature enablement by plan, store and pilot group*. **Per-id text is COUNT-MATCHED** (4 ids, 4 texts); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §06-H, the CTRL table, row 1; currently certified under the derived row P06-04`
- **Owner decisions:** **`J47` is open** — may a merchant see which pilots they are in? Nothing merchant-facing was built, and the decision package records that *"a merchant being enrolled in a pilot without being told is a product posture, not an oversight."* The clause asks for enablement BY those axes and names no merchant-facing surface, so `J47` does not block it.
- **Expected behaviour:** A feature can be switched on for a plan, for a single store, or for a pilot group, independently.
- **Actual behaviour (measured 2026-12-01):** **All three axes exist and are the three the clause names, verbatim.** `PlatformFeatureFlagTarget` declares exactly `plan`, `store` and `pilot_group` as its axes and `allow`/`deny` as its effects — read from the model's constants, not inferred. `GET /platform/feature-control` plus three writers (`state`, `target`, `pilot`) ship behind `PlatformOperatorOnly`. A pilot group **is its membership**: there is no parent `platform_pilot_groups` table by design, and the group name is normalised to lower case on write by `FeatureControl::addToPilotGroup()`, so two spellings cannot become two groups.
- **Implementation:** `app/Models/PlatformFeatureFlag.php`, `PlatformFeatureFlagTarget.php`, `PlatformPilotGroupMember.php`; `app/Support/Control/FeatureControlOverview.php`; `app/Http/Controllers/PlatformFeatureControlController.php`; `routes/web.php` (four `platform/feature-control` declarations, `PlatformOperatorOnly`)
- **Evidence (executed 2026-12-01):** `tests/Feature/Control/FeatureControlResolutionTest.php` — **22 passed, 95 assertions** (which axis wins, and in what order); `tests/Feature/Control/PlatformFeatureControlScreenTest.php` — **33 passed, 156 assertions**, driving a merchant *and* a `Customer` typed `super admin` with the route gate removed; `tests/Feature/Control/FeatureControlOverviewTest.php` — **13 passed, 30 assertions**; `tests/Unit/Control/FeatureControlMessagesAreDeclaredTest.php` — **4 passed, 120 assertions**
- **Gap:** **(a) Missing functionality:** none against the clause's three axes. **(b) Owner decision:** `J47`, which concerns a merchant-facing surface the clause does not require. **(c) Missing verification:** the migration creating these tables **is not applied to production** — additive, approved for development and isolated database testing only. **(d) Human acceptance:** absent, and the decision package is explicit that the three control views are asserted to declare **no colour at all** — *"That is a census, not a measurement"*: nobody has run the compositing contrast harness with `APP_DEBUG` off, and nobody has looked at the RTL rendering. **(e) The ordered-reading caveat** in §0.3.
- **Responsible:** Phase 06 (acceptance); owner (`J47`, and the migration)
- **Next action:** Run the compositing contrast harness over the three control views with `APP_DEBUG` off, in all four combinations, because the colour claim behind them is a source census and not a measurement. Then human acceptance. `J47` is lodged and does not block this clause.

---

## 5. `CTRL-002` — gradual rollout and safe disable

### `CTRL-002` — CTRL. Platform control

**Status (draft): IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** «إطلاق تدريجي وإيقاف آمن.» — *Gradual rollout and safe disable*. **Per-id text is COUNT-MATCHED** (4 ids, 4 texts); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §06-H, the CTRL table, row 2; currently certified under the derived row P06-04`
- **Owner decisions:** None required.
- **Expected behaviour:** A feature can be rolled out to a fraction of merchants and can be switched off without breaking anything.
- **Actual behaviour (measured 2026-12-01):** **Both halves exist and the bucketing is asserted over a large input set rather than at a couple of boundaries.** `PlatformFeatureFlag` carries `rollout_percentage`, clamped on read to `0…100` (`max(0, min(100, …))`), so a stored value outside the range cannot widen or invert a rollout. The safe-disable half is its own test file rather than a clause in the resolution one, which is what makes it measurable separately from `CTRL-004`'s data-preservation guarantee.
- **Implementation:** `app/Models/PlatformFeatureFlag.php` (`rollout_percentage` and its clamp); `app/Support/Control/FeatureControlOverview.php`; `app/Http/Controllers/PlatformFeatureControlController.php` (`state`)
- **Evidence (executed 2026-12-01):** `tests/Unit/Control/GradualRolloutBucketTest.php` — **8 passed, 3,311 assertions**, the assertion count being the point: the bucket function is exercised across a large input range rather than at two boundaries, so a distribution that is stable-but-wrong is visible; `tests/Feature/Control/FeatureControlSafeDisableTest.php` — **7 passed, 38 assertions**; `tests/Feature/Control/FeatureControlResolutionTest.php` — **22 passed, 95 assertions**
- **Gap:** **(a) Missing functionality:** none identified against the clause. **(b) Missing verification:** no rollout has been run against real merchant traffic — the bucketing is proved arithmetically and over the suite's fixtures, which is the strongest evidence available without production. **(c) Owner decision:** none. **(d) Human acceptance:** absent, with `CTRL-001`'s contrast caveat applying to the same three views. **(e) The ordered-reading caveat** in §0.3.
- **Responsible:** Phase 06 (acceptance)
- **Next action:** Human acceptance with `CTRL-001`, since the same screen carries both. Nothing further is owed by engineering for the clause as written.

---

## 6. `CTRL-003` — public policies, maintenance announcements and a change log

### `CTRL-003` — CTRL. Platform control

**Status (draft): PARTIALLY IMPLEMENTED — and it must not advance while `J44` is owed**

- **Requirement (original wording / faithful reference):** «سياسات عامة وإعلانات صيانة وسجل تغييرات.» — *Public policies, maintenance announcements and a change log*. **Per-id text is COUNT-MATCHED** (4 ids, 4 texts); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §06-H, the CTRL table, row 3; currently certified under the derived row P06-04`
- **Owner decisions:** **Three, and one of them is DECIDED in a way that keeps this row open on purpose.** `J44` — the five public policies — is **DECIDED 2026-11-30: *"Keep them owed, block release on them."*** All five stay empty and become a **named release blocker** rather than a silent gap: nothing misleading is ever published, and this clause *"stays open and visibly waiting on the owner's words"*. No placeholder, no draft, no interim notice. `J45` — may a maintenance announcement be aimed at a subset of merchants — **open**. `J46` — is the change log the operator's record or merchant-readable release notes — **a reading, not a blank**: both are defensible from «سجل تغييرات» and they are different products; the operator's record is what was built.
- **Expected behaviour:** The platform publishes its policies, announces maintenance, and keeps a log of what changed.
- **Actual behaviour (measured 2026-12-01):** **All three limbs have a mechanism; one of the three is DELIBERATELY EMPTY by owner decision.** *Public policies*: the editor, the public page and the operator-only write guard all exist and are tested — and `PlatformContent::owedFields()` returns **9 owed fields**, read by booting the application: the five policies (`legal.terms.text`, `legal.privacy.text`, `legal.acceptable-use.text`, `legal.refunds.text`, `legal.data-processing.text`) plus four contact fields (`contact.address`, `contact.telephone`, `contact.email`, `contact.hours`). **Nothing in this repository invents a privacy notice, a postal address or a telephone number**, and there is deliberately **no cross-locale fallback for an owed field** — an approved Arabic notice and an unapproved English one are not the same document. *Maintenance announcements*: `GET/POST platform/maintenance` behind `PlatformOperatorOnly`, with `PlatformMaintenanceAnnouncement`; **platform-wide with no audience targeting**, which is `J45`. *Change log*: `PlatformControlChange`, **append-only enforced at the Eloquent boundary** — `static::updating` and `static::deleting` both throw, and `updating` rather than `saving` deliberately, because `saving` fires for an INSERT too and guarding there would make the table unwritable.
- **Implementation:** `app/Support/Platform/PlatformContent.php` (`owedFields()`), `PlatformContentStore.php`; `app/Models/PlatformMaintenanceAnnouncement.php`, `PlatformControlChange.php`; `app/Http/Controllers/PlatformMaintenanceController.php`, `PlatformContentController.php`; `routes/web.php` (`platform/maintenance` ×2, `platform/site-content` ×3)
- **Evidence (executed 2026-12-01):** `tests/Feature/Control/MaintenanceAnnouncementTest.php` — **30 passed, 133 assertions**; `tests/Feature/Control/PlatformChangeLogTest.php` — **15 passed, 36 assertions**, including a test asserting the **LIMIT** of the append-only enforcement (a raw `DB::table()->delete()` still works), so the docblock cannot quietly become a claim of immutability; `OWNER-DECISION-PACKAGE.md` §4 and the `DECIDED 2026-11-30` block for `J44`, and §`J45`/`J46`; `PlatformContent::owedFields()` executed in this pass
- **Gap:** **(a) Owner CONTENT, and it is a release blocker by the owner's own decision:** the words of the five policies. `J44` is answered *"keep them owed, block release on them"*, so this is not an engineering gap and not a deferral — it is an accepted, named blocker, and the row must not be promoted while it stands. **(b) Owner decision:** `J45` (announcement targeting). The primitives are two tables away — `CTRL-001`'s three axes — which is exactly why it is a question rather than a commit. **(c) Missing functionality:** none pending (a) and (b). One reading is recorded rather than built: `J46`'s merchant-facing release-notes reading of «سجل تغييرات» has no surface, by choice. **(d) Human acceptance:** absent, with `CTRL-001`'s contrast caveat applying — and one measured consequence worth carrying: **a merchant who only uses the Flutter app sees no maintenance announcement at all.** Measured in the second repository: there is no announcement or maintenance surface in `lib/`, so there was nothing to extend, and `api/admin` is untouched, which preserves the shipped app's contract. **(e) The ordered-reading caveat** in §0.3.
- **Responsible:** owner (`J44`'s text — a release blocker; `J45`); Phase 06 thereafter
- **Next action:** Nothing is owed by engineering until `J44`'s text arrives; the capability is built and visibly waiting. Carry the Flutter observation with it — if announcements are to reach app-only merchants, that is an `api/admin` addition and therefore a public API contract change, which is a standing escalation and not part of this clause.

---

## 7. `CTRL-004` — do not delete a feature's data when its availability stops

### `CTRL-004` — CTRL. Platform control

**Status (draft): IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** «عدم حذف بيانات ميزة بمجرد إيقاف إتاحتها.» — *Do NOT delete a feature's data merely because its availability was disabled*. **Per-id text is COUNT-MATCHED** (4 ids, 4 texts); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §06-H, the CTRL table, row 4; currently certified under the derived row P06-04`
- **Owner decisions:** None required — this is a prohibition, the same shape as `SAAS-003`/`SAAS-006` and `EX-011`, and it needs no policy input.
- **Expected behaviour:** Switching a feature off makes it unavailable and destroys nothing.
- **Actual behaviour (measured 2026-12-01):** **Driven, in the direction the prohibition names, by a test file of its own.** `DisablingAvailabilityNeverDeletesDataTest` exists specifically for this clause rather than as a clause inside the resolution or safe-disable tests, which is what lets it be measured separately from `CTRL-002`'s "safe disable" — the two are different claims: *disabling does not break* and *disabling does not destroy*.
- **Implementation:** `app/Http/Controllers/PlatformFeatureControlController.php` (`state`); `app/Models/PlatformFeatureFlag.php`; `app/Support/Control/FeatureControlOverview.php`
- **Evidence (executed 2026-12-01):** `tests/Feature/Control/DisablingAvailabilityNeverDeletesDataTest.php` — **9 passed, 39 assertions**; `tests/Feature/Control/FeatureControlSafeDisableTest.php` — **7 passed, 38 assertions**
- **Gap:** **(a) Missing functionality:** none identified. **(b) Missing verification — and it is the same shape `SAAS-003` and `SAAS-006` carry, named rather than waved at:** the proof runs on **SQLite `:memory:`**, and a deletion that a MySQL foreign key would cascade is the class of defect SQLite's looser enforcement hides. `SAAS-003`/`SAAS-006` closed that half for the subscription prohibition with `verify-subscription-downgrade-on-mysql.php` (**24 checks, 0 failed on MariaDB 10.11.14**, re-run 2026-12-01), and no equivalent run exists here. **BUT THE REASON THAT RUN WAS NEEDED DOES NOT APPLY, AND I WROTE THE OPPOSITE BEFORE MEASURING IT.** This bullet first said the question *"depends on whether the three tables carry cascading constraints — unmeasured here and the cheapest next step"*, and the measurement refutes the premise: **all four platform-control migrations create ZERO foreign keys** — `->foreign(`, `->constrained(` and `cascadeOnDelete` occur **0** times in each of `..._create_platform_feature_control_tables`, `..._create_platform_incidents_tables`, `..._create_platform_control_changes_table` and `..._create_platform_maintenance_announcements_table` — and **no migration anywhere references these five tables in a foreign key**. Each migration says so in its own words with a reason (*"NOT a foreign key to a groups table"*, *"No foreign key: deleting an operator must not delete the record of what they did"*). So there is no cascade for a MySQL run to expose, and the SQLite-versus-MySQL hazard `SAAS-003` needed one for **is absent by construction here**. What the SQLite basis still cannot see is a `NOT NULL`/strict-mode difference on a write, which is not what this prohibition is about. Also unenumerated: whether any actor **other than** `PlatformFeatureControlController::state` can remove a feature's data on disable, which is the question `DowngradeActorCensusTest` answers for the subscription prohibition and nothing answers for this one. **(c) Owner decision:** none. **(d) Human acceptance:** absent. **(e) The ordered-reading caveat** in §0.3.
- **Responsible:** Phase 06
- **Next action:** **Enumerate the disable-path actors the way `DowngradeActorCensusTest` enumerates the downgrade ones** — the existing test proves `PlatformFeatureControlController::state` removes nothing, and nothing proves no OTHER actor does when a flag's state changes. That is the whole of what is owed, and it is a Unit-level census of the same shape that found `PlanController::update` to be a second entitlement remover nobody had looked at. **A MySQL run is NOT owed**, measured: all four platform-control migrations create zero foreign keys and nothing references these tables in one, so there is no cascade for such a run to expose — the reason `SAAS-003` needed one is absent here. Do not add one on the pattern-matching ground that `SAAS-003` has one.

---

## 8. Summary for the splice

| id | draft Status | what is actually owed | kind |
|---|---|---|---|
| `OPS-001` | PARTIALLY IMPLEMENTED | the integration-failure record (`GAP-368`) | **engineering** |
| `OPS-002` | IMPLEMENTED - VERIFICATION INCOMPLETE | acceptance; the fleet half externally blocked with `P1-PLT-02` | owner / external |
| `OPS-003` | PARTIALLY IMPLEMENTED | what a severity obliges, then alerting | **owner decision, then engineering** |
| `CTRL-001` | IMPLEMENTED - VERIFICATION INCOMPLETE | the contrast harness run, then acceptance; `J47` lodged | **engineering (measurement), then owner** |
| `CTRL-002` | IMPLEMENTED - VERIFICATION INCOMPLETE | acceptance | owner |
| `CTRL-003` | PARTIALLY IMPLEMENTED | `J44`'s text — **a release blocker by the owner's own decision**; `J45` | **owner content** |
| `CTRL-004` | IMPLEMENTED - VERIFICATION INCOMPLETE | a disable-path actor enumeration (**not** a MySQL run — measured as not owed) | **engineering** |

**Three of the seven have engineering owed; four are owner or external.** The cheapest engineering
items are `CTRL-001`'s contrast harness run and `CTRL-004`'s actor census; the largest is `GAP-368`,
which is scoped and designed and sits in the highest-risk area of the codebase.

**ONE DRAFTED NEXT ACTION WAS WRONG AND IS CORRECTED IN PLACE RATHER THAN SILENTLY REPLACED.**
`CTRL-004`'s first version asked for a MySQL cascade run *"if the three tables carry cascading
constraints"*, reasoning from `SAAS-003`'s precedent before measuring. They carry none — zero
foreign keys across all four platform-control migrations, and nothing references those tables in one
— so the run is not owed and recommending it would have cost a MySQL harness for a hazard that does
not exist. Recorded because reasoning from a neighbouring row's evidence is exactly how a
requirement acquires work it does not need.

**Every count in this document was produced by executing the test file named beside it on
2026-12-01**, not read from another document. Totals, for one run of everything cited:
`tests/Feature/Control tests/Unit/Control tests/Unit/Operations tests/Feature/Operations` plus the
four platform screen and measurement files — **284 passed, 7,769 assertions**.
