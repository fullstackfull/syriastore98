# Phase 06 — SaaS family re-measurement, 2026-11-30

**What this document is.** The measurements behind one workstream's pass over the Phase 06 SaaS
rows (`SAAS-001`, `SAAS-003`, `SAAS-005`, `SAAS-006`, `ADM-001`, `SUPPORT-005`, `P06-02`, `P06-05`).
Every figure below was taken by executing or reading the code in this worktree at
`dfbe6b9c0`'s descendants on branch `wk/saas`; nothing is restated from a register.

**What it is not.** It promotes no requirement status and changes no count in
`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`. Status promotion is the integrator's, because
CLAUDE.md §4's per-phase figures are ratcheted against that file and two workstreams moving them at
once is a merge conflict in a governance number.

---

## 1. `P06-02` — Discovery capability 10, re-measured at current HEAD

`P06-02`'s next action: *"Re-measure `docs/discovery/07-SAAS-GAP-ANALYSIS.md` capability 10 against
current HEAD before planning; at least one of its P0s is already fixed, so the register is stale in
the safe direction and must not be restated as current."*

Capability 10's gap column makes **six** distinct claims. Each is re-measured below, with the
evidence and a verdict. **Three are false at HEAD, two hold, and one is now an open owner
decision rather than a defect.**

### 1.1 "Plan-expiry enforcement is **commented out** in `SetLocate.php`" — **FALSE AS A CLAIM ABOUT THE PLATFORM; TRUE AS A CLAIM ABOUT THAT LINE**

The `return redirect()` in `SetLocate::handle()`'s merchant branch **is** still commented out, and
reading only that would reproduce the finding. But the comment above it now records why, and the
enforcement moved rather than vanished:

- `App\Http\Middleware\LapsedSubscriptionSellingGuard` is attached at the three doors that open a
  new order from outside the panel — `POST api/{slug}/place-order`, its `-guest` twin
  (`routes/api.php`) and `POST {storeSlug?}/process-order` (`routes/customer.php`).
  **HISTORICAL AS OF 2026-12-04, AND THE COUNT WAS THE ERROR RATHER THAN THE CLAIM.** This document
  is dated and the sentence was true of the tree it measured. The number came from a list of route
  URIs, and a census over order WRITERS later found three more storefront entry doors that were
  selling on day 15: `POST {storeSlug?}/whatsapp`, `POST {storeSlug?}/telegram` and
  `POST api/{slug}/order-save`. All six now carry the guard; see
  `PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md`.
- `config/saas.php` now ships `'grace_period_days' => env('SAAS_GRACE_PERIOD_DAYS', 14)`, measured
  in this pass. Owner decision `J27` (2026-11-30) set the figure, so the mechanism is **no longer
  inert**: on the 15th day after `plan_expire_date` a lapsed merchant's storefront stops accepting
  new orders.
- The uncommented redirect would have shut the merchant out of their **own panel** on every
  request, which `SAAS-004` does not ask for — it asks that existing orders, tracking and support
  be preserved.

So capability 10's P0 "the revenue rail is unenforced" is **closed**, and the register must not be
read as current on it. What remains at that site is §1.6.

### 1.2 "`order_approve/{id}` grants a paid plan with **no authorisation check of any kind**" — **FALSE, CLOSED**

`routes/web.php` declares `Route::any('order_approve/{id}', …)` and `order_reject/{id}` with
`->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)`, and the in-file comment
(`NEW-PLAN-APPROVE-UNGATED-01`) records that the Approve/Reject affordance rendering for the payer
was the defect rather than a workflow to preserve. `P06-02`'s row already recorded this one as
fixed; this pass confirms it independently.

### 1.3 "No recurring billing: `laravel/cashier-paddle` is installed and `Billable` is on `User`, but there is no cashier config, no subscriptions migration and no `subscribe()` call" — **HOLDS, UNCHANGED**

Measured: `composer.json` requires `laravel/cashier-paddle: ^1.9`; `app/Models/User.php` has
`use Laravel\Paddle\Billable;` in its trait list; `config/cashier.php` and `config/paddle.php` do
not exist; no migration under `database/migrations/` names `subscriptions`; and
`grep -rE '->subscribe\(|newSubscription\(' app/` returns nothing. Every limb of the claim still
holds.

### 1.4 "No expiry job: `routes/console.php` schedules one unrelated command" — **HOLDS IN SUBSTANCE, WRONG IN THE NUMBER**

`routes/console.php` now schedules **four** commands — `zid:process-events`,
`analytics:send-scheduled-reports`, `analytics:check-metric-thresholds` and
`marketing:detect-recovery-candidates`. **None is a subscription-expiry job.** So the substance of
the claim holds (nothing sweeps lapsed subscriptions on a schedule) and the detail "one unrelated
command" is stale. Expiry is evaluated **on request** instead, at the selling doors and at the auth
sites, through `SubscriptionLifecycle`.

### 1.5 "`plans.price` is a `string` column" — **HOLDS**

`database/migrations/2023_12_08_123752_create_plans_table.php` declares
`$table->string('price')->default(0)`, and no later migration under `database/migrations/*plan*`
alters it. Five plan migrations and two Phase 06 ones were read; none touches `price`.

### 1.6 "Only one plan is seeded, with tiny limits" — **HOLDS**, and the adjacent behaviour is now an OPEN OWNER DECISION rather than a defect

`PlansTableSeeder` creates exactly one plan — `Free Plan`, `Unlimited`, `max_stores` 2,
`max_products` 5, `max_users` 5 — behind an `if (count($plan) <= 0)` guard.

The sharper half of capability 10's wording was *"when an expired user has an empty `plan_id` the
code looks up the plan whose `duration` is `'Unlimited'` and **assigns it**, so expiry upgrades
them."* That branch **is still there**, now narrowed to `!isset($user->plan_id) || empty($user->plan_id)`
and reached only through `SubscriptionLifecycle::hasLapsed()`. It is **the same question as
`J29`** — *what allowance does a merchant with no readable plan get?* — which
`OWNER-DECISION-PACKAGE.md` records as **open**, with the note that until it is answered such a
merchant gets each handler's existing *exhausted* refusal, which is the conservative choice and not
the approved one. So this is not an unaddressed defect to plan around: it is a decision already in
front of the owner, and `SAAS-001`'s row says the same.

### 1.7 Disposition

| capability 10 claim | verdict at HEAD |
|---|---|
| expiry enforcement commented out / revenue rail unenforced | **closed** — moved to `LapsedSubscriptionSellingGuard` at three doors; grace ships 14 (`J27`) |
| `order_approve/{id}` ungated and self-approvable | **closed** — `PlatformOperatorOnly` on both it and `order_reject` |
| no recurring billing | **holds**, every limb |
| no expiry job | **holds in substance**; the "one unrelated command" detail is stale (four, none of them this) |
| `plans.price` is a string column | **holds** |
| one plan seeded with tiny limits | **holds**; the Unlimited-assignment behaviour beside it is `J29`, open |

**So the register is stale in the safe direction on two of six and in its details on a third.**
Two P0 limbs are genuinely closed, three genuinely open, one is the owner's.

---

## 2. `P06-05` — which branch do the SuperAdmin integration controllers live on?

`P06-05`'s next action: *"Establish which branch the SuperAdmin integration controllers live on
before assuming the platform-admin surface is thinner or richer than it is."* Answered by
measurement over every ref in this clone (150 local and remote refs):

1. **`app/Http/Controllers/SuperAdmin/` exists on NO ref.** A `git ls-tree -r` over all 150 refs
   found that path in **0** of them. The matrix's *"There is no `app/Http/Controllers/SuperAdmin/`
   directory on this branch"* is true, and true everywhere.
2. **The `SuperAdmin/IntegrationController` the Lynomia documents describe IS on this branch**, at
   `packages/workdo/LynomiaChat/src/app/Http/Controllers/SuperAdmin/IntegrationController.php` —
   present on **120 of 150 refs**, with its oldest commit here dated **2026-10-23**. The matrix's
   *"that is on a different branch and a different project"* is therefore **REFUTED**, confirming
   the lead `PHASE-06-INVENTORY-2026-11-24.md` reported and did not pursue.
3. **It is routed, and gated.** `packages/workdo/LynomiaChat/src/routes/web.php` declares **15**
   operations onto it — `show`, `approve`, `revoke`, `restore`, `suspend`, `resume`,
   `decommission`, `reauthenticate`, `remoteHealth`, `updateSeats`, `updateMarketingAllowance`,
   `storeAddon`, `grantAddon`, `issueCommerceCredential`, `revokeCommerceCredential` — under
   `prefix('super-admin/lynomia-integration')`, the whole group behind
   `\App\Http\Middleware\PlatformOperatorOnly`. The documents' "nine operations" is **stale low**.
4. **`grep -n SuperAdmin routes/web.php` no longer returns nothing**, which is the other half of
   the matrix's reasoning. It returns **9** route declarations onto **four** host controllers:
   `SuperAdminResourcesController` and `SuperAdminRevenueController`, both added **2026-11-25** in
   `1cde58005` (`GAP-192 / SAAS-007`); `SuperAdminOperationsController`, added **2026-11-26** in
   `3056c1dae` (`OPS-001`); and `SuperAdminIncidentsController`, added **2026-11-26** in
   `7006d474d` (`OPS-003`). All nine carry `PlatformOperatorOnly`.

**So there is no other branch.** The platform-admin surface is **richer** than `P06-05`'s row
assumes — 15 vendored operator operations plus 9 host ones, all operator-gated — and the row's two
supporting observations are now one true-but-irrelevant and one refuted. The requirement's own
CONTENT ("platform admin" is two words in a derived summary) remains unrecoverable and is the
owner's; this closes only the *next action*, which was a question of fact.

---

## 3. `SAAS-001` — the invoicing limb: measured, and escalated

`SAAS-001`'s next action asks to *"establish whether a plan **invoice** (as against a receipt view)
is required before calling this limb delivered."*

**Measured by rendering the surface**, not by reading it
(`tests/Feature/Saas/PlanInvoiceSurfaceTest.php`). `resources/views/plans/receipt.blade.php` is a
**one-cell DataTable fragment** that `PlanOrderDataTable` renders into the column titled
`__('Invoice')`. Driven per payment type, it emits:

| `plan_orders.payment_type` | what the `Invoice` cell emits |
|---|---|
| `STRIPE` | an anchor to `$order->receipt` — **the gateway's own hosted receipt URL** |
| `Bank Transfer` | an anchor to `asset($order->receipt)` — **the merchant's own uploaded payment slip** |
| `Manually`, or `receipt == 'free coupon'` | prose, **no document** |
| every other gateway | **`-`** |

And there is **no invoice record at all**: zero migrations under `database/migrations/` name an
invoice, so there is no number series, no issuer identity, no tax treatment and no line items. The
application writes many distinct gateway spellings into `payment_type` — `Razorpay`, `Paytm`,
`Paystack`, `Mercado`, `Benefit`, `Aamarpay`, `coingate`, `Cashfree`, `Skrill`, `Mollie`,
`Midtrans`, `Flutterwave`, `Cybersource`, `SSLCommerz`, `paiementpro`, `Paytr` and more — and the
view branches on two.

**ESCALATED, NOT BUILT.** The column labelled `Invoice` links a third party's document, the buyer's
own document, or nothing. What a Store Syria subscription invoice must *contain* — issuer identity,
numbering series, whether tax applies and at what rate, retention, and whether a merchant may
download one per payment or per period — is commercial and legal policy, which the standing rule at
the top of `OWNER-DECISION-PACKAGE.md` forbids engineering inventing. **`SAAS-001`'s «الفواتير»
limb is NOT delivered**, and the cases are `test_MEASURED_*` so whoever builds the invoice inverts
them in the same change.

One adjacent measurement, recorded because it almost produced a false reading: the stored
`payment_type` is the **display label**, not the constant. `BankTransferController` writes
`__('Bank Transfer')`, and `PlanPaymentType::canonical()` folds the stored value against the
*spellings* — `fold()` lowercases and collapses whitespace but does not touch an underscore, so
`'bank_transfer'` matches nothing. A test driving the constant would have fallen through to `-` and
"proved" the fall-through arm twice while never reaching the branch it was named for.

### 3.1 `GAP-354`'s shape ONE STEP EARLIER, closed at this door and OPEN at 53 others

Found on 2026-12-01 while reviewing this lane's own change, and fixed here because this lane owns
the handler. `PlanRequestController::userRequest()` opened with
`Crypt::decrypt($plan_id)` over a **path segment**, outside any `try`. A segment that is not a valid
payload throws `DecryptException`, so the door answered **HTTP 500** — measured on three inputs
(`not-a-ciphertext`, the empty segment, and a truncated payload) — *before* the plan lookup and
before `H1`'s three-word rule could refuse anything. That is `GAP-354`'s shape one step earlier than
the missing-row arm §3 already closed.

Closed: the decrypt is guarded and answers the **same** refusal a missing row gets, deliberately, so
a prober cannot learn which of their guesses decoded; nothing is written, so `users.requested_plan`
stays at zero and a failed attempt cannot lock the merchant out of requesting any plan at all.
`PlanRequestDurationRuleTest::test_a_plan_id_that_does_not_decrypt_is_refused_rather_than_crashing`
failed first (`Failed asserting that 500 is not identical to 500`), then passed; the mutation set is
**8 of 8 caught** with **one measured equivalent mutant recorded rather than chased** — swallowing
the exception into `$planID = null` reaches the same arm and emits the same refusal, so there is
nothing for a test to distinguish and the early return is kept for clarity, not for behaviour.

**AND THE CENSUS IS THE FINDING.** `Crypt::decrypt` appears at **84 sites across 56 files** in
`app/Http/Controllers/`, and **79 of the 84 take caller-supplied input** — 47 of them the identical
`Crypt::decrypt($request->plan_id)` at the head of a plan-payment gateway controller. Only **3 of
the 56 files name `DecryptException` at all**: `OrderController`, `YookassaController` and, now,
`PlanRequestController`. So the remaining **53 files answer HTTP 500 for a malformed id**, and
CLAUDE.md's note applies to every one of them — `APP_KEY` is in git history and unrotated, so the
ciphertext in those urls is an **encoding, not a control**, and need not have come from a link.
What keeps a tampered payload a refusal rather than a deserialization door is the container's
`ObjectFreeEncrypter`, so the exposure is the 500 and the trace behind it, not object injection.

**NOT FIXED HERE, AND ESCALATED** (§8 row 5). Those 53 are the payment callbacks
`ReactivationFunnelTest` enumerates as 63 of the 71 doors into `User::assignPlan()`; changing how a
payment callback behaves on a malformed id is a payment-path change, which the standing brief says
to escalate rather than decide. The figures above are stated so the sweep can be scoped rather than
rediscovered.

---

## 4. `SAAS-003` / `SAAS-006` — the downgrade path on a real MySQL

Both rows were held at `IMPLEMENTED - VERIFICATION INCOMPLETE` for one stated reason: the execution
proof ran on SQLite `:memory:`, *"and a deletion that a MySQL foreign key would cascade is exactly
the class of defect SQLite's looser enforcement hides."* `SAAS-006`'s next action: *"Promote with
`SAAS-003`, on the same MySQL re-run; the two stand or fall together."*

**`tests/Support/Security/bin/verify-subscription-downgrade-on-mysql.php` — 24 checks, 0 failed**,
on **MariaDB 10.11.14** at the production collation (`utf8mb4_unicode_ci`, `strict => false`),
against a merchant with 3 stores, 3 staff seats, 4 products, a customer, an order and a support
ticket. It is registered on `tests/Support/Security/bin/run-mysql-verifications.sh`, so it is on the
roster rather than off it.

What it establishes:

- the downgrade to a one-store, one-seat plan **removed no row** — every count identical before and
  after — and deactivated 2 of 3 stores and 2 of 3 seats;
- all **four** products survive a plan whose `max_products` is 1, and were not even deactivated;
- the customer, the order and the ticket are untouched;
- re-assigning the larger plan **restores** every store and seat (`SAAS-005`'s positive half), with
  no row added or removed across the whole round trip.

**The sixth section is why this is not a duplicate of the suite.** The five results above would read
identically on SQLite, so the script also performs a control inside a **rolled-back** transaction:

- deleting a store took `store_wallets` **1 → 0** and `currency_rates` **1 → 0** — the engine
  cascades;
- deleting the **merchant** took all **3 stores → 0**, because `stores` references `users`
  `ON DELETE CASCADE`. That is the exact shape `EX-011` forbids.

So "no row was removed" is a statement about an engine that punishes deletion, not a restatement of
SQLite's indifference. The script also asserts its own premises (`@@foreign_key_checks = 1` here;
`PRAGMA foreign_keys = 0` on SQLite, measured in the same process) and that the control was rolled
back.

**And it produced a NARROWING worth keeping.** Of the 85 foreign keys this repository's migrations
build on a fresh MariaDB, **none** is on `products`, `orders`, `customers` or `support_tickets`
referencing `stores`. So for the merchant's own content the SQLite proof and this one agree, and the
cascade risk `SAAS-003` was worried about applies to the **platform-level** child tables and to
`stores` itself. That is the honest size of the gap the SQLite basis left.

**`EX-011` is not weakened by this run; it is corroborated.** The harness was mutated to confirm it
can fail: replacing `$store->is_active = 0; $store->save()` with `$store->delete()` inside
`assignPlan()` turns it **5 of 24 failed**, naming the row counts.

**Recommendation to the integrator:** `SAAS-003` and `SAAS-006` can now be promoted together on
evidence that does not depend on the register's ordered reading. That is a status change and a
governance count, so it is left to the integrator rather than taken here.

---

## 5. `SAAS-005` — the reactivation doors, and the half that is not a single funnel

`SAAS-005`'s next action: *"Enumerate the reachable reactivation entry points the way `SAAS-004`
enumerated its three doors from the route table, and assert the funnel for restoration as well as
for deletion."* Done in `tests/Feature/Saas/ReactivationFunnelTest.php`.

**71 routed handlers can reach `User::assignPlan()`** — enumerated from the booted route table, not
from a reading of the controllers. 63 are plan-payment gateway callbacks, 2 are the auth paths, 4
are operator-initiated and 2 are merchant self-service. All 71 are declared literally, with the
equality asserted in both directions, so a new door **and** a removed door each redden.

**The plan-entitlement half is a single funnel.** `users.plan_expire_date` is assigned in exactly
**four** statements across the whole of `app/`, and all four are inside `assignPlan()`. So no route
can restore or extend a subscription's validity except through the method `SAAS-003`'s guard already
covers.

**The `is_active` half is not**, and that is this pass's finding. Two routed handlers switch a store
back on without consulting `max_stores`:

- `StoreController::changeStatus` — the merchant's own storefront on/off control;
- `UserController::UserUnable` — the store enable/disable control.

A merchant downgraded to one store can switch a deactivated store back on through either and exceed
the allowance until the next `assignPlan()` call recomputes it. **The direction is the safe one for
`SAAS-005`** — the merchant gets their store back and nothing is lost — so both are pinned as
`test_MEASURED_*` rather than closed. **ESCALATED:** making either door consult the plan allowance
changes what a merchant may do with their own storefront, which is a business rule.

`is_active` carries two meanings — "the operator has suspended you" and "your plan does not reach
this store" — with nothing in the schema separating them, which is why each write site is declared
with which it is rather than classified by a regex.

---

## 6. `ADM-001` — `Total Plan Orders`: the basis, and the figures either way

`ADM-001`'s next action: *"give `PlanOrder::total_orders()` and `Plan::most_purchese_plan()` a
`payment_status` predicate or a stated basis, as the merchant metric layer already requires."*

`most_purchese_plan()` **already has one**: owner decision `J48` (2026-11-29, *"Mirror `F257`"*)
delegated it to `App\Support\Operator\OperatorPlanRankings::popularPlan()`, which carries the whole
derivation — cancelled orders excluded, every other purchase counted regardless of
`payment_status`, and a plan purchase has **no** cancellation state, measured, so no status
predicate remains. The operator dashboard already states this on screen.

`PlanOrder::total_orders()` did **not**: it was a bare `PlanOrder::count()` with nothing in the
method saying what it counts, beside two cards whose basis is documented. That asymmetry is the gap,
and it is closed by giving it the **same stated basis in the same class**, so the three cards cannot
drift apart.

**The before/after figures, measured on one fixture of nine purchases spread across the eight
`payment_status` spellings the application writes** (`tests/Feature/Saas/TotalPlanOrdersBasisTest.php`):

| basis | `Total Plan Orders` |
|---|---|
| **before** — `PlanOrder::count()` | **9** |
| **after** — `OperatorPlanRankings::totalPlanOrders()` | **9** |
| rejected: settled purchases only | 4 — a **56% understatement** of how many subscriptions the platform has sold |
| rejected: `is_refund = 0` | 8 |

The **before** figure was taken by reverting the delegation and re-running the case, not inferred.
So the change is **a no-op on the number and not a no-op on the product**: the basis is stated once
instead of absent in one method of three, and the two bases `J48` rejected are *driven*, so the size
of the disagreement a later narrowing would create is on the record rather than available to be
rediscovered. `J48`'s own measurement is why that matters — 5 coupons and 30 redemptions, where
narrowing to settled purchases printed a **different** coupon, took the leader 12 → 5, moved **all
five** positions, and made a coupon with 7 redemptions disappear.

**And the screen says what it counts.** `resources/views/superadmin/dashboard.blade.php` prints the
basis for all three cards in both languages, pinned by
`OperatorDashboardDisclosureNamesItsCardsTest`; a mutant replacing that disclosure with
*"Platform subscription figures."* reddens. **6 of 6 mutants caught**
(`tests/Support/bin/mutate-adm001-total-plan-orders.py`).

---

## 7. `SUPPORT-005` — «بصلاحيات أعلى» cannot be built here, and the measurement says why

`SUPPORT-005`'s next action: *"Decide whether «بصلاحيات أعلى» requires an elevated permission set
distinct from the five existing scopes — today it does not have one, and that is the half of this
requirement nothing implements."*

**Decision: implement nothing; escalate.** Two measured facts close off both ways engineering could
have invented an elevation. Both are pinned by
`tests/Unit/Support/SupportAccessElevationCeilingTest.php`.

**Fact 1 — there is nothing above `full`, so a sixth scope cannot be higher.**
`SupportAccessScope::covers()` makes `full` satisfy every request, and `coversImpersonation()`
admits `full` alone, because `Impersonate::take()` signs the operator in **as** the merchant through
the `web` guard: from that moment the session holds every permission the merchant holds. Within a
merchant's tenant `full` is the maximum of the lattice, and a scope authorising more would have to
authorise more than the merchant themselves can do — which is not a support capability.

**Fact 2 — there is no role or permission to bind an elevation to.** The permission vocabulary in
`app/Models/Utility.php` contains exactly **one** support name, `Manage Support Ticket`, and it is a
**merchant-tenant** permission on the merchant's own helpdesk, granted to the `admin` role every
merchant holds. There is no platform support permission of any kind, and
`config/support_access.php`'s `emergency.approver_permission` ships `null` with its reason stated in
the file: there is no support-lead or security-officer role in `roles` to name, and inventing one
would be inventing an org chart.

**So «أعلى» has three possible readings and this platform can express exactly one:**

| reading | state |
|---|---|
| higher than **ordinary** support access | **DELIVERED, structurally.** An emergency grant is authorised by N distinct approvals *instead of* merchant consent, its ceiling is 240 minutes against 1440, the grantee's own approval never counts, and one decline is fatal. |
| a larger slice of the **merchant's** data | **IMPOSSIBLE.** `full` already is everything the merchant is. |
| **platform-level** capabilities an emergency responder holds and ordinary support does not | **THE OWNER'S.** It is an org chart and a statement about what a support organisation this platform does not yet have may do. |

**`J30` is not this.** Its 2026-11-30 answer — *"Measure first, then enforce."* — settled whether
*ordinary* support access is enforced at the door, and `SUPPORT-005`'s own row says *"Do not read
the 2026-11-30 `J30` answer as covering either."* `config/support_access.php`'s `enforce` stays
`false`; nothing in this pass changes it.

**The measurement half of `J30` works against the fixtures.** `php artisan support:access-gap
--days 30` already exists (`app/Console/Commands/SupportAccessGapReport.php`, with
`tests/Feature/Support/SupportAccessGapReportTest.php` driving it) and is read-only. It reports the
count of support logins taken without merchant consent in a window, whether enforcement is on, and
a comparison; against the test fixtures it reports the fixture's own rows, which is what makes the
gap countable before it is enforced. **It must never be pointed at production from here**: no
production access is authorised or implied.

---

## 7a. `SUPPORT-004` — this lane's entry point is DISCARDED; the coordinator's shipped

**Status: not this lane's delivery.** While this pass was running, the coordinator published the
SUPPORT-004 navigation entry point as `ed8e7f501` — `x-ss.support-access-link`, gated on
`SupportAccessConsent::permits()`, invoked once from `resources/views/partision/header.blade.php`,
with `tests/Feature/Support/SupportAccessConsentEntryPointTest.php` behind it. This lane had built a
parallel version of the same control. **On the coordinator's instruction it was discarded at the
merge rather than merged**, so the header carries ONE link and one component, and
`tests/Support/bin/mutate-support004-entry-point.py` was dropped with it. The merge commit records
the resolution. Nothing below is a claim that this lane delivered that screen's entry point.

**Two findings from this lane's pass survive the discard, because they are properties of the
CENSUSES rather than of either implementation.** Both were re-checked against the merged version,
and both still hold.

### 7a.1 `DeliveredScreenReachabilityTest` cannot, by itself, prove a reachability fix

`test_every_delivered_feature_has_an_entry_point_from_outside_itself()` asks whether **a file
outside the feature's own surfaces names one of its routes**. The component file
`resources/views/components/ss/support-access-link.blade.php` names `route('support-access.index')`
and sits outside `SupportAccessConsentController`'s surfaces — so **the census is satisfied by the
component's existence alone, whether or not any layout renders it.**

**Measured by execution against the MERGED control**, not against this lane's discarded one, and
not by reading — `tests/Support/bin/mutate-support004-census-limitation.py`. One mutation (remove
`<x-ss.support-access-link />` from the header, leave the component file in place, so the control
exists and nothing renders it), driven against both tests:

```
SURVIVED  DeliveredScreenReachabilityTest::test_every_delivered_feature_has_an_entry_point_from_outside_itself
          ->  Tests: 1 passed (2 assertions)
CAUGHT    SupportAccessConsentEntryPointTest::test_the_tenant_root_is_offered_the_consent_screen_from_the_dashboard
          ->  Tests: 2 failed (4 assertions)
```

The survivor **is the finding**, not a regression, and the script says so in its own header so a
later reader cannot mistake it for one. The day that line reads `CAUGHT`, the census has gained the
ability to see renderers and the script is obsolete.

That is the right question for **finding** the defect and the wrong one for **proving** the fix. The
test that can prove it is the entry-point test, which renders the real chrome for the real
principal. **Reported to the integrator as a standing limitation of that census**; nothing is
weakened and both tests are kept.

### 7a.2 `HeaderIconOnlyTooltipNamesTest` does not cover header *components*

`HeaderIconOnlyTooltipNamesTest::test_the_aria_label_and_the_title_do_not_drift` requires `title`
and `aria-label` to be identical on an icon-only tooltip control — but the only **markup** it scans
is `resources/views/partision/header.blade.php` (measured: its `header()` helper opens that one path
and nothing else; the test's other reads are `resources/lang/{en,ar}.json` and the vendored
`bootstrap.min.js`, neither a view). So neither the merged `x-ss.support-access-link` nor the
existing `x-ss.announcements-link` is in its scope, and both deliberately carry an `aria-label` **longer** than their `title` — which is the
convention the Store Link control in that same partial records as the measured one, since `title`
alone is not a reliable accessible name here. The controls are correct; **the census not covering
components is a separate question for whoever owns it**, and is reported rather than changed.

---

## 8. What this pass escalates

| # | decision | why it is not engineering's |
|---|---|---|
| 1 | **`SAAS-001`'s invoicing limb.** What must a Store Syria subscription invoice contain — issuer identity, numbering series, tax treatment and rate, retention, per-payment or per-period — and must one exist at all? | Commercial and legal policy. Today the only `Invoice` surface links the gateway's receipt, the merchant's own slip, or nothing (§3). |
| 2 | **`SUPPORT-005`'s «بصلاحيات أعلى».** Does it mean platform-level capabilities an emergency responder holds and ordinary support does not — and if so, which? | An org chart. There is no platform support role or permission to name, and nothing above `full` within a tenant (§7). |
| 3 | **`SAAS-005`'s two suspension doors.** Should `StoreController::changeStatus` and `UserController::UserUnable` consult `max_stores` before switching a store back on? | A business rule about what a merchant may do with their own storefront. The present behaviour is the safe direction for `SAAS-005` and is pinned (§5). |
| 4 | **`SAAS-001`'s one judgement call, reversible in a line.** A merchant can no longer *request* a plan whose stored billing period predates `H1`'s vocabulary. The conservative direction — it refuses a request the platform cannot price — and the operator's remedy is `H1`'s own edit form. | A change to who may request what. Named in `PlanRequestDurationRuleTest` so the branch is one line away. |
| 5 | **The 53 remaining `Crypt::decrypt` doors.** Should the plan-payment gateway controllers refuse a malformed encrypted plan id instead of answering HTTP 500 — and with which response, given a gateway is often the caller? | A payment-path change at 53 files, 47 of them the identical gateway-callback head. Measured and scoped in §3.1; this lane closed only the door it owns. |

Already decided and **not** re-asked here: `J27` (14 days, implemented), `J32` (approved and armed),
`J48` (mirror `F257`), `H1` (the three duration words), `I17` (never select the subject; floor at
one seat), `EX-011` (resolved by execution, corroborated in §4). Still the owner's and **not**
pre-empted: `J29` (the no-plan allowance), `J30`'s remaining values, `J35` (operator decision
queues on the platform dashboard), `ADM-002` acceptance.
