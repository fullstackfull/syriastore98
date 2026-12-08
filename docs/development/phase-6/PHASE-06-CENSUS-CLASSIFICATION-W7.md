# Phase 06 — three census classifications, and what they left open

Lane **W7**, 2026-12-02, branch `claude/w7-census`, base `0d16a8297`.

Six Feature tests were failing on the integration base and none was declared in
`.github/known-test-outcomes.json` (whose `expected_failures` is `{}` and stays `{}`). Two of the
six were **authorization classifications** rather than figure bumps. This document records the four
findings that came out of fixing them and are **not** this slice's to close, with the ids reserved
for it.

Everything below was measured against the booted route table or executed, on the dates given.
Nothing here is inferred from a middleware's name.

Ids: this lane's reserved block is `GAP-1340`-`GAP-1379` and `J430`-`J439`. Three gap ids and two
owner questions are used; the rest of the block is unallocated. The three have full rows in
`docs/development/MASTER-PLAN-GAP-REGISTER.md`, because `CitedGapIdsAreRegisteredTest` is right that
an id with no row is a promise nobody can resolve — it caught these three before this document was
committed.

---

## GAP-1340 — the pre-ruling comment block above the editorial routes still says they are operator-only

**Where:** `routes/web.php`, the first of the two comment blocks immediately above
`Route::get('platform/documentation', …)`.

**What it says, and what is now true.** Its heading is *"THE DOCUMENTATION CENTRE'S EDITORIAL
SURFACE, for the platform operator only"*, and its last substantive paragraph reads *"THE HANDLERS
CHECK AGAIN. `DocumentationEditorialController::refuseAnyoneButTheOperator()` repeats the test"*.
Owner ruling `I10`/`I19` changed the gate on these routes on 2026-12-02: `index`, `preview` and
`review` carry `DocumentationEditorialAccessOnly` and their handlers call
`refuseAnyoneButTheEditorialAudience()`. `refuseAnyoneButTheOperator()` still exists on that
controller and is now called by **`delegate()` alone** — measured by reading the four handlers.

**Why it is a finding and not a typo.** It is a false statement about an authorization surface, in
the file an auditor greps first, and the two halves are false in the direction that reassures: a
reader who lands on the heading concludes the surface is operator-only at the route *and* in the
handler. The mitigation that already exists is that the very next comment block, one line below,
opens *"OWNER RULING I10 + I19, 2026-12-02 — THE GATE ON THESE TWO ROUTES CHANGED"* and corrects
it, so a reader going through the file in order gets the correction immediately; only a grep that
lands on the stale line is misled.

**Why this lane did not fix it.** `routes/` matches `^routes/` in
`.github/scripts/flag-sensitive-diff.sh`'s `PATTERN_PARTS`, so any diff of that file is a sensitive
diff requiring `SECURITY-DIFF-REVIEW: completed` in a pull-request body; this lane was instructed
not to open one. A correction would also have to be a **zero-line-delta in-place rewrite** — the
stale block is 31 lines and at least nine prose citations in `docs/` and `tests/` point at
`routes/web.php` lines **below** it (`:1695`, `:1697`, `:1698`, `:1700-1707`, `:1706`, `:1745`,
`:1782`, `:2678`), so deleting it would stale all of them. Both are doable; neither is worth doing
inside a slice whose subject is the censuses.

**The true statement is recorded where a reader of the census will find it:**
`AnalyticsRouteAuthorizationCensusTest::NAMED_GATE_PLATFORM_HANDLERS` names the rule on each of the
three routes, says which handler asks which question, and cites the cases that drive each refusal.

---

## GAP-1341 — a write route gated by a NAMED rule that admits the operator is in neither input of the operator-disposition census

**Where:** `OperatorPlanDeletionApprovalTest::test_every_operator_reachable_handler_carries_a_disposition`,
whose subject set is the union of two censuses, and `config/operator_approvals.php`'s
`route_dispositions`.

**The measurement.** `POST platform/documentation/review` →
`DocumentationEditorialController@review` is reachable by the platform operator and is classified by
neither input:

* `gatedOperatorHandlers()` reads routes carrying `PlatformOperatorOnly`. This route carries
  `DocumentationEditorialAccessOnly` instead, so it is not in that set.
* `handlerGatedOperatorWriteHandlers()` reads non-gated **write** routes whose handler source
  contains `isOperator` or `'super admin'` with comments stripped. `review()` asks
  `DocumentationEditorialAccess::allowsApproval()`, which contains the operator limb one call
  deeper, so the literal is not in the handler and the route is not in that set either.

Confirmed by running the census: the undeclared set after this slice is empty and `@review` is in
neither half of the reachable set.

**It is a BOUNDARY, not a defect.** The route is gated (`auth` + `EmailIsVerified` +
`DocumentationEditorialAccessOnly`, then `allowsApproval()` for the article's own locale), the
delegate path is the feature the owner ruled for, and the surface *is* now examined — by
`AnalyticsRouteAuthorizationCensusTest`'s third partition limb, which declares the handler with its
rule and its driven refusals. What is missing is a **disposition**: nobody has written down whether
one operator recording a review decision alone is safe, in the place the IAM family keeps that
judgement.

**Why this lane did not widen the census.** The two inputs are keyed as they are for measured
reasons (`config/operator_approvals.php`'s own docblock states the blind spot). Widening input 2
from *"the handler names the operator literal"* to *"the handler asks any predicate that admits the
operator"* would pull in every handler that delegates its check to a service — a large, different
change to what the IAM family claims to classify, and the kind of scope decision §5 of
`PHASE-06-IAM-FAMILY.md` exists to keep away from an engineering slice. Raised as **J431** below.

---

## GAP-1342 — the `PlatformOperatorOnly` row of the Phase 06 owner decision package is stale by 26 routes

**Where:** `PHASE-06-OWNER-DECISION-PACKAGE.md`, the *"MEASURED OPERATOR-GATED SURFACE"* table
answering `D-P6-36`.

**The measurement, 2026-12-02.** The table gives `PlatformOperatorOnly` | **37** routes with a
breakdown by group. The gate carries **63** routes (**62** distinct handlers; the two
`zid/{storeId}/*` closures share the action name `Closure`), **35** of them under `platform/`.

**What this lane corrected and what it did not.** The partition sentence beneath that table said
*"20 routes — 9 operator-only, 11 public"* and described a two-way partition; it is corrected in
place to the measured **50 routes — 35 operator-only, 12 public, 3 behind the named editorial
rule**, and the third limb is explained. The **table** is left as written, with a note saying it is
stale and naming the two ratcheted authorities
(`PlatformOperatorOnlyPrincipalTest::test_premise_the_measured_blast_radius_matches_the_recorded_partition` for routes,
`OperatorPlanDeletionApprovalTest::test_every_operator_reachable_handler_carries_a_disposition` for
handlers and dispositions). Its value to `D-P6-36` is the **breakdown**, and twenty-six routes from
several workstreams have joined the gate since it was written, so re-deriving it is a measurement
job rather than a correction and belongs to whoever next answers that decision.

**The general lesson, already in CLAUDE.md and earning another instance:** this table and
`config/operator_approvals.php`'s *"56 handlers"* / *"36 handlers"* were two prose copies of figures
that two tests assert. Both drifted; neither drift was visible to anything. The config's two copies
were **removed** in this slice rather than corrected, and now point at the test, which is the rule
this project applies to the model-caching figure.

---

## J430 — should `ReportPermission`'s fallback REFUSE an action it does not know, instead of admitting it under `Manage Reports`?

**The question, in the owner's terms.** The report gate resolves a permission from
`ReportPermission::ACTIONS[$action] ?? 'Manage Reports'`. An action nobody has mapped is therefore
admitted to everyone holding `Manage Reports`. Should an unmapped action be refused instead?

**Why it is being asked now.** The census
`AnalyticsRouteAuthorizationCensusTest::test_every_merchant_analytics_action_resolves_to_its_declared_permission`
fails with the message *"the report gate falls back to Manage Reports for a name it does not know,
which admits by the wrong permission rather than refusing"*, and this slice was asked whether the
fallback itself should change. **It is not change-on-sight**: a gate that starts refusing is a
behaviour change on a shipped surface.

**The measured blast radius today is ZERO.** 2026-12-02, against the booted route table: **34 routes
carry `ReportPermission`, across 31 distinct actions; `ACTIONS` holds exactly 31 entries; the
routed set and the mapped set are IDENTICAL in both directions** — no routed action relies on the
fallback, and no map entry names an action that is not routed behind the gate. So flipping the
fallback to refuse would change the answer for **no request that exists today**.

**What it would change, which is the part that needs a decision.**

* **The failure mode for a future unmapped action.** Today: admitted to `Manage Reports` holders,
  silently and possibly too widely — the exact harm `ReportPermission`'s own `FINANCE` comment
  records (*"an unmapped finance action would have been admitted by the wrong permission rather than
  refused"*). With a refusing fallback: refused. The refusal would **not** lock out the operator or
  the tenant owner, because `ReportAccess::permits()` admits both **before** the permission is asked
  — so the loss falls on delegated staff only, and presents as "this report screen 403s for my
  staff", which is discoverable and reversible by one map entry.
* **The property the constructor attachment was chosen for.** `ReportPermission` is attached in
  `ReportController`'s constructor precisely so that *"a handler added later is covered without a
  line of its own"*. A refusing fallback keeps the coverage and makes it fail closed instead of
  open; the cost is that a new report screen does not work for staff until it is mapped.
* **The existing belt.** `ReportAuthorizationTest::test_every_routed_report_action_is_mapped_and_gated`
  already fails CI on an unmapped routed action, so the fallback is the runtime braces to a CI belt.
  The case where only the runtime matters is a change that reaches production without that gate
  running.

**Engineering has taken no default.** The recommendation, offered and not applied: the tightening is
small, has zero measured blast radius, and fails closed on the one principal class that is
substantially self-assignable — but it is a behaviour change on a shipped surface and the owner's to
authorise. If authorised, the safe form is a sentinel permission resolved **after** the operator and
owner limbs, never a bare `abort()`, so the ordering trap CLAUDE.md records for `FinancePermission`
is not re-run.

---

## J431 — should a write route gated by a named rule that admits the operator carry a disposition?

`GAP-1341` above is the concrete instance: `DocumentationEditorialController@review`. The IAM
family's inverted census classifies every handler the operator can reach **through
`PlatformOperatorOnly`, or through a handler that names the operator itself**. A third shape now
exists — a write gated by a named rule whose operator limb lives one call deeper, in a service —
and it is in neither input.

Two answers are defensible and the choice is a governance-scope one, not an engineering one:

1. **Widen input 2** to recognise any predicate that admits the operator. Honest, and it would pull
   in every handler that delegates its check to a service, which is a much larger declared set than
   the family currently claims to have read.
2. **Declare the named rules**, as `AnalyticsRouteAuthorizationCensusTest` now does for the
   `platform/` prefix, and require a disposition for the writes behind each. Narrower, and it keeps
   the census's input a closed, readable set — but it only covers the rules somebody has declared.

Engineering's own preference is (2), because it keeps the safe set enumerated rather than hunting
for dangerous spellings, which is the rule this project has paid for repeatedly. No default has been
taken, and `@review` carries no disposition today.
