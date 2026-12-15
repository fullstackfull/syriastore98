# `SUPPORT-004` / `SUPPORT-005` — the five numbers the mechanism refuses to invent

> ## `J30` VALUES DECIDED 2026-12-12 — under the ops/admin lane's delegated authority.
>
> The owner's 2026-12-12 instruction delegated the routine business-rule numbers of this mechanism
> to the ops/admin lane, "decide defensibly and record each". Three were still placeholders — the
> grant DURATION, the SCOPE vocabulary and the APPROVER COUNT — and they are now **decided**, at the
> values that already shipped, with the reasoning recorded beside each key in
> `config/support_access.php` and restated in questions 2, 2b, 3 and 4 below:
>
> | key | decided value | why it is defensible |
> |---|---|---|
> | `max_duration_minutes` | **1440** (24h) | a ceiling, not a grant length; obviously temporary, spans one conversation across time zones, revocable at any instant |
> | `emergency.max_duration_minutes` | **240** (4h) | a quarter of the ordinary ceiling — the shorter life is half of what makes emergency access "higher" than ordinary support (`SUPPORT-005`'s «أعلى») |
> | `scopes` | **`['orders','catalogue','customers','settings','full']`** | a closed allowlist derived from existing permission families, not invented; a sixth slice is a new decision |
> | `emergency.required_approvals` | **2** | the plural form forbids 1; 2 is the smallest "more than the one asking", fenced further by the three non-numeric properties |
>
> **ENFORCEMENT IS NOW ENABLED BY DEFAULT IN DEV AND STAYS INERT IN PRODUCTION.** The same instruction
> asked that the built, measured, audited mechanism not be dormant outside production. `enforce`'s
> default is now environment-aware (`SupportAccessEnforcement::enforcedByDefaultIn()`): **`true` in
> the `local` environment**, **`false` in production and in the automated `testing` suite**, and
> overridable anywhere by `SUPPORT_ACCESS_ENFORCE`. This does **not** reopen question 1 for
> production — the 2026-11-30 "measure first, then enforce" is a production decision and is unchanged
> (a production host with no env var still resolves `false`). No production migration is executed;
> the two support-access tables' migrations run in dev/test only, as before.
>
> **Still the owner's, and NOT decided here:** question 5 (the approver ROLE — no such role exists to
> name), questions 1b/1c/1d (the grace window, the store-switch door, the unreadable-window posture),
> and whether `enforce` should be flipped to `true` IN PRODUCTION. Human acceptance is untouched.

> ## QUESTION 1 DECIDED 2026-11-30 — "Measure first, then enforce."
>
> **`support_access.enforce` STAYS `false`.** The owner's answer authorises the measurement and the
> merchant-facing consent screen, and **does not authorise enforcement**. Nothing in the delivery
> below reads the key or behaves as though it were true, and
> `SupportAccessConsentScreenTest::test_enforcement_is_still_off_and_nothing_here_reads_it` asserts
> both halves — the shipped default, and a census over the comment-stripped source of the three new
> files for any mention of enforcement in CODE.
>
> **Delivered against the answer, 2026-11-30:**
>
> | | |
> |---|---|
> | the consent screen | `GET /support-access` (+ two POSTs) — `App\Http\Controllers\SupportAccessConsentController`, `resources/views/support_access/consent.blade.php`. The tenant root sees every grant against their stores, with its reason, scope, expiry and use count, and allows or ends it. |
> | the merchant-side predicate | `App\Support\SupportAccess\SupportAccessConsent` — the only new predicate. The operator, a staff member and a demoted merchant are each refused by name. |
> | the measurement | `php artisan support:access-gap [--days=30 \| --since= --until=] [--json]` — `App\Console\Commands\SupportAccessGapReport`. Read-only. |
>
> **The one thing that would have made the report wrong, measured rather than assumed:**
> `audit_logs.store_id` is **NULL on every `support_access_ungranted` row**, because
> `AuditAttribution::storeFor()` declines on both limbs — the subject is the target `User` (there is
> no grant to be the subject, which is the whole fact being recorded) and a `User` carries no
> `store_id`; and the actor is the platform operator, for whom the attribution answers null rather
> than the fabricated store 1. The store ids are in `new_values.stores`. A report grouping by
> `store_id` would have printed "0 stores affected" beside a non-zero count — a measurement that
> silently stopped measuring, which reads exactly like a result. The premise is asserted before any
> figure is read, and the mutation that reintroduces it is caught.
>
> **Still open, and NOT answered by this:** questions 2, 3, 4, 5 and 5b below. In particular
> **question 5 — who may approve emergency access — remains `null`** (any platform operator other
> than the grantee). There is still no support-lead role in `roles` to name, and inventing one would
> be inventing an org chart, so nothing was invented.
>
> **No deployment, and the migration is still not applied to production.**

> **Status.** The MECHANISM is built, tested and committed on `ws/p6-support`. The five questions
> below are the only things standing between it and being switched on. None of them is an
> engineering question, and none is answerable from anything in this repository — the recovered
> plan under `docs/development/master-plan/` states none of them, which was checked by reading
> `DECISION-ID-REGISTER.md` and the base plan rather than inferred.
>
> **The migration is NOT applied to production.** Two new additive tables, approved for development
> and isolated database testing only, as with the D8 consent tables and the ANA-003 schedule table.
> Applying it needs the owner's separate authorisation.

---

## What the owner approved

Verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md`:

| id | approved text | English |
|---|---|---|
| `SUPPORT-004` | وصول دعم مؤقت ومحدد بموافقة التاجر وسجل تدقيق. | Temporary, scoped support access with merchant consent and an audit log |
| `SUPPORT-005` | وصول طوارئ منفصل وبصلاحيات وموافقات أعلى. | Separate emergency access, with higher permissions and approvals |

Every adjective is a clause. **Before this work, one of `SUPPORT-004`'s four was implemented.**
Measured on this branch before anything was written:

```
grep -rl "support_access\|SupportAccess\|EmergencyAccess\|break.glass\|breakGlass" \
     app/ routes/ database/ tests/
→ (no output)
```

| clause | before | now |
|---|---|---|
| audit log | **present** — `App\Support\Audit\RecordImpersonation` writes one row per impersonation take/leave; `StoreController::changeStore()` writes `operator_store_switched` | extended: eight new action names, grant as the subject |
| temporary | **absent** — an impersonation session ends when the operator clicks "exit", or never | `expires_at` NOT NULL, a configured ceiling enforced at creation, a null expiry reads as EXPIRED |
| scoped | **absent** — `UserPolicy::impersonate` is all-or-nothing | one store per grant, plus a scope name; only `full` admits impersonation |
| merchant consent | **absent** — the operator self-authorised | only the merchant the grant took *from the store* may consent |
| `SUPPORT-005` emergency | **absent entirely** — no second path, so the emergency route IS the ordinary route, which is what منفصل forbids | a separate path authorised by N distinct approvals *instead of* consent |

---

## The five questions

Each maps to a key in `config/support_access.php`. Questions 2, 2b, 3 and 4 were **placeholders**
until 2026-12-12 and are now **decided** under the ops/admin lane's delegated authority (see the
banner at the top). The remaining numbers — question 5's approver role, and question 1b's grace
window — are **still placeholders**, each marked as one in the config file beside its question. A
decided value and a placeholder are told apart by whether its config comment carries a
`DECIDED 2026-12-12` note.

### 1. Should the mechanism be ENFORCED at the impersonation door? — **ANSWERED 2026-11-30**

> **The owner's answer: "Measure first, then enforce."** `enforce` stays `false`; the consent screen
> and the measurement are built (see the block at the top of this document). The "recommended
> sequence" below has had its first three steps taken, and the fourth — switching to `true` — is a
> separate owner decision that this answer does **not** give.

`support_access.enforce` — **ships `false`.**

`SUPPORT-004` says support access requires merchant consent, so the approved answer is eventually
`true`. It ships `false` for one reason, stated rather than hidden: **with no grants in the table,
`true` refuses every support login on the first deploy**, and support staff would be unable to help
a merchant who is on the phone. Switching it on has a prerequisite — a merchant-facing screen on
which to consent, which is not built here (see *What is not built*, below).

**`false` is not "the mechanism does nothing."** In that mode every ungranted support login writes
a `support_access_ungranted` audit row. So the gap `SUPPORT-004` names becomes **countable before it
is enforced**, and the count of ungranted support logins over a month is the best input to this
decision. Nobody has that number today.

> **Recommended sequence.** Deploy with `false`, read the count after a representative period, build
> the consent screen, then switch to `true`. The enforcing path is exercised in CI in both modes
> today, so turning it on is a config change and not a code change.

### 1b. When enforcement is switched on, how long should merchants have before refusals begin?

`support_access.enforcement_starts_at` — **ships `null`** (no window).

**THIS KEY EXISTS BECAUSE QUESTION 1'S OBJECTION COULD NEVER BE SPENT.** The reason `enforce` ships
`false` is true — `true` with an empty grant table refuses every support login — and it is true on
*every* day, because the day enforcement is switched on is always a day the table is empty and no
merchant has yet been asked. So "not yet" was the only safe answer available, permanently, and a
built and measured mechanism could never begin. Question 1's answer should be a **policy** choice,
not a bet on whether the platform survives the flip.

**The window makes the flip survivable.** Set this to an instant in the future and switch `enforce`
on together:

| | |
|---|---|
| until that instant | an access with no grant is **admitted** and recorded as `support_access_enforcement_grace` |
| from that instant | an access with no grant is **refused** |

Support keeps working throughout. The window closes **by itself**, with no second deploy and no
second decision. And the grace rows are the figure that says whether it is safe to let it close:
each one is an access that *would* have been refused, so a window whose last days are empty is a
window that can end.

**`null` means no window, not "enforcement off".** With `enforce => true` and this unset,
enforcement is immediate. A config key whose absence quietly disables a security control is the
failure mode this mechanism is written against — the same one question 4 refuses by treating a zero
approver requirement as a refusal rather than as self-approval.

**A value that cannot be parsed is neither case.** It makes the mechanism *not ready*: enforcement
whose start cannot be determined cannot be honoured, so a typo keeps support working and writes
`support_access_enforcement_not_ready` rather than either locking every agent out or silently
standing enforcement down. `php artisan support:access-arm` resolves this key, prints the mode and
the instant it produces, and refuses to recommend the flip while the mechanism is not ready — so a
typo is caught before the flip rather than after it.

> **Engineering has no view on the number.** A window is the mechanism; its length is operating
> policy, like every other value in this document. 7 or 14 days spans the merchants who log in
> weekly; a shorter one asks support to carry more refusals sooner.

### 2. How long may a grant last? — **DECIDED 2026-12-12**

`support_access.max_duration_minutes` — **ships `1440`** (24 hours).
`support_access.emergency.max_duration_minutes` — **ships `240`** (4 hours).

Chosen to be short enough to be obviously temporary and long enough to span one support
conversation, with emergency shorter because it skips the merchant entirely. `SupportAccessGrants::request()`
refuses a longer duration, so the ceiling is enforced at the only door that creates a grant.

The **existence** of a bound is the approved decision and is enforced in the schema (`expires_at` is
NOT NULL; the table rejects NULL, which was measured). The **value** is the owner's.

### 3. Which slices of a merchant's data should support be able to ask for separately? — **DECIDED 2026-12-12**

`support_access.scopes` — **ships `['orders', 'catalogue', 'customers', 'settings', 'full']`.**

Derived from the panel's existing permission families (`Manage Order`, `Manage Product`,
`Manage Customer`, and the settings screens), not invented.

**A measured consequence the owner should know before answering.** `full` is the only scope that
authorises impersonation, and that is not a preference — it follows from what impersonation does.
`Impersonate::take()` signs the operator into the `web` guard *as the merchant*, so from that moment
every permission the merchant holds is held by the session and `getCurrentStore()` answers for the
merchant's store everywhere. **There is no filter anywhere in that path that could confine an
impersonated session to orders.** A grant for `orders` that admitted impersonation would appear in
the merchant's consent prompt as a narrow request and deliver a broad one.

So today the narrow scopes are **expressible and consentable, and enforced at one door** (they are
refused there). Making them *useful* means building read surfaces that serve a scoped grant — which
is engineering, listed under *What is not built*, and not a question for the owner.

### 4. How many people must approve emergency access? — **DECIDED 2026-12-12**

`support_access.emergency.required_approvals` — **ships `2`**, meaning "more than the one person
asking".

**The parts that are not numbers are already enforced and are deliberately not configurable**,
because they are structural properties of "approval by others" rather than policy:

- the approvers must be **distinct people** — `UNIQUE (grant_id, approver_id)`, plus a check in the
  writer and a de-duplicating fold in the gate;
- **no approver may be the grantee** — an operator cannot approve their own emergency access;
- **one recorded decline is fatal**, however many approvals sit beside it. There is no majority
  rule, and inventing one would be inventing policy;
- a requirement of **zero refuses** rather than self-approving, so a deleted config key cannot turn
  into unlimited access.

### 5. WHO may approve emergency access?

`support_access.emergency.approver_permission` — **ships `null`.**

This is the one question that is genuinely unanswerable here. `null` means "any platform operator
other than the grantee", which is the widest honest reading and the only one this repository can
implement today: **there is no "support lead", "security officer" or equivalent role in `roles`**,
and inventing one would be inventing an org chart.

Set it to a Laratrust permission name once the owner has said who holds it, and
`SupportAccessGate::approverIsEligible()` will additionally require every approver to hold it.

> **Note for whoever sets it.** The check tests operator status **first** and only then the
> permission, because `isAbleTo()` refuses the platform operator (`permissions_as_gates => false`;
> CLAUDE.md §1). Setting this key does not lock the operator out. The check is also strictly
> narrower than the permission alone: an approver must be an operator **and** hold the permission.
> If the owner wants a non-operator approver role, that is a code change and it is named here.

### 5b. A sub-question inside question 1, which the mechanism answers conservatively

**May a merchant's staff member consent on the merchant's behalf?** Today: **no** — only the
tenant-root merchant whose `id` the grant took from the store's `created_by`.

Who inside a merchant's organisation may hand their data to support is a real decision the plan does
not state, and admitting every staff member with a panel login would answer it the widest way. The
narrow reading is reversible; the wide one is not. `SupportAccessGrants::consent()` is where it
changes.

### 1c. Should the STORE-SWITCH door be gated too? — **OPEN, and it is a decision, not an omission**

`config('support_access.enforce')` governs **one** door: `StoreController::LoginWithAdmin()`, which
asks `SupportAccessGate::impersonationDecision()`. `StoreController::changeStore()` asks nothing
about grants, so an operator switching stores is unaffected by the flag however it is set.

**And how far that door reaches was understated in the first version of this section, which a second
independent review refused the same day.** It said `changeStore()` *"constrains the caller to stores
they own (`R4-03`, `P1-SEC-66`)"*. That is the **merchant's** case. The `where('created_by', $root)`
limb sits inside `if ($user->type !== 'super admin')`, so for the platform operator — the principal
this question is about — it is **skipped by design** and `Store::where('id', $id)` resolves any store
on the platform. `POST change-store/{id}` is declared in the ordinary authenticated panel group, so
it needs no impersonation to reach, and what it writes is `users.current_store`: the discriminator
every `where('store_id', getCurrentStore())` read uses. The switch IS recorded —
`changeStore()` writes an `operator_store_switched` audit row — and all of this is pre-existing and
deliberate, not something the enforcement slice changed.

Raised by an independent review of the enforcement slice on 2026-12-05. What was WRONG and is now
fixed is the writing: `config/support_access.php`'s own heading said *"at the impersonation and
store-switch doors"*, which overstated the control's reach, and `php artisan support:access-arm`
now prints the uncovered door in its READY report, where the decision is actually taken
(`SupportAccessArmCommandTest::test_the_ready_report_names_the_door_the_flip_does_not_cover`).

**Why it is not simply closed.** Gating `changeStore()` would refuse an operator moving between
stores during an incident, and that is a product decision about how support works: whether reaching
a merchant's tenant must always pass a grant, or only when the operator acts *as* that merchant.

The first version of this section also offered a second reason — that the operator *"reaches that
door only after `LoginWithAdmin()` has already admitted them"*, making a gate redundant — and that
reason is **false and has been withdrawn**: `change-store` is an independent authenticated route.
For the operator it is therefore its own way into a merchant's tenant, and gating it would be
neither redundant nor merely stricter — it would be the **only** grant check on that path. That
makes the question bigger than it first read, which is the reason it is written down rather than
deferred quietly.

### 1d. When the start instant cannot be read, should support keep working or stop? — **OPEN**

The mechanism's answer today is **keep working, loudly**: an `enforcement_starts_at` that cannot be
resolved makes the mode `NOT_READY`, which admits the access and records
`support_access_enforcement_not_ready` with the reason named. The reasoning is in
`SupportAccessEnforcement::graceEndsAt()`: a refusal caused by a typo would lock every agent out of
every merchant, and that is an unrecoverable outage of the support function.

An independent review of the slice argued the opposite on 2026-12-05, and the argument is good: with
the schema present a grant CAN be obtained, so refusing is not an unrecoverable lockout, and the
current answer lets a typo stand a security control down while `enforce` still reads `true`. The
counter is that obtaining one needs the merchant to act, which during an incident is hours.

**Nothing was flipped.** It is a posture decision on a security control whose switch is already
question 1's, and it is recorded here rather than taken. What WAS fixed, because it is a defect
under either answer, is the value class that read as armed and never engaged: a RELATIVE expression
(`+14 days`, `tomorrow`, `now`) resolved against the moment of each call, so the window never closed
and the mode read `GRACE` for ever while this command printed a plausible instant. Such a value is
now `NOT_READY` with its own reason, `relative_enforcement_starts_at`
(`SupportAccessEnforcementModeTest::test_a_relative_window_opens_no_grace_and_is_named_as_such`).

---

## What is built, and where

| | |
|---|---|
| schema | `database/migrations/2026_11_26_000100_create_support_access_grants_tables.php` — two additive tables |
| the grant | `app/Models/SupportAccessGrant.php` — not `Cachable`, not `StoreScope`d, narrow `$fillable`; each a security property with a test |
| one approval | `app/Models/SupportAccessApproval.php` |
| the predicate | `app/Support/SupportAccess/SupportAccessGate.php` — every clause in one place |
| the lifecycle | `app/Support/SupportAccess/SupportAccessGrants.php` — request, consent, decide, revoke, recordUse |
| the vocabularies | `app/Support/SupportAccess/{AccessKind,SupportAccessScope}.php` |
| the trail | `app/Support/SupportAccess/SupportAccessAudit.php` — the **existing** `audit_logs`, no second table, no `Log::` line |
| the live door | `app/Http/Controllers/StoreController.php`, `LoginWithAdmin()` |
| the numbers | `config/support_access.php` — every key beside its question |

**Tests.** `tests/Feature/Support/SupportAccessGrantMechanismTest.php` (clause by clause, each
refusal with a positive control), `SupportAccessEnforcementTest.php` (the real door, both config
modes), `SupportAccessGrantStructureTest.php` (the three structural properties),
`SupportAccessOwnerQuestionsTest.php` (this document against the config file).

**Verified on a real server.**
`tests/Support/Security/bin/verify-support-access-grants-on-mysql.php` — 31 checks, 0 failed,
against MariaDB 10.11. It creates and drops its own throwaway database. Two results worth the
owner's attention:

- **The hazard it was written for did not occur, and the setting is printed so the reading is
  interpretable.** With `explicit_defaults_for_timestamp = OFF`, MySQL gives the *first*
  `TIMESTAMP NOT NULL` column in a table an implicit `ON UPDATE CURRENT_TIMESTAMP`. This table has
  two NOT NULL timestamps, `requested_at` and `expires_at`. Had that applied, **recording a use
  would have extended the grant** — the temporary clause undone by the act of using the access.
  Measured: no column on either table carries `ON UPDATE`, and both columns survive an unrelated
  UPDATE unchanged. SQLite cannot show this either way: it has no `TIMESTAMP` type and no
  `ON UPDATE` semantics.
- **One suite assertion was describing SQLite rather than production, and has been corrected.**
  `UPDATE support_access_grants SET expires_at = NULL` is *refused* by SQLite (NOT NULL violation)
  but *accepted* by MariaDB, which stores the **current timestamp** instead — neither an error nor
  a NULL. It fails closed (NOW() is not in the future, so the grant reads as expired, not
  permanent), so there is no defect; but the test now asserts the *outcome* that holds on both
  engines rather than the SQLite-only mechanism. This is CLAUDE.md's "SQLite's type affinity hides
  real MySQL defects", caught in the harmless direction and recorded rather than dropped.

**24 mutations, all caught — after four survivors were repaired by strengthening the tests.** The
most useful was collapsing the gate's two paths into `isConsented() || emergencyIsApproved()`,
which survived all 52 tests because both "the paths are separate" cases measured the *writer* (which
throws) and never asked the *gate*. The crossed states are now planted past the writer. The full
list is in the commit message of `3517ea8ae`.

---

## What is NOT built, and is engineering rather than a decision

Named so no one reads the list above as complete.

1. ~~**A merchant-facing consent screen.**~~ **BUILT 2026-11-30** (`J30`). `GET /support-access`:
   the tenant root sees each grant's reason, scope, expiry and use count and allows or ends it.
   Bilingual, and measured by the real compositing harness in all four configurations with
   `APP_DEBUG` off — 0 findings, after that harness caught the primary control at **2.58:1** in both
   dark combinations and the button was moved from the host theme's `btn btn-primary` to the design
   system's `ss-btn--primary`. **It remains the prerequisite for question 1's `true`, and question 1
   was answered "not yet".**
2. ~~**A merchant-facing "who has access to my data" screen**~~ — **BUILT 2026-11-30**, as the same
   page rather than a second one. The screen lists live AND historical grants with their use counts
   and `last used` stamps, marking the ended, run-out and emergency ones instead of dropping them:
   a list of only the pending requests would hide the half of the trail a merchant most needs.
3. ~~**An operator-facing request and approval screen.**~~ **BUILT** —
   `App\Http\Controllers\SupportAccessOperatorController`,
   `resources/views/superadmin/support_access_queue.blade.php` and the shared predicate
   `App\Support\SupportAccess\SupportAccessQueue`, driven by
   `tests/Feature/Saas/SupportAccessOperatorQueueTest.php`. `request()` and `decide()` are now
   called from a surface, so the N-approver rule of `SUPPORT-005` is exercised by a screen and not
   only by tests. **This entry read "unchanged / there is no UI" until 2026-12-05, after the screen
   had shipped** — and the same stale sentence is still quoted by `SUPPORT-004` (b) and
   `SUPPORT-005` in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` as the one thing keeping those rows
   partial. Corrected in all three places in the same change.
4. ~~**Read surfaces that honour a narrow scope.**~~ **BUILT 2026-12-13** — the scoped support
   console. `App\Http\Controllers\SupportAccessConsoleController`,
   `App\Support\SupportAccess\SupportAccessConsole`, two views under
   `resources/views/superadmin/`, and `tests/Feature/Saas/SupportAccessScopedConsoleTest.php`. An
   operator holding a live `orders`, `catalogue` or `customers` grant can now read exactly that part
   of the consenting merchant's store and nothing else, and the read is written to the same trail the
   impersonation door writes to. **`settings` is deliberately not served** and the reason is recorded
   in *The scoped read console* below. This was the last entry on this list that was engineering
   rather than a decision; the remaining two are a tidy-up (5) and a separate requirement (6).
5. **An expiry sweep.** Grants expire by `expires_at` being in the past, which the gate checks on
   every read, so an expired grant authorises nothing — correct without a sweep. A scheduled job
   would only tidy the table and notify. Note that `docs/` records production may have no
   `schedule:run` cron entry at all, so nothing here depends on one.
6. **The Flutter half.** `routes/api.php` has no support-access endpoint. `SUPPORT-002` (contextual
   help and announcements for web **and** Flutter) is a separate decision and is untouched by this
   work.

---

## Related, and deliberately not answered here

- **`D-P6-14`** — whether `SupportTicketController::ticket_status_change()` should have a permission
  gate, and whether `index()` should keep excluding the platform operator. **THE GATE HALF IS
  ANSWERED, 2026-12-13**, under the owner's delegation of routine engineering decisions: the door
  admits EITHER `Replay Support Ticket` or `Manage Support Ticket` and refuses the platform operator
  with its own reason, which closed the one place an operator could write inside a merchant's tenant
  without a `SUPPORT-004` consent grant. The cost was measured first and is zero — a principal with
  none of the three support permissions already gets 302 from both `support_ticket.index` and
  `support_ticket.edit`. `TicketStatusChangeAudienceTest` is re-pointed at the new contract in both
  directions, which is what its own failure message asked for. **`index()`'s operator exclusion is
  UNCHANGED** and stays the shipped audience; so does `conversion_store()`'s deliberate operator
  bypass. Full account: `PHASE-06-TICKET-STATUS-DOOR.md` and the handler's docblock §0/§0b.
- **`GAP-176` (b)** — `support_tickets.ticket_id` still has **no unique index**. The generator
  carries 24 bits of entropy per second, which makes a collision improbable rather than impossible;
  the index is the structural fix over a column that already holds colliding values, which is a
  different kind of migration from the two additive tables here.
- **`SUPPORT-001`'s knowledge base and videos** overlap Phase 03's separately scoped bilingual
  Documentation Center (`app/Support/Docs/DocumentationLibrary.php` exists). **Which phase owns them
  is an owner question** and building either before it is answered risks two documentation systems.

---

## The scoped read console — `SUPPORT-004`'s fourth clause, built 2026-12-13

This is the write-up for residual 4 above, and it is a section of this document rather than a 36th
file in `docs/development/phase-6/` because CLAUDE.md asserts the count of documents in that
directory (`MasterPlanTraceabilityCountsTest`), and prose answering a question belongs beside the
question.

### What was missing

`SUPPORT-004` reads *"scoped, time-limited, audited, consented"*. Three of those four were
implemented and the fourth was not, in a way that is easy to misread as built: `SupportAccessScope`
could express `orders`, `catalogue`, `customers`, `settings` and `full`; the consent screen could
consent to any of them; and the impersonation door refused every scope but `full`. So a narrow scope
was **expressible, consentable and enforceable — and useless.** An operator granted `orders` could do
nothing with it. The only scope that opened anything was `full`, which is the one that admits signing
in as the merchant, so every real support interaction was pushed to the widest grant on the list.
A requirement that offers four narrow scopes and serves none of them has not delivered "scoped"; it
has delivered a refusal.

### What was built

| | |
|---|---|
| the reader | `app/Support/SupportAccess/SupportAccessConsole.php` — which slices exist, which are served, and the three bounded reads |
| the surface | `app/Http/Controllers/SupportAccessConsoleController.php` — `index()` lists the operator's own openable grants, `show()` opens one slice of one grant |
| the views | `resources/views/superadmin/support_access_console{,_slice}.blade.php` |
| the routes | `platform.support_access_console.{index,show}` in `routes/web.php`, inside the existing `PlatformOperatorOnly` block |
| navigation | `SuperAdminMenuListener` — *Support console*, under Platform command, after *Support access* |
| the trail | `SupportAccessTrail::detailValue()` gained one sentence per slice, so a merchant reading their own trail sees *"Read your orders"* rather than a raw key |

**Authorisation, in order, and every clause has its own refusal sentence:** the platform operator
(`SupportAccessQueue::permits()`, `abort(403)` for anybody else); the grant must exist; **it must have
been issued to the signed-in operator**; the slice must be one the console serves; and
`SupportAccessGate::grantIsActive($grant, $slice)` must hold — consented, not revoked, not expired,
and covering that slice. `grantIsActive()` is asked about **the grant in the URL** rather than
`activeGrant()` being asked for the newest covering grant, because the audit line has to name the
consent actually being exercised; with `activeGrant()` a use could be recorded against a different
grant from the one the operator opened.

**The read is confined by the grant, not by the request.** `SupportAccessConsole::slice()` takes the
store id from `$grant->store_id` and nothing else — the string `store_id` occurs exactly once in the
controller, which a test asserts, because CLAUDE.md records four separate defects from a tenant
predicate built out of caller-supplied input. `orders` and `products` are in no tenancy scope at all,
so each read carries its own explicit `where('store_id', …)`; `customers` additionally excludes
soft-deleted shoppers, which the raw builder would otherwise return. Every slice is capped at 50 rows
and says so when it truncates.

**The use is recorded before the rows are read**, not after, so an error in the read cannot lose the
record of the access.

### Routine decisions taken under the owner's delegation

1. **`settings` is a known scope and is deliberately NOT served.** The `settings` table is an open
   key/value store — `SettingController` writes `$request->all()` at five sites and `app/` reads 315
   distinct names out of it — and it holds payment-gateway credentials. No safe subset can be
   enumerated today and stay true after the next module adds a key, so a "settings" reader would be
   a credential viewer with a scope name on it. The console says so on the screen instead of
   pretending the grant opens something: `isKnownButUnserved()` is true for exactly that one value,
   and the index renders the sentence rather than a dead link. Serving it would need a positive
   allowlist of setting keys, which is a separate piece of work with its own blast radius.
2. **One audit `door` value per slice** (`console_orders`, `console_catalogue`, `console_customers`)
   rather than one shared `console` value, so the trail distinguishes "read your customers" from
   "read your orders". `SupportAccessTrail::SHOWN_DETAILS` drops any key it has no sentence for, so
   each value needed its own entry; the vocabulary case in `SupportAccessTrailTest` now reads the
   values **from the writer** instead of the single hard-coded `impersonation` it was asserting while
   its own comment claimed otherwise, so the next value cannot slip through silently.
3. **A 50-row ceiling with an explicit sentence**, rather than pagination. Support reads the recent
   state of a store; an operator who needs the whole table needs a consented `full` grant and the
   merchant's own screens, not a paginated mirror of the merchant panel built behind a support gate.
4. **Read-only, with no writing route at all** — asserted by a census over the two route
   declarations, so a later `POST` cannot be added to this controller without the test saying so.

### Evidence

- `tests/Feature/Saas/SupportAccessScopedConsoleTest.php` — 26 cases, 202 assertions. Positive
  controls per slice with a cross-store absence beside each, the soft-deleted shopper, `full` opening
  all three, and every refusal keyed on **its own sentence** rather than on a status code (CLAUDE.md:
  a 302 from a missing row and a 302 from a gate are the same status and opposite facts). Both
  handlers are also driven **directly**, bypassing `PlatformOperatorOnly`, against a merchant and
  against a `Customer` row typed `super admin` — the `GAP-307` shape, which an HTTP test cannot see.
- `tests/Support/bin/mutate-support004-scoped-console.py` — 10 mutations, **all caught**: each
  authorisation clause, both tenant predicates, the soft-delete predicate, the audit write, the
  per-slice door value, the row ceiling and the index's grantee filter.
- `tests/Unit/Saas/ScopedSupportConsoleMutationRosterIsLiveTest.php` — keeps those ten anchors live,
  because a roster entry stops measuring anything the moment an unrelated edit moves the line it
  quotes, and nothing else says so.
- `database/seed-p2dev.php` now seeds three live consented grants through the real writers. The dev
  fixture previously had **no support-access grant at all**, which is why `/platform/support-access`
  had only ever been measured on its empty state.
