# `J334` — refund-record protection: the prohibition and the audited correction path

**Owner ruling, 2026-12-03. Implemented and published together, which is the only point at which
publishing it stops being a disclosure** — `OWNER-RULINGS-2026-12-03.md` §0 withheld this ruling by
id while the defect it answers was unremediated, and `§5` said it would be published with its fix.
This is that publication.

**Scope: development and test implementation only.** No production access, no production migration,
no deployment, no credential rotation, no merge into `main`.

---

## 1. The ruling

The owner was asked whether a merchant may delete its own refund records, and under what retention
rule (`J334`, `OWNER-DECISION-PACKAGE.md` §AK; measured as `GAP-1229`). **Option D was approved,
with option A as the immediate protection floor.** In the ruling's own binding terms:

* **Prohibit ordinary deletion of financial refund records by merchants, staff AND platform
  operators.** All three principals. **There is no operator exemption here.**
* **Preserve the original financial record and settlement history.**
* Provide a **restricted, audited correction mechanism** that annotates or corrects through
  **explicit compensating events rather than deleting evidence**.
* **Preserve permanent idempotency and duplicate-refund protection.**
* **Do not introduce soft-delete or archive behaviour that removes records from the
  duplicate-payment check.**
* **No automatic financial-record deletion** until a legally appropriate retention policy is
  explicitly approved. **No historical deletion is authorized.**
* **Complete the immediate prohibition without waiting for the final retention period.**

**Gate: a mandatory independent financial AND security review.** It has **not** been held. Nothing
below is accepted; it is implemented and measured.

---

## 2. What the platform does now

### 2.1 The prohibition

`App\Http\Middleware\BulkDeleteTenantGuard::FINANCIAL_RECORDS` now holds `order-refunds` beside
`plan-order`. That list is checked **ahead of the operator bypass**, which is the only place in that
guard where a refusal reaches all three principals — and it is checked ahead of the tenant narrowing
too, so the guard returns before it has even worked out which rows the caller owns.

A refusal **names the prohibition and points at the correction path** rather than answering the
generic permission error four other branches of the same guard answer. That matters to a merchant:
*"Deleting a refund record is not permitted. Correct it with an audited correction instead."* tells
them the record is protected, where *"Permission denied."* tells them they are under-permissioned and
sends them to look for a role that does not exist.

No deletion route for a refund record exists anywhere else, and none may be added. The panel's
`refund-request` resource is declared `->only(['index', 'show'])`; there is no `destroy`.

### 2.2 Why this is a money control and not record hygiene

The platform's no-double-payment argument rests on `order_refunds` holding **at most one row per
order**, enforced by a raw `exists()` on `order_id` in
`AccountProfileController::order_refund_request()`. That premise is what makes a second payout on an
order unreachable — and it is the *only* thing that does, because
`store_order_financials.paid_amount` is **preserved by design** (`P4-F124`, `OrderEntitlementReversal`),
so the entitlement ceiling does not shrink when a refund is settled. Remove the premise and the
ceiling is still there to be spent a second time.

That is why the protection is a financial-record rule rather than a tenancy one. The tenancy half was
already closed twice independently, and was never the open question.

### 2.3 The correction path

`App\Services\RefundRecordCorrection`, reached through
`OrderRefundController::recordCorrection()` at `POST refund-correction/{id}` (route name
`refund.correction`).

It appends **one compensating event** per correction to `audit_logs`: the actor, the time, a stated
reason, and the record's own money figures as they stood. It:

* **writes nothing to `order_refunds`** — not the status, not the amount, not the line breakdown, not
  `updated_at`, because a rewritten `updated_at` alone would make a settled refund look re-settled;
* **is append-only** — a second correction is a second row and the first stays readable, which is
  what makes the trail evidence rather than a status field with extra steps;
* **does not move money.** A correction that paid out or clawed back would be a new financial
  operation, which is a material change to business rules and the owner's to authorise;
* **does not restore refund eligibility.** That would be the forbidden behaviour under another name,
  for the reason in §2.2.

**Authorization is operator-first**, because `permissions_as_gates` is false in this application and
there is no super-admin bypass: `isAbleTo()` alone *refuses* the platform operator, and reversing the
two limbs is a lockout rather than a tightening. The permission is `Manage Order Refund Request` —
the one the five existing refund mutators already require, and one that is really seeded, so the gate
is not a permanent 403 for a name no role can hold. The principal is resolved on the `web` guard
**explicitly**, and the same object is both authorised and recorded, so the door cannot authorise one
principal and attribute another.

**No table, no column, no model and no migration.** `AuditLog::record()` is the mechanism this
application already uses for refund attribution; `audit_logs` is one of the models that is not
`Cachable`; and `AuditAttribution::storeFor()` files the row under the subject record's own
`store_id` rather than the fabricated store 1 that `getCurrentStore()` hands a platform operator.

### 2.4 What the gap was, in terms of the workflow

For an **unsettled** record the platform already had a correction: the state machine's own
`Processing -> Cancel` and `Accept -> Cancel`. What it had no answer for was a **terminal** record —
`Refunded`, or an already-cancelled row — which that machine cannot reach by construction, because
both terminal states are terminal precisely because reaching them had an irreversible effect. For
those, deletion was the only tool in the product. It is now prohibited, and the compensating event is
what replaces it.

---

## 3. How it is proved

### 3.1 The two suites

`tests/Feature/Security/RefundRecordDeletionProhibitionTest` — **10 cases, 42 assertions, all
passing.** All four principals refused (a merchant, a staff member holding the refund permission, a
staff member holding nothing, and the platform operator), the record asserted present through **both**
`DB::table()` **and** `withoutGlobalScopes()` in every prohibited case, the refusal keyed on its
**reason** rather than on a status, and the door driven end to end through the real route and the real
vendored controller.

`tests/Feature/Commerce/RefundRecordCorrectionTest` — **13 cases, 77 assertions, all passing.** Both
authorization limbs, the tenant refusal, the stated-reason requirement, byte-for-byte preservation of
the record and of the whole `order_refunds` table, the event's contents, append-only behaviour, and
the duplicate-payment property.

### 3.2 Three controls, because a door that refuses everybody would pass every refusal case

* a **non-financial** type still reaches the controller for the same merchant through the same door;
* the platform operator still reaches the platform-administration types an earlier owner decision
  deliberately left them (`country`, `state`, `city`, `newsletter`);
* the sibling `plan-order` entry is undisplaced and still refused.

And in the end-to-end case, the **same session, immediately afterwards, deletes a testimonial through
the same door** — without which "the refund record survived" is also what a 404, an absent module, a
refused permission or a broken fixture produces.

### 3.3 The duplicate-payment property, driven rather than argued

This is the owner's explicit constraint, and the trap in it is that the obvious implementation of
"stop deleting" is a soft delete — and a soft delete the duplicate-payment check cannot see re-opens
exactly the channel the deletion was opening, **with no row missing from any table**, so nothing looks
wrong. Four independent readers are therefore asked after a correction:

1. the storefront creation guard's own raw `exists()` on `order_id`;
2. `Order::refund()`, the `hasOne` the merchant screen, the shopper's return list and the storefront
   eligibility branch all read;
3. a scoped Eloquent read — what a `SoftDeletingScope` would filter silently;
4. the storefront door **end to end, as the shopper who owns the order**, which is the only reader
   whose answer is the product's behaviour rather than a query's.

A **structural** case asserts the absence of the mechanism as well as its effect — `OrderRefund` does
not use `SoftDeletes`, `order_refunds` has no `deleted_at`, and no soft-deleting global scope is
registered — because a soft delete added later would pass the four behavioural cases on the day it
landed and fail them only once some reader began honouring it.

### 3.4 The mutation run

`tests/Support/bin/mutate-j334-refund-record-protection.py` takes each piece of the protection back
out, one at a time, and runs the case that is supposed to say so. **15 of 15 CAUGHT, 0 survivors.**
Among them: the prohibition removed (against four separate cases), the prohibition demoted to the
*permission* that was option B of the owner's question, the financial check moved **below** the
operator bypass, the correction door's gate removed and then demoted to `isAbleTo()` alone, an
unscoped tenant read, an unexplained correction accepted, the correction **deleting** the record as
well, the correction touching `updated_at`, `OrderRefund` gaining `SoftDeletes`, and the preserved
snapshot losing the settled amount.

Each piece of this change is one or two lines of code with a great deal of prose around it, and the
correction mechanism's whole claim is a **negative** one — that it changes nothing and hides the record
from nobody. A test of a negative is satisfied by a door that does nothing at all, which is why the
mutation run is the evidence rather than the green suite.

### 3.5 The second instrument

`tests/Support/Security/bin/measure-bulk-delete-order-refunds-door.php` was written to measure the
**open** behaviour, with its expectations deliberately set to the defect, because a PHPUnit test
asserting that would have pinned the defect as correct. Its expectations are now the ruling's: **0
unexpected readings.** It is kept rather than deleted because it is the only instrument that composes
the guard with the **real vendored controller** in one process and then asks the storefront's creation
guard the money question — a refusal measured one way and one way only is a refusal nobody has checked
twice.

### 3.6 Suites run

| suite | result |
|---|---|
| the two new files | 23 passed, 119 assertions |
| the mutation harness | 15 of 15 caught, 0 survivors |
| the second instrument | 0 unexpected readings |
| `tests/Feature/Tenancy` (503 cases) | all passed — this is the suite that holds the raw-query inventories, and it is in no lane's per-slice set |
| the four neighbouring guard suites | 62 passed |
| `tests/Feature/Security`, whole directory | **7,572 cases passed**, 345 of 423 classes, before the runner's own background time limit stopped the process. My ten prohibition cases passed *inside* that run rather than only alone, which is the reading that matters. A second pass over the files it had not reached added **442 passed, 0 failed** before it too was stopped |
| the one failure in that run | `PlanActivationRailguardTest`'s plan-renewal premise, which is **pre-existing and not this change**: its file arrived with `d6a76c7b9` on 2026-12-02, an ancestor of this branch's base tip, and the case makes no HTTP request and reaches no refund code. Reproduced alone and reported to the caller rather than touched |

---

## 4. What was deliberately not done, and why

* **No merchant UI for the correction.** The mechanism is a routed, authorised, audited door and it
  is reachable end to end; there is no button on the refund screen. That screen's five AJAX calls are
  pinned by `RefundAjaxRefusalFeedbackTest` with a status-first refusal contract, and a sixth would
  carry that contract plus the four-combination bilingual and contrast obligations every UI change
  here does. A correction note is not a money input, so this is a smaller slice than the exchange
  picker that was deferred for the same reason — but it is a slice, and it is named here rather than
  half-built. **Until it ships, the correction path is available to the merchant panel's own clients
  and not by clicking.**
* **No retention job, no scheduled deletion, no command.** The ruling forbids automatic deletion
  until a retention policy is approved and says no historical deletion is authorized. So the
  prohibition has no expiry anywhere in the code: it does not lapse, and nothing would know what to
  do if it did.
* **No unique index on `order_refunds.order_id`.** `GAP-1227`(2) stands independently of this ruling:
  the creation guard is a check-then-act, so two simultaneous requests can both pass it. That is a
  persistent migration on a live table and the owner's. It is a *concurrency* gap in the creation
  path, not a consequence of deletion, and the prohibition neither fixes nor worsens it.
* **No change to `store_order_financials.paid_amount`'s preservation.** It is preserved by design
  (`P4-F124`) and this change depends on that being true rather than proposing to alter it.

---

## 5. The open owner question

**THE RETENTION PERIOD.** The ruling says *"no automatic financial-record deletion until a legally
appropriate retention policy is explicitly approved"*, *"no historical deletion is authorized"*, and
*"complete the immediate prohibition without waiting for the final retention period"*. The
prohibition is complete. **The period is not set, and no default has been taken** — there is
deliberately no configured number, no expiry and no job anywhere in this change, so nothing can
quietly become policy by being the value somebody typed first.

What a ruling on it would need to state: how long a settled refund record is retained; whether
retention differs for a cancelled request that never moved money; who, if anyone, may delete after
that period; and whether deletion or irreversible anonymisation is the end state. Each of those
changes what the code must do, and none of them can be inferred from the prohibition.

---

## 6. Status

**Engineering: complete and measured.** **Original requirement coverage:** this closes the
authorization half of `GAP-1229` and the `J334` question; `GAP-1227`(2) and the retention period
remain open and are named above. **Human acceptance: not held** — the ruling's own gate is a mandatory
independent financial **and** security review, and this document is written for it. **Production
readiness: not claimed.** Nothing here is authorised to merge or release.
