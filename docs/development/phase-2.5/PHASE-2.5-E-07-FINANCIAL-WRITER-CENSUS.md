# `P2.5-E-07` / D-42.7 — the counted set of financial write paths (2026-12-01)

D-42.7, verbatim from `PHASE-2.5-DECISION-REGISTER.md`:

> the operator's implicit store 1 — **APPROVED** as a narrow financial safety guard: fail closed on
> the **identified financial write paths** when no explicit merchant selection exists. Do **not**
> globally rewrite `getCurrentStore()`. **Owner's own stop condition:** if an explicit choice cannot
> be reliably distinguished from the fallback, stop and report the blocker.

The row's gap was never about the guards. It was about the WORD "identified":

> The known surfaces are guarded; what is missing is the PROOF that they are all of them. "At least
> one surface" was never a counted set.

**It is a counted set now: four, and all four fail closed.** The instrument is
`tests/Support/Security/bin/census-financial-writers-operator-limb.php`, which is a script and not
a test because its verdict on the second set below is a judgement, and a test encoding today's
judgement would freeze it rather than record it.

---

## 1. The row's own next action over-reached, and the number says so

The next action read: *"Run GAP-167's census over every `getCurrentStore()` caller."* Measured:

| | |
|---|---:|
| `getCurrentStore(` occurrences in `app/`, **raw text** | 1147 across 203 files |
| the same, with **comments and docblocks blanked** | **765 across 133 files** |

**382 of the 1147 were in prose.** A census over the raw text would have reported a population
three-eighths larger than the real one — and the first run of this census did exactly that until it
started stripping comments with `token_get_all`. It also produced a concrete false positive:
`ProductController::update` read as a financial write path because one line of its
83,795-character body says ``store_order_financials.product_cost`` **in a comment**. That is
CLAUDE.md's eight-times-recorded census failure, and in a census whose output is "which money paths
are unguarded" a false positive is as damaging as a false negative: it sends a reader to a file with
nothing in it.

And a per-site disposition of 765 sites would not be a census, it would be a reading. GAP-167's
question is also a different one — analytics and report READS, owned by `P05-19`, whose own next
action asks for a store predicate derived from the principal on every read of `Order`, `Visit` and
the other unscoped models. That row keeps it.

**D-42.7's own scope is narrower and IS countable: financial WRITE paths.** So the census is the
intersection of three measurable properties, per method:

    reads getCurrentStore(   AND   writes a financial model   AND   is a method

"A financial model" is **enumerated**, not guessed: `StoreWallet`, `StoreWalletTransaction`,
`StoreWithdrawal`, `DeliveryEarning`, plus the `store_order_financials` table and the
`OrderFinancial` name. Enumerating the money surface rather than hunting for dangerous-looking
writes is the same rule: a list of dangerous spellings is always short by the one nobody thought of.

---

## 2. SET A — D-42.7's identified financial write paths: 4, all guarded

| file | method | operator limb |
|---|---|---|
| `StoreFinanceController` | `addBalance` | **YES** |
| `StoreFinanceController` | `deductBalance` | **YES** |
| `StoreFinanceController` | `index` | **YES** |
| `StoreFinanceController` | `requestWithdrawal` | **YES** |

Each refuses through `operatorHasChosenNoStore()` → `refuseUnchosenOperatorStore()`, and the
refusal is logged. **The controller holds EIGHT such refusal sites in total**, which is more than
the row records: `updateFinancialPaymentStatus`, `index`, `addBalance`, `deductBalance`,
`requestWithdrawal`, `approveWithdrawal`, `rejectWithdrawal` and `payWithdrawal`. The row named
four (`index`, `requestWithdrawal`, `withdrawals`, `updateFinancialPaymentStatus`), so the guard is
**wider** than the record, not narrower.

**A measurement trap worth recording, because it produced the opposite answer first.** Extracting a
method body by finding the next `"\n    }"` is wrong on this controller: these methods are hundreds
of lines and contain nested blocks closing at that indentation, so the body is truncated and a
guard at the TOP of the method is missed. The first run reported all five money handlers as having
no operator limb when every one has one. The census counts braces.

---

## 3. SET B — the rest of the money surface, which D-42.7 does not reach: 9

Listed because "4 of 4 guarded" on its own invites the question "4 of how many money paths?".
These nine write a financial model and **never read `getCurrentStore()`**, so the implicit store 1
cannot reach them. Each takes its tenant from somewhere else, named here rather than left implicit:

| file | method | its tenant source | operator limb |
|---|---|---|---|
| `StoreFinanceController` | `approveWithdrawal` | the withdrawal row | YES |
| `StoreFinanceController` | `payWithdrawal` | the withdrawal row | YES |
| `StoreFinanceController` | `rejectWithdrawal` | the withdrawal row | YES |
| `StoreFinanceController` | `addBalanceApi` | `?store_id=` tied to the caller by `Store::where('created_by', $adminUser->id)`; only `super admin` bypasses it, which **is** the explicit selection | n/a |
| `StoreFinanceController` | `deductBalanceApi` | the same | n/a |
| `StoreFinanceController` | `walletTransactionsApi` | the same | n/a |
| `Api\DashboardController` | `assignOrder` | `?store_id=` through `resolveOwnedStore($storeId)` | n/a |
| `OrderController` | `order_assign` | the order, through `$this->authorize('assign', $order)` — an `OrderPolicy` check | n/a |
| `StoreController` | `store` | the store it has just created (`StoreWallet::firstOrCreate` on `$store->id`) | n/a |

**The three `*Api` handlers are the interesting row, and they are correct.** They take
`store_id` from the query string — which CLAUDE.md flags, rightly, as "a predicate built from
caller-supplied input is not a tenant check" — and then tie it to the caller with
`Store::where('id', $storeId)->where('created_by', $adminUser->id)`, refusing with 403 when that
finds nothing unless the caller is `super admin`. For the operator that bypass is not a fallback:
it is the explicit merchant selection D-42.7 asks for. The handler's own docblock already records
why the ordering matters — the duplicate-submission claim is taken *after* the ownership check,
because claiming first would let any authenticated caller name another store's id and evict its
claim.

So the shape of the whole money surface is: **13 methods, and every one takes its tenant from the
fallback-with-a-guard, an explicit caller-supplied id tied to the caller, a policy, or a row it
just created.** None takes it from the fallback unguarded.

---

## 4. D-42.7's stop condition is NOT triggered, and this is the sentence that says so

> **Owner's own stop condition:** if an explicit choice cannot be reliably distinguished from the
> fallback, stop and report the blocker.

An explicit choice IS reliably distinguishable, by two independent mechanisms measured here:

1. `operatorHasChosenNoStore()` tests `empty($user->current_store)` together with the exact
   `$user->type == 'super admin'` literal — and its own docblock records why `trim`/`strtolower`
   would be WRONG rather than merely unnecessary: the SQL-side comparison
   `User::where('type', 'super admin')` is exact, so a normalising PHP check would claim
   `' super admin'` is the operator while the engine says it is not, and the two would answer
   differently on the same row.
2. The API handlers require `store_id` in the request, so the choice is in the request or the call
   is refused.

**No blocker is reported, and that is a positive finding rather than an absence of one.**

---

## 5. What is still open, and it is not engineering's

The GAP-218 **audience** half: whether the platform operator should be **ADMITTED** to the
abandoned-cart show and send legs with an explicit selection, rather than merely refused without
one. That is a product decision about what an operator is for, and nothing here takes it. It is
carried in `OWNER-DECISION-PACKAGE.md` through `GAP-218`.

## 6. Reproducing

```bash
php tests/Support/Security/bin/census-financial-writers-operator-limb.php
php artisan test tests/Unit/Security/FinancialWritersFailClosedTest.php
```

The script prints both sets and the population figure; the test is the ratchet over the part that
is a pass/fail — the refusal sites must keep existing, and the size of the money surface must not
grow without somebody reading the new member.
