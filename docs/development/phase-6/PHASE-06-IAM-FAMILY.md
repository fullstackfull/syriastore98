# Phase 06 — the IAM family (`IAM-001`…`IAM-004`): measured, and what was built

**Written after the changes, because this repository is public.** Status per decision is in §2;
nothing here is authorised to merge or release, and `CLAUDE.md` §4.1 names the four states that
must never be collapsed into one label.

The approved texts, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md` §2, the IAM table
(plan section **06-G — الهوية والصلاحيات المؤسسية**; the register's §2 IAM table):

| id | approved text | English gloss |
|---|---|---|
| `IAM-001` | صلاحيات دقيقة لموظفي Super Admin. | Fine-grained permissions for Super Admin **staff** |
| `IAM-002` | مصادقة قوية وإدارة الجلسات. | Strong authentication and session management |
| `IAM-003` | موافقات ثنائية للإجراءات الخطرة. | **Two-person** approval for dangerous actions |
| `IAM-004` | سجل تدقيق مركزي واستجابة للحوادث. | A **central** audit log, and incident response |

**Tracker coverage, measured by grep over both files on 2026-11-26:** `IAM-002` and `IAM-004`
appear in **neither** `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` nor
`MASTER-PLAN-GAP-REGISTER.md`. `IAM-001` and `IAM-003` appear in the gap register only
(`IAM-003` is `GAP-198`, whose measurement column read *"Not located. No two-person approval for
dangerous actions"* until it was corrected on 2026-11-30 — four days after the row's own next-action
column had recorded that sentence as false, so the row contradicted itself);
the register's own §"requirements the matrix never carried" lists `IAM-003` at `:539`.

---

## 1. The architectural fact the whole family sits on

Operator status in this codebase is **a string comparison on `users.type`**, and nothing grants a
subset of it. `CLAUDE.md` §1 records the two halves and both were re-measured here:

- `permissions_as_gates => false`, so `can()` and `@can` are always false;
- **`isAbleTo()` alone REFUSES the platform operator** — there is no super-admin bypass.

`App\Http\Middleware\PlatformOperatorOnly` is therefore the gate on every operator surface, and it
**was binary until 2026-12-06** — `IAM-001` is built, and §3 records what changed and what it cost.
Operator IDENTITY is still a string comparison and nothing grants a subset of it; what is now
divisible is the operator SURFACE, by area, which is a different thing and is why the two halves
below are still true as written. **Its blast radius is 67 routes, re-measured 2026-12-06 by
running
`PlatformOperatorOnlyPrincipalTest::test_premise_the_measured_blast_radius_matches_the_recorded_partition` against the
booted route table (1 passed, 2 assertions).** This document said **40**, then **57**, and both went
stale, which is the drift a count in prose always has: each was true when it was written, and
workstreams keep adding to the same gate independently. The number lives in that test's METHOD NAME
and in `GROUP_SIZES`, which fail in both directions; this sentence is a copy and is dated for that
reason. **The method name no longer carries the number either (2026-12-06):** a figure in a cited
method name is a duplicated figure, and renaming it when the radius moved to 67 broke ten citations
across two source files and seven documents, this one included. The figure is asserted three times
inside that test instead.

---

## 2. The four decisions, by bucket

| id | bucket | what exists now |
|---|---|---|
| `IAM-001` | **MISSING FUNCTIONALITY** (BUILT 2026-12-06) + **MISSING VERIFICATION** (done) + **OWNER DECISION** (answered under the Phase 06 delegated authority, not left open) | An operator account can be scoped to named AREAS of the operator surface, fail-open by default so nothing changed for any existing operator. `App\Support\Iam\OperatorAreas`, `App\Support\Iam\OperatorAreaAccess`, `platform/operator-access`, `tests/Feature/Iam/`. Human acceptance is absent and the two stated residuals are in §3. |
| `IAM-002` | **partly MISSING FUNCTIONALITY** (done, operator half) + **EXTERNALLY BLOCKED** (token half) | Operator sign-in, sign-out and failed sign-in now reach the central audit log. Token lifetime is untouched. |
| `IAM-003` | **MISSING FUNCTIONALITY** (built) + **OWNER DECISION** (the action list, the quorum, provisioning) | A complete two-person approval mechanism, wired to **two** actions, **off by default**. Both of the 2026-11-30 findings in §4.1 are closed. |
| `IAM-004` | **partly MISSING FUNCTIONALITY** (done for the operator's sessions, for every approval transition, and — 2026-12-04 — for ATTRIBUTION under impersonation) + **MISSING FUNCTIONALITY** (remaining: catalogue writes) | Every transition of an approval, and every operator session event, is an `audit_logs` row. **And every row written while an operator impersonates a merchant now names the operator** — §9. |

---

## 3. `IAM-001` — fine-grained permissions for Super Admin staff

### What was measured

**Operator access WAS all-or-nothing** — the measurement below is what the gap looked like before
2026-12-06, and it is kept because it is the argument for the shape of the fix rather than a current
state. What is still true, and still asserted from both sides by the same test, is the narrower
claim: **permissions neither grant nor withhold operator powers**, which is why the fix is an area
and not a `permissions` row
(`tests/Feature/Security/OperatorStaffPermissionGranularityTest`):

- a `User` holding **every** `Permission` row in the database, who is not type `super admin`, is
  refused `403` on a representative route from every operator group;
- a `User` of type `super admin` holding **no role and no permission at all** is admitted to all of
  them.

There is no third state. An operator assistant who should read the platform revenue screen but must
not disable a plan **cannot be expressed today**.

### Why it cannot simply be built on Laratrust permissions

The codebase already states the blocker beside its own operator routes (`routes/web.php`, the
`platform/*` block) and it is the decisive fact: *"A merchant creates their own roles through the
product, so a permission is substantially self-assignable."* `RoleController::store()` is reachable
with the `Create Role` permission that the seeded global `admin` role carries for every
self-registered merchant. The `permissions` table is **shared with every tenant's own role editor**.
And `isAbleTo()` would refuse the operator anyway. So a permission name is wrong in both directions
at once.

### The one partial mechanism that exists

`config/superadminaccess.php` — **13 names** a merchant may not grant themselves, filtered
server-side on both role write paths by `RolePolicy::isGrantableBy()`, already covered by
`RoleEscalationTest`. It is a **grantability denylist**, not an operator capability set: the
operator does not hold those permissions, which a case now asserts.

**A drift was found and corrected here.** `PlatformAnalyticsController`'s docblock said the list
holds *"15 names"*; it holds **13**, and `RolePolicy` says "thirteen" twice and was right. The
sentence is corrected, the count is asserted against the config, and a comment census over `app/`
fails if any prose beside that config states a different number — the correction cannot silently
un-correct itself.

### What `IAM-001` needed — and what was built on 2026-12-06

This section said *"not built, and why"*. It is now built, and the design is the one this section
specified, with one deliberate substitution and the three stated reasons answered rather than
dropped.

**What was specified here:** a capability namespace a tenant cannot reach at all — not a
`permissions` row — with the owner holding everything implicitly so the control cannot lock the
platform out.

**What was built:** exactly that. The namespace is the **operator surface's own first path segment**
(`OperatorAreas::AREAS`, 18 of them, plus a `SEGMENT_AREAS` map for the operator routes that are not
under `platform/`); the grant lives in a `settings` row keyed on the subject's `users.id` with a
**NULL `store_id`**, which no merchant-facing settings writer can produce because each pins
`store_id` to the acting store; and `PlatformOperatorOnly` now asks, after its unchanged identity
test, whether this account may reach this area. **The substitution is the storage**: a `settings`
row rather than a new grant table, because the population is a handful of staff accounts and
`App\Support\Platform\PlatformContentStore` had already established that pattern for
platform-level key/value state — a table, a schema guard and a model would be three artefacts
carrying no information the row does not.

**The three reasons it was not built, each answered:**

1. **"It re-gates 57 routes"** — it re-gates **67**, and the lockout risk the reason names is
   answered by the DEFAULT rather than by care: an account with **no restriction row reaches
   everything**, so the control only ever subtracts and installing it changed nothing for anybody.
   The owner-holds-everything-implicitly property this section asked for is that default, and it
   needs no list of implicit grants to go stale. The lockout direction is a mutation on the roster
   ("the default inverts"), caught by the case that drives an unrestricted operator across every
   declared area.
2. **"There is no second operator account to grant anything to"** — true of this container's
   fixtures and not a property of the product; a platform with one operator simply never writes a
   row, which is the shipped state. The feature is what makes a second account WORTH creating, and
   the tests create them.
3. **"Which subsets exist is a policy question"** — answered, under the Phase 06 delegated
   authority over administrative controls, by making the answer **measurable instead of asserted**:
   the subsets are the operator surface's own path segments, censused against the booted router in
   both directions, so a new operator route in an undeclared area fails a test rather than being
   silently ungoverned. *Who may grant them* is answered too: an unrestricted operator and nobody
   else, with the managing area itself un-grantable and self-restriction refused.

**The census changed the design on its first run**, which is the part worth carrying: it was RED,
naming **eight** operator-gated routes outside `platform/` — `plan-disable`, `plan-coupon` and its
four CRUD siblings, `refund/{id}/{user_id}`, `order_approve/{id}` and `order_reject/{id}`. Those are
the consequential ones, so declaring them a residual would have shipped a control whose most
dangerous doors were the open ones. They are areas (`plans`, `payments`) keyed by first path
segment. The two families that remain ungoverned — `super-admin/lynomia-integration/*` and `zid/*` —
are **declared**, with both directions asserted.

**Two residuals, stated:** (a) a restriction governs route-gated areas, so a handler that tests
operator status in its own body is not area-governed — the second-door shape `GAP-198` paid for;
(b) a restriction row is honoured whoever wrote it, so a forged row could DENY an operator, though
it could never widen one. The asymmetry is the point: this control can only subtract.

**Human acceptance is absent.** Nobody has looked at the screen with a real second operator account
on it.

### 3.1 — `IAM-001` IS BUILT (2026-12-06), and the three reasons above are each answered

The paragraph above is kept verbatim, because the specification it gives is exactly what was built:
a capability namespace a tenant cannot reach, a grant table keyed on `users.id`, and the operator
gate re-expressed as "operator AND holds this capability" with a full operator holding every
capability implicitly.

| The specification said | What exists |
|---|---|
| a first-party list of operator capabilities | `App\Support\Iam\OperatorCapabilities` — 13 names, all in a `platform.` namespace no Laratrust permission can collide with. 12 are grantable; `platform.staff` is deliberately not. |
| a grant table keyed on `users.id` | `operator_capability_grants`, one row per staff member carrying the SET. `App\Support\Iam\OperatorDelegations` is the only writer; `App\Support\Iam\OperatorDelegation` is the value object the gate reads. |
| the operator gate re-expressed | `App\Http\Middleware\OperatorCapabilityGate`, appended to the `web` and `api` groups. `App\Support\Iam\OperatorCapabilityMap` classifies the surface, keyed on `$route->getActionName()`. |
| a full operator holding everything implicitly | **no row means FULL OPERATOR.** `OperatorDelegations::isFullOperator()` is the single reading of that, in one place. |
| (not in the specification, and `IAM-003` §5.2 was waiting on it) | `App\Http\Controllers\OperatorStaffController` + `resources/views/superadmin/operator_staff.blade.php` — the provisioning screen that creates the SECOND operator account. |

**Reason 1 — the blast radius — is answered by making the new behaviour unreachable by any
principal that exists on a stock install.** The gate returns `$next()` unless the principal is a
`User`, **is** an operator, **and** holds a delegation row. A stock install has one operator
account and an empty grant table, so no existing principal's answer can change, in either
direction. `OperatorCapabilityDelegationTest::test_premise_the_gate_is_inert_for_every_principal_that_exists_on_a_stock_install`
asserts that for an anonymous request, a merchant and the platform operator — and then asserts a
scoped operator IS refused on the same route, because without the second half "the gate passed
them" is also what a gate that does nothing at all looks like. The lockout direction is a mutation
in `tests/Support/bin/mutate-iam001-delegation.py` (entry 2) rather than an argument.

**Reason 2 — no second operator account — is the thing that was built**, and it is what
`IAM-003` §5.2 names as the prerequisite for turning two-person approval on. The screen creates a
`users` row typed `super admin` with the `super admin` role attached and its delegation in the same
request; if the delegation write is refused the account is **deleted again**, because an operator
account with no delegation row is a FULL operator and leaving one behind would be the escalation
this design exists to prevent.

**Reason 3 — which subsets exist — IS DECIDED, by this lane, under the autonomous-decision
authority, and the decision is recorded rather than deferred.** The 13 capabilities are derived
from the operator surface the repository already has, not invented: each one is the set of screens a
single desk needs. Four role templates (`support_agent`, `finance_reviewer`, `content_editor`,
`platform_engineer`) pre-tick a bundle on the form; **nothing stores which template was used**, so
no capability decision hides inside a template name and an operator may change any box before
saving. The names are deliberately desks rather than job titles, because a job title would be an
org chart, which `SUPPORT-005` records as the thing engineering must not invent.

#### What confines, and what does not — stated rather than left to be discovered

The map carries **three** sets, and a route in none of them is **not confined**: the handler's own
authorization applies, unchanged. That is the honest limitation, and the census makes a new
*operator* screen a red test rather than a screen a support assistant can open:

- `OPERATOR_SURFACE` — every route carrying `PlatformOperatorOnly` (**68** of them after this
  slice's five). Default-**deny** inside that surface, so an unclassified operator route refuses
  rather than admits — and `OperatorCapabilityDelegationTest::test_every_operator_gated_route_resolves_a_capability`
  fails on it anyway, because a screen nobody classified is a screen nobody decided about.
- `SHARED_SURFACE` — every key of `config/operator_approvals.php`'s `route_dispositions`, which is
  the measured census of operator-reachable handlers including the ones whose gate is **in the
  handler**. This is why `PlanController@destroy` — `IAM-003` §4.2's measured second door, which
  *"a surface census cannot see"* — is confined by `platform.billing` for a scoped operator. A
  handler declared `SHARED` (sign-out, a shopper's own notifications, leaving an impersonated
  session) is never gated, each with its reason beside it.
- `BEYOND_THE_DISPOSITIONS` — four handlers the dispositions census does not carry.

Two things are deliberately **not** done. **A refusal is not audited**: a scoped operator opening a
screen they do not hold is an ordinary navigation mistake, and a log line per mis-click would be
noise in the file `IAM-004` exists to keep readable. **The navigation entry is not hidden** from a
scoped operator who cannot open the staff screen: the menu is built from `permission` strings and a
capability is not one, so the entry is visible and the screen refuses. Hiding it would mean a
second copy of the capability reading in the menu builder, which is the duplicated-figure hazard.

#### Verification

| | |
|---|---|
| `tests/Feature/Security/OperatorCapabilityDelegationTest` | 24 cases — the gate, the writer's five refusals, the audit trail, the two-sided censuses, every handler driven **directly** (`GAP-307`), and the screen rendered in both languages |
| `tests/Unit/Iam/OperatorCapabilityVocabularyTest` | 8 cases — the vocabulary, the templates, and every label and description resolved through `__()` in **both** locales |
| `tests/Support/bin/mutate-iam001-delegation.py` | 19 mutations: **17 caught, 2 declared survivors** with their equivalence arguments written beside them |

**THE TWO SURVIVORS ARE RECORDED BECAUSE THE INVESTIGATION CHANGED WHAT THIS SLICE CLAIMS.** (5)
reading the default guard instead of `web` cannot be caught by this suite at all, because
`actingAs()` makes `web` the default — the explicit guard is still correct code and the suite does
not hold that line. (15) dropping `instanceof User` from the staff screen's first clause was
expected to be CAUGHT: it is the measured `GAP-307` shape. It survived because
`OperatorDelegations::isFullOperator()` carries its own class check, so the door is class-safe
twice over and **neither copy alone is load-bearing** — mutation 19 was added to make both clauses
class-blind at once, and that one is caught.

**TWO DEFECTS WERE FOUND IN THIS SLICE BY ITS OWN INSTRUMENTS, both closed.** (a) A role template
was written out of `GRANTABLE` order, so the same set would have stored two different JSON strings
and the audit trail would have reported a change nobody made — found by the vocabulary test's
ordering assertion. (b) **The screen answered HTTP 500 while the handler's test was green.** A
JavaScript comment in the view spelled out an empty Blade echo *while explaining the rule about
Blade inside script*; Blade compiled the prose and the page died on *"Too few arguments to function
`e()`"*, a message naming neither Blade nor a comment. It is `CLAUDE.md`'s census-reads-comments
hazard arriving in the sentence describing it, and it was caught by `OperatorPlatformNavigationTest`
two files away — because **asserting a handler's returned view NAME never renders it.** The
delegation test now renders the screen for that reason.

#### What `IAM-001` still does not do

- **No SSO and no external identity provider.** Nothing here authenticates against one, and no
  provider response is simulated anywhere. A capability is a first-party name in a first-party
  table; wiring an IdP would be a separate requirement with a real external dependency.
- **A capability is not time-bounded.** `SupportAccess{Approval,Grant}` is the time-bounded
  mechanism for reaching a merchant's data; a delegation is a standing one, withdrawn by name.
- **Delegated administration is one level deep, deliberately.** A scoped operator can delegate
  nothing — `platform.staff` is not grantable, the map requires it for the screen, and
  `OperatorDelegations::assertActorMayDelegate()` refuses any actor holding a delegation row. Three
  independent refusals, because a delegation screen that can widen its own holder's access is a
  permanent self-escalation.

---

## 4. `IAM-002`, `IAM-003`, `IAM-004` — what was built

### `IAM-003` — two-person approval (the mechanism)

| file | what it is |
|---|---|
| `database/migrations/2026_11_26_000100_create_operator_action_approvals_table.php` | new additive table; `up()` is a no-op when the table exists |
| `app/Models/OperatorActionApproval.php` | the row. **Deliberately not `Cachable`** — it is written and read back in the next request, which is why `AuditLog` and `Permission` are also exceptions |
| `config/operator_approvals.php` | the switch, the quorum, the **wired** action, and the **proposed and not wired** list with the measured reason for each |
| `app/Support/Iam/TwoPersonApproval.php` | the service: `gate()`, `approve()`, `reject()` |
| `app/Support/Iam/ApprovedActionExecutor.php`, `ExecutionOutcome.php`, `GateDecision.php`, `ApprovalResult.php` | the executor contract and the three-outcome value objects |
| `app/Support/Iam/Executors/DisablePlanExecutor.php` | the first wired effect |
| `app/Support/Iam/Executors/DeletePlanExecutor.php` | the second, added 2026-11-30 — see §4.1 |
| `app/Http/Middleware/RequiresTwoPersonApproval.php` | the door, appended to the `web` group |
| `app/Http/Controllers/OperatorApprovalController.php` + `resources/views/platform/approvals.blade.php` | the second operator's queue |

**The two properties that make such a mechanism wrong in practice are each closed and each has its
own case:**

1. **Self-approval** — `approve()` compares `$approver->id` against the stored `requested_by` as
   integers, and returns a named reason (`REASON_SELF_APPROVAL`). The test keys on the **reason**,
   not on "nothing happened": a stale row, a missing executor, a non-operator and a crash all
   produce "nothing happened".
2. **Effect at request time** — `gate()` never performs anything; the effect lives in an executor
   that only `approve()` calls, so there is no code path from the request to the effect.

Three further properties, each with a case and a mutant: **execution happens once** (the
`pending → approved` transition is one conditional `UPDATE` carrying the old state, so concurrency
is answered at the engine); **the executor re-asks its own safety question at execution time** (a
merchant who subscribes between the request and the approval is not silently overridden); and
**every transition reaches `audit_logs` with the actor of that step** — an approval attributed to
the requester could not evidence two-person control at all.

A **fourth** was added on 2026-11-30 because it had been claimed and was false: **a crashed
execution does not read like a decided one**. See §4.1(b).

**`plan.disable` is the one wired action, chosen and not invented:** the repository already treats
it as dangerous (`PlatformOperatorOnly` on the route, plus the handler's own operator test added
after `GAP-307`), disabling a plan withdraws a product every merchant buys, and its effect is one
column on one row and so **can** be performed at approval time from a recorded payload. An action
whose effect needs the requester's own live session — impersonation — cannot be, and is in
`proposed_actions` saying exactly that rather than wired to a mechanism that does not fit it.

### 4.1 — two defects measured in the mechanism itself (2026-11-30), both closed

Found by driving the framework rather than reading it, which is how both became visible.

**(a) A SECOND DOOR TO THE GOVERNED EFFECT.** With `operator_approvals.enforced` on, the operator
was held at `POST /plan-disable` — the flag stayed `1`, one pending row — and the **same** operator
then reached `DELETE /plan/{plan}`, got *"Plan deleted successfully"*, and the row was gone with the
approvals table still holding only that one pending ask. One operator achieved alone the withdrawal
the governed action exists to require two people for.

Deletion is the **same** withdrawal, not a different action: `PlanController::index()` lists
`Plan::where('is_disable', 1)->get()`, so a deleted plan is absent from the merchant plan list
exactly as a disabled one is — and a deleted row cannot be put back by flipping a column, so it is
the irreversible form of the governed effect. The repository already treats the two as one danger in
its own code: `destroy()` and `planDisable()` carry the **same** subscriber refusal and repeat the
**same** `instanceof User` + `UserPolicy::isOperator()` test.

**How it was missed, which is the part worth keeping.** §5.1's `proposed_actions` list was built by
reading the operator **surface** — the routes `PlatformOperatorOnly` gates — and `plan.destroy` is in
the ordinary `auth` group with its authorisation in the handler. A surface census cannot see it. The
replacement ratchet reads the **effect**:
`OperatorPlanDeletionApprovalTest::test_the_only_plan_deleter_in_the_application_is_the_governed_handler`
declares the four `app/` files that delete a `Plan`-named model, each with its reason (two of them
delete a *different* model whose name starts with `Plan`, declared rather than filtered out), and
states its own blind spot: a receiver variable whose name does not contain `plan`. The wider net —
every `app/` file that references `Plan` and deletes anything — measures **23 files**, almost all
payment controllers deleting a cart, and a 23-entry exception list is a list nobody reads.

Closed by wiring `plan.delete` to `DeletePlanExecutor`, with a `GOVERNED` entry on
`PlanController@destroy`. **The door reads the ROUTE parameter, not `input('id')`**: `destroy(Request
$request, $id)` takes its identifier as a method argument, while `planDisable` reads the body — so a
shared read would have recorded, for a deletion, whatever the requester put in the body, and an
approval would then delete a plan no URL named and no screen showed. A second ratchet asserts the
config's wired set and the door map describe the same set **in both directions**.

Nothing a non-operator or a stock install can observe changed: the delete affordance is a real
`<form method="DELETE">` submitted by `public/js/custom.js`'s `.show_confirm` handler with
`form.submit()` — a native submit, not `$.ajax`, measured by reading that handler — so the door's
non-JSON branch answers the same `redirect()->back()->with('error', …)` the handler itself would,
and for a non-operator the flash is the handler's own `__('Permission denied.')`.

**(b) A CRASHED EXECUTION READ LIKE A DECIDED ONE.** `approve()`'s own comment said *"Both are
recorded on the row and in the central log; neither leaves it `approved`."* Measured with an
executor that throws: the row was left `state = approved`, `executed_at` NULL, `refusal_reason`
NULL, **no `audit_logs` row for the attempt** — and because the claiming `UPDATE` had already taken
it out of `pending`, it could be neither retried nor rejected (both answered `REASON_NOT_PENDING`).
`recentlyDecided()` includes `approved`, so the approvals screen showed it as decided with no
outcome: exactly the reading CLAUDE.md says a refusal without its reason is satisfied by, and a hole
in `IAM-004`'s claim that **every** transition of an approval reaches the central log.

Closed by completing the row (`failed`, `REASON_EXECUTOR_THREW`, `executed_at`, and the exception's
**class** — never its message, because `refusal_reason` is `varchar(255)` and the screen prints it)
and writing the audit row, then **re-throwing**. Re-throwing is the point rather than an omission: a
throw means the effect is of unknown extent and may be half-applied, and the skill's §12 records that
a 500 after a commit is a half-written state and not a refusal — so returning
`ApprovalResult::refused()` would put a sentence about a decision nobody made in front of the
operator. The operator-visible response is therefore **unchanged**; only the row and the log are.

The crash is injected at the **contract** (`Tests\Support\Security\ThrowingApprovedActionExecutor`,
wired into `actions` for one case) rather than by arranging a real executor's inputs — a first-party
executor that can be made to throw by its inputs would be a defect in that executor, not a case.

**`is_disable` is inverted: 1 means ENABLED.** Measured, and not first by this slice —
`PlatformSiteController.php:161` holds the measurement and its evidence. So `is_disable = 0` is the
dangerous direction, and an executor written from the column's name would have governed the
harmless one.

### 4.2 — the census inverted, and the three things it found (2026-11-30)

`actions` and `proposed_actions` are both lists of **dangerous** things, and section 4.1a is what
that shape costs here: the list was short by `plan.delete`. So `config/operator_approvals.php` now
also enumerates the **safe** set — `route_dispositions`: **90 entries**, one per
operator-reachable handler that is not already a wired door, each with its reason — and
`OperatorPlanDeletionApprovalTest::test_every_operator_reachable_handler_carries_a_disposition`
asserts set equality against the booted route table **in both directions**. A handler with no
disposition fails; a disposition naming a handler no route uses fails too, because a classification
about a route that has moved reads as cover for a surface nobody has looked at.

**The input is the union of two censuses**, because either alone has a blind spot that has already
produced a finding, and **neither filters on the HTTP verb** — `PlanController::refund()` is a
**GET** that marks a plan order refunded and downgrades an arbitrary merchant, so a write-verb
filter is the same mistake one layer down:

| census | measured | what it cannot see |
|---|---|---|
| every route carrying `PlatformOperatorOnly` | **56 handlers** | a door whose operator test is in the handler — the `plan.destroy` shape |
| every non-gated **write** route whose handler asks the operator question, in **either** spelling | **36 handlers** | a handler-gated operator route with a **read** verb |

**THREE FINDINGS, AND THE THIRD IS THIS CENSUS FAILING ITSELF.**

1. **`StoreController::changeStore()` is a second door to impersonation and is in no dangerous
   list.** Its own docblock calls it *"THE SECOND WAY INTO A MERCHANT'S TENANT"* under
   `SUPPORT-004`, while `proposed_actions`' `operator.impersonate` cites only
   `StoreController::LoginWithAdmin()`. Classified `owner_decision`: the reason stated there — that
   approval-time replay cannot produce an effect on the **requester's own live session** — applies
   to it unchanged, so this family cannot wire it either.
2. **`StoreFinanceController::addBalanceApi()` and `::deductBalanceApi()` credit and debit a
   merchant's wallet**, on `api/admin` routes the shipped Flutter app reaches, and were in no
   dangerous list. Classified `owner_decision` for the reason `plan.order.refund` is proposed and
   not wired: `CLAUDE.md` requires an owner escalation for a material change to payments.
3. **The census's first draft read only the helper name `isOperator` and measured 15.** The shape
   it could not see is the **other spelling of the same test** — `CLAUDE.md`'s own
   `strtolower(trim((string) $user->type)) === 'super admin'`, which `CustomerController` uses.
   Reading both measures **36**, and 21 of the 36 had been invisible: the two wallet doors above,
   and **`ModuleController::enable()`, which is the real handler behind `proposed_actions`'
   `module.disable`** — an entry that until now cited a controller and no method. A list of
   dangerous spellings is short by the one nobody thought of, and a census of dangerous spellings
   is short by the spelling nobody thought of.

**The ratchet is proved by landing a route, not by reading the assertion.**
`…::test_the_census_reports_a_newly_added_operator_route_as_undeclared` registers a route behind the
real `PlatformOperatorOnly` at runtime and asserts the census then reports it undeclared, restoring
the route collection in a `finally` — a leaked route would redden the census above in whichever
order PHPUnit happened to run the two, which is a harness defect that reads as a real finding.

**AND THAT CASE'S OWN RESTORE WAS A NO-OP WHEN IT WAS FIRST COMMITTED.** Measured against a
booted application rather than reasoned about: `Route::getRoutes()` returns the **live**
collection, so holding it as a snapshot and calling `Route::setRoutes()` on it restores the
mutation — 1490 routes, add one, restore, **1491**, with the probe route still on the operator
surface. The docblock describing the hazard had the hazard. A leaked operator route would have
made `PlatformOperatorOnlyPrincipalTest` read a blast radius of **58** against its declared 57
and `HostUtilityCensusPopulationTest` read an **undeclared operator route** — two findings about
the application that would both have been this file's fault, in whichever process PHPUnit put
them. `clone` fixes it because `RouteCollection`'s state is plain arrays, which copy by value on
a shallow clone; the restore is now **asserted** in the same case, and mutation 31 is aimed at
the harness rather than the application for that reason.

**One blind spot of keying on the handler is closed rather than stated:** every closure route
reports its action name as the single string `Closure`, so a third closure on the operator surface
would inherit the existing disposition and land silently. There are two (the `zid` diagnostics) and
the count is pinned.

**`route_dispositions` changes no behaviour.** Nothing reads it but those tests — the same standing
as `proposed_actions`. In particular the `owner_decision` entries are **not** added to
`proposed_actions`: that list is this workstream's own proposal, and extending it would be this
slice deciding what the owner is asked, which section 5 exists to avoid. They are classified rather
than silent, which is the whole point of enumerating the safe set.

### 4.3 — what was verified on 2026-11-30, and what the verification found

The slice that added `DeletePlanExecutor` and the crash transition was **committed unverified** (its
own commit message says so: terminated by a rate limit, no gates run, no mutation battery). It has
now been run:

| gate | result |
|---|---|
| `OperatorPlanDeletionApprovalTest` | **22 passed, 1852 assertions** (16 on first run before this completion, all green) |
| `OperatorTwoPersonApprovalTest` | **25 passed, 180 assertions** |
| `tests/Unit/Security` + `TranslationFileIntegrityTest` | **271 passed, 1 skipped** |
| `tests/Feature/Saas` | **238 passed** |
| `PlatformOperatorOnlyPrincipalTest`, `HostUtilityCensusPopulationTest` | **passed** |
| `mutate-iam003.py` | **31 mutations, 31 CAUGHT, 0 survived** |

**Two harness lessons were produced by the mutation run itself**, and both were reported by
`mutate.py`'s own guard as *"anchor x0 — NOT APPLIED, proves nothing"* rather than as survivors,
which is exactly what that guard exists for: a Python literal collapses the **doubled** backslash a
PHP single-quoted class name carries on disk, so two config mutations anchored on nothing; and the
mutation list's docstring described a mutation 22 that the list did carry — the mismatch was in the
reading, not the file.

### `IAM-002` / `IAM-004` — the operator's sessions

`AuthenticatedSessionController` carried **zero** references to `AuditLog` — measured by reading the
whole file. So the trail recorded what the operator did and never that they had signed in, from
where, or that somebody had tried and failed.

`app/Support/Iam/OperatorSessionAudit.php` records `operator_signed_in`, `operator_signed_out` and
`operator_sign_in_failed`. Three design points, each measured:

- **An `Illuminate\Auth\Events\Login` listener was considered and rejected.**
  `app/Http/Middleware/CustomAuth.php:110-117` calls `auth()->login($tokenable)` on every
  Sanctum-authenticated request, and that middleware guards 189 route declarations — a listener
  would write **one audit row per API request**.
- **The failed attempt carries no actor.** Nobody is authenticated, so the targeted operator is the
  **subject** and `user_id` is null. A row naming the victim as the actor would read, to anybody
  auditing it later, as the operator having done something.
- **No caller-supplied text reaches the row, and it is not an existence oracle.** The posted address
  is used only to look a row up, and nothing is written unless it resolves to a real operator — so
  the table cannot be probed for which addresses exist, nor filled with an attacker's prose (the
  shape of P1-SEC-79/80). The write rate is bounded by `LoginRequest::ensureIsNotRateLimited()`
  (5 attempts per email-and-IP key).

**Nothing a visitor sees changed.** `LoginRequest::authenticate()`'s exception is caught, a row is
written, and the **same** exception is re-thrown, so the response, status, error bag and throttle
behaviour are byte-for-byte what they were. A case drives a wrong password and asserts the ordinary
refusal still arrives.

**No `Log::` line was added**, so `docs/security/P01-OBSERVABILITY-INVENTORY.md` and the other three
`file:line` inventories are untouched — checked: none of them names any file this slice edits.

---

## 5. OWNER DECISIONS — named, not answered

### 1. Which operator actions require two people, and the quorum

`config/operator_approvals.php` holds the proposal. Each entry is an action the repository
**already** guards as dangerous, with its citation and the reason it is not wired:

| action | why it is dangerous | why not wired |
|---|---|---|
| `plan.order.refund` | `PlanController::refund()` marks any plan order refunded and calls `assignPlan(1)` on a caller-supplied `user_id`, downgrading an **arbitrary** merchant | it moves money; `CLAUDE.md` requires an owner escalation for material payment changes |
| `plan.bank_transfer.approve` | `BankTransferController::orderapprove()` grants a paid plan on one person's reading of an uploaded receipt | same |
| `user.delete` | `UserController::destroy()`; `docs/security/P0-USER-DELETION-CASCADE.md` is the analysis | the door is shared with **merchants deleting their own staff**, which must not need an operator; governing it needs the narrower action "the operator deletes a type-`admin` row" |
| `store.delete` | destroys a tenant's storefront | same shared-door problem |
| `operator.impersonate` | `StoreController::LoginWithAdmin()`; `OperatorCatalogueWrite`'s docblock records that impersonation is the one delegation mechanism that exists and that it is not a sound one | **the mechanism here does not fit it** — see §4; it needs a second "grant" mode, deliberately not built on speculation |
| `module.disable` | withdraws a feature from every tenant | `CTRL-002`/`CTRL-004` own the semantics of disabling a feature and forbid destroying its data; wiring a gate first would fix the wrong half |

The quorum is **2** and only 2 is implemented — the table carries a single `approved_by` column, so
a higher quorum is a schema change. A case asserts the configured value, so a 3 cannot be set and
silently behave as 2.

### 2. Enforcement is OFF by default, and turning it on needs three things

`PermissionTableSeeder::run()` creates **exactly one** `super admin` row, and no path in the
application writes that type. **Two-person approval with one operator account is a lockout, not a
tightening** — the failure `CLAUDE.md` names by name. So enforcement needs:

1. at least two operator accounts provisioned (there is no self-service path — that is `IAM-001`);
2. the action list above, confirmed or changed;
3. the quorum, confirmed.

A premise test asserts the shipped default is off, so the switch cannot flip by accident on an
upgrade and start refusing operator actions nobody decided to govern.

### 3. Should every user's sign-in be recorded, or only the operator's?

Only the operator's is recorded, for the volume reason in §4. Recording every merchant sign-in is a
**retention and personal-data** question (an IP address per sign-in) and the answer decides a volume
this schema has no partitioning for. Named rather than assumed in either direction.

### 4. `IAM-002`'s token half is EXTERNALLY BLOCKED and was not touched

`docs/security/P01-TOKEN-EXPIRY-PROPOSAL.md` holds a staged plan whose §Recommendation is *"Do
stages 0 (done), 1 and 2. Hold 3 until stage 1 has numbers"* — an owner decision that is pending.
Sanctum tokens never expire, every one carries `['*']`, `CheckAbilities` is imported and never used,
and there is no refresh path. **Nothing in this slice changes any of that**, deliberately: the
operator's interactive session is a separable half and is what was addressed.

---

## 6. What `IAM-004` still does not cover

**THE CATALOGUE GAP THIS SECTION DESCRIBED IS CLOSED — 2026-12-05. The paragraphs below are kept
because the sequence is the point: this section was written twice, each time correcting one half of
one sentence, and a reader who stops at the first paragraph gets the state of 2026-12-03.**

`App\Support\Audit\CatalogueAudit` is the seam and it is called from six doors: the web editor's
create, update and delete (`ProductController::store()`, `::update()`, `::destroy()`) and the admin
API's `AddProduct`, `UpdateProduct` and `DeleteProduct` — the doors the shipped Flutter app calls.
`tests/Feature/Audit/CatalogueWriteIsAuditedTest` drives all six and asserts the audited door set in
**both directions** over comment-stripped source, so a new catalogue writer that records nothing is a
red test rather than a reading exercise; 12 mutants caught, 0 survived. A price edited while
impersonating now names the operator in `new_values._impersonated_by`, which is §9's marker finally
reaching a call site on this door.

**WHAT THIS SECTION SAID BEFORE, AND WHY BOTH HALVES MATTERED.** It read: *"no catalogue write is
audit-logged anywhere in this application … It is **not** called for a product, a price, a stock
level or a variant"*, and before 2026-12-04 it continued *"So a price edited while impersonating is
still indistinguishable in the record from one the merchant made themselves"*. The
indistinguishability was *two* problems wearing one sentence. §9 closed the attribution half on
2026-12-04 — an impersonated write at the call sites that DO log names the operator — and this
section then recorded, correctly, that a price edit was still invisible *because nothing logged it*.
That second half is what is now closed. The marker without a call site had recorded the absence
perfectly, which is the reason the two halves had to be separated before either could be fixed.

The owner's `F206` *"explicit and specific delegation"* is therefore no longer blocked on the audit
step. What `IAM-004` does **not** cover is unchanged and stated rather than implied: only the fields
`F206` names are recorded (`CatalogueAudit::RECORDED_FIELDS` — not the description, not the images,
not the custom fields); `ProductStockService`'s builder writes on the stock columns fire no model
event and are **not** audited, because they are the order paths rather than a person editing a
catalogue; and nothing refuses a write because it could not be recorded — the trail is a record and
not a control, argued in that class's docblock against `ProductController::store()`'s own
`catch (\Exception)`.

---

## 7. Limitations of what was built, stated rather than left to be discovered

1. **THE MECHANISM IS NOT REACHABLE IN THE SHIPPED DEFAULT.** `operator_approvals.enforced` is
   `false`, so on a stock install `gate()` returns `proceed` and the product behaves exactly as it
   did. The code is complete and tested in both modes, and a premise test pins the default — but
   "built and tested" is not "in force", and §5.2 is what it waits on.
2. **TWO ACTIONS ARE WIRED (`plan.disable`, `plan.delete`), AND THE SIX PROPOSED ONES ARE
   UNCHANGED.** `RequiresTwoPersonApproval::GOVERNED` has two entries and they are the same effect
   through two doors (§4.1a). The six in §5.1 each still carry the measured reason they are not
   wired, and each of those reasons is an owner decision or another family's — **not** a judgement
   this slice revisited. Two are worth re-reading rather than re-deciding: `module.disable` was
   deferred to `CTRL-002`/`CTRL-004`, and that family has since LANDED (`platform/feature-control`'s
   four write routes), so the stated reason has been overtaken by events — but *whether an emergency
   kill switch should need two people* is exactly the kind of question CLAUDE.md reserves to the
   owner, and requiring a colleague to switch a broken feature off is a plausible way to make an
   incident worse. And `SupportAccessApproval`/`SupportAccessGate::emergencyIsApproved()` is a
   **second, differently-shaped** multi-person approval that already exists for `SUPPORT-005` — N
   distinct approvers, a single decline fatal, the grantee excluded, re-evaluated at **every door
   read** because it unlocks a standing window rather than producing a one-shot effect. It is not a
   duplicate of `TwoPersonApproval` (which exists so that the effect is produced BY the approval and
   has a single `approved_by` column), and the right answer is **two canonical mechanisms, one per
   shape** — one-shot dangerous actions here, standing access grants there — not a third.
3. **A PENDING APPROVAL NEVER EXPIRES.** A request recorded today can be approved months later.
   The executor re-asks its own safety question at execution time, which is what stops a stale
   approval overriding a world that has changed — but the window itself is unbounded, and how long
   an ask should stand is an owner question rather than a number to invent. It needs a column and a
   sweep, neither of which is built.
4. **THE FINGERPRINT DEDUPE IS CROSS-REQUESTER, AND THAT IS NOT A HOLE.** An identical ask by a
   second operator returns the first operator's pending row. Two distinct people still have to sign
   off — the second cannot approve a row they are recorded as having requested only if they ARE the
   recorded requester, and they are not — so dual control holds. It is stated because the behaviour
   is surprising on first reading.
5. **THE GATE'S NON-OPERATOR BRANCH IS UNREACHABLE FOR THE ONE WIRED DOOR.**
   `PlatformOperatorOnly` refuses a non-operator on `plan-disable` first. The branch stays because
   the gate is generic middleware and must fail closed on a door that has no such route gate; it is
   covered by a direct-call case rather than over HTTP, for the `GAP-307` reason.
6. **WITH ENFORCEMENT ON, A NON-OPERATOR'S REFUSAL BODY ON `plan-disable` WOULD CHANGE** from
   `{status, message}` to `{error}`, both HTTP 403. With enforcement off — the shipped default —
   nothing about that route's responses changes at all. No path gains a 401, which would force a
   logout in the shipped Flutter app.
7. **`proposed_actions`' `not_wired_because` TEXT IS ENGLISH-ONLY.** It is owner-decision metadata
   rendered on the approvals screen while the list is unconfirmed, and it goes away when §5.1 is
   answered. Every other string on that screen, and every flash message, is in `resources/lang/ar.json`
   (48 entries added) and asserted by `ArabicUiCoverageTest`.
8. **HUMAN ACCEPTANCE IS OUTSTANDING for the approvals screen.** It has not been looked at by a
   person in Arabic (RTL) or in dark mode, and `CLAUDE.md` requires both directions plus a contrast
   check with `APP_DEBUG` **off**. It is built from `x-ss.*` components and `@extends('layouts.app')`
   with no directional CSS and no raw echo, so it should mirror with the layout — but "should" is
   not a measurement.
9. **`plan.delete`'s SCREEN HALF IS THE SAME OUTSTANDING ITEM.** A `plan.delete` row renders on the
   approvals queue through the same component as a `plan.disable` one, with the label translated in
   both catalogues — but it has not been looked at by a person in either direction, and
   `GAP-378` records that this screen already overflows sideways by 484px at phone width. Nothing
   in this slice touches that, and nothing in it fixes it.
   **`GAP-378` IS CLOSED 2026-12-01 (the overflow only) AND §8's ACCEPTANCE ITEM IS NOT.** The
   escapee was the reject form's own visually hidden label, not the table: `.table-responsive` is
   `position: static`, so an absolutely positioned box inside it resolves against an ancestor
   OUTSIDE the scroll container, and in the 735px Decision column its static position is x=874 —
   the document width. Both tables now sit in the design system's `.ss-table-wrap`, which was given
   the `position: relative` that `.ss-visually-hidden`'s own docblock has required of every
   scrolling component since `P2.5-DESIGN-B`. Measured 8 findings → 0 over 64 of 64 cells.
   **A person still has not looked at this screen in Arabic or in dark mode**, which is §8, and a
   geometric measurement in four combinations is not that.
10. **ENFORCEMENT BEING SWITCHED OFF DOES NOT NEUTRALISE A PENDING ROW.** Measured 2026-11-30:
   with a row already `pending`, setting `enforced` to `false` and then approving still executes.
   Defensible either way — the ask was recorded while the control was in force, and a second
   operator deciding on it is the control working — but worth knowing, because with the switch off
   the requester can ALSO perform the action directly, so the effect could be applied twice. Both
   wired executors are idempotent in the relevant direction (a re-applied column write, and a
   re-asked delete that answers `plan_no_longer_exists`), so there is nothing to fix today; a future
   non-idempotent executor would need this decided. Reported rather than guessed at.
11. **THREE PRE-EXISTING DEFECTS IN `PlanController::destroy()` THAT THIS SLICE DID NOT FIX**, named
   because it now wires a door onto that handler and a reader will assume they were looked at.
   `Plan::find($id)` is dereferenced unguarded (`$plan->id == $id`), so a nonexistent id is a fatal
   rather than the handler's own "Something went wrong" branch; `$id` reaches
   `User::where('plan_id', $id)` unparsed, so MySQL's coercion of `'5abc'` to row 5 applies; and the
   comparison is a loose `==`. With enforcement **on** the door parses strictly before any of it,
   so the first two are unreachable through the governed path — with it off they stand. They belong
   to whoever owns `PlanController`, and the skill records that removing a crash a test pins has
   been the wrong move here before.

   **ALL THREE ARE CLOSED, 2026-12-01, BY THE SaaS LANE — read this before re-finding them.** Two
   of the three were LIVE on SQLite, not merely theoretical, and were measured before anything was
   changed: `DELETE /plan/<id>.0` **and** `DELETE /plan/0<id>` both **deleted the plan**, because the
   `id` column's INTEGER affinity converted the operand and the loose `==` then agreed, and
   `DELETE /plan/<id>abc` dereferenced a null `Plan::find()` for an **HTTP 500**. `destroy()` now
   parses with `filter_var($id, FILTER_VALIDATE_INT)` refusing `=== false || <= 0` — **the same
   question `DeletePlanExecutor::execute()` asks, asked the same way**, which is what keeps §4's
   agreement case honest — and guards the null instead of comparing loosely. The subscriber refusal
   still runs **first**, so no message a caller can already receive changes, and the two paths' order
   difference (this handler asks about the subscriber before the plan's existence; the executor asks
   after) is left exactly as it was and recorded rather than "tidied", because reordering would
   change which refusal an orphaned `plan_id` receives. Neither `is_numeric` nor a cast would have
   done: one accepts `'5.9'` and rejects `'5abc'`, and `(int)` **normalises** `'5.0'` and `'05'` to 5
   rather than refusing them — a cast closes neither case. The skill's warning above was honoured
   rather than waved past: nothing in the suite pinned the crash and no decision-register entry rules
   on it, both checked first. `tests/Feature/Saas/PlanDeletionIdentifierTest` (7 cases, 54
   assertions, 4 of 7 red before the fix); `tests/Support/bin/mutate-p0602-plan-delete-identifier.py`
   (8 mutations, 7 caught, 1 declared output-equivalent survivor).
12. **THE NEW `catch` DOES NOT GUARD AGAINST ITS OWN RECORDING FAILING, DELIBERATELY.** If the row
   update or the `AuditLog::record()` inside it threw — a connection lost mid-request is the only
   realistic cause — that exception would replace the executor's, which is a worse message than
   the one we hold. A nested `try` re-throwing the original would fix it in five lines. It is NOT
   added, and the reason is the discipline rather than laziness: the scenario needs the connection
   to fail AFTER the claiming `UPDATE` that precedes the executor and BEFORE the recording, and
   nothing in this harness can drive that without a DDL inside `RefreshDatabase`'s transaction —
   so the limb would be uncovered code in an authorisation control. The corner's behaviour is
   **unchanged** from before this slice (the exception propagated then too, and the row was left
   unrecorded either way), so this is an unimproved corner and not a regression. Named here so the
   next person decides it on purpose.

13. **THE INVERTED CENSUS HAS ONE BLIND SPOT AND IT IS NOT CLOSEABLE BY SPELLING.** A
   handler-gated operator route with a **read** verb that is nevertheless destructive is in
   neither of section 4.2's two censuses. `PlanController::refund()` is exactly that shape and is
   caught only because it also carries `PlatformOperatorOnly`; one in the ordinary `auth` group
   would not be. What closes it for the single effect this family governs is the **effect**-side
   ratchet `…::test_the_only_plan_deleter_in_the_application_is_the_governed_handler`, and the
   honest statement is that no equivalent ratchet exists for any other model.
14. **THE CENSUS NOW PUTS SIX HANDLERS IN FRONT OF THE OWNER THAT SECTION 5 DID NOT.** Four are
   `owner_decision` (`PlatformFeatureControlController@state` and `@target`,
   `PaymentController@handlePaymeraTrigger`, `StoreController@changeStore`) plus the two wallet
   doors; one resolves `module.disable` to `ModuleController@enable`. None is wired, none is added
   to `proposed_actions`, and nothing about any of them behaves differently — the change is that
   they are classified instead of unlisted. `@state` and `@target` must be answered **together**:
   narrowing a feature's audience reaches the same withdrawal as disabling it, so governing one
   alone leaves the other open, which is the section 4.1a defect in a second family.
15. **`StoreController::destroy()` ALWAYS REFUSES TODAY**, measured while classifying it: its own
   docblock records that a store owner always owns a store, so the `store.delete` proposal in
   section 5 is about a door that currently answers nothing. The disposition still names it
   `proposed` rather than `safe`, because the guard is stated there as a *limitation held under an
   owner instruction* and not as a decision that deletion is unnecessary — a later repair would
   reopen it.

---

## 8. `IAM-002` — a second finding: there is no server-side session store to manage

Measured 2026-11-26, and reported rather than acted on, because the remedy is a migration decision
that is the owner's:

| what | where | measured |
|---|---|---|
| the configured driver | `config/session.php` | `env('SESSION_DRIVER', 'database')` |
| the shipped default | `.env.example:29` | `SESSION_DRIVER=database` |
| a migration creating `sessions` | `database/migrations/` | **none.** `grep -rn "Schema::create('sessions'" --include=*.php .` outside `vendor/` returns **nothing** — not in the host, not in any of the 70 vendored modules |
| what the suite runs on | `phpunit.xml:40` | `SESSION_DRIVER=array`, so **no test touches the question** |
| the measured production structure | `docs/GATE-F-VERIFIED-SCHEMA.md` | `sessions` is **not listed** |

Two consequences, and the second is the one `IAM-002` turns on:

1. **A fresh environment built from this repository's own migrations cannot serve
   `SESSION_DRIVER=database`.** This is the same shape as `audit_logs` before GATE F — a table live
   code depends on that no migration creates — so either production has it out of band or
   production runs a different driver. Which, this repository cannot say.
2. **"إدارة الجلسات" (session management) has nothing to manage.** Listing an operator's active
   sessions, or revoking them after a password change, needs a server-side session store to read.
   With no `sessions` table, neither is implementable, and the operator sign-in/sign-out audit rows
   added in §4 are the closest thing available: they say a session *began* and *ended*, not which
   are open now.

**Not fixed here.** Adding the table is a migration, and `CLAUDE.md` §2 makes a persistent migration
an owner escalation; GATE F exists because a guessed structure becomes permanent and invisible once
a migration has created a table. The honest step is to measure production (does `sessions` exist,
and what is `SESSION_DRIVER` really set to?) before anything is written. That measurement needs
production access, which this workstream does not have — so `IAM-002`'s session-store half is
**EXTERNALLY BLOCKED**, separately from its token half.

---

## 9. `IAM-004` — attribution under impersonation (2026-12-04)

### The defect, and why it was worse than a missing record

`AuditLog::record()` resolves its actor from `auth('web')`, and `lab404`'s
`ImpersonateManager::take()` calls `quietLogin($to)` — so **during an impersonated session that guard
IS THE MERCHANT.** Measured at this commit: **38 `AuditLog::record()` call sites across 16 files**
(comments stripped with `token_get_all()`). Every one of them filed an operator's action under the
merchant's name.

That is a *positively false* attribution rather than an omission, which is the kind of record that
gets believed. The call sites an operator actually reaches while impersonating are the ones that
matter: `UserController` (8), `StoreFinanceController` (5), `OrderController` (2),
`BankTransferController` (2), `OrderRefundController` (1), `OrderExchange`, `RefundRecordCorrection`
and `ReferralRewards`. A refund issued, a finance adjustment made or a user's role changed by an
operator driving a merchant's panel was recorded as the merchant's own act.

`RecordImpersonation`'s START/END rows are a **bracket, not an attribution**: on a shared table they
interleave with every other actor's rows, so they cannot say which writes between them were the
operator's.

### What was added

`AuditLog::IMPERSONATED_BY` (`_impersonated_by`), written into `new_values` by `record()`.

**WHY A JSON KEY AND NOT A COLUMN — measured, not chosen for convenience.** `audit_logs` is a GATE F
table: its structure is a measurement of production in `App\Support\Database\GateFProductionSchema`,
`GateFSchemaGuard::differences()` reports an **extra** column as an incompatibility, and
`assertCompatible()` **throws** on it. A new column would redden
`verify-gate-f-migrations-on-mysql.php`, which compares a freshly migrated database against that
measurement — so it is a GATE F decision, which is exactly what GATE F exists to stop anybody taking
in passing. `new_values` is already a nullable JSON bag carrying non-diff context on this table
(`ThemeVersionController` writes `theme` and `reason` into it) and no surface renders it as a
before/after diff.

Three design points, each load-bearing:

- **Read from the SESSION, not the guard.** `config('laravel-impersonate.session_key')` is the only
  place the real actor survives `quietLogin()`. Read through the config rather than the literal, so
  retuning that key cannot silently stop attribution.
- **Only when the actor came from the guard.** `RecordImpersonation` passes the OPERATOR explicitly,
  because the guard holds the merchant at listener time; marking those two bracket rows would read as
  a nested impersonation that did not happen.
- **Cast to `int` and refused when not positive.** A session value is not a verified id. No marker is
  an honest absence; a wrong marker is not.

`user_id` is unchanged — it stays the *effective* principal, so nothing that reads the trail today
changes meaning. One consequence worth knowing: a marked row's `new_values` is non-null even when the
action recorded no values, so code reading "null `new_values`" as "nothing recorded" must ask about
the payload keys instead. A case pins exactly that.

### The first version of this fix suppressed the marker at the sites it was built for

**Found by independent review, 2026-12-05, and it is worth recording because the reasoning sounded
right.** The suppression condition was `! $actor instanceof User`, justified as *"an explicit
`$actor` means the caller already knows who acted"*. That is true of `RecordImpersonation`, which
passes the operator deliberately — and **false of a caller that merely re-read the same `web` guard
the marker exists to correct.** Two were measured:

| caller | what it passes | what it records |
|---|---|---|
| `OrderRefundController::recordCorrection()` → `RefundRecordCorrection::record()` | `auth('web')->user()` | a **money correction** |
| `KycVerificationController`'s eight handlers → `KycAccessLog`, `KycDocumentStore` | `Auth::guard('web')->user()` | **identity PII** reads |

During impersonation that guard IS the merchant, so those rows named the merchant and carried no
marker. **That was worse than before the marker existed.** Once most rows carry one, a MISSING
marker reads as positive evidence that the merchant acted alone — on a refund correction and on a
KYC document read.

The real question is not *"did the caller pass an actor"* but *"is the actor it passed already the
impersonator"*. The condition is now `$impersonatorId === $actor->id`, which keeps
`RecordImpersonation`'s bracket rows unmarked (it passes the operator, so they match) and marks the
two kinds of caller above (they pass the merchant, so they do not). `TwoPersonApproval` and
`OperatorSessionAudit` pass an operator acting as themself and match too, correctly.

**An earlier draft of this section claimed "for the 38 call sites that DO log, an operator's
impersonated action now names the operator."** That was not true while those ten sites suppressed
it, and the sentence is corrected rather than deleted because a document that quietly stops
claiming something a reader relied on is worse than one that is wrong.

Pinned by `tests/Feature/Security/AuditTrailAttributesAnImpersonatedWriteTest` (6 cases), which drives
the real impersonation door rather than setting the session by hand.

---

## 10. `DATA-007` and `DATA-010` — the two data-safety requirements built alongside this family

Both are recovered owner-approved requirements with **no row** in
`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` (measured 2026-12-04: all fourteen `IAM-*`/`DATA-*` ids
return zero occurrences). They are recorded here because they were built in the same package, and the
rows themselves need a coordinated edit — the per-phase totals are asserted against CLAUDE.md §4.

### `DATA-007` — «الطلبات التاريخية لا تُحسب كمبيعات جديدة»

A **live money defect**, not future-proofing. `OrderReplacement::cancelAndReplace()` writes a second `orders`
row copying every economic value, and `replaced_order_id` appeared in **zero** files under
`app/Support/Metrics/` or `app/Support/Analytics/`. Measured before the fix: a replaced sale of 250.00
reported **500.00** of GMV, and a customer with one replaced order reported **135.00** of lifetime
spend against a real 75.00. So every time a merchant corrected an address, gross sale, the reports,
the customer's lifetime spend and the AOV derived from it all moved by the order's value.

Two deliberately distinct predicates, because conflating them is the obvious mistake:

| predicate | excludes | why |
|---|---|---|
| `Order::onlyNewSales()` | reissues **and** imported history | a *new sale* figure must count neither |
| `Order::withoutReissues()` | reissues only | imported history IS money the customer spent; excluding it would make importing a backlog look like losing it |

Applied at the metric layer (`Metric::newSales()`, so every GMV entry point inherits it) and at all
ten declared aggregation sites across seven methods. Null-safe by construction: `NULL NOT IN
('import')` is `NULL`, which would have dropped the entire pre-column history.

The exclusion was demanded by an earlier lane's tripwire, which this package **discharged rather than
relaxed**: `HistoricalOrderImportSalesExclusionTest` asserted the `order_source` vocabulary had not
grown, precisely so that adding a historical-import value would force every aggregation site to be
narrowed first.

**THE FIRST PASS NARROWED THE NUMERATOR AND NOT THE DENOMINATOR** — found by independent review,
2026-12-05. `Customer::total_spend()` was narrowed; `Customer::Ordercount()` was not, and they are
divided together in `CustomerDataTable`, in `customer/filter.blade.php` and inside
`CustomerListFilter`, where AOV is a **filter axis** — so "AOV between X and Y" selected a different
set of customers. For one 60.00 order that was reissued: `120.00 / 2 = 60.00` before (right answer,
both halves wrong), `60.00 / 2 = 30.00` after the first pass, with the row reading "2 orders,
60.00". The two `Api\DashboardController` sites had wrapped both halves from the start, so for one
release the Flutter app and the web panel disagreed about the same customer.

**Nothing could have caught it**, which is the part that mattered more than the fix: the census's
`AGGREGATES_ORDER_MONEY` pattern matched `SUM`/`sum('final_price')` only, so a `->count()` was
structurally invisible to it. The pattern now has a **second axis** — the shared resolver
`ownStoreOrders()`, keyed on the resolver rather than on `count(` so that any future aggregate over
a customer's orders is caught while the thousands of unrelated `->count()` calls in `app/` are not
swept in. The alternative was measured before being rejected: matching aggregates over any
order-shaped receiver returns 63 lines, mostly `is_guest` and `delivered_status` splits this
requirement does not govern.

**A known limit of the DATA-007 evidence, stated so "the aggregation-site test is green" is not read
as more than it is.** `best_selling_brand_chart()` still carries five `MONTH(order_date)` constructs
inside `selectRaw`, so on SQLite those branches answer HTTP 500 and the nineteen `Order::newSales()`
insertions there are covered by the **source census only, never behaviourally**. The metric layer,
the customer figures and the AOV pair ARE covered behaviourally.

### `DATA-010` — «منع إعادة تنفيذ الأحداث المالية والمخزنية»

The rule is **already enforced** for every instance that exists — six mechanisms, measured and listed
in the migration header. What was missing is the **shared primitive**, and the cost of its absence is
stated in `channel_order_imports`' own header: *"A second channel that imports orders would have to
reinvent it, and the obvious reinvention is the broken one: read, then insert if absent, which
races."*

`App\Support\Events\FinancialEventClaim` + `financial_event_claims`. The guarantee is a UNIQUE
index, not a check in PHP, so two concurrent claimants produce one winner without either reading
first. `store_id` is recorded but is **not** part of the key: adding it would let the same event be
claimed once per store, which is the re-execution the table exists to refuse.

It **re-decides nothing**: `ARCH-002` and `EX-002` forbid a parallel engine, and
`FinancialEventClaimTest::test_no_existing_mechanism_has_been_rewired_through_this_primitive` keeps
that true by failing if any existing call site starts using it. The COD-collection instance belongs to
the COD lane and the refund instance to the returns lane; this defines no second rule for either.

It carries its older sibling's paid-for lesson verbatim — **the test is the ROW, not the SQLSTATE**.
`ExternalOrderImport::claim()` once caught `QueryException` unconditionally and answered "already
imported" to every database error, so an importer was told to SKIP events that had never been
recorded. A dropped financial event is worse than a doubled one, because an absence is invisible. The
test drives that with a real second UNIQUE index, so the failure carries a duplicate's own SQLSTATE
and only asking the table distinguishes them.
