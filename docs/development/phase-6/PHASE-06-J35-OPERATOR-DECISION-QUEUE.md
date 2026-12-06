# J35 — the operator decision queue

**Status: DECIDED 2026-12-06 and implemented.** No part of this question remains open.
**Date: 2026-12-06.** Taken under the Phase 06 delegated authority over administrative controls and
administrative workflows, and recorded here, in `App\Support\Operator\OperatorDecisionQueue`'s
docblock, and in `tests/Feature/Saas/OperatorDecisionQueueTest` — which asserts the ruling's two
load-bearing constraints (the excluded populations and the absence of a writer) in both directions,
so a disposition cannot change without editing all three.

This document has the same shape as `PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md`, and for the same
reason: the ruling is only usable by somebody who can see what it cost.

---

## 1. The question as it stood

`OWNER-DECISION-PACKAGE.md` → `J35`, open nine days:

> **`ADM-001`: must the platform dashboard carry operator DECISION QUEUES?**
> Every one of the six dashboard cards is a count or a name linking to a list; nothing says what
> needs the operator's decision today.

It carried a recommendation — *"Yes … but add no queue derived from `plan_orders.payment_status`,
and surface the one queue whose rows are the operator's by construction"* — and that recommendation
named its own weakness: *"it is the **narrow** one. It leaves the other two candidate queues
unsurfaced, so the dashboard still will not tell the operator everything that needs them."*

`J35` was the last engineering item on `ADM-001` and on the `P06-01…07` rows. Under the project's
scope rules a conservative answer that leaves an approved requirement permanently unbuilt is not
available, so the question is decided here rather than deferred again.

## 2. THE RULING — one list, drawn from the records that already exist, read-and-route only

**Yes.** The platform operator has one screen, `platform/decisions`, that lists everything awaiting
an operator decision. It is **not** the narrow single-queue answer the package recommended, and it
is **not** a new inbox: it derives every item from a record that already exists and already has its
own screen, its own gate and its own recorded decision.

**Six sources are in, and the test of membership is "an operator decision by construction" — the
operator is the principal who clears it, and no interpretation of a status word is needed to know
that.**

| Source | Record | Where the decision is actually taken |
|---|---|---|
| `operator_action` | `operator_action_approvals.state = pending` | `platform.approvals.index` |
| `support_access` | a grant the operator's own queue calls AWAITING | `platform.support_access.index` |
| `kyc_record` | `kyc_verifications.status` submitted / in review | `kyc.queue` |
| `kyc_document` | `kyc_documents.status = pending` on such a record | `kyc.queue` |
| `plan_request` | every `plan_requests` row — its existence IS the ask | `plan-request.index` |
| `module_review` | `module_review_records.review_state = pending` | `module.review.index` |

**Each item states, in words rather than as a code:** what is being asked, the consequence of each
of the two outcomes, who asked, how long it has been waiting, and **on behalf of which store** —
`scope` is `store` (one store, named, linked to its Store 360), `merchant` (the account as a whole,
because a plan covers every store its owner owns) or `platform` (the platform itself). A store that
cannot be named is printed as missing rather than omitted; `StoreThreeSixty` takes the same line for
the same reason, that the operator is exactly the person who needs to see it.

**The list is one list, sorted oldest-first across all six sources.** Six populations each sorted
inside itself is six queues on one page; the question an operator actually has is *what has been
waiting longest*, which only a merged sort answers.

### 2a. READ-AND-ROUTE is a constraint, not an omission

The screen performs **no decision**. There is no POST route under `platform/decisions` and no second
executor. Every item carries `surface_route`, the existing screen where its decision is taken, and
the queue routes there.

This is the half of the ruling most likely to look like unfinished work, so the reasoning is
recorded. Each existing door already carries its own gate, its own validation, its own recorded
actor / timestamp / reason and its own bilingual refusal. A decide button here would duplicate that
validation and could then drift from it — two doors onto one decision, one of which is nobody's
primary surface. And a queue that becomes a second way to perform the underlying action is precisely
the parallel system `ADM-002`'s «وإدارته من أنظمته الأصلية» argues against, one requirement over.

`OperatorDecisionQueueTest::test_the_queue_declares_no_state_changing_route_of_its_own` asserts the
absence against the booted route table, with an anti-vacuity check that the scan is finding this
screen at all. Mutation-proved: adding a POST under that path reddens it.

### 2b. Deciding is a recorded act at FIVE of the six executors — and the sixth was measured, not assumed

The ruling's requirement that *"deciding is a recorded act with an actor, a timestamp and a reason,
and a refusal must carry its reason in both languages"* is the reason routing beat re-implementing:
an executor that already records those facts does not need a seventh recorder beside it.

**This section first claimed all six did, and that claim was wrong — so each was measured.** Five
record the decider, the moment and the words:

| Executor | What it records |
|---|---|
| `operator_action_approvals` | `approved_by`, `decided_at`, `refusal_reason` |
| `support_access_approvals` | `approver_id`, `reason`, and a DECLINED row kept rather than deleted |
| `kyc_verifications` | `reviewed_by`, `reviewed_at`, `review_note` |
| `kyc_documents` | the same three |
| `module_review_records` | the same three |
| **`plan_requests`** | **nothing: `user_id`, `plan_id`, `duration`, timestamps** |

And **both arms of `PlanRequestController::acceptRequest()` delete the row**. So an ACCEPTED plan
request left a `plan_orders` row that does not name its approver, and a REFUSED one left **no trace
anywhere** — the one operator decision in this product that was unattributable, on the path that
assigns a paid plan. Both arms now call `AuditLog::record()` (`IAM-004`, not `Cachable`) **before**
the delete, under `plan_request.accepted` and `plan_request.rejected`, with no migration, no column
and no new model: the central trail already existed and this path had never called it.
`tests/Feature/Saas/PlanRequestDecisionIsRecordedTest` — 6 cases.

**Two halves of that clause are still open and are named rather than implied.** There is no reason
FIELD on either arm of the plan-request screen, so the trail carries the outcome, the actor, the
moment and what was asked, and the WORDS of a refusal are nowhere; and nothing tells the merchant
their request was refused at all. A test pins the absence, so the field cannot be added without
coming through it. Recorded on `SAAS-002`; the increment is a form plus a merchant-facing notice,
which is engineering's and not an owner decision.

**The lesson worth carrying out of this section: the queue's value was never only the list.**
Measuring the claim the design rested on is what found an unattributable decision on a
money path (`plan_requests` has shipped since its 2023 migration and no slice had read it this way), and no census could have — a census over records finds tables that exist, not the
executor that deletes the only evidence it had.

What was genuinely missing on the screen side was **visibility** — nothing told the operator that
any of it was waiting — and that is what this ruling builds.

## 3. THE TWO EXCLUSIONS, both measured rather than preferred

**`plan_orders.payment_status = 'pending'` is OUT.** This is `J35`'s own measurement, carried
forward: `SaasRevenueFigures`' settled-status census classifies `pending` as *"awaiting the payer OR
the operator"*. A queue built on it sends the operator to rows they cannot act on — the one failure
mode that makes a decision queue worse than no queue, because an operator who finds undecidable
rows in a list stops trusting the list. Separating the two populations needs a workflow definition
the one-line recovered `ADM-001` text does not state.

**`store_withdrawals.status = 'pending'` is OUT, and this one was measured here rather than
assumed**, because it looks like the obvious operator queue. It is not:
`POST /finance/withdrawals/{id}/approve` carries `finance.permission:` with
`StoreFinanceController::WITHDRAWAL_REVIEW_PERMISSIONS`, and `approveWithdrawal()` resolves
`financeStoreId()`. `routes/web.php` states the consequence in terms at that guard — *"finance names
403 for every user including the platform operator"*. A withdrawal awaiting review is a decision
taken **inside the merchant's own store** by a principal holding that store's finance permissions,
so listing it on an operator queue would be the same defect as the plan-orders one in the opposite
direction: a row the operator can see and cannot clear.

**The screen says what it leaves out.** A closing card names both populations in both languages,
because an operator who believes the list is everything stops looking at the populations it excludes.
`test_the_two_excluded_populations_stay_out` fixtures one of each, asserts neither appears, asserts a
real item does (so the negative cannot pass on an empty queue), and asserts the disclosure is
rendered. Mutation-proved: deleting the disclosure card reddens it.

## 4. The alternatives, and what each would have cost

1. **Defer again** (the status quo for nine days). Cost: `ADM-001` and the seven `P06` rows stay
   open on a visibility gap, and the operator keeps learning about waiting decisions by visiting six
   screens in turn. Not available under §4.1's scope rules.
2. **The narrow answer the package recommended** — surface `platform/approvals` alone. Cost: named
   in the recommendation itself. Five of the six populations stay invisible, including both KYC
   queues, which are the ones a merchant is actively waiting on. It would also have been the
   cheapest thing to build, which is the honest argument for it.
3. **A real inbox** — its own table, rows written when something becomes decidable, cleared when
   decided. Cost: a second source of truth that can disagree with the records it mirrors, a
   backfill, and a new failure mode where the inbox says a decision is waiting after it was taken
   elsewhere. Rejected; the coordinator's instruction to draw from existing records independently
   reached the same conclusion.
4. **A queue with decide buttons on it.** Cost: §2a. Rejected.
5. **The ruling: a derived, read-and-route list over the six by-construction populations.** Cost,
   named: the list is only as timely as the records it reads, so a source whose rows become
   decidable without a status change would be invisible to it, and nothing warns you — which is why
   membership is keyed on "by construction" and why the two exclusions are asserted rather than
   described. A seventh population arriving in `app/` is not automatically detected; it needs a
   builder and a `SOURCES` entry, and the bilingual-words case fails until both exist.

In the project's tie-break order: Master Plan completeness first (option 2 leaves the requirement
substantially unbuilt and option 1 leaves it unbuilt entirely), then merchant interest (the KYC and
plan-request populations are merchants waiting on the platform, which is the population option 2
drops), then security and isolation (options 3 and 4 each add a write path; option 5 adds none),
then maintainability.

## 5. Authorization, and the store-selection refusal that is NOT owed here

`platform/decisions` carries `PlatformOperatorOnly` on the route **and** the handler asks the
operator question again, in that order, because a handler-level check behind an `abort()`ing
middleware is invisible to an HTTP test (`GAP-307`). `OperatorDecisionQueueController::index()` is
driven **directly** by two cases — a merchant and a `Customer` typed `super admin` — and refuses
with `abort(403)` rather than a redirect, so the refusal cannot be confused with a missing row. The
`instanceof User` test precedes the operator test because `'type'` is in `Customer::$fillable`.

**No store-selection refusal is owed on this door, and the reason is recorded rather than assumed:**
the screen writes nothing and resolves no `getCurrentStore()`. It never acts against a store, so
there is no store for it to be wrong about. The doors it routes to each own that refusal already.

Every read is cross-tenant **by design** and none of it leans on the global scope, which for this
caller is not a filter anyway: `StoreScope::apply()` has a platform-operator bypass,
`config('tenancy.null_tenant')` is `'open'`, and the six models read here are absent from
`scoped_models`. The gate is the caller's, not the absence of a predicate.

`PlatformOperatorOnly`'s partition table and `PlatformOperatorOnlyPrincipalTest::GROUP_SIZES` both
moved by one for this route (63 → 64). That movement is the first in that census that **adds a
disclosure and no new authority**, and it is noted as such in the middleware.

## 6. What this changed, and what it did not

**Added:** `app/Support/Operator/OperatorDecisionQueue.php` (the producer, no writer),
`app/Http/Controllers/OperatorDecisionQueueController.php` (one `index`),
`resources/views/superadmin/decisions.blade.php`, one GET route, one navigation child under
`Across the platform`, a conditional `<x-ss.attention>` block on the operator dashboard, and 56
translation keys in both `en.json` and `ar.json`.

**Not changed:** no executor, no existing gate, no existing screen's behaviour, no table, no
migration, no model — and in particular **no file in `app/Models/`**: `OperatorActionApproval`
already exists and is read through `App\Support\Iam\TwoPersonApproval::pending()`, and nothing here
needed a record of its own, which is the strongest evidence that read-and-route was the right shape.

**Not claimed:** no requirement row is promoted by this document. `ADM-001`'s remaining question is
the owner's scope reading (`E4` — does the recovered one-line text describe what exists, a superset,
or a replacement), which is not engineering's, and human acceptance is absent as it is everywhere
else in Phase 06.

## 7. Evidence

`tests/Feature/Saas/OperatorDecisionQueueTest.php` — **17 cases, 151 assertions, measured green**;
per-source listing, a decided row not listed, store-scope naming with its Store 360 link, a document
as its own item, a plan request against the whole account, a module review stating that no approved
review standard exists (`J34` is still open and the queue says so rather than implying the platform
checked something), the merged oldest-first order in the producer **and** on the rendered screen, the
two exclusions, the absent writer, every item's route registered, two handler-direct refusals plus
one over HTTP, the dashboard block present and absent, every source's words and consequences present
in **both** languages with an Arabic-script assertion on each, and an Arabic render of the screen.

**Four mutants, all caught**, each run and reverted:

| Mutation | Caught by |
|---|---|
| reverse the merged sort | `test_the_list_is_oldest_first_across_sources` |
| read every approval instead of the pending ones | `test_a_decided_operator_action_is_not_listed` |
| delete the "what this list does not include" card | `test_the_two_excluded_populations_stay_out` |
| add a POST route under `platform/decisions` | `test_the_queue_declares_no_state_changing_route_of_its_own` |
