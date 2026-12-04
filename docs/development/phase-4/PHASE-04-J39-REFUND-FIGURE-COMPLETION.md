# `J39`-a/b/c/d — completing the refund figure, not just its ceiling

*Produced 2026-11-30 by reading and executing this repository's own code. Every figure below was
measured by a command that is named beside it; nothing is copied from another document, and where a
claim is stated rather than asserted it says so. The slice is the owner's four rulings of 2026-11-30
(batch five), recorded verbatim in `docs/development/OWNER-DECISION-PACKAGE.md`.*

**Status: engineering complete; `J39` stays PARTIALLY IMPLEMENTED.** The owner requires *a further
independent financial review of the new figure before integration*, and that review is not this
workstream's to sign.

> **[2026-12-02] EVERY CEILING FIGURE BELOW NOW CARRIES ONE MORE PREMISE: THE STORE MUST OFFER A
> SHIPPING REFUND.** The owner's `J1` ruling, and `GAP-1100`, moved the read of
> `order_refund_settings.shiping_deduct` into `RefundIntegrityService::refundEntitlementLimit()`'s
> shipping arm, which had been granting `orders.delivery_price` unconditionally. So *"goods +
> shipping + tax = 540.00"* is the figure for a store that **offers** a shipping refund; a store
> that discloses a deduction — and, since `RefundPolicy::allows()` is default-deny, a store that
> has never saved the Refund tab — now has a ceiling of **520.00** on the same order.
>
> **NOTHING IN THIS DOCUMENT'S MEASUREMENTS IS INVALIDATED**, because every one of them is of the
> TICKED-BOX flow, and that box renders only when the policy is on. What changes is the premise a
> reader has to carry: the figures are for a policy-ON store. The withheld direction is measured by
> `RefundShippingEntitlementPolicyTest`, and the default for an unconfigured store is an open owner
> question (`GAP-1118`, asked in `PHASE-04-REFUND-RAILS-OWNER-QUESTIONS.md`).
>
> Two further corrections from the same remediation touch figures stated here: the tax completion no
> longer fires on a reconstructed total that EXCEEDS the order's components (`GAP-1104` — a negative
> excess answered `CHARGE_TAX_ON_TOP` and added the tax to a second refund), and the bound now
> subtracts an order's already-settled refunds (`GAP-1103` — the whole-order ceiling was payable once
> per `order_refunds` row). §7's and §9's `GAP-398` figures are unaffected: both are single-refund
> measurements on a policy-ON store.

---

## 1. The finding this slice exists to close

The owner's ruling of 2026-11-30 (morning) was *"A full refund **must include** the applicable tax
actually paid by the customer."* That is a requirement on **the refund**. What shipped raised the
**ceiling** from 520.00 to 540.00 and changed nothing about what any client sends.

Reproduced here before anything was changed, on the canonical 540.00 order (500.00 goods + 20.00
delivery + 20.00 tax), with the shipping box ticked, driven through the screen's own posted shape:

| step | what the client does | figure |
|---|---|---|
| the rendered cell | `$("td.refunded_amount b").text()` | `500` |
| ticking the box | `POST update-final-price` with `finalPrice = 500 + 20` | returns `$520.00` |
| pressing refund | `POST refund-amount/{id}` with that cell's text | posts **`$520.00`** |
| what was stored | `order_refunds.refund_amount` | **520.00** |
| what the merchant was told | `capped` | **false** |

So the customer's 20.00 of tax did not come back, and nothing on the screen said so: the view had
**zero** occurrences of `tax` (case-insensitive) and **zero** editable `refund_amount` inputs.

**And the test that looked like proof passed `'540'` straight to the handler**
(`RefundTaxEntitlementTest::test_a_full_order_refund_can_now_recover_the_tax_the_customer_paid`), so
it proved the ceiling ADMITS 540 — not that a refund RECOVERS the tax. No client posts 540. That is
why every figure case in `RefundSettlementCarriesTheTaxTest` renders the real screen, reads the cell
with the selector the page's own script uses, pushes it through `updateFinalPrice` exactly as
ticking the box does, and only then posts it (`screenWouldPost()`).

---

## 2. What changed, by ruling

### `J39`-a — the figure carries the tax, server-side

`RefundIntegrityService::settlementAmount()` is new and is where the arm belongs: the only place
every door shares, and the only place no client can reach. The ruling says so in terms — *"rather
than relying on a client to send it."*

    amount = min(cappedRefundAmount(requested) + tax, ceiling)

        ... and the `+ tax` term applies only to a POSITIVE request, on a WHOLE-order return,
        with a positive recorded tax, and only when the ORDER RECORDS THE TAX AS HAVING BEEN
        CHARGED ON TOP OF ITS LINE PRICES. Each of those four conditions is a case below and a
        mutation.

        THE FOURTH CONDITION READ "only when the ceiling was not itself bounded by what was
        paid" UNTIL `F1` OF THE SECOND INDEPENDENT FINANCIAL REVIEW — see §7.

* `cappedRefundAmount()` is **untouched**, so the sign refusal, the coercion and the `capped` flag
  still describe the live primitive and its existing tests and MySQL checks still measure what runs.
* Only a **positive** request is completed. A signed or unusable request collapses to 0.00 and stays
  refused — completing it would turn a refusal into a tax-sized payout, the one way this change
  could invent money.
* The predicate is the ceiling's own `whole_order_returned`, **read rather than re-derived**, so a
  partial return acquires nothing and there is no second derivation of "the whole order came back"
  to drift.
* `min(…, ceiling)` makes double-counting unreachable: the ceiling already contains the tax and is
  itself bounded by what was paid, so a client that posts a tax-inclusive figure is not topped up.
* `capped` is **not** raised by a completion. It reports whether the MERCHANT'S figure was reduced;
  telling a merchant who asked for exactly their entitlement that it "was reduced" is GAP-316's
  failure mode with the sign reversed.
* `tax_added` is returned and recorded in the audit row, because the server moved a money figure and
  a row that cannot say by how much cannot tell a completion from a merchant who typed 540.
* The amount is rounded to cents, which the ruling asks for in terms ("preserve … rounding").
* **THE COMPLETION IS WITHHELD WHEN THE TAX IS ALREADY INSIDE THE LINE PRICES.** For an
  INCLUSIVE-tax order (a guest basket: `Cart::cart_list_cookie()` records the tax and does not add
  it to the charge) this slice's own earlier analysis already says *"the returned goods therefore
  already give it back, so adding it on top would refund it twice"*. Measured on the inclusive
  fixture (500.00 goods, 20.00 shipping, 20.00 recorded tax, **520.00 charged**): with the
  completion ungated, a merchant who does NOT tick the shipping box posts 500.00 and it would be
  raised to 520.00 — refunding the 20.00 of shipping they chose to keep, under the name of tax.
  `shiping_deduct` is the merchant's decision (`J1`), not the server's.
  **THIS CONDITION WAS WRITTEN AS `! paid_ceiling_applied` AND THAT WAS WRONG BY 19.00 ON A 539.00
  ORDER — `F1`, §7.** The intent was right; the signature was not. One flag was carrying three
  facts, and the two the completion does not need (an un-prorated coupon, a part-paid or
  written-down order) were suppressing it. The gate is now
  `RefundIntegrityService::howTheTaxWasCharged()`, which asks only *"was the tax charged on top of
  the line prices?"*, of the order's own recorded figures. **The cost the old rule carried is gone
  with it:** a part-paid exclusive order is now completed up to the bound, because `min(…, ceiling)`
  is what enforces the bound and the clamp has already put the bound into the ceiling.

**After, same order, same client shape:** posts `$520.00` → stores **540.00**, `capped = false`,
`tax_added = 20.00`, and the merchant is told *"The tax recorded on this order was added, so a full
refund returns the tax the customer paid."* **(THAT SENTENCE IS HISTORICAL — it shipped until
2026-12-03 and a grep now finds nothing. `J49-A` made the tax a SHARE of the payout, and `F5`/`F6`
of the third independent financial review established that a partial payout is the ordinary path, so
the words *"a full refund"* became a promise the server no longer keeps. Both the screen hint and
this message now say the tax *on the amount refunded* was added, in both languages. §10.)**

**And the merchant can now see it before pressing anything.** `show()` passes a server-computed
breakdown and `refund_details.blade.php` renders it: returned goods, shipping charged, tax paid, and
the most that can be refunded — every figure from the same method that bounds the payout, so the
screen cannot disagree with the settlement. Nothing in that block is posted anywhere; making the tax
client-supplied is what the ruling forbids. Both languages (§5).

**One thing deliberately NOT changed, with its reason.** `updateFinalPrice()` still echoes the
merchant's own arithmetic (goods, plus the delivery charge when the box is ticked) rather than the
completed figure. Returning the completed figure would make the posted amount already tax-inclusive,
`tax_added` would then be 0.00, and the audit row would lose the only record that the server moved
the figure. So the cell means "what you asked for", the breakdown means "what it will come to", and
the completion is visible in the audit trail and in the message. **The residual is that the cell and
the payout differ by the tax until the merchant reads the breakdown beside it.**

### `J39`-b — the bound is what was actually paid

`store_order_financials.paid_amount` replaces `orders.final_price` as the bound, in
`RefundIntegrityService::amountActuallyPaid()`.

**The three claims the decision makes about that column, verified here rather than taken over:**

1. *"written once at order creation"* — **partly true, and the correction matters.**
   `createForOrder()` writes it behind its own `$exists` guard, but `markFinancialAsPaid()` also
   writes it when a payment is later confirmed and `markFinancialAsUnpaid()` zeroes it when one is
   reversed. Both are PAYMENT paths. The load-bearing half of the claim is the next one.
2. *"never updated by any refund path"* — **true.** `OrderEntitlementReversal::reverse()`, the one
   thing a settled refund does to that table, writes `payment_status` and `updated_at` only and
   deliberately preserves `paid_amount` and `paid_at` (P4-F124). So the bound cannot be moved by the
   workflow it bounds. Asserted by
   `RefundSettlementCarriesTheTaxTest::test_premise_no_refund_path_writes_the_paid_amount`, which
   censuses every PHP file under `app/` keyed on the WRITE rather than on the spelling — keyed on
   the spelling it reported `StoreFinanceController` too, where the occurrence is an
   `AuditLog::record()` field.
3. *"`decimal(15,2)` in production"* — **true**, in the migration and in the measured production DDL
   (`App\Support\Database\GateFProductionSchema`, which carries `docs/GATE-F-VERIFIED-SCHEMA.md` §2
   verbatim). That DDL also carries `UNIQUE KEY uq_store_order_financial_order (order_id)`, so one
   row per order is enforced three ways.

**The measured gap closed:** a delivered, `Unpaid`, `cod` order admitted **540.00** while
`paid_amount` was **0.00**, and neither refund door read `payment_status` anywhere. It is now
refused, with a sentence that names that cause.

**The decision table, and the tension it resolves.** The ruling requires both *"fail closed for an
order with no financial row"* and *"without refusing legitimate refunds on historical ones"*. Those
pull opposite ways, so each shape is decided on its own evidence:

| the ledger row | bound | source reported | why |
|---|---|---|---|
| `paid_amount` > 0 | that figure | `BOUND_PAID_AMOUNT` | the ruling, directly |
| 0, state records a payment (`paid`, `partially_paid`) | `orders.final_price` | `BOUND_ORDER_TOTAL_SILENT` | a recording gap in the writer (GAP-294), not a nil |
| 0, state records no payment | **nothing is refundable** | `BOUND_NOTHING_PAID` | the fail-closed half |
| no row at all | `orders.final_price` | `BOUND_ORDER_TOTAL` | historical — see below |
| the table cannot be read | `orders.final_price` | `BOUND_ORDER_TOTAL` | an unmigrated environment |

**The fallback decision, and the measurement behind it.** "No row" is not a tampering shape:

* the row is written by `OrderObserver::created` → `createForOrder()` and by **nothing else**
  (`grep -rn createForOrder app/` — one call site);
* that observer **swallows its own failure** (P4-F032: a store with no wallet row lost the ledger
  entry permanently, and nothing revisits it);
* the table's migration is dated **2026-11-02** and **backfills nothing**.

So a missing row means *an order older than the table*, or one whose observer threw. Refusing those
would refuse a legitimate refund on a real, paid, historical order — the failure direction the
ruling's own second clause forbids. Measured in the suite: **20 of 20** orders written through the
model get a row (`test_premise_an_order_created_through_the_product_gets_a_financial_row`), so the
no-row shape is not produced by the ordinary path. The fallback is logged and reported through
`bound`, so a rising count is visible rather than silent. **What is NOT measured: how many rows in
the production table are missing. That needs a production read, which this workstream has no access
to, and the number is the one thing that would turn this disposition from "deliberate" into
"quantified".**

**The bound applies to every arm, including the null-permissive fallback** for an order whose lines
record nothing. A bound any shape can walk round is not a bound; the fallback is permissive about
the LINES, not about the money.

**The tax arm's own check still reads `orders.final_price`, deliberately.** It asks "does the order
record a charge this tax could have been part of" — a question about the ORDER — while `paid_amount`
asks how much arrived. Routing both through the payment bound would make a part-paid order withhold
the tax AND clamp the sum, i.e. apply one bound twice.

**One behaviour inverted by this, named rather than buried.** A total that a prior `product_return()`
wrote down is **no longer** the bound (`RefundTaxEntitlementTest::test_a_total_a_prior_return_wrote_down_is_no_longer_the_bound`,
inverted with its old figures quoted). That method writes order columns and credits stock — read for
this change, it contains no wallet, ledger or customer credit of any kind — so the write-down records
returned GOODS, not returned MONEY, and the customer is still owed what they paid. The old bound
refused a legitimate refund of money the platform was holding.

### `J39`-c — the settlement's recomputation drops the tax on a full refund

`RefundAmonut()`'s `Refunded` branch recomputed `grandTotal = lineTotal + delivery_price + tax_price
− coupon_price`. On a whole-order return the tax term is now 0.00, scoped by the ceiling's own
`whole_order_returned`.

**Measured:** the platform pays 540.00 and left `orders.final_price` at **40.00** — exactly delivery
+ tax. After: **20.00**. A PARTIAL refund still recomputes **with** the tax (the customer keeps taxed
goods), asserted.

**What reads `orders.final_price`, found by reading the tree** (`grep -rn "final_price" app/`, then
each hit read):

| reader | what it does with it |
|---|---|
| `Support\Metrics\GrossMerchandiseValue` | `SUM(orders.final_price)` — GMV |
| `Support\Metrics\PlatformAnalyticsFigures` | the same sum across every store, for the operator |
| `Support\Metrics\Metric` | lists it as a money column |
| `Support\Metrics\CustomerLedgerMoney` | customer money figures |
| `Support\TopSellersByRevenue` | credits a category the whole order |
| `Customer::total_spend()` | `->sum('final_price')`, no payment predicate |
| `ActivityLog::totalspend()` | `DB::raw('SUM(final_price) …')` |
| `CustomerDataTable`, `OrderDataTable`, `OrderExport` | printed per customer / per order |
| `CodCollectionService` | the cash a driver is owed |
| `ReportController` | `+= (float) $order->final_price` across the report surface |

Every one of them was counting the tax of an order the platform had refunded in full.

**The SHIPPING half of the residual stays**, by the decision's own wording, and is asserted to stay
(`test_the_shipping_half_of_the_residual_is_left_exactly_as_it_was`) rather than left to be noticed.
**`orders.tax_price` itself is untouched** — P1-INV-15 (C) stopped `product_return()` zeroing it and
the ceiling reads it as the original recorded amount, so dropping the tax from the TOTAL must never
become zeroing the tax.

**Not changed, and stated:** a fully refunded order's total no longer equals
`product_price + delivery + tax − coupon`, so it does not reconcile against its own components.
`OrderTotalReconciler` is called from the PAYMENT paths only (`PaymentService`,
`PaymentVerificationService`, `OrderTaxResolver`, `Api\ApiController`) and from no refund path, so
nothing reconciles it today — and the same was already true of the shipping residual and of the
coupon floor.

### `J39`-d — the three cleanups

1. **The bound compares cents.** Measured over **40,000** consistent synthetic orders — orders whose
   recorded total IS the exact decimal sum of their three components, so every fire is spurious by
   construction — the raw-double comparison fired on **roughly a seventh** of them. **In cents: 0**,
   and that is the load-bearing figure, because it is not a sampling result: such an order's
   components and its total are the same integer number of cents. The percentage is a function of
   the distribution and is quoted as an order of magnitude only — this line said "5,760 (14.40%),
   largest spurious reduction 9.095e-13" from a generator that was not committed, which was `F9`
   of the second independent review; the committed generator and what is and is not a property of
   the distribution are in §4. One such triple is pinned as a case: 499.00 + 19.07 + 19.07 against
   a recorded 537.14.
   `round()` before the integer cast, deliberately: `(int) (0.29 * 100)` is 28, which would make the
   comparison wrong in the money-moving direction.
2. **The clamp applies to a partial return too, and that is deliberate.** The ruling scopes the
   SHIPPING and TAX arms to the whole order; it does not scope the bound, and the bound is on the
   AMOUNT. Documented in `boundedByWhatWasPaid()` and pinned by
   `test_the_bound_applies_to_a_partial_return_too` (goods worth 100.00, paid 50.00 → ceiling 50.00).
3. **`TAX_WITHHELD_UNREADABLE` was dead on the live path, and now is not.** `Order::$casts` carries
   `'tax_price' => 'float'`, so the cast ran before `is_numeric()`: measured on a persisted `Order`,
   `'20.00abc'` **granted 20.00** with `tax_source = orders.tax_price`, while the same bytes through
   a `DB::table()` stdClass — which the test and the MySQL harness pass, and `RefundAmonut()` never
   does — reported `recorded_tax_unreadable`. `recordedTax()` now reads the raw stored attribute for
   a persisted model, which is also the literal reading of *"use the original recorded order
   amounts"*; the docblock's "the whole point" claim is corrected in place rather than deleted.
   Three guards, each for a shape that exists: not a model (the harness's stdClass), not persisted
   (`new Order([...])` has an empty original bag — measured), not loaded (a partial `select()`).
   **The ENGINE statement is unchanged and still true:** on MySQL under `strict => false` the column
   holds a number however it is read, so the branch stays unreachable there — for a reason in the
   database rather than a reason in this class.

---

## 3. Evidence

```bash
# the four refund files this slice owns or inverted
php artisan test tests/Feature/Commerce/RefundSettlementCarriesTheTaxTest.php \
                 tests/Feature/Commerce/RefundTaxEntitlementTest.php \
                 tests/Feature/Commerce/RefundCapBasisTest.php \
                 tests/Feature/Commerce/RefundBelongsToTheOrderTest.php

# the mutations: thirty-five one-change mutations, each applied alone and restored byte-for-byte.
# 32 caught, 3 declared survivors, kept with their argument in the script's own docstring; the
# first of them is what added the seam case and the inclusive rule above. (All three figures here
# were wrong before `F8` of the second independent financial review -- that section quotes them --
# and all three are now asserted against the script by
# `RefundSettlementCarriesTheTaxTest::test_the_documents_quote_the_real_mutation_count`.)
python3 tests/Support/bin/mutate-j39-batch-five.py

# real MariaDB: the bound on a DECIMAL(15,2) beside three DOUBLEs (§J), and the figure (§K)
MYSQL_SOCK=/var/run/mysqld/mysqld.sock php \
  tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php
```

**THE INVARIANT A FINANCIAL REVIEW SHOULD ATTACK FIRST** is asserted over the SETTLED figure and
not only over the ceiling: `test_no_branch_settles_more_than_the_order_records_as_paid` drives a
9,999,999 request through ten rows — one per shape the bound resolves to — and requires the stored
amount to be at most `bound_amount` in cents, plus eight of the ten to still admit a positive refund
so the invariant cannot be met by refusing everything. Mutation 3b (dropping the `min()` in the
completion) reddens it.

Case counts: `RefundSettlementCarriesTheTaxTest` **39**, `RefundTaxEntitlementTest` **23**,
`RefundCapBasisTest` **16**, `RefundBelongsToTheOrderTest` **5**. The first three are now asserted
against the two documents that quote them
(`RefundSettlementCarriesTheTaxTest::test_the_documents_quote_the_real_case_counts`) — the register
and the decision package both said `RefundTaxEntitlementTest` had **19**, and it had 22, three cases
having arrived in a commit that touched neither document.

---

## 4. The clamp incidence, re-measured — AND THE GENERATOR IS NOW COMMITTED

**`F9` OF THE SECOND INDEPENDENT FINANCIAL REVIEW: THE 14.40% HEADLINE WAS NOT REPRODUCIBLE FROM
THIS REPOSITORY.** This section said the generator was *"not committed — it generates no evidence a
test could not"*, and quoted **14.40%** as a measurement. The reviewer's own generator over 40,000
consistent orders returned **16.54%**. Both numbers are right about their own inputs: the percentage
is a function of a distribution that was never stated, so it was a measurement of nothing a reader
could check. The generator is now
`tests/Support/Security/bin/measure-refund-bound-cents-incidence.php`, which states its
distribution and its seed:

```bash
php tests/Support/Security/bin/measure-refund-bound-cents-incidence.php
```

```
orders:            40000  (seed 20261130)
raw-double fires:  5871  (14.68%)
cents fires:       0  (0.00%)
largest spurious reduction: 1.81899e-12
first firing triple: 931.97 + 86.10 + 681.02 against a recorded 1699.09
```

A "consistent" order here is one whose recorded total is exactly the decimal sum of goods, shipping
and tax, so every fire is spurious by construction. **WHAT IS AND IS NOT A PROPERTY OF THE
DISTRIBUTION, which is the whole correction:**

* the **cents figure is 0 and that is not a sampling result** — a consistent order's components and
  its total are the same integer number of cents, so the comparison cannot fire. This is the
  load-bearing figure: it says the clamp's warning, which is that control's only observability,
  stopped carrying a false `cap_basis` into `audit_logs`.
* the **largest spurious reduction moves with the magnitudes drawn**, not with the sample size,
  because it is bounded by the double's own spacing there: 2.27e-13 with goods capped at 999.99,
  1.82e-12 with goods to 9999.99, 9.09e-13 in both earlier generators. What is distribution-free is
  the order of magnitude — a femto-cent, i.e. no money moved either way.
* the **percentage is distribution-dependent and is quoted as an order of magnitude**: three
  independent generators give 14.40%, 16.54% and 14.68%, i.e. **roughly a seventh of consistent
  orders**. A one-decimal figure from any of them is a figure about that generator, and this
  document no longer presents one as a property of the platform.

The triple this script reports first is not the one pinned as a case
(`test_the_bound_does_not_fire_on_a_binary_representation_difference` carries 499.00 + 19.07 + 19.07
against a recorded 537.14, from the original run); both are the same phenomenon and the pinned one
is kept so the case does not move with a seed.

---

## 5. Strings added, and what was left

Eighteen keys, added to **both** `resources/lang/ar.json` (5,418 → 5,436) and
`resources/lang/en.json` (5,453 → 5,471). Both files, because
`TranslationFileIntegrityTest::test_arabic_declares_no_key_english_has_dropped` requires every
Arabic key to have an English sibling and `ArabicInventoryRatchetTest` requires every English key
with no Arabic row to be a payment-gateway brand. `Shipping charged` already existed with an Arabic
value and was reused rather than duplicated.

* **The screen's breakdown (9):** `Refund breakdown`, `Returned goods`, `Tax paid`, `Most that can
  be refunded`, and the four help sentences — one per arm, including the bounded-ceiling arm, because
  the sentence the screen shows has to ask the same question the payout asks.
* **This door's own messages (2):** the tax-was-added sentence and the nothing-recorded-as-paid
  refusal — both introduced by this slice.
* **The sentences those two are concatenated with (7):** `Refund Amount successfully!`, the
  approved-not-settled sentence, and all five capped-message arms. The original work disclosed that
  none of the five had an Arabic entry and deliberately left them; they are translated here because
  the message is **concatenated**, so leaving them would show an Arabic merchant half a sentence in
  each language — a worse outcome than either consistent state.

**Left untranslated, deliberately, and named so the next person does not have to find it:** the
three other refusal sentences on this door — `This refund request records no returned goods with any
value…`, `This order's total is not a positive amount…`, `This order has no recorded total…` and
`A refund amount must be a positive number no greater than the order total.` The last of those
carries wording `J39` has made stale (the ceiling is no longer the order total), and rewording a
merchant-facing financial refusal the owner has not ruled on is content work, not this slice's.
`RefusalReasonsAreTranslatedTest` covers one file's refusals and could be extended to this door, but
its regex reads `__('…')` literals and these sentences are arguments to `refundDenied()`, so it
would need a different shape — stated, not done.

**One message arm was split rather than translated as it stood.** `BASIS_AMOUNT_PAID` said *"reduced
to the total recorded for this order"*, which `J39`-b makes false whenever the bound is
`paid_amount`. The original sentence is kept for the historical fallback it is still true for, and a
second arm names what was paid.

**THE SECOND INDEPENDENT FINANCIAL REVIEW CHANGED THIS SET: four keys added, one REMOVED (ar.json
5,436 → 5,439; en.json 5,471 → 5,474).** `F1` split the breakdown's hint chain, because the clamp
and the tax turned out to be independent facts rather than one arm:

* ADDED, with Arabic values: *"This order records neither a total nor a payment amount…"* (`F3`'s
  nil cause, whose remedy differs from the other one's), *"The tax on this order is already inside
  the item prices…"* (the inclusive explanation, which the old chain gave as "the refund is limited
  to what was paid"), *"This order's goods, shipping and tax do not add up to the amount it records
  as charged…"* (the third charge shape), and *"The amount is also limited to what this order
  records as paid."* — now a SECOND sentence rather than an arm, so a couponed order is told both
  facts.
* REMOVED from both files: *"The goods, shipping and tax together come to more than this order
  records as paid, so the refund is limited to what was paid and no tax is added."* Its second
  clause was the `F1` defect stated to the merchant. It is deleted rather than left in the
  catalogue, because a wrong sentence that is still a key is a sentence somebody reuses.
* `F3`'s new refusal at the door adds **no** string: it joins the arm whose two existing sentences
  are already true for it, which is also the arm this section records as deliberately untranslated.
  So the untranslated set above is unchanged in size and in membership.

**AND THE SECOND PASS EMPTIED THE "LEFT UNTRANSLATED" SET, WHICH THIS SECTION ARGUED AGAINST DOING.**
Four keys added to both files (`ar.json` 5,439 → 5,443; `en.json` 5,474 → 5,478): `F7`'s replacement
sentence, plus the three refusals the paragraph above named and left.

The argument for leaving them was that *"rewording a merchant-facing financial refusal the owner has
not ruled on is content work"*. That argument is sound for REWORDING and it does not reach
TRANSLATING — and the two had been conflated, which is how three sentences on a live merchant path
came to render **English on an Arabic merchant's screen**. The posture had also stopped being the
project's own: this very section records translating all five capped-message arms rather than leaving
them half in each language, and `J39`-b's refusal sits beside these three with an Arabic value. So
five sentences on one branch were translated and three were not, for no reason that survives being
written down.

**NO RATCHET COULD HAVE FOUND THEM**, which is the part worth keeping. `ArabicInventoryRatchetTest`
compares `en.json` against `ar.json` and requires every English key with no Arabic row to be a
payment-gateway brand — and these three were in **NEITHER FILE**, so they were invisible to it.
`__()` falls back to the key, so the English prints and nothing fails. The gap is between the CODE
and `en.json`, and no census covers that for this door; the shape
`RefusalReasonsAreTranslatedTest` would need is still the one this section describes (its regex
reads `__('…')` literals, while these are arguments to `refundDenied()`) and is still not done.

`F7`'s own sentence is the one the owner has not ruled on, and it is NOT reworded on anyone's
authority: its false clause is corrected to name a figure the screen already shows, which §7 argues
is an honesty correction rather than a content decision. `'Refund request not found.'` stays
untranslated and out of this set: it is a generic not-found message shared with three other doors
rather than a financial sentence.

---

## 6. What this slice does not do

* **No gateway refund.** `hasGatewayRefundDriver()` is still a hard-coded `false` for every type, so
  an online payment still resolves to `Accept` — approved, not settled — and no money leaves this
  server. The completed figure is recorded for those too, so that a driver, when one is written,
  pays what the customer is owed rather than a figure short by the tax.
* **No production read.** How many live orders have no `store_order_financials` row is the one
  figure that would quantify §2's fallback, and it needs the operator.
* **No proration.** There is still no per-line tax figure in either cart's `product_list` (read key
  by key, asserted), so a partial return cannot be given a share of the tax and is given none.
* **No change to `shiping_deduct`.** Whether the delivery charge joins a refund stays the merchant's
  decision (`J1`); the server adds the tax and not the shipping.
* **No contrast or RTL harness was run on the new breakdown block**, and that is a judgement rather
  than an omission by accident: the block introduces NO new colour, no inline style and no new CSS
  rule — it is a `table.ss-table` with `th`/`td` and the design system's own `.ss-field__hint`, both
  already pinned on other surfaces — and the Arabic rendering IS asserted
  (`test_the_refund_screen_shows_the_tax_it_will_pay_out_in_arabic`, which also asserts the English
  string does NOT render beside it). What was not done is a browser measurement of this screen.
* **`updateFinalPrice()` still echoes the merchant's figure**, so the cell and the payout differ by
  the tax until the merchant reads the breakdown — see §2 for why that is preferred to losing the
  audit trail of the completion.
* **The one arm of `amountActuallyPaid()` that no test reaches** is the missing-TABLE `catch`:
  `RefreshDatabase` always creates `store_order_financials`, so it is observable only where the
  GATE F migration has not run. The absent-ROW shapes are driven (suite and §J of the harness); the
  absent-TABLE arm is reasoned, logged at `critical`, and stated here rather than claimed as tested.
* **The further independent financial review the owner required has not happened.** `J39` is
  PARTIALLY IMPLEMENTED until it does.

---

## 7. The SECOND independent financial review of `bcb23ad2e`, and what was done about it

The owner required a further independent financial review of the new figure before integration. It
returned **DO NOT INTEGRATE**, with twelve findings. Its verdict, verbatim: *"F1 means a full refund
still does not include the tax actually paid on any order carrying a coupon smaller than its tax,
which is the same class of miss as the one this slice was written to correct, and F2 and F3 leave the
'never more than actually paid' bound respectively currency-blind and unenforced for the one
population it was written for."*

Every finding below was **reproduced as a failing test before anything was changed**, and each fix
was then reverted by the mutation harness to confirm the test reddens again. Figures are measured,
before and after.

### F1 — BLOCKING, FIXED. A coupon smaller than the recorded tax lost `tax − coupon` on every full refund

The completion was gated on `! $entitlement['paid_ceiling_applied']`, which is
`cents(goods + shipping + tax) > cents(paid_amount)` — **true for ANY couponed order**, because the
order's lines are stored pre-coupon. Measured through the screen's own posted figure (the rendered
cell plus `delivered_charge`, i.e. 520.00) on the canonical 500.00 / 20.00 / 20.00 order:

| coupon | charged & paid | ceiling | clamp | payout BEFORE | payout AFTER | was short by |
|---|---|---|---|---|---|---|
| 0.00 | 540.00 | 540.00 | false | 540.00 | 540.00 | 0.00 |
| 1.00 | 539.00 | 539.00 | true | **520.00** | 539.00 | 19.00 |
| 5.00 | 535.00 | 535.00 | true | **520.00** | 535.00 | 15.00 |
| 15.00 | 525.00 | 525.00 | true | **520.00** | 525.00 | 5.00 |
| 20.00 | 520.00 | 520.00 | true | 520.00 | 520.00 | 0.00 |
| 50.00 | 490.00 | 490.00 | true | 490.00 | 490.00 | 0.00 |

`capped` was `false` on the rows that lost money and the reply was the bare *"Refund Amount
successfully!"*, so nothing told the merchant — and the view has zero editable `refund_amount`
inputs, so no merchant could have posted a larger figure. The slice's only couponed case used
coupon = 50.00, the one region where the clamp lands on the right answer.

**The gate's intent was right and its signature was wrong.** `RefundIntegrityService::
howTheTaxWasCharged()` now answers the one question the completion needs, from the order's own
recorded figures and in cents:

    excess := (goods + shipping + tax) − final_price = coupon + (inclusive ? tax : 0)

    excess <= 0                       -> CHARGE_TAX_ON_TOP            complete
    excess == coupon                  -> CHARGE_TAX_ON_TOP            complete
    excess == coupon + tax            -> CHARGE_TAX_INSIDE_THE_LINES  withhold
    anything else                     -> CHARGE_NOT_DECOMPOSABLE      withhold

**THE REVIEW ASKED FOR A THIRD SHAPE THAT COLLIDES WITH THE DISCRIMINATOR, AND THERE IS ONE.** An
order whose `final_price` a PRIOR SETTLED REFUND has already written down has an excess equal to the
write-down, matching neither expression, so it answers `CHARGE_NOT_DECOMPOSABLE` and the completion
is withheld — the conservative direction, and the same answer the old clamp gave. It is asserted
rather than hidden (`test_the_charge_shape_separates_inclusive_pricing_from_a_coupon`, seven rows).
**The near-collision the lead would have hit is the coupon that EQUALS the tax**, which satisfies
both expressions: the coupon arm is therefore tested first, and that row is in the table. A
write-down that happens to equal the tax exactly would read as inclusive and withhold — conservative
— and one of exactly zero is no write-down at all.

The screen carried the same wrong signature (`show()` computed `includes_tax` as
`tax > 0 && ! paid_ceiling_applied`) and is corrected with it, so the hint and the payout still
cannot disagree. The hint's old *"the refund is limited to what was paid and no tax is added"* arm is
**removed, not reworded**, and its string deleted from both language files: the clamp and the tax are
independent facts and one sentence asserting both was wrong about the second.

A withheld completion now logs on its own account — `info` for the ordinary inclusive case,
`warning` for `CHARGE_NOT_DECOMPOSABLE` — because the clamp's line no longer coincides with it.

### F2 — BLOCKING, FIXED. The bound was currency-blind, and newly so

`StoreCurrencyConversionService::convertStoreCurrentValues()`, reached from the merchant's own
Settings screen via `StoreCurrencyChange::apply()`, rewrites `orders.product_json` line prices,
`delivery_price`, `tax_price`, `coupon_price`, `return_price`, `final_price` and
`orders.currency_code` for every `payment_type = 'cod'`, `delivered_status = 0` order, and touches
`store_order_financials` not at all. Driven through the real service, measured:

```
order converted to SYP:  goods 6,500,000 / shipping 260,000 / tax 260,000, charged 7,020,000
ledger row untouched:    currency_code USD, paid_amount 540.00

BEFORE  bound=store_order_financials.paid_amount  limit=540.00  clamped=true  settles 540.00
AFTER   bound=orders.final_price_ledger_in_another_currency  limit=7,020,000  clamped=false
        posting the goods alone settles 6,760,000; with the shipping, 7,020,000
```

A **7,019,460.00** shortfall on a refund that was fully owed, with the merchant told *"The amount was
reduced to what this order records as paid, which is the most that can be refunded."* Before `J39`-b
the bound was `orders.final_price`, in the same denomination as the components, so this arrived with
the bound. **The error is a ratio, not an amount.**

**Not converted, deliberately:** converting would read `CurrencyRate` — the store's CURRENT rates —
which the ruling excludes in terms, and would put a rate multiplication on a refund path with no
rate history. A figure in another denomination is simply not a bound for this ceiling, so the
historical bound in the right denomination applies and the disagreement is logged at `critical`.

**The residual, stated:** the two writers derive the code from different fallback chains
(`OrderCurrencyStamp::codeFor()` is `defult_currancy ?? currency ?? 'USD'`; `createForOrder()` is
`defult_currancy ?? $wallet->currency_code ?? 'USD'`), so a store with no `defult_currancy` setting
and a wallet in another currency disagrees with no conversion having happened and takes the looser
historical bound. It is logged at `critical` on every such refund. The asymmetry is deliberate: a
spurious mismatch costs one step of tightness, a missed real one costs an exchange rate.

### F3 — BLOCKING, FIXED. "Never more than actually paid" was unenforced for the population the arm exists for

`boundedByWhatWasPaid()`'s guard was `$bound > 0`, so a bound of 0.00 from a NON-nil source applied
nothing. Measured on real MariaDB and in the suite:

```
BEFORE  ledger=paid  paid=0.00  final_price=NULL  -> bound_amount=0.00  limit=520.00
                                                     request 9,999,999 SETTLES 520.00
        ledger=paid  paid=0.00  final_price=''    -> SETTLES 520.00
        ledger=paid  paid=0.00  final_price=0     -> SETTLES 520.00

AFTER   all three -> basis=no_recorded_amount_to_bound_by  limit=0.00  SETTLES 0.00
        the door answers 422 "This order has no recorded total, so a refund cannot be checked
        against it. The order total has to be recorded before a refund amount can be entered."
```

The population is produced by the exact writer the arm exists to accommodate: `createForOrder()`
sets `paid_amount = (float) ($order->final_price ?? 0)`, so an order created `Paid` with no recorded
total gets `paid` / `0.00` by construction, and `GAP-294` records that NULL-`final_price` orders
exist. With 9,000.00 of goods on the lines it settled 9,020.00 against a ledger recording 0.00, and
because the payment type is offline `resolveRefundStatus()` returns `Refunded`: the merchant hands
the cash back and `OrderEntitlementReversal::amountToReverse()` falls back to `paid_amount = 0.00`,
so the wallet is debited 0.00 and nothing in the books records the outflow.

**The headline invariant test excluded this row by construction and its own `else` branch message
said so.** That row is now in the table (eleven shapes, nine of which must still admit a positive
refund) and it was the first failing test written for this pass.

**Refusing is not a new money rule:** before `J39` existed `RefundAmonut()` passed
`$order->final_price` as the ceiling, so an order with no recorded total was already refused.
`J39`'s goods-based ceiling made it payable. `BASIS_NO_RECORDED_AMOUNT` is kept separate from
`BASIS_NOTHING_PAID` because the remedies differ — record the TOTAL, not the PAYMENT — which is
GAP-316's rule, and it joins the arm whose two existing sentences are already true for it rather
than growing a sixth string.

### F4 — SETTLED BY EXECUTION: REAL, AND FIXED

The review verified each link by reading and executed only the `isSettled` step. All six links are
now driven end to end in one Feature test. Measured before the fix:

```
step 2  the owning customer's POST api/{slug}/product-return
        -> return_price > 0, final_price 540.00 -> 240.00, delivered_status still 1
step 4  the panel door's payment flip answers {"status":"success"}, and
        markFinancialAsPaid() returns before writing: paid_amount 0.00, ledger state unpaid
step 6  bound=store_order_financials.nothing_paid  bound_amount=0  basis=nothing_recorded_as_paid
        limit=0  HTTP 422 "Nothing has been recorded as paid on this order, so there is nothing
        to refund. Record the payment against the order first."
```

— advice the platform will not honour, because recording the payment re-enters the same refused
credit for as long as `return_price` is positive. **It is new:** before `J39`-b the bound was
`orders.final_price`, which this chain writes down but leaves positive.

**The fix is the decision table's own existing arm with one more row.** That table already treats
"the LEDGER states a payment but records no amount" as a recording gap and bounds it by
`orders.final_price`. This is the same disagreement with the other record naming the payment: the
ORDER says `Paid`, the ledger has no figure. After the fix the bound is
`orders.final_price_order_records_the_payment` at 240.00 and the remaining 200.00 of goods is
refundable.

**It does not reopen the gap `J39`-b closed** — that order is `Unpaid` on `orders.payment_status`
too, and `test_f4_does_not_reopen_the_unpaid_order_the_bound_was_written_for` drives exactly it.
The order column is free text several doors write, so it is read through the ledger writer's own
vocabulary and a test asserts the two agree on every spelling
(`test_premise_the_order_payment_vocabulary_matches_the_ledger_writer`).

**The root cause is left alone and named:** `markFinancialAsPaid()` refuses a settled order because
`J20` withholds the WALLET CREDIT, not because it means to decline to record what arrived. Widening
that refusal's scope would be editing a `J20` ruling on the credit path, which is not this
correction's to make.

### F8 — FIXED. The mutation count disagreed in three places

The review executed the script and got **16 mutations, 14 CAUGHT, 2 SURVIVED**. The completion
document said *"fifteen one-change reverts … 13 caught"*; the script's docstring said *"Eleven
one-change mutations"*. The script now holds **35**, answers **32 caught, 3 declared survivors** (28 and 26 after the
first pass; `F7` and `F10` added three more, and `J49-A` of 2026-12-03 added three for the tax
share, its cap and the basis -- all three CAUGHT, one of them only after a surviving first filter
sent it to a seam-level input the ceiling does not mask. The THIRD survivor is mutation 3, which
was CAUGHT until `J49-A` made it harmless: a zero amount now pro-rates to a zero share, so
deleting `$amount > 0` no longer turns a refusal into a tax-sized payout),
and all three figures are asserted against the script itself by
`RefundSettlementCarriesTheTaxTest::test_the_documents_quote_the_real_mutation_count` — the rule
commit `1b26ac5c2` was written to enforce.

### F9 — FIXED. The headline is reproducible, and the old one no longer stands as a claim anywhere

The generator is committed. See §4 for what is and is not a property of the distribution.

**THE SECOND HALF, DONE ON A SECOND PASS: committing the generator corrected §4 and left the
unreproducible figure standing as a measurement in four other places** — this document's own §2,
`RefundIntegrityService::boundedByWhatWasPaid()`'s docblock, §D of
`RefundSettlementCarriesTheTaxTest`, and §K of the MySQL harness, plus `(d)` of the owner decision
package and the gap register row. A figure corrected in the document that explains it and left in
the code that implements it is still an unreproducible figure; all of them now quote the committed
generator (14.68% / 0 / 1.81899e-12 at seed 20261130) or the order of magnitude, with the old one
kept as the record of having been wrong.

**AND IT IS RATCHETED, which is `F8`'s rule with a different number.**
`RefundSettlementCarriesTheTaxTest::test_the_documents_quote_the_committed_incidence_generator`
asserts that the generator still declares the 40,000/20261130 defaults the figures were drawn at,
that all five quoting files name the script and its figure, and that none of them presents the
one-decimal figure as a claim. **Its first run failed on its own source**, because a needle written
as one literal is found in the assertion that looks for it; the needles are assembled from pieces
and the docblock deliberately does not spell them out. Revert-proved: putting the old figure back in
the service docblock reddens it (1 failed, 6 assertions), restoring it passes (26 assertions).

### F11 — FIXED. `round($amount, 2)` made the payout exceed the ceiling its own audit row recorded

Measured: components 100.125 + 5.005 + 5.005 = 110.135, `paid_amount` 110.14, a posted 105.13 stored
**110.14** while `cap_limit` in the `refund.settled` audit row read **110.13499999999999**. The
invariant survived; the audit row did not, and a row saying a payout exceeded its own ceiling is
unusable as the evidence it exists to be. Every ceiling now leaves `boundedByWhatWasPaid()` through
`centAligned()`, which is the same `cents()` helper the bound's comparison uses — one notion of
cents, not a second one. After: `cap_limit` 110.14, payout 110.14.

**The cost, named:** a three-decimal currency (KWD, BHD, OMR, TND) has its ceiling quantised to two
places, exactly as `round($amount, 2)` already quantised its payout. Honouring a real minor unit
needs a per-currency figure `currency_rates` does not carry (it has `currency_code`,
`currency_name`, `symbol`, `rate_per_usd`, `is_active` and nothing about precision), so that is
recorded and not invented.

### F7 — FIXED on a second pass. The refusal still named the order total as the bound

The review listed *"one stale, wrong, untranslated refusal on a live path"* and did not name it. It
is the sentence `RefundAmonut()` ends its zero-amount branch on:

    'A refund amount must be a positive number no greater than the order total.'

Both halves were true when written — that method passed `$order->final_price` as the ceiling — and
`J39` replaced the ceiling with the returned lines' value, plus shipping and tax on a whole-order
return, bounded by what was paid. So on every PARTIAL return the sentence quoted a figure that is
not the limit. Measured through the real handler:

```
one unit of three back, worth 100.00, on an order recorded at 320.00 and paid in full
  ceiling (basis returned_goods) 100.00
  posted '0' -> HTTP 422 "A refund amount must be a positive number no greater than the order total."
```

A merchant reading that tries 320.00, then 200.00, and is refused identically — **GAP-316, the
defect this whole branch was rewritten for, one sentence further down.** The clause now reads *"and
no greater than the refundable amount shown for this order"*, pointing at the figure the screen
already renders from `$refundEntitlement['limit']`.

**WHAT IS NOT CHANGED, deliberately:** the refusal, the 422, the ceiling, and the fact that a
signed, empty or non-numeric request collapses to 0.00 and is refused. `AMOUNT_WORDING` — the
assertion the file's two existing controls make — is still `'must be a positive number'`, so this is
demonstrably a change to the clause and not to the cause. **No figure is interpolated:** printing
the ceiling needs `currency_format_with_sym()` and a store id this path does not have in hand, and
would make the sentence untranslatable as one key.

**AND IT IS TRANSLATED**, which is the other half of the review's "untranslated": the old string had
no entry in either language file, the replacement has one in both (`en.json` 5,474 → 5,475,
`ar.json` 5,439 → 5,440). Pinned by
`RefundRefusalNamesTheCauseTest::test_a_refusal_on_a_partial_return_does_not_name_the_order_total_as_the_bound`
and mutation-proved (24, CAUGHT). **The reproduction's own first draft failed for the wrong reason:**
it wrote `product_json` with `DB::table('orders')->update()`, and `Order` is `Cachable`, so
`Order::find()` served the pre-write row and the premise read `basis = order_total` / `limit =
320.00`. Written through Eloquent it reproduces. Exactly CLAUDE.md's model-caching trap.

### The findings left, with a disposition each

* **F5 — the unpaid-refusal blast radius is a POPULATION, not a gap, and this document should not
  have framed it as "the measured gap closed".** COD orders are created `Pending` by owner decision
  **D-06** and `paid_amount` becomes positive only when a human flips `orders.payment_status`, so
  `J39`-b's refusal applies to every COD order on the platform that nobody has marked paid — not to
  an edge case. §2's wording is left as the record of what was decided, and this is the correction:
  the population is the merchant's own workflow, and the remedy (record the payment) is one the
  merchant can reach. **Not changed, because changing it is a money rule** — admitting a refund on
  an order the platform records as unpaid is precisely what the ruling forbids.
* **F6 / F6b — merchant-facing, NOT FIXED, named. F7 IS FIXED; see above.** (a) a ceiling the
  screen cannot reach: the breakdown's "most that can be refunded" can exceed what the cell will
  post, because `updateFinalPrice()` echoes the merchant's own arithmetic — §2 states why that is
  preferred to losing the audit trail of the completion. (b) two hints that name the wrong cause in
  shapes this pass did not touch. Both are copy and disclosure rather than figures, and a
  merchant-facing financial sentence is a content decision; they are listed here so the next pass
  does not rediscover them. **The third item is `F7` and it was not a content decision**, which is
  why it moved out of this bullet: it was a sentence making a FALSE statement about the ceiling.
* **F10 — `cappedRefundAmount()` still compares raw doubles, and the arithmetic is still not
  changed. THE DISPOSITION IS THE SAME AND IT IS NOW EVIDENCE RATHER THAN JUDGEMENT.** The ceiling
  it is handed is cent-aligned (`F11`), which removes the side of the comparison a tail could come
  from; the request side is a string the client posts, normalised by `preg_replace('/[^0-9.]/', '')`
  and read by `strtod`. Both are correctly rounded, so for any two-decimal figure they produce the
  same double and the comparison cannot fire spuriously; more precision than that is a real excess
  and capping it is correct. Changing a live money primitive on an unreachable shape is churn a
  money path does not need — **but "unreachable" was a claim about the code and nothing checked it.**
  `test_f10_the_only_live_caller_of_the_cap_hands_it_a_cent_aligned_ceiling` now pins the two facts
  it rests on: **exactly one application caller** (census over `app/`, keyed on the call — keyed on
  the spelling it matches three docblocks in `OrderRefundController` that merely discuss the
  method), and **every ceiling cent-aligned on every exit**. A second caller fails it, which is the
  one thing that would reopen the question.
  **ITS FIRST VERSION MEASURED THE WRONG THING AND THE MUTATION HARNESS SAID SO.** It drove four
  order shapes and mutation 22 — `centAligned()` removed from the UNCLAMPED exit — **SURVIVED all
  four**, because every shape was clamped and so left `boundedByWhatWasPaid()` by the clamp's exit:
  the case was measuring the clamp again. A tail-carrying component sum BELOW the bound separates
  them (500.00 + 19.07 + 19.07 is 538.14000000000010 as a double against a 600.00 bound), and the
  case now asserts that such a shape was reached rather than trusting the arithmetic. Both
  mutations are CAUGHT and both are on the permanent roster.
* **F12 — the completion's log line is `info`, outside the observability inventory. NOT FIXED,
  named.** `SecurityLogInventoryTest` covers `critical` and `warning` only, by that file's own
  design, so an `info` line cannot be inventoried without widening the inventory. The two lines this
  pass added that DO belong there — the `F2` currency `critical` and the `F3` / `F4` / withheld-
  completion `warning`s — are inventoried. The completion's own `info` stays `info`, because a
  correctly completed refund is not a warning; the figure it reports is in the audit row, which is
  the durable record.
  **VERIFIED RATHER THAN ASSERTED on the second pass:** `SecurityLogInventoryTest::LEVELS` is
  literally `['critical', 'warning']`, so the census cannot see an `info` line at all — widening it
  is a change to that file's design and not to this slice. The claim that the new `critical` and
  `warning` lines ARE inventoried is held in BOTH directions by
  `test_the_observability_inventory_matches_the_source` (6 passed, 28 assertions), which fails on an
  undocumented source line AND on an inventory row with no source line.
  **AND IT FOUND SOMETHING THIS SLICE HAD TO FIX:** that inventory is keyed on `file:LINE`, so the
  docblock corrections `F9` required shifted **13 rows** out of alignment — 12 in
  `RefundIntegrityService` and one in `OrderRefundController` — and the census failed. They are
  re-derived from source, not adjusted by the offset. **This is a standing fragility worth naming
  for whoever owns that file:** any comment added anywhere in `app/` above a `critical` or `warning`
  call breaks a census that is otherwise unrelated to the change, which is the opposite of
  CLAUDE.md's "cite a METHOD, never a line number". Not changed here — re-keying the inventory is
  that file's decision and touches 480-odd rows.

---

## 8. The MANDATORY AUTHORIZATION REVIEW of `wk/money`, and its three findings

The project requires the `tenant-authz-reviewer` pass before committing any change to
authorization, tenancy, a route's middleware, an order, a payment, or a handler that reads an id
from request input. This slice is all six. The review returned **three findings, none blocking**,
and the coordinator independently verified each against the integration base `dfbe6b9c0` before
any of it was written. Every fix below was reproduced as a failing test first and then
mutation-proved.

**THE MUTATIONS ARE COMMITTED, NOT A SCRATCH FILE** — `F9`'s lesson, applied before anyone asked:
`tests/Support/bin/mutate-j39-authz-review.py` holds **twenty-seven** one-change mutations, **26
CAUGHT and one DECLARED SURVIVOR**, each applied alone and reverted byte-for-byte. (Twenty of them
are the authorization review's; §9 adds seven for the third financial review's conditions, including
**the one that matters most in the file** — `P1` applies the reviewer's own suggested gate for
`GAP-398`(A) and the pin reddens, which is what pinning an open owner decision is for.) The survivor is an
**attribution control** that must survive; see the cross-store observation at the end of this
section. Run it with `python3 -I tests/Support/bin/mutate-j39-authz-review.py`. Its docstring said
*"nineteen … 18 CAUGHT"* against a list of twenty on its first run — `F8` repeating inside the file
written to record `F8` — so the count is now asserted against the script's own mutation list by
`RefundSettlementCarriesTheTaxTest::test_the_authorization_review_script_quotes_its_real_mutation_count`,
itself mutation-proved in three directions (the wrong count restated, a mutation removed without
telling the docstring, and the survivor un-declared).

### FIX 1 — `OrderRefundController::show()` had no permission check, and this slice put the new money figures into it

`canManageRefunds()` guards `index()` and all five mutators — `updateRefundStatus()`,
`CancelRefundStatus()`, `RefundStock()`, `updateFinalPrice()`, `RefundAmonut()` — and did **not**
guard `show()`. **The asymmetry is PRE-EXISTING**, confirmed on `dfbe6b9c0`, and `index()`'s own
docblock describes it. What this slice introduced is what the gap discloses: the refund-entitlement
breakdown — returned goods, shipping charged, tax paid, "most that can be refunded" and the
nil-cause flags — is the merchant's payout, and it was readable by a principal refused every door
that could act on it.

**NOT CROSS-TENANT, WHICH IS WHY IT IS LOW.** The ownership predicate lives in
`OrderDocumentAccessGuard::TARGETS` (`refund-request/{refund_request}`) and already refuses another
store's order with `abort(403)`. The principal this admitted, and now refuses, is staff of *this*
store holding `Manage Order` but not `Manage Order Refund Request`. No write, no money moves.

The guard is `canManageRefunds()` itself and not a copy of its two limbs — the reason `index()`'s
own note gives, and it makes the check operator-first by construction, which matters because there
is no super-admin bypass in this application. It sits **before** the `try`, deliberately: inside
it, a future edit that raised rather than returned would be swallowed by the catch-all and reach
the merchant as *"Something Went wrong."* — a refusal indistinguishable from a bug.

**THE TEST SHAPE IS THE `GAP-307` TRAP INVERTED, AND THE REVIEW CAUGHT THAT TOO.** CLAUDE.md's rule
is that a handler check behind an `abort()`ing middleware is invisible to an HTTP test. The inverse
applies here: every other case in `RefundSettlementCarriesTheTaxTest` drives
`(new OrderRefundController())->show(...)` **directly**, which cannot see a permission check either
way, while the route's ownership control is in the middleware. So the direct cases prove the
FIGURES and prove nothing about who may see them.
`test_the_refund_screen_refuses_a_principal_without_the_refund_permission` therefore drives
`GET /refund-request/{enc}` over the real route, with a **positive control on the same principal
shape** holding the permission — without it, a refusal would be the same observation whether the
guard or the handler produced it — and keys the refusal on the **reason** (`Permission denied.`),
because `show()`'s catch-all and a missing row both redirect as well.

Mutations, all CAUGHT: the guard removed entirely (the pre-fix state); weakened to
`! auth()->check()`; and present but with its `return` dropped so the refusal falls through.

### FIX 2 — `canManageRefunds()` tested operator status with a raw `===`, and the failure direction is REFUSAL

It read `$user->type === UserPolicy::PLATFORM_ADMIN`, a case- and space-sensitive comparison.
`UserPolicy::isOperator()` normalises with `strtolower(rtrim($type, ' '))` — rtrim of SPACE only,
matching MySQL's PAD SPACE — and `StoreScope::isSuperAdmin()` with `strtolower(trim())`.
`UserPolicy`'s own note records the trap and three sibling methods corrected for it:
`utf8mb4_unicode_ci` treats `'Super Admin'` and `'super admin '` as EQUAL to that literal while
PHP's `===` does not. **Pre-existing.**

**THE CONSEQUENCE IS THE INVERSE OF A HOLE AND WORSE FOR BEING INVISIBLE.** Such a row fails the
literal, then fails `isAbleTo('Manage Order Refund Request')` — Laratrust's `permissions_as_gates`
is false and there is no super-admin bypass — so it is refused `index()`, `show()` and all five
mutators. Meanwhile `StoreScope` DOES recognise that row and gives it unscoped reads: the operator
sees every store's refunds and can action none of them. That is `P4-F089`, the defect
`canManageRefunds()` was written to fix, surviving in the spelling of a comparison.

It is now `UserPolicy::isOperator($user)`. A loosening, and only for the operator: it admits a row
the database already treats as the platform admin and nobody else; the permission limb is
untouched and the operator-first ordering is unchanged.

`test_the_operator_is_not_locked_out_by_the_spelling_of_their_type` drives **both** spellings the
policy accepts over the real route — `'Super Admin'` is the CASE half, `'super admin '` the
PAD-SPACE half — because a fix that lower-cased without trimming passes one and fails the other. A
tab is deliberately NOT driven: `isOperator()` rtrims space only, on purpose, because MySQL ignores
a trailing space and not a tab, so admitting a tab would be looser than the database.

Mutations, all CAUGHT: the raw `===` restored; `strtolower()` without `trim()`;
`trim()` without `strtolower()`; and the operator limb dropped altogether.

### FIX 3 — `RefundPolicy`'s class docblock stated a money premise the code refutes

It argued that honouring a switched-off `shiping_deduct` raises `orders.final_price` *"and
`final_price` is the figure `OrderEntitlementReversal::reverse()` then takes back off the merchant's
entitlement"*, and classified the toggle as an owner money decision on that basis.

**The second half is false, measured by reading the file.**
`OrderEntitlementReversal::amountToReverse()` takes the `order_paid` **wallet transaction** amount
(`store_wallet_transactions`, `reference_type = 'order'`, `type = 'order_paid'`,
`status = 'completed'`, latest id) and falls back to `store_order_financials.paid_amount`. The ONLY
occurrence of `final_price` anywhere in that file is a payload field in the `Log::critical` inside
`reverseOrLog()`'s `catch`. So the wallet debit is computed from what was COLLECTED and this flag
cannot move it.

What the flag therefore moves is a **revenue and metrics** figure and not a payout — the same
`orders.final_price` readers `J39`-c found were being fed the tax of a fully refunded order. The
same client-supplied flag (`$request->isTrendingChecked == 'true'`, which zeroes `delivery_price`
before `J39`-c's recomputation reads it) is thus the **benign** direction, which is why this is a
finding against the DOCUMENTATION and not against the code.

**THE DEFERRAL STANDS, ON THE CORRECTED PREMISE.** Changing what a client-supplied flag does to a
recorded order total is still a money-policy change and still the owner's. But read as originally
stated it looked like it could pay a merchant **less than they were owed**, which it cannot — and
**an owner deferral resting on a false premise is a decision nobody can take properly.**

`test_premise_the_entitlement_reversal_amount_does_not_come_from_the_order_total` pins it, keyed on
`amountToReverse()`'s own body rather than on the file, because the file legitimately contains the
string in that log payload: a whole-file absence assertion would be the "a census is satisfied by
prose about the thing it measures" trap CLAUDE.md records eight times, here with a log field as the
prose. The window is brace-matched, so it cannot silently stop covering the method as it grows, and
the two figures the method DOES read are asserted as well — an absence census alone is satisfied by
an empty method.

Mutations: restoring the false premise to the docblock — CAUGHT; the fallback really reading
`orders.final_price` — CAUGHT; `amountToReverse()` renamed so the census covers nothing — CAUGHT;
the `order_paid` transaction type changed — CAUGHT. **One mutation was withdrawn as meaningless
rather than recorded as a survivor:** `'order_paid' /* final_price */` hid the needle in a comment,
which `sourceWithoutComments()` strips by design, so it tested the harness and not the code.

### The reviewer's nit, which was real in BOTH directions at once

`RefundBelongsToTheOrderTest::methodBody()` took a fixed `substr($source, $at, 6000)` window.
Measured on `OrderRefundController` with comments stripped: `CancelRefundStatus` is **4,580**
characters, so the window **overruns** its closing brace by 1,420 and covers `restorationPlan()`;
`RefundStock` is **9,604** and `RefundAmonut` **9,325**, so it **truncates** them by 3,604 and
3,325; and `show()` overruns by 1,102 into `updateStatus()`. Neither direction is a false pass
today — the spill happens to carry no occurrence of the anchor string — **and that is why it was
worth fixing**: the helper was right by luck, about a controller this slice grew by 286 lines.

The window is now brace-matched and
`test_premise_the_method_window_is_bounded_by_the_method` asserts both directions, because a fix
for one is not a fix for the other: a window widened to 12,000 stops truncating and overruns
further. Both mutations CAUGHT — the 6,000 window restored, and the plausible wrong fix of widening
it.

### The review's two coverage observations, and what each turned out to be

* **`show()`'s cross-tenant order read fails closed only by accident. NOT FIXED, recorded.**
  `Order::order_detail($id)` carries no store predicate; the request is refused by
  `OrderDocumentAccessGuard` before the handler runs, and if that guard were ever bypassed the
  method would die on a null dereference inside its own catch-all. The new entitlement block does
  not rely on that accident, and changing the read is a change to a shared order accessor rather
  than to this slice.
* **No case posted another store's REAL refund id at `refund-amount/{id}`. ADDED — and the obvious
  version of it proved nothing.** The first fixture (store B's refund against store B's order) was
  **mutation-REFUTED**: dropping the tenant predicate from `findRefundInCurrentStore()` left it
  passing, and so did dropping that predicate AND `OrderRefund`'s `StoreScope` together, because
  `GAP-390`'s mismatch guard fires first and answers the **same sentence by design**. That case was
  a second copy of `test_a_refund_cannot_be_settled_against_a_different_order` wearing a
  cross-tenant label.
  So the refund row now **claims this store's order** — `store_id` is store B while `order_id` is
  store A's order, the row an attacker would need, which the shared-table global autoincrements
  allow. The mismatch guard is then satisfied (asserted as a premise) and only tenancy is left to
  refuse the request. **Removing the `GAP-390` guard SURVIVES, which is the attribution control**;
  dropping both tenant controls is CAUGHT. Either one alone is caught by the other, which is
  recorded rather than hidden, because `null_tenant => 'open'` means the scope adds no predicate at
  all for a principal that resolves no tenant.

### One thing the three censuses had to be told, and one they had got wrong

`J39`-b's ledger read is the **one** new raw query-builder entry point in `app/`, and it carries
`->where('store_id', $storeId)` from the order's own row. Declared in all three tenancy censuses,
measured on the merged tree: entry points **285 → 286** (sum **330 → 331**), per-table
`store_order_financials` **[17, 5] → [18, 5]** with the UNSCOPED half unchanged, attributable
**227 → 228**, service layer **112 → 113** with `$scoped` **61 → 62** and `$storeLess` unchanged at
**51**. Dropping that one predicate is CAUGHT by two of them independently.

And `ServiceLayerRawQueryInventoryTest`'s wallet-caller ratchet reported
`RefundIntegrityService` as a **new caller** of `markFinancialAsPaid()`, which it is not: the name
appears in a `Log::warning` payload's `reason` field, explaining the `F4` recording gap. That
ratchet already strips comments, after being bitten the same way by
`OrderEntitlementReversal`'s docblock, on the argument that *a comment cannot call a method*. **A
string literal is prose by the same argument**, so `T_CONSTANT_ENCAPSED_STRING` and
`T_ENCAPSED_AND_WHITESPACE` are stripped too. Nothing is lost: the detector looks for the name
immediately followed by `(`, and in every spelling that legitimately puts a method name in a string
— `call_user_func([$x, 'markFinancialAsPaid'])`, `$this->{'markFinancialAsPaid'}()` — the quote
sits between the name and the parenthesis. Pinned in both directions on a fixture, and both halves
mutation-proved: comments-only CAUGHT, and stripping `T_STRING` as well (so a real call is lost too)
CAUGHT.

### Three things the self-review checked by reading, because the answer was not obvious

* **FIX 2 is TIGHTER than the scope it is reconciling with, not looser.** `UserPolicy::isOperator()`
  normalises with `strtolower(rtrim($type, ' '))` — right-trim of SPACE only — while
  `StoreScope::isSuperAdmin()` uses `strtolower(trim(...))`, which also removes tabs, newlines and
  leading whitespace. So `isOperator()` admits strictly fewer rows, and it admits exactly what
  MySQL's PAD SPACE comparison treats as equal to the literal: a trailing space is ignored by the
  engine, a leading one is not, and neither is a tab. The fix therefore closes the gap in the
  fail-closed direction and widens nothing beyond the collation.
  **The residual, stated rather than left to be found:** a `users.type` padded with a TAB would
  still be given unscoped reads by `StoreScope` and refused by this gate. That asymmetry is
  pre-existing, is now far narrower than the raw `===` left it, and lives in `StoreScope` being
  looser than the database rather than in this gate being stricter. Not changed here.

* **FIX 1 refuses nobody who could legitimately reach `show()`.** The route is
  `Route::resource('refund-request')->only(['index', 'show'])`, and the only navigation entry point
  to `show()` is the refund list itself: `OrderRefundDataTable` renders
  `order/refund-action.blade.php`, whose anchor is the single `route('refund-request.show', …)` in
  the application, and that datatable has exactly one consumer — `index()`, which has required
  `Manage Order Refund Request` since `P4-F089`. So any principal who could arrive at the screen
  already holds the permission the guard now asks for; the journey is consistent rather than newly
  broken. (A screen reachable only by typing the URI is not a delivered journey here — that defect
  has shipped twice — and the inverse applies to a refusal: a gate that locks a user out of a
  screen their own menu offers would be the defect.)

* **`J39`-b's ledger read takes its tenancy from the ORDER, never from the caller.**
  `amountActuallyPaid()`'s `$storeId` is `$order->store_id`, and at the settlement door that
  `$order` is `findOrderInCurrentStore($id)` — `where('store_id', getCurrentStore())`. Nothing on
  that path reads `$request->store_id`, which would not be a tenant check at all: it only compares
  the caller's own two values, and that pattern has produced four separate defects in this codebase.

---

## 9. The THIRD independent financial review, and its three conditions

The review returned **INTEGRATE WITH NAMED CONDITIONS**, lifting the second review's
*DO NOT INTEGRATE*. It reproduced both mutation rosters (20/19/1 and 31/29/2), the MySQL harness at
69 checks / 0 failures, the incidence generator to the digit, and the four `methodBody()` window
measurements to the character; it verified `GAP-390`'s block byte-identical between the integration
branch and this one rather than taking the claim; and it ran the blocking gates — **Unit 7863
passed + 1 skipped, Contract 70 passed**.

### CONDITION 2 — FIXED. `tax_added = 0` meant two opposite things and the row could not say which

A whole-order return whose tax is **withheld** (`tax_already_inside_the_lines` or
`charge_does_not_decompose`) recorded `tax_added = 0`. **So does an order with no tax at all.** From
`audit_logs` — the durable financial record — a deliberate withholding and a zero-rated order were
byte-identical, and the only statement of which was an `info`/`warning` line that **`F12` above
establishes the observability census cannot see**.

`'charge_shape' => $entitlement['charge_shape']` is now on the `refund.settled` payload. One
existing key: `refundEntitlementLimit()` always populates it, which
`RefundTaxEntitlementTest::test_every_entitlement_says_how_the_tax_was_charged` asserts, so this
records a fact already established rather than deriving a new one at the audit site. **No behaviour
and no figure changed.**

Pinned in both directions **and on the two shapes disagreeing** by
`RefundSettlementCarriesTheTaxTest::test_the_settled_audit_row_says_how_the_tax_was_charged` — a
constant in that slot satisfies either half alone, so the disagreement is what makes the key a
discriminator.

### CONDITION 1 — RECORDED, **NOT FIXED**. It is a money rule, and those are the owner's

The completion gate is `$amount > 0 && $wholeOrder && $tax > 0 && $chargeShape ===
CHARGE_TAX_ON_TOP`. **`$wholeOrder` is a fact about the GOODS** — every line and every unit came
back — and nothing in the gate requires the **payout** to be a full refund. So any positive amount
on a whole-order return gets the order's whole recorded tax added on top.

Measured through the real service on goods 500 / shipping 20 / tax 20 / `final_price` 540, `Paid`,
`CHARGE_TAX_ON_TOP` (re-measured here, not quoted from the review):

| posted | settled | tax_added | capped | ceiling | merchant told "tax added" |
|---|---|---|---|---|---|
| 0.01 | 20.01 | 20.00 | false | 540.00 | YES |
| 1.00 | 21.00 | 20.00 | false | 540.00 | YES |
| 100.00 | 120.00 | 20.00 | false | 540.00 | YES |
| 250.00 | 270.00 | 20.00 | false | 540.00 | YES |
| **500.00** | **520.00** | 20.00 | false | 540.00 | YES — the screen's figure |
| **520.00** | **540.00** | 20.00 | false | 540.00 | YES — the screen's figure, shipping ticked |

A posted 1.00 pays out 21.00 — twenty times what was asked — and the merchant is told *"The tax
recorded on this order was added"*: true, and misleading, because a 1.00 refund is not the full
return the ruling is about.

**Why it is not blocking, both halves measured rather than argued.** It never exceeds the ceiling or
what was paid — `min($amount + $tax, $limit)` is unchanged and `capped` is false only because 21.00
is far *below* 540.00. And the shipped screen cannot produce it: `refund_details.blade.php` has **no
editable amount input** (measured with Blade comments stripped — the only `refund_amount` in code is
`$("td.refunded_amount b").text()`, the text of a rendered cell, and the only `<input>` naming an
amount is a hidden `product_refund_price`), so the two reachable figures are 500.00 and 520.00 and
**both settle correctly**. The shape needs a hand-crafted POST. That absence is itself asserted by
`test_premise_the_refund_screen_has_no_editable_amount_input`, because if the view ever grows such
an input the severity of an open owner decision changes with nobody noticing.

**The review's suggested gate — `cents($amount) >= cents($goods + $shipping)` — is deliberately NOT
applied.** It changes what is paid out in a shape a merchant can reach by hand, and a change to a
payout is reserved to the owner here **even when it is a conservative tightening**. The gate carries
this table in its own docblock, `GAP-398` carries it for the owner, and
`test_pin_a_partial_payout_on_a_whole_order_return_still_receives_the_whole_tax` pins the present
behaviour so a tightening reddens and names the decision — the same instrument, for the same reason,
as the two pins `J39` later **inverted** when the owner ruled. It is not an endorsement.

### CONDITION 3 — the three corrections, each re-verified by reading before rewriting

* **The `$storeId` citation was wrong, in six places and not one.** §8 attributed it to
  `boundedByWhatWasPaid()`; it is in **`amountActuallyPaid()`**, together with the
  `DB::table('store_order_financials')` read and the `markFinancialAsPaid()` mention in a
  `Log::warning` reason. Attributed by brace-walking the file rather than by eye, which also showed
  that the `$bound > 0` guard and the `centAligned()` exits **are** in `boundedByWhatWasPaid()` — so
  the other citations of that method are correct and were left alone. My three census notes in
  `RawQueryTenancyInventoryTest` and two in `ServiceLayerRawQueryInventoryTest` carried the same
  error and are corrected with it. The substance was always right: `$order->store_id`, never
  `$request->store_id`. **The review noted the irony of a citation error in a section arguing for
  citing methods, and it is worth keeping: a method citation cannot drift with the lines, but it can
  still name the wrong method.**
* **`F2`'s residual direction was stated too narrowly — it is BOTH directions.** The note said *"a
  bound one step looser"*. The fallback is `orders.final_price`, so a spurious mismatch takes the
  **looser** bound when `paid_amount < final_price` and the **tighter** one when
  `paid_amount > final_price` — where it **refuses money that is owed.** That second case is
  reachable, not theoretical: `Order::performProductReturn()` writes `final_price` down by the
  returned value and never touches `store_order_financials`, so after a line return the ledger still
  records the full amount collected while the order's total records less. Corrected in the docblock.
  **The half that keeps the arm safe is confirmed:** it sits inside `if ($paid > 0)`, verified by
  walking the enclosure, so it can never reopen `BOUND_NOTHING_PAID`.
* **`NEW 3` — ~~a split-path whole return can never satisfy `whole_order_returned`~~ — SUPERSEDED
  2026-12-03; the correction is the blockquote at the end of this bullet and the claim below it is
  HISTORICAL.** `$everyLineEmpty`
  requires every line's `qty` to be exactly 0, and `Order::performProductReturn()` writes the return
  flags and `final_price` but **never zeroes a line's `qty`** (read by walking its body: the only
  `qty` references are the two stock-restore calls). So **both** the shipping arm and the tax arm are
  withheld, and `charge_shape` additionally reads `charge_does_not_decompose` because the written-down
  total no longer reconciles with the components either way.

  Measured on goods 500 (3 + 2 units) / shipping 20 / tax 20, every unit returned through that door
  and `final_price` written down to 340 — **and there are TWO populations, which the review's single
  figure did not separate:**

  | population | whole | goods | shipping | tax | limit | basis | short by |
  |---|---|---|---|---|---|---|---|
  | ledger row, paid 540 | false | 500.00 | 0.00 | 0.00 | **500.00** | `returned_goods` | 40.00 |
  | **no** ledger row | false | 500.00 | 0.00 | 0.00 | **340.00** | `amount_actually_paid` | 200.00 |

  The review's 340.00 is the second row — the historical population, where the written-down total
  bounds the refund as well. **A shortfall, never an over-refund**, and consistent with the
  conservative posture `J39` took everywhere else; but the owner's *"a full refund must include the
  applicable tax actually paid"* **is not met for this population**, so it is on the record rather
  than argued away. **Not fixed:** the candidate remedies (zero a fully returned line's `qty`, or
  read `refunded_qty >= qty`) both pay out **more** on a live population, which is the owner's call.

  > **CORRECTED 2026-12-03 — THE RESIDUAL ABOVE IS NOT THERE, AND THE FIXTURE IT WAS MEASURED ON IS
  > NEITHER RETURN DOOR'S OUTPUT.** The paragraph above is left standing because this project records
  > that a figure was wrong and why; everything in it is superseded by what follows.
  >
  > The two premises are still true — `$everyLineEmpty` does require a readable `qty` of 0, and
  > `performProductReturn()` does leave `qty` alone. **The conclusion is not**, because the predicate
  > no longer reads `qty` alone: `refundEntitlementLimit()`'s `$flaggedReturned` branch satisfies a
  > line by its `return` flag instead, and that branch **is** the `J49`(B) fix. The service's own
  > docblock records the 500.00 shortfall in the PAST tense (*"before this branch `$anyCounter` was
  > FALSE for every such order"*) while this entry and `GAP-398`(B) went on quoting it as live.
  >
  > And the pin's fixture wrote `refunded_qty`/`refunded_value` with `qty` left intact and **no
  > `return` flag** — the request door's counters on the line door's quantities, which no writer in
  > this application produces. Re-measured on the canonical 500 / 20 / 20 order by driving each door
  > ITSELF rather than imitating its output:
  >
  > | shape | whole | goods | shipping | tax | limit | basis | `charge_shape` |
  > |---|---|---|---|---|---|---|---|
  > | the LINE door (`Order::product_return()`, both lines) | **true** | 500.00 | **20.00** | **20.00** | **540.00** | `returned_goods_shipping_and_tax` | `tax_charged_on_top_of_the_lines` |
  > | the REQUEST door (`order_refund_request()`, whole order) | **true** | 500.00 | **20.00** | **20.00** | **540.00** | `returned_goods_shipping_and_tax` | `tax_charged_on_top_of_the_lines` |
  > | the two composed on one order | **true** | 500.00 | 20.00 | 20.00 | 540.00 | `returned_goods_shipping_and_tax` | `tax_charged_on_top_of_the_lines` |
  > | a flagged line whose `qty` is absent or non-numeric | **true** | 500.00 | 20.00 | 20.00 | 540.00 | `returned_goods_shipping_and_tax` | `tax_charged_on_top_of_the_lines` |
  > | a genuine PARTIAL return (one line of two) | false | 300.00 | 0.00 | 0.00 | 300.00 | `returned_goods` | `charge_does_not_decompose` |
  > | **the pin's own fixture** (counters, `qty` kept, no flag) | false | 500.00 | 0.00 | 0.00 | 500.00 | `returned_goods` | `charge_does_not_decompose` |
  >
  > So **both real doors already qualify and already pay the shipping and the tax**, with or without
  > a coupon (a 5.00 coupon gives 535.00, clamped by `amount_actually_paid`, tax still 20.00). The
  > line door's 540.00 depends on `Order::originalRecordedTotalFor()` reconstructing the total it
  > wrote down — which is why the `J49`(B) reconstruction is load-bearing here and why the pin,
  > measuring a shape with no flagged line to reconstruct from, saw `charge_does_not_decompose`.
  >
  > **WHAT REMAINS — TWO THINGS, AND NEITHER IS THE MECHANISM RECORDED ABOVE.**
  >
  > **(i) A POS order reaches NEITHER door** — `linesAreReturnable()` refuses it at the line door
  > (*"This order cannot be returned from here."*) and the request door's own per-line check reads an
  > absent `qty`, so **no `order_refunds` row is written at all** — so it never becomes a whole-order
  > return. It loses no tax either: the no-counter fallback hands it its **whole recorded total**,
  > 540.00, which already contains the tax charged.
  >
  > **(ii) A 500.00 SHORTFALL IS STILL REAL, AND IT IS `GAP-1111`.** Measured the same day, the LINE
  > door on an order with **no `store_order_financials` row**: `whole_order_returned` **true**, goods
  > 500.00, shipping 20.00, tax 20.00 — all three arms computed — and then `limit` **40.00**, bound
  > `orders.final_price_no_financial_row`, `paid_ceiling_applied` **true**, `basis`
  > `amount_actually_paid`; settling a posted 540.00 pays **40.00**, `capped` true, `tax_added`
  > **0.00**. So the arms are earned and clamped away by the `J39`-b bound's no-row arm, which has
  > only the written-down total to read. **That is a BOUND question, it is on `GAP-1111`, and it is
  > with the owner** — raising it pays out more on a live population.
  >
  > **The request door is not in that population at all**, which `GAP-1111` does not say: it leaves
  > `orders.final_price` intact, so the same arm reads 540.00 and applies no clamp. The shortfall is
  > a consequence of the LINE door writing the total down, not of the missing row by itself — worth
  > knowing before anyone sizes the population. Both halves are pinned
  > (`::test_the_line_doors_whole_order_return_is_still_clamped_with_no_ledger_row`,
  > `::test_the_request_door_is_not_clamped_by_a_missing_ledger_row`).
  >
  > The replaced pin is now four cases that drive the doors themselves plus the POS shape, and the
  > historical fixture is kept as a pin on the predicate's deliberate posture (`null` is not empty;
  > `$everyLineEmpty` is not `refunded_qty >= qty`) with its provenance stated —
  > `RefundSettlementCarriesTheTaxTest::test_the_line_return_door_is_a_whole_order_return_and_pays_the_shipping_and_the_tax`
  > and its three siblings. `GAP-398`(**A**) is untouched by all of this and remains with the owner.

### Where that leaves the branch

The owner's constraint was that this branch may not be integrated until its defects are corrected
**and a fresh independent review has passed it**. The third review is that review and it returned
**INTEGRATE WITH NAMED CONDITIONS**; the three conditions are addressed above — one **fixed**
(CONDITION 2), one **recorded for the owner and deliberately not fixed** (CONDITION 1, `GAP-398`),
and three **documentation corrections** (CONDITION 3), two of which turned out to be wrong in more
places or in more directions than the review had found.

**ONE OF THE THREE IS AN OPEN OWNER DECISION, NOT A CLOSED ITEM**, and that is the honest reading
of this section: `GAP-398` carries two money questions — the partial payout that receives the whole
tax, and the split-path whole return that receives neither shipping nor tax — and **both are pinned
rather than answered.** Integration does not decide them; it carries them forward with their
figures attached. Integration itself is the coordinator's call, not this document's.

**AMENDED 2026-12-03: `GAP-398` CARRIES **ONE** MONEY QUESTION, NOT TWO.** (B) — the split-path
whole return — was re-measured by driving each return door itself, and **both doors already qualify
and already pay the shipping and the tax**; the shape the residual was measured on is written by
neither. See the correction inside `NEW 3` above. (A) stands exactly as recorded and is still the
owner's. **This does not mean the money is settled:** a 500.00 shortfall on the line door with no
ledger row is real, measured and pinned — but it is the `J39`-b BOUND, carried on **`GAP-1111`**,
which was already with the owner before this correction. Moving a residual to the row that actually
owns it is the point of the exercise, not a reduction in what is open.

---

## 10. `J49-A` — THE OWNER ANSWERED (A), AND THE MANDATORY REVIEW OF THE ANSWER FOUND THE RULING'S
OWN NAMED REGRESSION STILL REACHABLE

**THE RULING, 2026-12-03.** A whole-order physical return does **not** automatically authorize
return of the entire recorded tax. *"For partial monetary refunds, do not automatically add the
order's entire recorded tax. Calculate the applicable tax adjustment from the eligible refunded
components and approved tax treatment... The regression case where a requested 1.00 payout becomes
21.00 solely because all goods were returned must be corrected. Preserve all valid full-refund
cases."* The reviewer's `cents($amount) >= cents($goods + $shipping)` gate was refused by name in
the same message.

**WHAT WAS IMPLEMENTED.** `settlementAmount()` computes
`applicable = min($tax, round($amount * $tax / $taxableBase, 2))`, where `taxable_base` is a new
entitlement key equal to `order_total - shipping_recorded - tax`. That subtraction is not a second
derivation: under the identity that establishes `CHARGE_TAX_ON_TOP` (`excess === coupon`, i.e.
`orderTotal = goods + shipping + tax - coupon`) it **is** `goods - coupon`, so the basis and the
charge shape cannot disagree and the coupon column is not read twice. A share needs no full-refund
gate — at `$amount === $taxableBase` it is `$tax` exactly — which is how *"preserve all valid
full-refund cases"* is met arithmetically rather than by a second comparison that could drift from
the payout.

| posted | before (`J39-a`) | after (`J49-A`) | tax added |
|---|---|---|---|
| 1.00 | 21.00 | **1.04** | 0.04 |
| 100.00 | 120.00 | **104.00** | 4.00 |
| 250.00 | 270.00 | **260.00** | 10.00 |
| 500.00 | 520.00 | **520.00** | 20.00 |
| 520.00 | 540.00 | **540.00** | 20.00 |

The last two rows are the point of the table: the figures the shipped screen can post are
**unchanged**, so the ruling corrected the regression without touching any valid full refund.

### `F1` — the ruling's own regression, through the coupon arm

The independent financial review the owner made mandatory found it, and the implementation's own
61-case suite did not. `taxable_base` is `goods - coupon`, so a coupon approaching the goods value
drives the share's **denominator** toward zero while the recorded tax stays put, and a ratio
explodes. Measured on MariaDB 10.11.14 at the implementing commit:

```
goods 500.00  coupon 499.99  shipping 20.00  tax 20.00  charged 40.01
taxable_base 0.01
posted 1.00 -> share = min(20.00, 1.00 * 20.00 / 0.01) = min(20.00, 2000.00) = 20.00
settled     = min(1.00 + 20.00, 40.01) = 21.00
```

That is the owner's sentence word for word. **The share is now taken only where the implied rate is
possible** — `cents(basis) >= cents(tax)`, a tax no larger than the amount it was charged on. Above
that the tax is **withheld** and logged as its own `warning`, inventoried separately from the
no-basis line because the remedies differ: a non-positive basis points at the recorded total, an
impossible rate points at the coupon.

**A SECOND BASIS WAS REFUSED, not overlooked.** The stored figures cannot say whether the tax was
computed before or after the coupon — the identity constrains only the sum — so choosing the
undiscounted goods would be the guess *"do not invent statutory tax obligations"* forbids.
Withholding is the arm the ruling already names: *"Prevent cumulative refunds exceeding the
legitimate entitlement."*

**100% IS A POLICY FLOOR, NOT ARITHMETIC**, and it is written as one comparison so that a genuine
regime above it is a one-line owner decision rather than a re-derivation. No real regime charges
more tax than its own basis; every real rate is 5–27%, and this file's own cap case is 50%.

Evidence: `RefundSettlementCarriesTheTaxTest::test_a_coupon_that_nearly_cancels_the_goods_withholds_the_tax_instead_of_multiplying_it`
(three rows — the subject, the row sitting exactly ON the threshold, and a control that must still
complete), mutation `J4`, and **§N.4 of the MySQL harness**, three rows driven on the production
column types where reverting the guard reproduces `settled=21.0` exactly. The engine matters here:
every figure is a two-decimal difference of DOUBLEs (`540 - 499.99`, `500 - 499.99`), so the
identity and the 0.01 basis both have to survive the round trip for the case to mean anything.

### `F5`/`F6` — a premise this implementation had written down, and it RAISES the severity

A docblock argued the screen's sentence stayed true because the merchant screen has no editable
amount input. The first clause is true and the conclusion does not follow: the posted figure is read
from `order_refunds.product_refund_price`, which `AccountProfileController::order_refund_request()`
stores from the **shopper's** own `product_sub_total` hidden field. So a payout below the taxable
base is the ordinary path and needs no crafted request. Both sentences are reworded in both
languages; the no-editable-input fact keeps its own test but is no longer load-bearing.

### Three residuals recorded rather than fixed, with figures

- **`F2`** the share's NUMERATOR is the whole posted payout, which may include shipping that was
  never in the basis — **+0.80** on an 80/20 split of a 100.00 payout. Not fixable from stored data:
  nothing records how a payout divides between goods and shipping.
- **`F3`** on a mixed-rate basket the share applies one BLENDED rate — **±10.00**.
  `orders.product_json` carries no per-line tax figure, the same absence `GAP-362` records for the
  ceiling.
- **`F7`** rounding lets cumulative `tax_added` reach **20.04** across many payouts (38.57 in a
  wider sweep) with no over-payout, latent because `order_refund_request()` refuses a second refund
  row.

A fourth was examined and **dismissed**: a non-finite `tax_basis` would break the audit row's
`json_encode`, but DOUBLE cannot store NaN or Inf on the production engine, and `refund_amount`,
`cap_limit` and `tax_added` on the same row carry the identical exposure — so a guard on one cell
would be theatre rather than a fix.

### And the required instrument was itself broken, which no census could see

The MySQL harness this row's verification rests on **crashed at §L** on a missing
`order_coupon_details` table — introduced by two commits that are ancestors of the published base,
so the harness had been asserting nothing since 2026-12-02 while reading as available. Two further
checks then read `already_refunded=0.0` and reported a cumulative hole that was not there: the
documented `Cachable` stale read, since `OrderRefund` is `Cachable` and the fixture writes are raw.
Both are fixed (the table, and ten `flushCache()` calls), and the harness now answers **99 checks /
0 failures** on MariaDB 10.11.14 — 69 before `J49-A` added §N and `F1` added §N.4.
