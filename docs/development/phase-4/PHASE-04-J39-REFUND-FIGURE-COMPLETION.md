# `J39`-a/b/c/d — completing the refund figure, not just its ceiling

*Produced 2026-11-30 by reading and executing this repository's own code. Every figure below was
measured by a command that is named beside it; nothing is copied from another document, and where a
claim is stated rather than asserted it says so. The slice is the owner's four rulings of 2026-11-30
(batch five), recorded verbatim in `docs/development/OWNER-DECISION-PACKAGE.md`.*

**Status: engineering complete; `J39` stays PARTIALLY IMPLEMENTED.** The owner requires *a further
independent financial review of the new figure before integration*, and that review is not this
workstream's to sign.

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
refund returns the tax the customer paid."*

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
   recorded total IS the exact decimal sum of their three components — the raw-double comparison
   fired on **5,760 (14.40%)**, largest spurious reduction **9.095e-13**. In cents: **0**.
   Re-measured by `php` over the same generator after the change (§4). One of the 5,760 is pinned as
   a case: 499.00 + 19.07 + 19.07 against a recorded 537.14.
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

# the mutations: twenty-eight one-change mutations, each applied alone and restored byte-for-byte.
# 26 caught, 2 declared survivors, kept with their argument in the script's own docstring; the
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
one-change mutations"*. The script now holds **28**, answers **26 caught, 2 declared survivors**,
and all three figures are asserted against the script itself by
`RefundSettlementCarriesTheTaxTest::test_the_documents_quote_the_real_mutation_count` — the rule
commit `1b26ac5c2` was written to enforce.

### F9 — FIXED. The 14.40% headline is now reproducible

The generator is committed. See §4 for what is and is not a property of the distribution.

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

### The five findings left, with a disposition each

* **F5 — the unpaid-refusal blast radius is a POPULATION, not a gap, and this document should not
  have framed it as "the measured gap closed".** COD orders are created `Pending` by owner decision
  **D-06** and `paid_amount` becomes positive only when a human flips `orders.payment_status`, so
  `J39`-b's refusal applies to every COD order on the platform that nobody has marked paid — not to
  an edge case. §2's wording is left as the record of what was decided, and this is the correction:
  the population is the merchant's own workflow, and the remedy (record the payment) is one the
  merchant can reach. **Not changed, because changing it is a money rule** — admitting a refund on
  an order the platform records as unpaid is precisely what the ruling forbids.
* **F6 / F6b / F7 — merchant-facing, NOT FIXED, named.** (a) a ceiling the screen cannot reach: the
  breakdown's "most that can be refunded" can exceed what the cell will post, because
  `updateFinalPrice()` echoes the merchant's own arithmetic — §2 states why that is preferred to
  losing the audit trail of the completion. (b) two hints that name the wrong cause in shapes this
  pass did not touch. (c) one stale, wrong, untranslated refusal on a live path. All three are
  copy and disclosure rather than figures, and a merchant-facing financial sentence is a content
  decision; they are listed here so the next pass does not rediscover them.
* **F10 — `cappedRefundAmount()` still compares raw doubles. NOT FIXED, and the review could not
  construct a real client figure that trips it.** The ceiling it is handed is now cent-aligned
  (`F11`), which removes the side of the comparison a tail could come from; the request side is a
  string the client posts, normalised by `preg_replace('/[^0-9.]/', '')`. Left alone deliberately:
  that method is the live primitive whose own tests and two MySQL harnesses describe what runs, and
  changing its arithmetic on an unreachable shape is the kind of churn a money path does not need.
* **F12 — the completion's log line is `info`, outside the observability inventory. NOT FIXED,
  named.** `SecurityLogInventoryTest` covers `critical` and `warning` only, by that file's own
  design, so an `info` line cannot be inventoried without widening the inventory. The two lines this
  pass added that DO belong there — the `F2` currency `critical` and the `F3` / `F4` / withheld-
  completion `warning`s — are inventoried. The completion's own `info` stays `info`, because a
  correctly completed refund is not a warning; the figure it reports is in the audit row, which is
  the durable record.
