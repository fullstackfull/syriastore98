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
        with a positive recorded tax, and only when the ceiling was not itself bounded by what
        was paid. Each of those four conditions is a case below and a mutation.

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
* **THE COMPLETION IS WITHHELD WHEN THE CEILING WAS ITSELF BOUNDED, and this was found by
  self-review after the first form was written and tested.** `paid_ceiling_applied` means
  `goods + shipping + tax` came to more than the order records as paid, which is the signature of
  INCLUSIVE-tax pricing (a guest basket: `Cart::cart_list_cookie()` records the tax and does not add
  it to the charge) or of an un-prorated coupon — and this slice's own earlier analysis already says
  that for an inclusive order *"the returned goods therefore already give it back, so adding it on
  top would refund it twice"*. Measured on the inclusive fixture (500.00 goods, 20.00 shipping,
  20.00 recorded tax, **520.00 charged**): with the completion ungated, a merchant who does NOT tick
  the shipping box posts 500.00 and it would be raised to 520.00 — refunding the 20.00 of shipping
  they chose to keep, under the name of tax. `shiping_deduct` is the merchant's decision (`J1`), not
  the server's. **The cost of the rule, stated rather than hidden:** a part-paid EXCLUSIVE order is
  not completed either, so such a refund can fall short of the bound by the clamp's own margin. That
  is the conservative direction, and it is not silent — the clamp logs on exactly those orders.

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

# the mutations: fifteen one-change reverts, each applied alone and restored byte-for-byte.
# 13 caught; the two survivors are kept with their argument in the script's own docstring, and the
# first of them is what added the seam case and the inclusive rule above.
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

Case counts: `RefundSettlementCarriesTheTaxTest` **25**, `RefundTaxEntitlementTest` **22**,
`RefundCapBasisTest` **16**, `RefundBelongsToTheOrderTest` **5**. The first three are now asserted
against the two documents that quote them
(`RefundSettlementCarriesTheTaxTest::test_the_documents_quote_the_real_case_counts`) — the register
and the decision package both said `RefundTaxEntitlementTest` had **19**, and it had 22, three cases
having arrived in a commit that touched neither document.

---

## 4. The clamp incidence, re-measured

The generator and both comparisons, run as a one-off script (not committed — it generates no
evidence a test could not, and the triple it found is pinned as a case instead):

```
orders:            40000
raw-double fires:  5760  (14.40%)
cents fires:       0  (0.00%)
largest spurious reduction: 9.095e-13
```

A "consistent" order here is one where the recorded total is exactly the decimal sum of goods,
shipping and tax, so every fire is spurious by construction. The figure reproduces the independent
review's own measurement to the second decimal.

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
