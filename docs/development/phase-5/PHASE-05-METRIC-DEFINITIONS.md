# Phase 05 — revenue and commerce metric definitions

**These definitions are the contract between the ledger and every report built on it.** Owner
instruction: *"Every metric must have an explicit definition, source, inclusion/exclusion rules and
verification tests"*, and *"Do not reuse `SUM(orders.final_price)` as settled revenue merely because
existing reports do."*

They are written against the semantics established by the Phase 05 financial-policy work, not
against the pre-existing ambiguity:

| record | what it now means |
|---|---|
| `orders.payment_status` | **the customer's settlement.** `Paid` / `Unpaid` / `Pending`. Cancellation no longer rewrites it (P4-F124). A merchant cannot assert it without evidence (P4-F126, P4-F145). |
| `store_order_financials.payment_status` | **the merchant's entitlement.** `paid` / `unpaid` / `pending` / `partially_paid` / `cancelled` / `refunded`. One row per order, enforced by `UNIQUE (order_id)`. |
| `store_wallet_transactions` | **the audit trail of every balance movement**, typed and reasoned: `order_paid`, `order_payment_reversed`, `order_cancelled`, `order_refunded`. |

**The single most important consequence:** settlement and entitlement are deliberately *independent*
(owner decision on P4-F128). A metric must name which one it is measuring. A report that mixes them
is not a rounding difference — it is a different question.

---

## 0a. Which approved decisions this document answers to

**Added 2026-11-16, after the Master Product Plan was recovered.** These ids were unreadable when this
document was written, so it was built from the owner's instruction wording alone. The register
(`docs/development/master-plan/DECISION-ID-REGISTER.md`) shows it was answering `ANA-*` all along:

| id | recovered decision | where it lands here |
|---|---|---|
| `ANA-005` | separate sales, collection, settlements and profitability | §§1–8 — the entire settlement/entitlement split |
| `ANA-006` | **do not claim precise profitability when cost or fee data is missing** | §8, and its cost caveat |
| `ANA-007` | show data quality, estimates and omissions | §11 rule 5, and every per-metric caveat |
| `ANA-008` | **document metric definitions and their sources** | **this document is `ANA-008`** |
| `ANA-010` | do not build a new accounting engine | §11, and `PHASE-05-EXECUTION-PLAN.md` §3 |

**`ANA-006` and `ANA-007` are already partly delivered, by PHASE 02.** The honest stat grid, the refusal
to display revenue or profit, the period on every figure and the eleven report screens' qualifications
were built under the label `PRD-001`, which the recovered plan shows means *"full product editor"* — a
mis-attribution, traced in `DECISION-ID-REGISTER.md` §4.1. The work is sound; it answers here. Phase 05
should **extend** it rather than re-derive it, and a Phase 05 completeness claim must count it.

**This is a citation, not a status change.** No metric became verified by acquiring an id.

---

## 0. Why `SUM(orders.final_price)` is not revenue

Measured, and it is the reason this document exists. `app/Http/Controllers/ReportController.php` is
**3660 lines and contains zero `payment_status` predicates**. Every money figure it produces counts
orders irrespective of whether the customer ever paid, whether the order was cancelled, and whether
the money was refunded.

`SUM(orders.final_price)` over an unfiltered order set therefore includes:

- orders never paid for (`Unpaid`, and COD `Pending` that was never collected);
- orders **cancelled** — which keep their `final_price` and, since P4-F124, correctly keep
  `payment_status = 'Paid'` when the customer really did pay;
- orders **fully refunded** — `order_refunds` records the refund; `orders.final_price` does not
  change on the online path at all;
- the **shipping and tax** the merchant collects but does not keep as margin.

It is a usable figure for exactly one metric — gross merchandise value — and only with explicit
exclusions.

---

## 1. Gross merchandise value (GMV)

**Computed by.** `App\Support\Metrics\GrossMerchandiseValue`.

**Definition.** The total customer-facing value of orders *placed* in the period, before any
settlement, cancellation or refund is considered. A demand measure, not a money measure.

**Source.** `orders.final_price`, keyed on `orders.store_id`, dated by `orders.order_date`.

**MERCHANT money, and not the platform's own — see §20 and §21.** This is what shoppers pay the
stores on this platform. What merchants pay **Store Syria** for their subscriptions is a different
kind of money from a different payer, read from different records, and is defined as MRR in **§20**
and ARR in **§21**. `SAAS-007` requires the two never be confused, and a separation stated from one
side only is not stated — which is how it was found wrong on the screens themselves. So this
section points at §20 and §20 points back here.

**Includes.** Every order regardless of `payment_status`.

**Excludes.** Orders with `delivered_status = 2` (cancelled) — **stated as an option, not a
default**: GMV conventionally includes cancellations, and this platform has no prior convention. The
report must label which it used. Never silently pick one.

**Verification test.** Two orders, one paid and one unpaid, both counted; one cancelled order
counted or not according to the stated flag, and the label asserted to match.

---

## 2. Collected customer payments

**Computed by.** `App\Support\Metrics\CollectedCustomerPayments`.

**Definition.** Money the customer actually settled. The answer to *"what did shoppers pay us?"*

**Source.** `store_order_financials.paid_amount` where the row's history shows a capture.

**Includes.** Rows whose `payment_status` is `paid`, **and rows now at `cancelled` or `refunded`
whose `paid_amount > 0`** — because P4-F124 deliberately preserves `paid_amount` and `paid_at`
through a reversal. The customer *did* pay; that fact does not stop being true.

**Excludes.** `unpaid`, and `pending` (COD not yet collected, bank transfer not yet settled, and any
gateway return whose capture could not be verified).

**The trap this definition exists to avoid.** Filtering on `payment_status = 'paid'` alone
*under-counts*, because a cancelled-but-captured order drops out. That is the direct consequence of
the F124 change and the reason this metric reads `paid_amount`, not the status.

**Verification test.** An order paid then cancelled contributes to this metric and not to net
receipts (§6).

---

## 3. Unpaid orders

**Computed by.** `App\Support\Metrics\UnpaidOrders`.

**Definition.** Orders awaiting money, split by *why*.

**Source.** `store_order_financials.payment_status` with `orders.payment_type`.

**Three sub-metrics, never one.** Collapsing them is how a COD book looks like bad debt:

| sub-metric | predicate |
|---|---|
| awaiting COD collection | `payment_status = 'pending'` and `payment_type` in the COD set |
| awaiting manual settlement | `payment_status = 'pending'` and `payment_type = 'bank_transfer'` |
| genuinely unpaid | `payment_status = 'unpaid'` |

**What "the COD set" is, and why matching it is not a plain `IN`.** The set is
`PaymentVerificationService::COD_PAYMENT_TYPES` — `['cod', 'cash_on_delivery', 'cash']` — and
`UnpaidOrders` compares against it through `Metric::normalisedPaymentTypeSql()`, which wraps the
column in `LOWER(TRIM(...))`. Both halves carry weight: `payment_type` is free text and this database
holds `COD` and `Cash On Delivery`, so a raw `IN` against a lowercase list would silently reclassify
those orders as *genuinely unpaid* — a COD book reported as bad debt, which is the precise failure
this section's three-way split exists to prevent. The SQL reproduces
`PaymentVerificationService::isCashOnDelivery()` rather than re-inventing it.

**Excludes.** Cancelled orders — a cancelled unpaid order is not awaiting anything, which is exactly
why P4-F124 moves such rows to `cancelled` rather than leaving them at `unpaid`.

**Verification test.** A cancelled COD order appears in none of the three.

**Surfaces (`D-N35`, 2026-12-13).** *Orders still awaiting payment* — a **panel of three rows with no total** on `/analytics`,
its cross-tenant counterpart on `/platform/analytics` (one row per *part and currency*,
because across tenants a part can be owed in two denominations), and both downloads. The
panel also carries the counts the metric exposes for money its three predicates do **not**
reach — a partly-paid order and an order awaiting payment by some other method are in none
of the three rows — so the three never read as the whole of what is owed. The row labels
chosen under `D-N35`: *Cash on delivery still to collect*, *Bank transfers awaiting
settlement*, *Unpaid*, under the column *Why it is outstanding*.

**REAL-ENGINE EVIDENCE FOR THE FACADE, NOT ONLY THE CLASSES (`P05-23` point 6 / `P05-03`).** The
five metric classes are each on `verify-metric-layer-on-mysql`; the FACADE that drives all five in
one request, sharing one `LedgerCoverage` read between three of them, was not — and that is the
shape a merchant's screen really executes.
`tests/Support/Security/bin/verify-dn35-settlement-and-coupon-rows-on-mysql.php` section A measures
it on **10.11.14-MariaDB under `ONLY_FULL_GROUP_BY` and `STRICT_TRANS_TABLES`**: that an empty store
answers all five keys rather than raising, that a part with nothing under it still gets its row on
the engine too, that the amounts come back as formatted strings rather than raw driver values (the
`SUM(DECIMAL)`-arrives-as-a-string hazard `verify-gap222-wallet-currency-on-mysql` measured), and —
section C — that a storeless caller is **refused** rather than reading every tenant's receivables.
**23 checks / 0 failed**, registered on `run-mysql-verifications.sh`.

Two things the engine taught that SQLite could not, both recorded in the script:
`store_order_financials.wallet_id` is NOT NULL with a foreign key onto `store_wallets`, so a fixture
inventing a financial row without a wallet is refused here and accepted in the suite (foreign keys
are off there); and `MetricScope::store()` **throws** on a non-positive id rather than returning an
empty scope — so the `max(0, $storeId)` in the facade is a second line behind
`MerchantAnalyticsController::resolveStore()`'s own `$storeId <= 0` refusal, not the guard itself.
The redundancy is recorded, not removed.

**WHY THIS LINE IS HERE AT ALL.** `P05-02`(2), `P05-03`(d) and `P05-04` each recorded this metric
as *"computed by a class nothing instantiates"* while its verification test above passed, and
`P05-03`(d) named the consequence in one sentence: *"their definitions have been verified against a
class and never against the product."* So every section this applied to now states where a reader
sees it, and `OrderSettlementFiguresReachTheirSurfacesTest` (12 cases) plus
`tests/Support/bin/mutate-dn35-settlement-figures.py` (8 mutations, all caught) hold it there in
both languages, on both screens and in both downloads.

---

## 4. Cancelled orders

**Computed by.** `App\Support\Metrics\CancelledOrders`.

**Definition.** Orders cancelled in the period, with the value involved.

**Source.** `store_order_financials.payment_status = 'cancelled'`, dated by `orders.cancel_date`.

**Note on the date.** `DashboardController::orderCancel` writes **no `cancel_date`** — measured;
every other door stamps it. Until that is fixed, a `cancel_date`-dated report under-counts
cancellations from that door, and the ledger row's `updated_at` is the fallback. **Stated rather
than silently worked around.**

**Verification test.** A cancellation through each door appears, and the one that writes no
`cancel_date` is still counted via the fallback.

**Surface (`D-N35`, 2026-12-13).** *Value of cancelled orders* — a **tile** on `/analytics` and a
per-currency **table** on `/platform/analytics` (a cross-tenant money figure is a set of amounts and
never a total), plus both downloads. The label names the VALUE and not the count, because the metric
sums `customer_total` and *"cancelled orders"* alone reads as a number of orders. **The date note
above travels with the figure rather than being buried here**: when the fallback has been used, the
tile states how many cancellations were placed by their financial row's `updated_at` instead of a
`cancel_date`, so a reader can judge whether the period's edges matter to them.

**WHY THIS LINE IS HERE AT ALL** is stated once, in §3's own Surfaces note: this metric was recorded
as *"computed by a class nothing instantiates"* by three requirement rows while its verification
test above passed. `OrderSettlementFiguresReachTheirSurfacesTest` and
`tests/Support/bin/mutate-dn35-settlement-figures.py` hold all five on their surfaces.

---

## 5. Completed refunds

**Computed by.** `App\Support\Metrics\CompletedRefunds`.

**Definition.** Money actually returned to customers. **A refund request is not a refund.**

**Source.** `store_order_financials.payment_status = 'refunded'` plus the
`store_wallet_transactions` row of type `order_refunded`.

**Explicitly NOT** `order_refunds.refund_status`, and this is the sharpest exclusion in the
document. That column holds `Processing` (a shopper's request), `Accept` (approved, **not settled**)
and `Refunded` (completed). Only the third is money. For every online gateway the resolved status is
`Accept` and the `Accept → Refunded` edge is **unreachable by construction**, because
`hasGatewayRefundDriver()` is a hardcoded `return false` and no refund request has ever left this
server.

**Partial refunds are excluded entirely and must be reported as a known gap**, per
`docs/finance/P4-F127-PARTIAL-REFUND-CAPABILITY.md`: the ledger cannot represent them safely, so no
metric may imply it has counted them.

**Verification test.** An order at `Accept` contributes nothing; one at `Refunded` contributes once;
a replayed refund contributes once.

**Surface (`D-N35`, 2026-12-13).** *Refunds paid to customers* — a **tile** on `/analytics`, a
per-currency **table** on `/platform/analytics`, and both downloads. **"Paid"** is the load-bearing
word in the label, because this section's sharpest exclusion is that an AGREED refund is not a paid
one. The tile answers `PARTIAL_REFUNDS_EXCLUDED` in its own words rather than leaving the generic
sentence: *this is the least that went back, never more* — a bound a merchant can act on, where
"partial refunds are excluded" invites them to guess in which direction.

**WHY THIS LINE IS HERE AT ALL** is stated once, in §3's own Surfaces note: this metric was recorded
as *"computed by a class nothing instantiates"* by three requirement rows while its verification
test above passed. `OrderSettlementFiguresReachTheirSurfacesTest` and
`tests/Support/bin/mutate-dn35-settlement-figures.py` hold all five on their surfaces.

---

## 6. Net financial receipts

**Computed by.** `App\Support\Metrics\NetFinancialReceipts`.

**Definition.** Collected payments minus completed refunds minus cancellations of captured
payments. The closest thing to *"money we kept"* at the order level.

**Source.** §2 − §5 − (cancelled rows with `paid_amount > 0`).

**Equivalently, and this is the preferred computation** because it needs no inclusion rules at all:
the signed sum of `store_wallet_transactions` for `reference_type = 'order'`:

```sql
SUM(CASE WHEN direction = 'credit' THEN amount ELSE -amount END)
```

**Why the transaction sum is preferred.** It is the only representation that is *self-reconciling*:
every movement is typed, reasoned, and written exactly once by a locked, idempotent path. The
status-based computation has to re-derive what the transactions already record.

**THE EQUIVALENCE IS CONDITIONAL, AND THIS SECTION CLAIMED IT UNCONDITIONALLY.** The two
computations are comparable only when the wallet's currency is the store's display currency. The
movement leg is stamped in the **wallet's** currency carrying a **converted** amount; the status leg
is stamped in the store's display currency. Measured with a USD wallet and `defult_currancy` SYP at
10,000/USD:

```
movement {"USD":200}   status {"SYP":2900000,"USD":-90}   agrees: false
```

§11 rule 3 forbids conversion inside a metric, so **no shared rule can reconcile those two legs** —
the difference is real and neither leg is wrong. A second, narrower case has the same shape: the
legs read different columns (`store_wallet_transactions.currency_code` for refunds,
`store_order_financials.currency_code` for collected payments), so re-spelling one column's currency
splits them by construction.

**So "NOT COMPARABLE" is not "DIVERGES", and `reconcile()` NOW TELLS THE TWO APART — implemented
2026-11-30 (`P05-03`(e)).** Until then it reported a per-currency difference either way, which is
investigable but labels a currency mismatch as a reconciliation defect. It now returns a three-way
`state` — `agrees`, `diverges`, `not_comparable` — decided by comparing the two legs' sets of
denominations BEFORE their amounts, because a per-currency difference between a USD leg and a EUR
leg is arithmetic on two scales and means nothing. `comparable` and the two legs' `currencies` are
returned beside it, and `agrees` is now true only in the agreeing state, so an incomparable pair can
never read as a reconciliation that was performed.

`for()` attaches `MetricCaveat::RECONCILIATION_DIVERGENCE` **only** for `diverges` and the new
`RECONCILIATION_NOT_COMPARABLE` for `not_comparable`, so a figure whose cross-check could not run
says so instead of saying nothing — and is not withheld as though it had been refuted.

**NOTHING ABOUT THE FIGURE CHANGED, and that is the point:** the reported value is still the
movement record, unaveraged and unconverted, and the divergence map is still computed the same way.
A currency whose rows net to zero is not counted as a denomination (a credit and an equal debit in
another currency carries no money, and reporting a store as incomparable over it would be the
over-disclosure that trains a reader to ignore the label), and letter case is still not a currency
(P5-R9 / FIN-SYM-3). The underlying wallet-versus-display misalignment is **unchanged and still held
pending an owner decision** — this separates two states; it reconciles nothing.

**HOW THE INCOMPARABLE STATE ARISES FROM RECORDS THE APPLICATION ITSELF WRITES, measured
2026-11-30.** `P05-03`(e) reported it after a currency change through the admin API "which unlike
the web door does not convert the wallet". **That mechanism is closed**:
`Api\DashboardController`'s currency handler now goes through `App\Services\StoreCurrencyChange`,
the same service the web screen uses, which converts the wallet and stamps its `currency_code`.
**The state is still reachable by a route nothing can close**: the movement leg is stamped in the
wallet's currency with a converted amount (`OrderFinancialService`), while
`store_order_financials.currency_code` is written when the order is created and is never converted —
`StoreCurrencyConversionService` converts products, the wallet's balances and pending undelivered
COD orders, and touches neither `store_order_financials` nor `store_wallet_transactions`. So an
order created before a currency change and settled after it leaves the two legs denominated
differently, permanently. Converting the historical records is a rewrite of money records and is
the owner's decision, not engineering's.

**Verification test, for the separation.** `ReconciliationSeparatesNotComparableFromDivergingTest`
(`tests/Feature/Metrics/ReconciliationSeparatesNotComparableFromDivergingTest.php`) — ten cases: the
premise, agreement named rather than inferred, a real one-currency difference still reported as a
divergence with its caveat, the straddling-currency-change order reported as not comparable, both
legs' currencies reported, the defect caveat NOT attached to a currency mismatch, the figure
unchanged, letter case, a zero-netting bucket, and another store's mismatch not reaching this one.

**No shipped surface calls this metric today.** `NetFinancialReceipts` has no caller anywhere in
`app/` — the only repository references outside the class are prose in docblocks. The
`RECONCILIATION_DIVERGENCE` caveat it attaches is a capability, not something a merchant is
currently shown, and the paragraphs above must not be read as describing live behaviour.

**Verification test.** The two computations agree on a dataset containing a paid order, a cancelled
paid order, a refunded order and an unpaid order, **in one currency**. **Disagreement there is a
reconciliation defect and must fail the build, not be averaged.**

**Surface (`D-N35`, 2026-12-13).** *Net money received* — a **tile** on `/analytics`, a per-currency
**table** on `/platform/analytics`, and both downloads. Not *"net revenue"* and not *"profit"*: this
is the movement record's own net and nothing is deducted for the cost of the goods, which the tile's
own sentence says. **The cross-check's verdict reaches the reader rather than stopping at the
build**: the two reconciliation caveats are answered in the tile's words — a divergence says which
of the two legs is shown and asks for a report, and *not comparable* says the two legs are
denominated differently and that nothing was converted. Across tenants *not comparable* is the
likelier of the two, because one store that changed currency mid-life is enough.

**WHY THIS LINE IS HERE AT ALL** is stated once, in §3's own Surfaces note: this metric was recorded
as *"computed by a class nothing instantiates"* by three requirement rows while its verification
test above passed. `OrderSettlementFiguresReachTheirSurfacesTest` and
`tests/Support/bin/mutate-dn35-settlement-figures.py` hold all five on their surfaces.

---

## 7. Merchant wallet entitlement

**Computed by.** `App\Support\Metrics\MerchantWalletEntitlement`.

**Definition.** What the merchant may withdraw. `store_wallets.available_balance`.

**It is NOT revenue** and must never be labelled as such in any UI: it is reduced by withdrawals
(`total_withdrawn`) and by reversals, and it is denominated in the **wallet's** currency, which can
differ from the order's.

**Verification test.** `available_balance` agrees with the signed sum of the ledger rows **that
actually moved it**, within `MerchantWalletEntitlement::EPSILON` (0.005, one unit of
`DECIMAL(15,2)`). This is the **corrected** form of the drift check in
`P4-F032-WALLET-RECONCILIATION-PROCEDURE.md` §Q-F032-5, not a copy of it. That check — and
`GateFReconciliation` R1 — sums every transaction, which produces two structural false positives:

- **The withdrawal lifecycle double-counts.** `available_balance` is reserved when a withdrawal is
  *requested*, so the later `withdrawal_paid` row carries `balance_after = balance_before` by
  design. Summing it debits the wallet a second time. `drift()` therefore joins only rows where
  `balance_after <> balance_before`.
- **A currency change rewrites balances with no ledger row at all**, so no sum over the ledger can
  reproduce the result. A wallet whose ledger spans more than one currency is reported as its own
  fact (`ledger_currencies`) rather than folded into a difference that would mean nothing.

The invariant is therefore **not** "equals the transaction sum". Implementing that literal sentence
yields a false drift report for every wallet that has ever paid out a withdrawal.

---

## 8. Actual store revenue (margin)

**Computed by.** `App\Support\Metrics\StoreRevenueMargin`.

**Definition.** What the merchant earned, net of the cost of goods.

**Source.** `store_order_financials.gross_profit`, which is
`(product_amount − discount_amount) − product_cost`.

**Which orders count is a stated choice, as in §1.** The definition names no status predicate, and
§0 is explicit that counting orders nobody paid for is the error this document exists to prevent —
so the default is **settled orders only** (`StoreRevenueMargin::__construct(settledOnly: true)`),
meaning `payment_status = 'paid'` and **not** §2's wider eligibility. §2 counts a
cancelled-but-captured order because the *shopper* really paid it; margin must not, because the
*merchant* did not keep it. Whichever way the flag falls, `notes()['basis']` records which was used.
Never silently pick one.

**The date column swaps with the basis.** Settled margin is dated by
`store_order_financials.paid_at`, all-orders margin by `store_order_financials.created_at`, because
an unsettled row has no `paid_at` to be dated by at all. A report that mixes the two bases is
comparing two clocks.

**THREE CAVEATS, AND THEY DO NOT BEHAVE ALIKE.**

- **`COST_UNKNOWN` is conditional.** `product_cost` is a snapshot of `products.cost_price` **at
  order time**; for any financial row written before the P1-SEC-44 fix it may be 0 or, historically,
  another store's cost. Where it is 0 the column reports the whole sale as profit — not an
  approximation, a 100% margin on goods that cost something. The flag is attached **only** when rows
  in the answer actually carry `product_cost = 0`, with `notes()['rows_without_cost']` giving the
  count, because attaching a warning to answers that do not have the problem is how a warning
  becomes furniture.
- **`EXCLUDES_SHIPPING_AND_TAX` is unconditional and only half true.** Shipping is excluded for
  every store — it is its own column. **Tax is excluded only when the merchant enters prices without
  it.** A store set to `TaxOption price_type = inclusive` carries tax inside `product_price`, which
  `Cart::cart_list*` passes into `PaymentService` as `$product_price`, so for that store this figure
  **includes** the tax and the caveat's claim is false. Found by independent review of P5-16; the
  `/finance` tile no longer makes the claim, but `MetricCaveat::MESSAGES` still does. Tracked as
  **GAP-213(d)**.
- **`EXCLUDES_PAYMENT_FEES` is unconditional and was disclosed on no surface at all** until
  ANA-006(c). `store_order_financials` has no fee column, so the arithmetic omits processing fees as
  completely as it omits shipping. Both are unconditional because the absence is total: there is no
  per-order signal that would let either be shown "only when it applies".

**Verification test.** An order whose product has no `cost_price` reports margin equal to
`product_amount − discount_amount` and is flagged cost-unknown, not silently treated as 100% margin.

---

## 9. Coupon redemption

**Computed by.** `App\Support\Metrics\CouponRedemption`.

**Definition.** Coupons actually consumed.

**Source.** `order_coupon_details` joined to the order.

**CONDITIONALLY AUTHORITATIVE, PER WINDOW** (was: blocked outright). The owner's instruction was
*"Review P4-F134 and P4-F135 before using coupon-redemption records as authoritative data."* That
condition is a **review**, not a permanent ban, and the review is done: both defects were measured,
fixed and mutation-proved on 2026-11-20 (`PHASE-04-FINDINGS-REGISTER.md` P4-F134/F135).

What each was, and what it means for history:

- **P4-F134**: `ordersave` recorded **no coupon redemption at all**, so caps never saw those orders
  — redemption **under-counted** by an unknown amount before the fix;
- **P4-F135**: a **refused** coupon still wrote `order_coupon_details` and `user_coupons`, burning
  the shopper's allowance — redemption **over-counted** by an unknown amount before the fix.

**The fix does not repair the records already written, and nothing reconstructs them.** Errors in
both directions exist in the back history and are still unquantified. So authority is decided
**per window**, not once for the metric:

| the window | verdict | mechanism |
|---|---|---|
| lies entirely inside the store's fully-recorded period | **authoritative**, qualified by the start date | `MetricCaveat::COUPON_REDEMPTION_COVERAGE` — deliberately **not** blocking |
| reaches back before the recording fix, or is all-time, or has no `from()` | **not authoritative** | `MetricCaveat::COUPON_REDEMPTION_UNRELIABLE` — the only member of `BLOCKING` |

`CouponRedemption::windowIsFullyRecorded()` decides which, and
`CouponRedemptionCoverage::forStore()` computes the fully-recorded start date by anti-joining
`orders` (`coupon_price > 0`) to `order_coupon_details` — **by measurement, never by a hardcoded
cut-over date**, because the fix date is not the same as the date a given store's records became
complete. A store with an unrowed discounted order *after* the fix is not complete, and says so.

**A merchant-facing figure must therefore state its period**, which the `Coupon discounts given`
tile on `/analytics` does: outside the complete period it renders *Not available* with the reason
rather than a number, because a number under a "this cannot be trusted" sentence gets read as a
number. **Campaign-redemption reporting over historical windows is still not supported.**

### 9.1 Which money a redemption is worth — owner ruling, 2026-12-13

**THE AMOUNT EXPRESSION IS `COALESCE(order_coupon_details.applied_discount_amount,
order_coupon_details.coupon_discount_amount)`, and it is a constant
(`CouponRedemption::AMOUNT_EXPRESSION`) rather than a literal because the figure now has two
readers.**

The owner ruled: *"the authoritative financial meaning of an applied discount is the actual monetary
amount deducted, not the configured percentage rate… use the existing server-derived
`applied_discount_amount` as the authoritative monetary value."* `coupon_discount_amount` is **not
reliably money**: `CouponDiscountAmountProducerCensusTest` measures seven producers and two of them
write the **configured rate**, so a 10% coupon that took 22.00 off a 220.00 basket contributed
**10.00** to this figure while a flat coupon contributed its real money, and the two were added
together.

**It is a COALESCE and deliberately not a column swap.** `applied_discount_amount` (`GAP-1401`) is
NULL exactly where no writer established one — every row written before that column existed — so a
swap would re-report the whole back history as `0.00`. The ruling's *"preserve historical records"*:
no migration, no backfill, and a pre-`GAP-1401` row keeps answering what it answers today.

**NEITHER CAVEAT NARROWS.** `COUPON_REDEMPTION_COVERAGE` / `_UNRELIABLE` are about which orders
recorded a redemption **at all**, not about which column the figure is read from. A window reaching
back before `P4-F134`/`P4-F135` is still both under- and over-counted. What changed is that the rows
it *does* have mean one thing instead of two.

**`FLOAT_PRECISION` still applies and its basis is unchanged**: both columns of the COALESCE are
`float()` on `order_coupon_details`. Per CLAUDE.md `$table->float()` emits a MySQL `double`, so
whether that caveat is right at all is a separate question held in the financial review pack
(`J24`) and is **not** decided here.

### 9.2 Per coupon — the same figure, grouped (`P05-10`, 2026-12-13)

**Computed by.** `CouponRedemption::byCoupon()` — *not* a second class, and the distinction is the
design. A per-coupon money report is one aggregation with a second **grouping**: it shares §9's
amount expression, tenant predicate, coverage doctrine and caveat pair, and the only difference is
`GROUP BY`. Two answers to one money question is the defect `P4-F120` **is**.

**Consequently the rows add up to the total above them**, which is asserted as an arithmetic
identity rather than described
(`CouponPerformanceIsTheSameFigureGroupedTest::test_the_rows_add_up_to_the_total_above_them`). A
merchant checks exactly that, and a report whose rows do not add up to its total is worse than no
report because they conclude the wrong one is broken.

**What a row is.** One per coupon **code as the order recorded it**
(`order_coupon_details.coupon_code`, never the current `coupons` row — a coupon can be renamed or
deleted and its money must not leave the report while staying in the total), carrying the money and
`COUNT(DISTINCT orders.id)`. The **money** sums detail rows, as the total does; the **order count**
is of orders, because `order_coupon_details` permits a fan-out and the pre-fix writers were not
idempotent.

**What it is still not.** No rate (the denominator is nobody's to choose) and no revenue
attributable to a coupon (which order total, refunds and currency mixing are an owner decision).
`CouponRedemptionsByCoupon` argues both exclusions at length and §9.2 reopens neither.

**Across tenants a row says how many stores it covers**, per `D-N42`'s rule for campaign traffic:
`coupons` is per store, so two tenants can each own `SPRING` and a grouped row merges them.

**Surfaces.** `Coupon performance` — a panel directly beneath the `Coupon discounts given` tile on
`/analytics`, its operator counterpart on `/platform/analytics`, and both downloads. Under the
blocking caveat the panel shows **no rows and the reason**; never a `0.00` beside a coupon code,
which is the claim *this coupon discounted nothing* in a state where no period could check it.

**Verification tests.** `CouponPerformanceIsTheSameFigureGroupedTest` (8 cases) — the identity, the
money-not-rate reading per coupon, the pre-`GAP-1401` fallback, the fan-out, a deleted coupon's row,
the deterministic order, cross-tenant isolation of an identical code, and every row carrying the
total's caveats. `CouponPerformanceReachesItsSurfacesTest` (8 cases) — both facades, both screens in
EN and AR, the store-count note on the operator screen and its absence on the merchant's, the
withheld state, and both downloads. `tests/Support/bin/mutate-p0510-coupon-performance.py` — 12
mutations, 11 caught and 1 declared survivor with its equivalence argument.
`tests/Support/Security/bin/verify-dn35-settlement-and-coupon-rows-on-mysql.php` section B — the
grouped read on **10.11.14-MariaDB under `ONLY_FULL_GROUP_BY` and `STRICT_TRANS_TABLES`**, which is
the half no Feature test can take: that the grouping is legal under the stricter mode at all (the
`P05-GATE-01` shape does not recur), that the COALESCE falls back over two real **`double`** columns,
that `COUNT(DISTINCT orders.id)` really defeats the detail-row fan-out on the engine, that the
largest-money ordering survives a server whose sort is not stable, and that the rows add up to the
total. Registered on `run-mysql-verifications.sh`. **23 checks / 0 failed**, and it bites: replacing
the amount expression with the bare legacy column reports SPRING at **60.00** (the RATE, 20+20+20)
against a real **50.00** (22+8+20) and fails two checks.

**What this does NOT discharge.** `P05-10`'s status stays **OWNER DECISION REQUIRED**. The owner's
`P4-F134`/`P4-F135` review is what would make a coupon figure authoritative in general, and a
disclosure stating that it is not does not perform that review — this row's own point (6) and
CLAUDE.md §4.1. The owner's 2026-12-13 ruling answers *which figure is the money*; it does not
answer *whether the redemption records may be treated as authoritative data*.

**Verification test.** `P05-03`(a) recorded that this section named none although tests for it
existed; these are the tests, named rather than written. `MetricLayerTest::test_coupon_redemption_over_an_all_time_window_is_never_authoritative`
and `::test_coupon_redemption_inside_the_recorded_period_is_authoritative` — the per-window verdict
in both directions. `CouponRedemptionCoverageTest` (10 cases) — the fully-recorded start date
itself: a store with no discounted orders, one whose every discounted order is unrowed and can state
nothing, the day-after rule, an order with two coupon rows counted once, an undated unrecorded order
counted without moving the start, and another store's unrecorded redemptions not affecting this one.
`MerchantAnalyticsFiguresTest::test_coupon_discounts_show_no_number_when_a_redemption_is_missing` —
that the merchant-facing tile withholds the number rather than printing one under the caveat.

### 9.3 The reports screen answered the same question differently; the owner ruled, and the two surfaces now agree (`P05-10`(5) · `P04-P2-03`, 2026-12-14)

*(Superseded heading, kept per this document's convention: "9.3 The reports screen answers the same
question differently, and the divergence is recorded rather than fixed (`P05-10`(5), 2026-12-13)".)*

**THE OWNER RULED, AND THIS SECTION'S OWN LAST PROMISE IS WHAT CAME TRUE: the record went red and
named what to update.** The ruling is *"actual server-calculated monetary discounts are authoritative
across orders, reports and customer-facing surfaces"*, with *"preserve legacy API compatibility and
historical records"* beside it. So the divergence below is closed by **re-pointing the reports
surface onto §9's basis**, not by writing a second definition for the same question.

**Two surfaces in this product answer "how much did coupons take off", and they now answer it off one
expression.** §9 is one of them. The other is `reports/_sales_stats`'s **`Coupon value applied`**
tile, rendered by `ReportController::order_reports_chart()`, `::order_reports_chart_data()` and
their period arms. Both now read
`COALESCE(order_coupon_details.applied_discount_amount, order_coupon_details.coupon_discount_amount)`
— §9 through `App\Support\Metrics\CouponRedemption` as a window total, the reports screen through
`App\Support\Reports\AppliedCouponDiscountPerOrder` **per order**, because its arms bucket money by
day or by month and narrow it per order by currency. The COALESCE is replicated *exactly*: any
departure from §9's own SQL would be a fresh divergence, which is the defect being closed.

*(Superseded: "…rendered by `ReportController::order_reports_chart()` and its four sibling period
arms from a running sum of **`orders.coupon_price`** — which `P4-F120` measured to be a **line-level
component**, not the applied total. On one order with one coupon they disagree, and the tile reports
the smaller number.")* That measurement is why the re-point was needed and is kept for it.

**The hint moved with the figure, which is the half of a re-point that is easiest to leave behind.**
`ReportFigureNote::couponValueApplied()` now reads *"The money coupons actually took off these
orders, as the server calculated it for each order, not the configured coupon rate. It is already
deducted from order value."* The clause `already deducted from order value` is **kept** and is still
true of the new figure: the whole applied discount is reflected in `orders.final_price`.
*(Superseded: "**The tile also states the reading `P4-F120` disputes, in the product's own voice.**
`ReportFigureNote::couponValueApplied()` is *The amount discounted by coupons, already deducted from
order value.* — so the divergence is not two figures with two names, which would merely be ambiguous;
it is a figure asserting it is the applied total while reporting a component of it.")*

*(Superseded: "**Nothing here changes either number or either sentence, and that is a boundary rather
than a shortfall.** Re-pointing the tile changes what a merchant's reports screen says about money;
correcting the sentence settles `P4-F120`'s reading by editing a string. Both are the owner's, and
`P05-10`'s own point (5) lodges the sentence on `P04-P2-03`.")* Both were the owner's; the owner has
now decided, and `P04-P2-03` is exactly where point (5) lodged it.

**THE PER-PERIOD SERIES WAS RE-POINTED WITH THE TILE, deliberately — re-pointing the tile alone would
have been the worse defect.** Tile and series are accumulated from one shared operand, this card has
already had a round in which a figure disagreed with the bars beneath it, and the CSV export writes
the series as a column. So all **18** sites that read the operand moved together: 10 tile
accumulations and 8 chart-series ones.

**WHAT DID NOT CHANGE, because the ruling's second clause forbids it.** No API response key and no
key's meaning — `order_coupon_details.coupon_discount_amount` still returns what it returned
(`D-28` / `P4-F150`), and `coupon_applied_amount`, the additive money key that ruling asked for,
**already existed** in `ApiController::apply_coupon()` at two sites and was left byte-identical. No
migration, no backfill and no historical row rewritten: a row written before
`applied_discount_amount` existed still answers from `coupon_discount_amount` through the COALESCE,
on **both** surfaces.

**The record that made the divergence impossible to lose is now the record that makes the agreement
impossible to lose.** `tests/Feature/Analytics/CouponValueAppliedDivergenceRecordTest` (8 cases, up
from 5) drives the real handler over HTTP and reads the tile out of the `html` key of its JSON body —
the exact bytes the merchant's browser is handed. On the fixture it has always used — **one order,
`coupon_price` 10.00, applied discount 22.00** — it now asserts that both surfaces read **22.00** and
that the difference between them is **0.00**, and it keeps the recorded delta of **12.00** by
recomputing the old basis live. The deleted ratchet was not replaced by a paragraph; it was
re-pointed, and it still fails in every direction that matters:

* either producer re-pointed off the authoritative basis → the agreement case is red;
* the tile re-pointed back to `orders.coupon_price` → the delta case reads 0.00 and is red;
* the per-day series re-pointed away from the tile → the series case is red;
* an `applied_discount_amount`-NULL row stops answering from the legacy column → the historical case
  is red (15.00 expected on both surfaces against the 4.00 in `coupon_price`);
* the hint re-worded away from what the figure now means → the hint case is red.

**The ratchet is still keyed on BEHAVIOUR, deliberately.** The rendered tile value, the per-day series
beside it and the hint sentence as the merchant reads it — not a line number and not a source
fragment. A re-point reddens it, a re-wording reddens it, and an insertion above either does not.

**One measurement taken on the way, stated as a measurement and not as a defect.** With no
`chart_data` and no `Date` the handler falls to its custom-range arm, whose both edges are
`date('Y-m-d', strtotime($request->Date))`; a null `Date` gives `strtotime('')` → `false` →
**1970-01-01 to 1970-01-01**, so every money figure in that arm reads 0.00. No product caller
reaches it — `reports/order_report.blade.php` always sends the period its `<x-ss.report-filter>`
has pressed, `year` by default — which is why the record names its arm instead of taking the
handler's fallback, and why this is recorded here rather than raised as a finding.

---

## 10. Shipping and tax

**Computed by.** `App\Support\Metrics\ShippingAndTax`.

**Definition.** Amounts collected on the merchant's behalf and largely passed through.

**Source.** `store_order_financials.shipping_amount` and `tax_amount` — **not**
`orders.delivery_price` / `tax_price`, because `RefundAmonut` zeroes `orders.delivery_price` on a
client-supplied boolean without recomputing `final_price`, so the order's own components can stop
agreeing with its total. The financial row is the snapshot taken at order time and does not move.

**Verification test.** An order whose `delivery_price` was later zeroed still reports its original
shipping on the financial row.

**Surfaces (`D-N35`, 2026-12-13).** *Shipping and tax collected* — a **panel of two rows** on
`/analytics` (column *Charge*, rows *Shipping charged* and *Tax charged*), its cross-tenant
counterpart on `/platform/analytics` with a currency column, and both downloads. **The two are never
added together**, for §3's reason applied to a different pair: tax is remitted and delivery is paid
to a carrier, so neither is the merchant's to keep and a single "shipping and tax" number answers no
question.

**`D-N36` IS DISCLOSED HERE, NOT ANSWERED.** The open inclusion question — whether *collected*
should exclude rows whose payment never arrived — remains the owner's, and the panel states the
basis it actually uses in its own words: *"Every order with a financial record in this period is
counted, whether or not it has been paid for."* That is the precedent §13 and §28 set for shipping a
figure that rests on an open owner question: state the basis, do not pick an answer.

**The row label is `Shipping charged`, reusing this project's existing key, and that is a
localisation decision with a measured reason.** `__('Shipping')` IS declared in `ar.json` and renders
*"النقل البحري"* — **sea freight** — a vendored artefact (`Shipping Class` is *"فئة السفن"*, ship
class, from the same hand). A declared key is not a correct key, and the localisation census can
only see the first, so the obvious label would have printed the wrong word on the Arabic page while
every ratchet read clean.

**WHY THIS LINE IS HERE AT ALL** is stated once, in §3's own Surfaces note: this metric was recorded
as *"computed by a class nothing instantiates"* by three requirement rows while its verification
test above passed. `OrderSettlementFiguresReachTheirSurfacesTest` and
`tests/Support/bin/mutate-dn35-settlement-figures.py` hold all five on their surfaces.

---

## 11. The rules that apply to every metric

1. **Name the record.** Every figure states whether it measures settlement (`orders`), entitlement
   (`store_order_financials`) or movement (`store_wallet_transactions`).
2. **Tenant predicate at the call site.** `Order` is not in `config/tenancy.php`'s `scoped_models`,
   so no global scope will add `store_id` for you — on any principal, operator included.
3. **Currency is not assumed.** `store_order_financials` carries `currency_code`;
   `order_refunds.refund_amount` carries none and is never converted. A cross-store total without
   conversion is meaningless.

   **Currency IDENTITY is a separate rule from currency conversion, and only the second one is
   forbidden** (FIN-SYM, 2026-11-22). `MetricResult::make()` keys its money buckets through
   `App\Support\Money\CurrencySymbol::code()` — three ASCII letters, case folded, or `''` — which
   settles two questions the earlier wording left open:

   - **Spellings of one currency are one bucket.** `usd`, `USD` and ` USD ` are the same currency
     and are summed. They were three buckets, each with a partial subtotal, and the figure was
     reported as mixed-currency. Summing them converts nothing; it recognises them.
   - **A recorded value that is NOT a currency code is not a currency.** It joins
     `MetricResult::UNKNOWN_CURRENCY`, the same bucket a `NULL` or empty `currency_code` goes to,
     because a writer that stored a symbol recorded no currency. P5-R14 measured that
     `Api\ApiController::place_order()` and `::ordersave()` really did stamp the store's SYMBOL
     into `orders.currency_code`, and owner decision D-N34 leaves those rows in place, so this is
     a live state and not a hypothetical. `assumingUnknownCurrencyIs()` then folds that bucket into
     the store's own currency **only when a caller opts in**, attaching
     `MetricCaveat::CURRENCY_UNRECORDED` and the exact amount assumed — no rate is applied, and no
     rate exists to apply (`currency_rates` holds current rates; nothing stamps one onto an order).

   What this cost before it was fixed was NOT an exception. `total()` does throw on more than one
   bucket, but every caller checks the bucket count first, so the figure was **suppressed or
   split**: a single-currency store's tile refused to show one number, the wallet surface offered a
   merchant a symbol as a currency beside its own code, and `MetricThreshold` skipped the
   comparison entirely, so a real floor breach went unreported.

   The one bucket key that is deliberately not a currency code is printed through
   `MoneyText::currencyLabel()` ("Currency not recorded"), never as the raw token.
4. **`FLOAT`, not `DECIMAL`, on `orders`.** ~7 significant digits on a currency that runs to
   millions. Aggregate on `store_order_financials` (`DECIMAL(15,2)`) wherever both are available.
   `MetricCaveat::FLOAT_PRECISION` states this of one figure; `MONEY_FLOAT_PRECISION` states the
   same measured thing of a row carrying several, where "This figure" cannot name which it means.
   Every money figure in `ReportController`'s report handlers is in this class — each is
   accumulated in PHP as `+= (float)` off `orders.final_price`, `delivery_price` or `coupon_price`.
5. **A metric with a known gap displays the gap.** §9 is blocked, §5 excludes partials, §8 has a
   cost caveat, §4 has a date caveat. A number that hides its own limits is worse than no number —
   which is the whole point of "trustworthy analytics".
6. **An export carries the same disclosure as the screen, as a COLUMN.** A caveat in a header
   preamble or a trailing comment line does not survive sorting, filtering or copying a range out
   of a spreadsheet, which is exactly what a merchant does to a downloaded file — so the
   disclosure is a column repeated on every row (`App\Support\Metrics\FigureCsv` for the
   `/analytics` and `/finance` figures; `figureNote` in the five `ReportController` export
   payloads, rendered by each view's client-side CSV builder).

   The sentence must be **read from one source, not restated**: `App\Support\Reports\ReportFigureNote`
   is what both the screen's `<x-ss.stat>` `:hint` and the export handler call, so the two cannot
   drift. This rule was vacuous until 2026-11-21 — `MetricCaveat` had zero consumers outside
   `app/Support/Metrics/` and `tests/`, so there was nothing on any report screen for an export to
   carry, and all five exports shipped a bare money column. The duplication is also what caused
   the divergence it was meant to prevent: the "Order value" definition was an identical literal in
   **four** blades, and two of those four carried the precision caveat beside it while two did not.

---

## 12. Customer retention and repeat purchase

**Computed by.** `App\Support\Metrics\CustomerRetention`.

**Definition.** Of the customers who can be recognised again, the share who ordered more than once.
`repeat_customers / identified_customers`. A **customer**, not an order: two orders from one person
is one repeat buyer, not two.

**Source.** `orders`, joined to `customers` by `orders.customer_id`, over a **declared basis**:

| basis | what it reads | honest about |
|---|---|---|
| `settled_only` (**default**) | INNER JOIN `store_order_financials` on `payment_status = 'paid'` | **authoritative** for what it covers, and blind to every order with no financial row |
| `all_orders` | `orders` alone | **all history**, and overstates retention by however much of the book was never paid |

`RetentionFigures::notes()['basis']` always says which was used. The default is the settled one by
the P5-2 gate: *a repeat-purchase rate computed over orders nobody has confirmed were paid is not a
retention figure.*

**Two exclusions, both reported as counts rather than assumed away:**

- `orders_without_identifiable_customer` — a guest order cannot be attributed to a person, so it
  cannot be a first or a repeat purchase. Excluded from both numerator and denominator.
- `orders_without_ledger_row` — on the settled basis, an order the ledger cannot see. Reported
  **by count, never by a cut-over date**, for the reason given in §9.

**Null is a real answer.** `repeatRate()` returns `null`, not `0.0`, when no order in the window
belongs to an identifiable customer: there is nothing to divide by, and zero would claim every
buyer is a one-time buyer.

**Its period is not the dashboard's.** A repeat purchase needs two orders, so a thirty-day window
systematically reports a store as less loyal than it is. The `Repeat purchase` tile measures over
`LedgerCoverage::window()` — the span the financial record can vouch for under owner decision
**D1** — and prints that period beside the figure: *all time* when coverage is complete, *from
&lt;date&gt;* when it is not, and nothing at all, with the reason, when the ledger can vouch for no
period yet.

**Not built, and not inferred:** cohort retention, churn and new-vs-returning *trend*. Each needs
either a subscription record or an assumption about what counts as churned; the plan invents neither.
**This line also said "lifetime value" until 2026-11-30, and that is now wrong rather than cautious:**
§15 defines what one customer is worth on §2's collected basis and on §6's retained basis, both
computed by `CustomerLedgerMoney` and both on merchant surfaces. What remains unbuilt is a
*predicted* lifetime value, which would need the churn assumption this paragraph refuses — and the
repointing of the shipped `Total Spend` figure, which is an owner decision (`P05-08`).

**Verification test.** `P05-03`(a) recorded that this section named none although tests for it
existed; these are the tests. `MetricLayerTest::test_a_customer_who_ordered_twice_is_a_repeat_customer_and_one_who_ordered_once_is_not`
— the customer-not-order rule; `::test_two_unpaid_orders_are_not_retention_but_are_counted_when_the_basis_says_so`
— the declared basis in both of its settings; `::test_retention_refuses_another_tenants_customers`
— the tenant predicate. `MerchantAnalyticsFiguresTest::test_repeat_purchase_is_measured_over_the_ledgers_own_period`,
`::test_repeat_purchase_shows_nothing_when_the_ledger_can_vouch_for_no_period` and
`::test_repeat_purchase_discloses_the_orders_it_excluded` — the period this figure uses instead of
the dashboard's, the null answer, and the two exclusions reported as counts.

## 13. Storefront conversion

**Computed by.** `App\Support\Metrics\MerchantAnalyticsFigures::conversion()` — a presenter figure, not a
`Metric` subclass, declared as such in `MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS`.

> **Written from the shipped code on 2026-11-22, not ahead of it.** The `Conversion` tile reached
> `/analytics` with P5-5 and had no entry here: the definition lived only in the docblocks and
> on-screen hints of `MerchantAnalyticsFigures`. `GAP-155` recorded that as "conversion has no
> definition" with a next action of asking the owner. Engineering had by then already settled the
> only basis the data supports and disclosed its limits on the tile, so this section specifies what
> is there. It decides nothing new.
>
> **THE OWNER HAS NOT RULED ON THIS BASIS, AND THIS SECTION IS NOT THAT RULING.** The traced
> requirement (`P05-07`) expects *"visitors or sessions against orders"*. What ships is neither: it
> divides by **page views**. Whether that satisfies the requirement, or whether a visitor- or
> session-based figure is wanted, or whether conversion should be withdrawn until one exists, is
> still the owner's to say and stays open on `GAP-155`. Documenting a shipped figure is `ANA-008`;
> it does not make the figure approved.

**Definition.** Orders placed in the period divided by storefront page views recorded in the same
period, as a percentage to two decimals: `orders / page_views × 100`.

**Source.** Two records that nothing joins:

| | what it reads | counted by |
|---|---|---|
| numerator | `orders` for the store — **every** order, whatever its payment or fulfilment state | `order_date` |
| denominator | `shetabit_visits` for the store — one row per themed storefront request | `created_at` |

The numerator is the same count as the `Orders` tile beside it (`countOrders()`), so the two
cannot disagree. A paid-orders rate would be a different metric; it is not built.

**A page view is not a person and not a session.** The tile says so in words every time: *"the
same visitor browsing five pages is five, and automated traffic such as search-engine crawlers and
link previews is included."* Nothing in the log distinguishes a crawler from a shopper.

**It is a ratio of two counts, not a funnel.** No visit row is linked to an order row — there is no
cart token or session key carried onto an order — so the figure cannot say *which* visits became
orders. Conversion **by device, by source or by campaign is therefore not derivable** and is not
shown; that is a schema limit recorded under `ANA-004`, not a gap waiting for a query.

**Null is a real answer.** With no page view in the period the tile shows no figure and says
there is nothing to divide by. `0%` would read as a failing store; the truth is no data.

**More orders than page views is possible, and is stated.** Some orders arrive by a route that
logs no page view. The tile then says so rather than printing a rate above 100% unexplained.

**Coverage is disclosed, and the period is not silently narrowed.** Page views are attributed to a
store only from the first row carrying its `store_id`. A period that starts before that date is
only partly covered, and the tile names the date. The window stays exactly as the merchant asked
for it — re-scoping it would answer a question they did not ask and make this tile disagree with
the `Orders` tile.

**The change against the earlier period is in percentage POINTS.** `2.10%` rising to `2.80%` is
`+0.70` points; calling it `+33%` is how an analytics screen overstates a small movement. And
**no change is shown at all** when the earlier period has no page views, or when it reaches back
across the date page views began to be recorded — its figure would be understated, and the
comparison would report a trend that did not happen.

**Verification test.** `MerchantAnalyticsFiguresTest` — orders over page views, and no figure with
the reason when there are no page views. `ConversionBaselineTest` — the change in percentage
points, rising and falling, and no rate rather than a rise from zero when the earlier period has no
page views. `VisitCoverageStartTest` — the coverage date is this store's own, the partly-covered
sentence appears only when the period really starts before it, and no comparison is shown when
the earlier period straddles that date.

**Computed by** `MerchantAnalyticsFigures::conversion()` and `::rateComparison()`. It is a screen
figure and deliberately **not** a class of the `Metric` family: that base reads the three money
records of §0, and this reads none of them.

**Not built, and not inferred:** a visitor- or session-based rate; conversion by device, source or
campaign; a paid-orders rate; attribution of any order to any visit.

## 14. Campaign arrivals

**Computed by.** `App\Support\Metrics\MerchantAnalyticsFigures::campaigns()` — a presenter figure, not a
`Metric` subclass, declared as such in `MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS`.

> **Written from the shipped code on 2026-11-22.** `GAP-161` recorded marketing performance as
> having "no slice and no metric definition". Half of that was overtaken — the arrivals panel
> shipped under P5-5 — and half is a limit of the data. This section specifies the half that
> exists and names the half that cannot.

**Definition.** For each `utm_source` / `utm_campaign` pair, the number of storefront requests in
the period whose **landing address carried that tag**.

**Source.** `shetabit_visits.url` for the store, by `created_at`. The tags have been recorded all
along — the visit logger keeps the query string and redacts only credential-shaped parameter
names, which `utm_*` do not match — and nothing displayed them before this panel.

**It counts ARRIVALS — not people, not sessions, and not revenue.**

- **Not people or sessions.** A shopper who arrives on a tagged link and then browses five untagged
  pages is **one** row here and **six** page views on the tile beside it. The two columns are not
  comparable and the panel says so, because the layout invites exactly that comparison.
- **Not last-touch.** Only the request that actually carried the tag is counted. No tag is carried
  forward across a visit.
- **A campaign with no source is not shown.** `utm_campaign=spring` alone names a campaign and not
  where it ran; a row labelled only `spring` beside `spring — newsletter` would read as a third
  channel. This is a judgement, recorded as one. **The converse is kept:** a source with no
  campaign is a real statement about where traffic came from, so it is shown and labelled as
  having no campaign name.
- `utm_term` and `utm_content` are ad-level and are not shown.

**CAMPAIGN REVENUE AND CAMPAIGN CONVERSION ARE NOT BUILT, AND MUST NOT BE BUILT BY INFERENCE.**
They need the link §13 says does not exist: a visit row tied to an order row. A per-campaign
revenue figure derived from tags alone would be an invented attribution, which this plan's own
rules forbid. `GAP-161`'s revenue half is therefore **blocked on the schema**, not unimplemented:
it becomes buildable only if an order starts carrying the identity of the visit that produced it,
which is a persistent schema change and so an owner decision.

**The list is bounded, and says when the bound is reached.** Only the most common tagged landing
addresses are read; when the cap applies the panel states it, because a silently truncated
breakdown reads as a complete one.

**Verification test.** `CampaignTrafficTest` — tagged landings counted per campaign; untagged
requests absent; a source without a campaign kept; the letters `utm` elsewhere in an address not
mistaken for a tag; another tenant's campaigns never shown; and the breakdown present in the
export as well as on the screen.

**Computed by** `MerchantAnalyticsFigures::campaigns()` and `::campaignTags()`. A screen figure,
not a class of the `Metric` family, for the reason given in §13.

**Not built, and not inferred:** revenue, orders or conversion per campaign; a people- or
session-based count; multi-touch or last-touch attribution; spend, cost per arrival or return on
ad spend — no campaign cost is recorded anywhere in this product.

## 15. What one customer is worth: collected, and retained

**Computed by.** `App\Support\Metrics\CustomerLedgerMoney`.

**Why this section exists.** `GAP-156` states the defect in one line: *every money-bearing customer
figure counts cancelled, unpaid and refunded orders, and no customer metric is defined in this
document*. Both halves were true. The customer timeline, the merchant customer list and its
financial filter, and the admin API all read `SUM(orders.final_price)` with no payment predicate at
all, so a shopper whose only order was cancelled before delivery read as a paying customer, and a
merchant could build a segment out of money nobody ever handed over.

**The predicate cannot live on `orders`, and that is a decision, not a preference.** Owner decision
**Option A**, quoted verbatim in `Order::order_status_change()`: *"`orders.payment_status`
represents the customer's actual payment settlement. Cancellation must not rewrite a captured
payment as Unpaid merely to trigger wallet reversal. Represent cancellation and financial reversal
reasons in the existing financial ledger structures."* So the cancel branch leaves
`orders.payment_status` alone and `OrderEntitlementReversal` records the reversal in the ledger
instead. **No filter on `orders.payment_status` can exclude a cancelled order.** The money has to
come from the ledger, which is also where §2 and §6 already read it.

**Two figures, and the whole point is that they differ.**

| figure | section it applies | includes money later reversed? | answers |
|---|---|---|---|
| **Collected from this customer** | §2, per customer | **yes** | *has this person ever paid us?* |
| **Retained from this customer** | §6, per customer | **no** | *what is this person worth to the business?* |

A paid-then-cancelled order makes them disagree by exactly the captured amount. That disagreement
is information, not an error: the shopper really did pay, and the merchant really did not keep it.

**NEITHER IS EVER PRINTED UNDER THE OTHER'S NAME.** They carry different machine keys
(`customer_collected_payments`, `customer_net_retained_receipts`), and a surface that shows one
labels it for what it is. This is the rule §11 states generally, written out here because the two
quantities are close enough to be confused and far enough apart to matter.

**Source.** `collected` reads `store_order_financials.paid_amount`, dated by `paid_at`, under §2's
own inclusion rule — `paid`, plus the reversed-but-captured states where `paid_amount` is still
above zero because P4-F124 deliberately preserves it through a reversal. `partially_paid` is
**included**, stated here as §11 requires rather than chosen silently: such a row holds real money
the shopper handed over, and excluding it would commit the exact under-count §2 exists to prevent.
`retained` reads the signed sum of order-referenced `store_wallet_transactions`, dated by
`created_at`, which is §6's preferred computation for §6's own reason — every movement is typed,
reasoned and written once, so a reversal subtracts itself without this layer restating the rule.

**Which orders are this customer's** is not decided here. `Customer::ownStoreOrders()` already
answers it for the product — directly by `orders.customer_id`, and for a customer with no such
orders by matching unattributed orders on the billing e-mail — and the figures follow that answer
rather than inventing a second one. A figure that covered a different order set from the
`Total Spend` beside it would read as a payment difference when it was really an attribution one.

**`customer_id <= 0` is refused, not aggregated.** `orders.customer_id` is `INTEGER DEFAULT 0`, so
"nobody attached" and "customer zero" are one value. §12 excludes such orders from a store-wide
rate and reports the count; for a figure *about one person* it is worse than a caveat, because id 0
would return every unattributed order the store ever took, presented as one shopper's history.

**Two coverage boundaries, reported by count rather than assumed away** — the §9 rule:

- `orders_without_ledger_row` — an order the ledger cannot see. `store_order_financials` is written
  only by `OrderObserver::created()` and was never backfilled, so orders predating it have no row
  and contribute nothing. Without this count the new figure would silently under-report to 0.00
  where the old one over-reported, and `MetricCaveat::ENTITLEMENT_RECORD_INCOMPLETE` would not fire.
- `movements_without_resolvable_order` — `store_wallet_transactions.reference_id` carries **no
  foreign key**, so an order-referenced movement whose order row is gone resolves to nothing. It is
  excluded from the per-customer figure, which is why the sum of every customer's `retained` need
  not equal §6 for the same store and window.

**Verification test.** `CustomerLedgerMoneyTest` — a paid order in both figures; a paid-then-
cancelled and a refunded order in `collected` but not in `retained`; an unpaid order in neither; a
never-paid cancellation contributing no row; another tenant's orders for the same customer id
absent; a ledger row whose order belongs to another store absent; two currencies kept apart and
refused a total; an order with no ledger row contributing nothing rather than a guess; repeated
movements on one order counted once; a movement of another reference type not attributed; a
voided movement excluded; bounded windows on both figures, including the case that tells
*dated by the movement* apart from *dated by the order*; the bulk read agreeing with the single
read and not leaking between customers; and `customer_id <= 0` refused.

**Computed by** `CustomerLedgerMoney`.

**Not built, and not inferred:** customer lifetime value, VIP or segment eligibility, churn, and
any refund policy. Each is a business choice this document does not hold, and §11's rule applies —
the quantities are supplied and the choice is left to whoever is entitled to make it.

### 15.1 A third boundary, found by a test that failed for the right reason

The two figures read two different tables, so there are **two** ways the record can fail to answer
and only one of them is `orders_without_ledger_row`:

- **The financial record cannot see the order.** Counted per customer; fires
  `ENTITLEMENT_RECORD_INCOMPLETE`; applies to BOTH figures, because both cover the same order set.
- **The financial record says money was collected and the wallet holds no movement against it.**
  `syncFromOrder()`'s early return blocks a late-collection wallet credit (AUD-3), so this is a
  live divergence rather than a theoretical one. Left alone it renders as *collected 125.00,
  retained 0.00* — which reads as "every penny was refunded", a claim about that shopper that
  nothing in the data supports. The retained figure is therefore **withheld**, not zeroed.

**Counted by ROWS, never by the amount, and the two cases are opposite.** A retained figure of 0.00
reached by one credit and one equal debit is a real, fully-refunded zero and must be shown; a 0.00
reached by there being no movement to read is an absence. Only `rowCount()` separates them.

### 15.2 What a merchant may filter on, and what an absence means there

Both figures are offered as customer-list filter fields (`Payments Collected`, `Net Retained`)
**beside** `Total Spend`, never instead of it. Repointing `Total Spend` would have changed which
customers an existing saved segment returns with nothing on screen to say so, and an absence from a
list is the hardest thing in a product to notice.

A filter needs a scalar where a tile can refuse, so the comparison distinguishes three states —
`CustomerMoneyFigures::filterValue()`:

| state | value | why |
|---|---|---|
| no orders attributed at all | `0.0` | nothing to collect and nothing unknown; belongs in "less than" |
| orders, all covered | the sum (may be `0.0`) | a customer who has genuinely paid nothing is a real zero |
| orders the record cannot see, or the wallet divergence above | `null` | unknown; excluded from **both** directions, since including it either way asserts a figure nobody has |

`applyNumeric` skips a null for every operator, so the naive implementation — `comparable()`, which
answers null for any empty ledger — would have dropped exactly the customers a re-engagement
segment is looking for. **The filter refuses precisely what the tile refuses**, so the list can
never select on a number it declines to print.

**Surfaces.** Customer timeline, merchant customer list and its filter, the filter fragment at
`GET /customer-filter-data`, and the admin API's `ledger` block on `customerlist` and
`/customer/orders`. All of them go through `CustomerMoneyFigures`, so display and selection cannot
drift. `Total Spend` / the API's `total_spend` keep their shipped values and now carry a caveat
saying they are order value and not money received.

**THIS PARAGRAPH SAID "ALL FOUR" AND THE FOURTH WAS MISSING, which is worth recording because it is
the failure this whole section exists to repair, committed again inside the repair.**
`resources/views/customer/filter.blade.php` is a SECOND copy of the customer list — the `<tr>` rows
`CustomerController::CustomFilterData()` returns — and it went on printing `total_spend` as a bare,
unlabelled money cell with neither ledger figure beside it. The duplication is why it was missed,
and this exact pair had already produced a defect for the same reason: `P2.5-R-06` found all three
numeric filter faults in *both* `CustomerDataTable::query()` and that method, six instances of three
bugs, because a reader who repaired one copy had not repaired the screen.

It was also the one place §15.2's own rule did not hold. `CustomerListFilter::NUMERIC_FIELDS`
carries `Payments Collected` and `Net Retained`, and `apply()` is shared, so that fragment could
*already* be filtered by a ledger figure while showing only order value — the opposite of "the
filter refuses precisely what the tile refuses, so the list can never select on a number it
declines to print".

The fragment has no header of its own and cannot borrow the list's by position
(`buildDataTableColumn()` prepends a hidden `id` column, and a checkbox column where bulk delete is
on), so each of its money cells carries its own label, taken from the same words as the list's
column titles. The full order-value sentence is the cell's `title` rather than a visually hidden
span: `P5-11` found nine honesty sentences clipped to 1×1 with no reveal rule and ruled that a
caveat must be **visible**, and on this surface the visible disclosure is the label itself.

**A fifth surface is now a test failure rather than a discovery.**
`tests/Unit/Metrics/CustomerMoneyFigureCensusTest` counts every call site of the two per-customer
money methods and every per-customer `SUM(orders.final_price)`, comment-stripped and keyed on the
call rather than on a word, declares each with what stands beside it, and asserts every printing
surface still names the resolver. Two of its six cases redden when either half of this repair is
reverted.

**One attribution question is left open, deliberately.** The two admin API endpoints attribute
`orders`/`total_spend`/`aov` by `customer_id` alone, while `Customer::ownStoreOrders()` — which
these ledger figures follow, so that a figure and the `Total Spend` beside it cover one order set —
falls back to matching unattributed orders on the billing e-mail for a customer who has none of
their own. So those endpoints can report `orders: 0` beside a non-zero collected figure. Which rule
is right is a product question, not a correctness one; the payload states `attribution` rather than
a guess being made.

**Verification test.** `CustomerMoneySurfacesTest` — the filter fragment carrying both ledger
figures beside an order value that counts a refunded and a never-paid order, its order-value cell
stating that it is not money received, and a figure the record cannot produce withheld there rather
than printed as 0.00 (with a positive control on the same fragment, because "Not available appears"
is otherwise satisfied by a fragment that prints it for everyone); the tiles in the customer's own
currency and not the viewer's; the two figures differing on a refund; an unpaid order as a real zero; an
uncovered order withheld with its count; two currencies listed and never added; a storeless
customer refused; the wallet divergence withheld and its fully-refunded opposite shown; the filter
selecting on the printed figure, keeping a never-paid customer in "less than", excluding an unknown
one both ways, refusing the divergence case, never crossing tenants, and leaving `Total Spend`'s
selection unchanged; the dropdown's field names matching the filter's exactly; and the API carrying
both figures with their notes, keeping `total_spend` unchanged, sending `null` rather than 0.00 for
an unreadable figure, listing no other tenant's customer, and refusing another tenant's store.

### 15.3 Customer lifetime value — which of these two figures answers it

**Computed by.** `App\Support\Metrics\CustomerLedgerMoney::collected()`, over an unbounded
window. **It is not a new computation**, and that is the answer rather than a limitation of it.

**Why this subsection exists.** `P05-08`'s next action read *define customer lifetime value against
§2 (collected payments) rather than §1 (GMV), then repoint the surfaces* — and §15 above closed
with *"Not built, and not inferred: customer lifetime value …"*. Both statements were true at once,
because they are about different things. What §15 declines to build is a **predicted** or
**modelled** lifetime value: a forecast of future spend, a discount rate, a churn probability, a
margin assumption. What `P05-08` asks for is which **recorded** quantity answers the question *what
is this customer worth* — and that question has a record-based answer this product already computes.

**Definition.** A customer's lifetime value is the money that customer has settled with this store,
over all time, read from the financial record: §15's `collected` figure with no window. Machine
key `customer_collected_payments`; the surfaces label it **Payments collected**.

**Source.** §2's, unchanged: `store_order_financials.paid_amount`, dated by `paid_at`, over the
order set `Customer::ownStoreOrders()` defines, scoped to the customer's own store. §15's inclusion
rules apply verbatim — `partially_paid` rows are included, and the reversed-but-captured states are
too, because `paid_amount` survives a reversal by P4-F124's design.

**It is defined against §2 and NOT §1, and the difference is the whole point.** §1 (GMV) is the
value of the orders a customer placed. It counts cancelled, refunded and never-paid orders in full,
because owner decision **Option A** forbids a predicate on `orders.payment_status` — see §15 — so
no filter can turn it into money. It is the figure the surfaces call **Order Value** and the admin
API calls `total_spend`. **A lifetime value taken from it would be the value of orders, not of a
customer**, and a shopper who cancelled everything would read as valuable.

**Why `collected` and not `retained`.** §15's table already answers it. `retained` (§6) excludes
completed reversals, so it answers *what did the business keep* — a question about the business.
`collected` answers *what did this person pay* — a question about the customer, which is what
lifetime value is. Both are printed, both are labelled, and neither is ever shown under the other's
name (§11).

**Inclusion and exclusion.** Every rule is §15's and none is added here. In particular: an order the
ledger cannot see contributes nothing and is **counted and reported**, not assumed to be zero;
amounts in more than one currency are listed and never added; and `customer_id <= 0` is refused
rather than aggregated, because id 0 would return every unattributed order the store ever took,
presented as one person's lifetime.

**Known limits, stated because `ANA-007` requires it.**

- **It is a history, not a balance.** Money later cancelled or refunded is included. The figure
  beside it (`retained`) is what survives reversal, and the two differ by exactly the reversed
  amount.
- **It reaches back only as far as the financial record does.** `store_order_financials` is not
  backfilled, so a long-standing shopper whose orders predate it has an **unreadable** figure, not
  a zero one. The count of orders the record cannot see is in the hint.
- **No prediction of any kind.** No expected future spend, no discount rate, no churn model, no
  margin. Each is a business choice, and §11's rule applies: the quantity is supplied and the
  choice is left to whoever is entitled to make it.

**What changed on the surfaces, and what deliberately did not.** The collected figure now **says in
words** that it is the lifetime-value figure and that it covers all time
(`CustomerMoneyTiles::lifetimeValueHint()`), and the sentence under **Order Value**
(`CustomerMoneyTiles::spendHint()`) now names it, because Order Value is the figure a merchant
reaches for first. **No value moved.** `total_spend`, the saved segments that filter on it and the
admin API's `total_spend` key all keep their shipped meaning: repointing them would change which
customers a live saved segment returns without a merchant being able to see that it had, and the
API key is a public contract that belongs to the owner. On the admin API the lifetime-value figure
is already carried as `ledger.payments_collected`, with `ledger.period` reading *all time* and
`ledger.order_value_note` carrying the caveat for the `total_spend` the app already shows.

**Verification test.** `CustomerMoneySurfacesTest` — `lifetimeValueHint()` naming lifetime value
and its window; `spendHint()` naming the figure that answers it while keeping its own
*not money received* clause; the sentence reaching the **rendered** collected tile on a customer
whose figure is readable (so the hint is on a number and not on a refusal); and the customer
timeline printing it, driven over HTTP as the merchant who holds `Show Customer` rather than by
rendering the view with a hand-built variable set.

### 15.4 `Average Order Value` — defined, denominated, and attributed the same way on every surface

**Computed by.** `App\Support\Customers\CustomerOrderValue::averageOrderValue()`, reached through
`App\Models\Customer::aov()`. **There is now a class, and that is the change**: this subsection
used to open *"**There is no class**, and saying so is the point"*, and the point it was making was
real — the quotient was written out five times (`CustomerDataTable`'s `aov` closure,
`customer/filter.blade.php`, `CustomerListFilter::figureFor()`, and twice inline in
`Api\DashboardController`), each copy with its own guard, its own rounding and its own idea of what
"no average" looks like, two of them read by a shipped phone app and three by the merchant's desk.
`P05-04` (lane L, 2026-12-06) collapsed them into one.

**Definition.** The mean value of the orders attributed to one customer, in the store's own
currency: the **order value** (`Customer::total_spend()`, the figure the grid labels *Order Value*)
divided by the **number of orders that value came from**,
rounded to two decimals. `null` — rendered *Not available* — when there is no such order.

**Inclusion.** Every order attributed to the customer by `Customer::ownStoreOrders()`, whatever its
payment, cancellation or refund state. Owner decision **Option A** means no predicate on
`orders.payment_status` can change that (§15), so this is an average **order value** and never an
average payment. It is not the `collected`/`retained` pair of §15 divided by anything, and neither
of those is ever shown under this name (§11).

**Exclusion, stated so a merchant can argue with it.**

- A **reissue** is never counted. `OrderReplacement::cancelAndReplace()` copies the original's
  `final_price` onto a second row, so counting it would double both halves of the quotient
  (`Order::withoutReissues()`, `DATA-007`).
- **Imported historical orders ARE counted.** A merchant imports their history precisely so a
  customer's record is complete; `newSales()` would hide it and make a migration look like a loss.
- A **guest order whose billing record carries no e-mail** is attributed to nobody, by design — an
  "identifier" that is really the absence of one would hand one customer the store's whole guest
  book (`GAP-156`).
- Matching on the fallback limb is **exact e-mail equality**: no alias handling, no phone match, no
  case folding beyond the database's own collation.
- The fallback is **all-or-nothing**: a customer with one directly-attributed order gets that one
  and no e-mail matches at all.
- **Money in another currency is left out of the numerator** and named beside the figure, never
  added and never converted.

#### The three decisions `P05-04` took, each replacing a question this subsection used to hold open

**`D-L-AOV-1` — one attribution rule, `Customer::ownStoreOrders()`, on the web and on the admin
API.** This subsection previously recorded the divergence as *"measured, not a worry"*: the grid
read the customer's own `customer_id` rows for their store, or — for a customer with none — their
billing e-mail among that store's unattributed orders, while `Api\DashboardController::CustomerList()`
and `::getCustomerOrdersApi()` counted and summed on `customer_id` and `store_id` **only**. So a
customer whose orders carried no `customer_id` — the ordinary state of someone who checked out as a
guest before registering — read a real figure on the panel and `0` on the phone, for the same
person. `GAP-156` left the choice open as *"a real product question (which rule is right), not a
correctness one"* and flagged it on the response with an `attribution` key instead.

It is decided on the merchant's reading: **the rule that finds the orders.** A registered shopper's
earlier guest orders are genuinely theirs. Two further grounds, both measured rather than argued:
the API's own `ledger` block already followed `ownStoreOrders()`, so one response reported money
collected from orders its `orders` key said did not exist; and `getCustomerOrdersApi()` **lists**
those orders in full detail beside the figures, so it answered "0 orders" on a screen showing two.
The `attribution` key stays — it still says which limb produced the figure — but it no longer
reports a difference between surfaces.

*What this changed on a shipped contract:* the keys, their types and their meaning are unchanged;
for a guest-only customer the values rise from `0` to the truth. No new status code.

**`D-L-AOV-2` — an undefined average is `null` and renders *Not available*, never `0`.** The old
guard was `if ($customer->total_spend() && $customer->Ordercount())` — **truthiness** — so `0` meant
three different facts in a column a merchant **sorts and segments** on: this customer has no orders;
their orders really come to `0.00`; and (once the money was denominated) they trade only in a
currency this figure cannot add. §15's ledger figures already send `null` for an amount they cannot
read and the grid already prints *Not available* for them **on the same row**, so this makes one
screen self-consistent rather than introducing a convention.

*On the API the key stays a formatted string and is never null*, because the shipped Flutter app
reads it as a display string and a `null` there is a parse failure rather than a better figure. The
fact travels beside it: **`aov_available`** (false for a customer with no orders and for one whose
orders are all in another currency, and for nobody else) and **`aov_note`**, which carries the
reason plus the currency disclosure. Rendering those words in the app is a Flutter change and is not
in this slice.

**`D-L-AOV-3` — the money is denominated; the count is not.** This subsection used to record *"It
adds currencies"* as a limit, noting that §28 refuses that for the ranking cards and §11 rule 3
forbids conversion inside a metric, and that *"this figure is older than both and is not repointed
here"*. It is repointed now, by the rule this project has settled four times (`P5-R7-C`, `ANA-TOP`,
`P5-R7-A`, `P05-05`) and through the same class, `App\Support\Reports\ReportCurrencyNarrowing`, so
the customer list and the sales report cannot drift about what a mixed-currency store is told:

- count the store's own configured currency (`OrderCurrencyStamp::configuredCodeFor()`);
- fold in orders that recorded **no** currency, counted in the store's currency, and say how much
  (`D-N34` leaves those rows untouched);
- list what was earned in other currencies, **never** added and **never** converted.

**A count is not denominated.** `Customer::Ordercount()` keeps every attributed order whatever
currency it recorded, because narrowing it would hide an order the merchant really received and
leave them no way to see that it existed. The **average** divides by the orders whose money is in
the numerator (`CustomerOrderValue::valuedOrders()`), so the quotient's two halves carry one
predicate. Dividing denominated money by every order would under-state the average by exactly the
proportion of foreign trade — a wrong answer that looks plausible.

#### The project had already answered this once, in the place a reader would not look

`App\Support\Reports\CustomReportAccumulator` has computed the custom report's own AOV as
`round($bucket['value'] / $bucket['valued'], 2)`, with **`null`** when `valued` is `0`, since the
custom-report slice shipped — denominated numerator over the count of the orders that numerator came
from, and no average of no orders. All three of the decisions above are therefore *the same answers
this product already gave on its other AOV surface*, applied to the customer list rather than newly
invented for it. That is the strongest available argument that `D-L-AOV-1`..`3` are consistent
rather than merely defensible, and it is also the reason the two figures can now be compared: a
merchant building a custom report by customer and reading the grid beside it gets one definition.

#### Two limits that remain, and are limits rather than open questions

- **The two API endpoints format money differently, and that is now a decision.**
  `CustomerList()` returns digits (`number_format`), `getCustomerOrdersApi()` returns a symbol
  (`currency_format_with_sym`), for `aov` and for `total_spend` alike. The **quantity** is unified;
  the **shape** is deliberately left alone, because a money string's shape is the one thing a client
  parses — "5.00" against "$5.00" — while a magnitude is read as text. Unifying it is a
  public-contract change with a real breakage mode and no merchant-facing benefit.
- **`ActivityLog::totalspend()` is a different figure and is not this one.** The customer timeline's
  spend tile reads an activity window, not a lifetime, and is denominated separately. It is named
  here only so a reader does not take the two for one.

**Verification test.** `CustomerAverageOrderValueTest` — every figure hand-computed from a stated
fixture, both surfaces driven for every case, including
`::test_a_customer_with_no_orders_has_no_average_rather_than_an_average_of_zero`,
`::test_a_customer_whose_orders_really_sum_to_zero_is_not_the_same_as_one_with_none`,
`::test_the_average_counts_only_the_store_currency`,
`::test_the_order_count_keeps_every_order_whatever_its_currency`,
`::test_the_admin_api_finds_a_guest_only_customers_orders_the_way_the_web_does`,
`::test_a_replacement_order_is_still_not_a_second_order` and
`::test_a_customer_with_no_store_reads_no_stores_orders` — that last one because an empty tenant
predicate is a *silent success* in SQL, so "no orders matched" and "no store was asked for" have to
be distinguishable on the screen rather than both reading `0.00`. Then
`CustomerOrderAggregateTenancyTest` for the tenancy of both inputs,
`CustomerGridFilterTest::test_the_grid_narrows_on_aov` and
`CustomerNumericFilterOperatorsTest` for the filter axis, and
`AdminApiCustomerReadPermissionTest` for who may read it at all. The mutation roster is
`tests/Support/bin/mutate-p0504-customer-average-order-value.py` — **20 entries, 18 caught, 2
declared survivors**.

**Three censuses moved with this figure, and none of them is in the behavioural test's reach.**
Recording them here because a reader auditing §15.4 should be able to see what else had to change
for the arithmetic to live in one place, and because all three were found by a suite run *after*
the slice read green, not by the slice:

- `CustomerMoneyFigureCensusTest::METHOD_SITES` gained `Api\DashboardController`. The two admin
  endpoints used to build their own sum, so they were in the *raw* census; they now call
  `Customer::total_spend()`, `::Ordercount()` and `::aov()`, so they are a method call site. That
  migration between two censuses **is** `D-L-AOV-1` as the instruments see it.
- `CustomerMoneyFigureCensusTest::RAW_SITES` went from three declared files to two, and the
  recogniser had to be **widened** in the same change or the census would have shrunk to one while
  the aggregate it exists to watch was still there. `CustomerOrderValue::forOrders()` receives the
  customer's orders as a parameter, so `customer_id` and `ownStoreOrders` are at the CALL SITE and
  appear in that file only in prose the comment-stripper correctly removes.
- `ProductLineKeySpellingCensusTest`: `final_price` 60 → 61, in both quoting docblocks. The one new
  writer is `forOrders()`'s `'final_price' => $amount`, the argument shape
  `ReportCurrencyNarrowing::accepts()` takes — a customer's denominated spend for one currency, not
  a product line. **All six keys were re-measured in one pass**, because PHPUnit stops at the first
  failing `assertSame` in a per-key loop and the other five would have read as unmoved.

Each of the three is mutated in the roster above, so a census edit nobody checked cannot pass for a
census edit that holds.

### 15.5 `D-L-CUR-1` — a store whose reporting currency is not set is told so

**THE DECISION.** A store that has configured no reporting currency now reads one sentence saying
so, naming the code its figures are counted in, denying that the code was chosen, stating that
nothing is converted, and saying where the setting lives. `ReportFigureNote::storeCurrencyNotSet()`
is that sentence and the only copy of it; `ReportFigureNote::denominationSentence()` decides which
of the three answers a store is owed. Both are already translated.

**NO SETTING, FORM, ROUTE OR `SettingController` LINE WAS ADDED, AND MEASURING THAT FIRST IS THE
WHOLE OF THIS SLICE'S DESIGN.** The brief allowed a merchant-facing reporting-currency setting. It
would have been a duplicate: `OrderCurrencyStamp::configuredCodeFor()` already reads the merchant's
own `defult_currancy` / `currency` rows, `ReportCurrencyNarrowing::forStore()` and
`DimensionPeriodRevenue::primaryCurrencyFor()` already consult it, and
`setting/currency_setting.blade.php` is a working merchant form that writes it. A second setting
beside a working one is the parallel-engine mistake in miniature. **The defect was in what the
readers SAY when they find nothing**, not in where they look — so this is a disclosure slice, and
`UnsetStoreCurrencyDisclosureTest::test_the_premise_both_disclosure_classes_already_read_the_merchants_own_setting`
asserts the premise rather than leaving the reader to take it on trust.

**WHY SILENCE WAS THE DEFECT.** Both classes correctly withhold *the sentence about a code the
merchant chose* for an unconfigured store — `ProductReportCurrencyTest` has pinned that since
`P5-R7-A` and it is untouched. But they emitted **nothing in its place**, while the figures were
denominated all the same: in `OrderCurrencyStamp::DEFAULT_CODE` for the narrowing class, and in the
**busiest recorded code** for the dimension class, so a store trading mostly in EUR saw totals
labelled EUR with nothing saying the label came from its own data instead of from a choice. Silence
renders identically to "there is nothing to disclose", and those mean opposite things — the same
confusion §15.4's absent average resolved, one layer down on the currency. `D-L-AOV-3` made it
*more* visible by giving the customer list a denomination note for configured stores only.

**NO FIGURE'S VALUE MOVED, AND THAT IS ASSERTED, NOT ASSUMED.** The coordinator's condition was
that reading the real setting must not re-denominate anything a merchant has been seeing. It does
not: the setting was already being read, so the resolved code is unchanged and only the sentence
beside it is new. `test_no_figure_moves_when_the_disclosure_arrives` hand-computes the worked
example — two orders of 40.00 and 60.00, total 100.00, average 50.00, code `USD` — and asserts the
disclosure really is present for that same store, so it cannot pass by nothing having changed.

**THREE ANSWERS, ONE DECISION POINT.** The configured/unconfigured branch stood in **three** places
— `ReportCurrencyNarrowing::note()` and both of `DimensionPeriodRevenue`'s caveat builders — and the
configured sentence's key was written out in **two** of them, each carrying a comment naming the
other as the reason they matched. Two copies that agree by hand are the duplicated-figure hazard
applied to prose: nothing failed if one changed. All three now call `denominationSentence()`, and the
private `denominationNote` method that held the second copy is deleted from
`DimensionPeriodRevenue` — named in prose rather than as a citation because it no longer exists on
that class, which `CitedMethodsExistTest` is what says. 
`ReportFigureNoteIsTheOnlySourceTest` — which had been **blind to that key** — now holds both
sentences to one home. The third answer is the one a ternary at each call site kept losing: a
principal for whom no store resolved is told **nothing**, because "your store currency is not set"
is a claim about a store.

**THE EXPORTS, AND AN EXISTING RATCHET FOUND THIS HALF RATHER THAN I.**
`ReportExportsCarryTheScreensCaveatTest::test_every_sentence_the_screen_renders_is_in_the_file` went
red on the first version of the slice: the three report screens had gained a sentence their exports'
shared `figureNote` did not carry, which Phase 05's own rule calls a defect. The repair is
`ReportFigureNote::withDenomination()`, applied at the three export sites **at zero line delta**,
because line-keyed citations into `ReportController` reach past 3300 and two of them are in
`RawQueryTenancyInventoryTest`. It rebuilds the sentence from the screen's **own** two session
values (`figureCurrency`, `figureCurrencyIsConfigured`) rather than re-deriving it — re-deriving
would be the worse bug, since the two classes infer differently and an export could legitimately
name a *different* code than the screen the merchant is looking at. Two codes for one set of figures
is worse than silence. An absent payload leaves the note byte-for-byte unchanged, which is what
keeps that file's identity assertion green. **The same red also showed that the configured case had
been dropping its denomination from every export all along**; the fix closes both branches.

**WHERE THE SCREEN DIFFERS FROM THE FILE.** The sentence names the Settings page **in words and is
not a link**, because the string reaches CSV cells and an `<a href>` in one puts markup in a
spreadsheet. The customer list carries the anchor beside it, offered only when the currency is
*not* set — and the absence assertion for that is keyed on the link's own words, never on
`route('setting.index')`, because the merchant sidebar carries that URL on every page and an
absence assertion against it could never fail.

**EVIDENCE.** `UnsetStoreCurrencyDisclosureTest` — 12 cases; `tests/Support/bin/mutate-dlcur1-unset-store-currency.py`
— 14 entries, 13 caught, 1 declared survivor, the declared one being `storeCurrencyIsSet()`'s
storeless limb whose absence no screen can show.

#### A near-miss worth more than the slice: a grep keyed on one spelling of a safe thing

Recorded here because this is where it happened. Choosing this slice's subject meant deciding
whether any merchant-facing analytics setting was still unbuilt. My first census grepped `app/` and
`resources/views/` for the **literal** setting names and found them in one file, which read as "no
form writes these" — and I was one step from building a configuration screen for a threshold that
**already has one**. The controller reaches those names through `MetricMovement::` **constants**, so
a literal grep cannot see the writer at all; the already-shipped form was invisible to the
instrument I had chosen.

This is the hazard CLAUDE.md §3 states in the abstract — *a list of dangerous spellings is always
short by the one nobody thought of* — arriving in the lane that had just written a paragraph about
it, in the direction that costs most: the census said **absent** where the truth was **present**, so
acting on it would have produced a duplicate feature rather than a missing one. The correction is
the same one §3 gives: enumerate the SAFE set. "A setting name that is read or written anywhere,
however it is spelled" is the safe set; "a setting name written as a string literal" is a
dangerous-spellings list wearing a safe-set costume. The cheap sanity check applies too — a census
that credits none of a known, shipped feature's coverage should be suspected on that alone. The
coordinator reports this as the third independent instance of the same error in one day.

For the same reason, the companion script that reported *296 of 334 setting names unwritable* is
recorded as **untrustworthy and acted on by nobody**: gateway settings are written by dynamic
`$request->all()` loops, so its writer safe-set under-counts by construction.

### 15.6 `D-L-CAV-1` / `D-L-CAV-2` — what the caveat vocabulary is for, and the defect that followed from asking

**THE DECISION, `D-L-CAV-1`.** `MetricCaveat` is the vocabulary of **fixed** data-quality claims and
the figures classes are the single source of **parameterised** sentences. Neither is folded into the
other and neither is deleted. `ANA-007`(e) had stood as a design question offering exactly those two
moves, and both rest on its measurement — *"12 of the 14 `MetricCaveat` sentences never reach a
merchant verbatim"* — which is wrong in both numbers.

**WHAT IS ACTUALLY TRUE, MEASURED 2026-12-06 BY DIRECT SCAN:** **18** constants; **17** attached to
a figures class; **17** named by a test; and the generic renderer the clause called unreached,
`components/ss/figure.blade.php`, is used by `finance/index` and `analytics/custom-reports`. So
"parameterise the bespoke sentences into `MetricCaveat`" would stand a second single-source beside a
working one — report sentences already have `ReportFigureNote`, with a ratchet refusing a second
copy — and "delete the unreferenced vocabulary" would delete **one** constant, not twelve.

**I REPRODUCED THE CLAUSE'S OWN ERROR WHILE CHECKING IT, WHICH IS THE LIKELIEST ACCOUNT OF WHERE THE
FIGURE CAME FROM.** My first scan excluded `app/Support/Metrics/` on the reasoning that it is "the
vocabulary's own home" — and that directory is exactly where the figures classes live, so it
reported **10** unattached constants against a real **one**. Only `MetricCaveat.php` itself may be
excluded. This is the safe-set lesson one turn further in than usual: the mis-scoping was not a
dangerous-spellings list, it was a *dangerous-directory* list, and it excluded the only place an
attachment can live.

**SO THE DELIVERABLE IS THE INSTRUMENT, NOT A CLEAN-UP.** A clause that turns on *how much of a
vocabulary reaches a merchant* cannot be settled once by a person reading greps: the next constant
is added unattached and the clause reopens with nothing saying so.
`tests/Unit/Metrics/MetricCaveatVocabularyReachTest` asserts, in **both directions**, that every
caveat is attached to a figures class **and** named by a test, or is in a declared exception set
whose entries carry a measured reason. Three properties of it are worth copying:

- **Comments are stripped in both scans, and it is load-bearing rather than tidy.** Both
  `OrderRefundController::updateFinalPrice()` and the new refund test NAME the one unattached
  constant in prose, explaining why it is unattached. A census over raw bytes counts each as an
  attachment and declares the exception satisfied *by the documentation of the exception*. Mutation
  7 of the roster proves it: the census goes green on a tree where nothing is attached.
- **Constant names are read by reflection, not derived by `strtoupper($key)`.** Every key happens to
  be the lower-case of its name today, so the derivation works — and would fail silently in the
  comfortable direction, since a mismatched key reads as permanently unattached and sends a reader
  hunting for an attachment spelled differently. This is the one declared survivor in the roster.
- **A file with no code in it is skipped, and the skip is asserted.** Eight first-party views strip
  to nothing — three of `front_end/hooks/*` are **0 bytes**, while `hooks/product_rating`, three
  `sections/homepage/*_section` and `sections/partision/footer_section` are **entirely one
  `{{-- --}}` comment**, real files of 344 to 3,478 bytes that render nothing. The shared
  `StripsSourceComments` guard refuses a file it empties, correctly; the census skips them and
  asserts every skipped file really does strip to nothing, so the skip cannot become an excuse.

**`D-L-CAV-2` — AND FOLLOWING THE ONE UNATTACHED CONSTANT TO ITS SURFACE FOUND A LIVE DEFECT.**
`REFUND_AMOUNT_UNCONVERTED`'s docblock records that `order_refunds.refund_amount` carries no
currency column. That column reaches a merchant in exactly one place: the JSON
`OrderRefundController::updateFinalPrice()` answers, which `refund_details.blade.php` writes into
the refunded-amount cell. It was formatted with
`currency_format_with_sym($amount, getCurrentStore())` — **the STORE's currency, on an amount
belonging to an ORDER whose own currency is loaded and tenant-checked two lines above**. Measured: a
refund on a €90 order was answered to the merchant as **`$90.00`**.

**That is a wrong label, not a missing disclosure, so the repair is a formatter and not a caveat.**
`order_currency_format_with_sym($amount, $order->id)` already exists and already prefers the order's
stored `currency_symbol`/`currency_code` snapshot — the function this codebase wrote precisely so a
completed order does not change currency when a merchant changes a setting. Nothing was invented.

**NO AMOUNT MOVES, AND FOR A SINGLE-CURRENCY STORE THE OUTPUT IS BYTE-IDENTICAL.** Both formatters
read `getAdminAllSetting(null, $storeId)` for separators, decimals, symbol position and spacing, and
`findOrderInCurrentStore()` guarantees `$order->store_id === getCurrentStore()`, so the settings are
identical by construction and only the currency NAMED can differ. The equivalence is asserted
against `currency_format_with_sym()`'s own return value rather than a literal, so it stays true when
a merchant changes separators instead of pinning today's settings.

**WHY NO EXISTING TEST SAW IT — the one-sided-fixture shape, and it is the second instance this lane
has met in two slices.** `RefundSettlementCarriesTheTaxTest::screenWouldPost()` drives this very
handler and takes the figure back out with `preg_replace('/[^0-9.]/', '', $figure)`, the client's own
arithmetic, which **strips the symbol**: a test that reads only the digits is green on every currency
symbol there is. And no fixture in the suite gave an order a currency its store did not share. The
export defect in §15.5 was the same shape from the other end — a ratchet whose fixture configured no
currency could not see the configured branch.

**The constant is KEPT, not deleted**, as the single declared exception: no shipped figure sums
`order_refunds.refund_amount` across currencies — `OrderRefundDataTable` renders no money column at
all, `CompletedRefunds` deliberately reads `store_wallet_transactions` (which has its own
`currency_code` and is summed by currency), and the two in-request sums in `RefundIntegrityService`
and `OrderExchange` are per-order and therefore single-currency by construction. It records a schema
fact that is still true and becomes attachable the moment a cross-currency refund total is built.

**TWO MUTATIONS SURVIVED UNDECLARED FIRST, AND BOTH ARE NOW PREMISES.** The plausible wrong fix —
handing the STORE id to a formatter that takes an ORDER id — passed, because the first order in a
one-store fixture has id 1 and so does the store, so `Order::find($order->store_id)` found the right
order **by coincidence**; the fixture now burns ids until the two differ and asserts it. And the
second-direction case passed when its tree was swapped for the source tree, because the one declared
exception is unattached in both; it now names a file that exists in one tree and not the other.

**EVIDENCE.** `tests/Feature/Commerce/RefundAmountCarriesTheOrdersCurrencyTest` — 5 cases;
`tests/Unit/Metrics/MetricCaveatVocabularyReachTest` — 5 cases;
`tests/Support/bin/mutate-ana007e-caveat-reach-and-refund-currency.py` — 10 entries, 9 caught, 1
declared survivor.

## 16. Stock on hand, valued at cost and at retail

**Computed by.** `App\Support\Metrics\StoreInventoryValuation`.

**Definition.** What the merchant is holding **right now**, counted in sellable items and valued
twice: at what it cost to acquire, and at what it would fetch at today's prices. Seven figures from
one read — `units`, `cost`, `retail_value`, `potential_profit`, `valued_products`,
`uncosted_products`, `uncosted_retail`.

**It measures none of §11 rule 1's three records, and the class is therefore not a `Metric`.**
Settlement is `orders`, entitlement is `store_order_financials`, movement is
`store_wallet_transactions`. Stock is the **catalogue** — `products` and `product_variants`, two
tables no accessor on `Metric` reaches, carrying no order, no payment and no currency column at all.
`MetricResult::make()` throws on any source but those three, so naming one of them would put a false
statement into the result and send a reader to reconcile this figure against a ledger it never came
from. The class keeps §11's discipline without the inheritance: a `MetricScope` it cannot be
constructed without, a `MetricWindow` it says what it did with, `MetricCaveat` keys, and its own
`notes()`. `notes()['source']` is `catalogue` and `toArray()['dated_by']` is `null`, so a dumped
figure says what it was taken from. **This is still a metric section for census purposes** —
`MetricDefinitionsAreDocumentedTest` pairs a section with whichever class *declares* `definition()`,
not with whatever extends `Metric`, which is why this section needs no entry in
`PRESENTER_FIGURE_SECTIONS`.

**Source.** `products` for a simple product; `products` joined to `product_variants` for a variant
one. **Two queries, never 1 + N** — the implementation this replaced read every product of the store
into memory and walked each one's variants in a nested PHP loop on a money surface. Both legs
aggregate **in the database**, and the only SQL used is `SUM`, `COUNT`, `COUNT(DISTINCT …)`,
`CASE WHEN` and `COALESCE`. Measured over the comment-free source: 9 `SUM`, 1 `COUNT(*)`,
2 `COUNT(DISTINCT`, 5 `CASE WHEN`, 15 `COALESCE`, no `GROUP BY`, and **zero** of the MySQL-only
constructs that make most of `ReportController` answer HTTP 500 under the suite. Every one of these
is in SQLite, so the tests really reach the SQL instead of proving something about PHP. The only
arithmetic left in PHP is adding the two result rows together and rounding.

**THE WINDOW IS IGNORED, AND THE FIGURE SAYS SO.** Stock on hand is a running quantity with no date
column to filter on — the treatment §7 gives `store_wallets.available_balance`, for the same reason.
`products.updated_at` is not a substitute: a window over it reports *the stock of products edited
this month*, which means nothing. No table in this schema records what stock used to be, so a
historical valuation is not computable from here by any query. A window is **accepted rather than
refused**, so that a caller cannot pass one and never find out: `notes()['running_quantity']` is
always true, and `notes()['window_ignored']` is true whenever the window handed in was not all-time.

**Includes.** Only stock that is actually there. A simple product counts when `product_stock > 0`. A
variant product (`variant_product = 1`) is valued from its **in-stock variants and from nothing
else** — its own parent `price`, `sale_price` and `product_stock` are ignored, so a product declaring
itself a variant product while holding stock on its parent row and owning no variants contributes
nothing. Its `cost_price` **is** used, because cost lives on the product and not on the variant;
that is why a variant product with no recorded cost discloses the whole of its variants' retail
value.

**Excludes.** Out-of-stock rows, and every other tenant's catalogue — see the predicate below.

**The two branches pick a selling price by different rules, and both rules are the product's own.** A
simple product uses `sale_price` only when it is **greater than zero**, which is this product's
existing convention for "is there a sale price" (`Product.php`, `product_price.blade.php`,
`preview.blade.php`, `ApiController`). The `sale_price ?? price` spelling it replaced could never
reach its second operand — `??` fires on `NULL` alone and `products.sale_price` is
`NOT NULL DEFAULT 0` — so a product simply not on sale was valued at **0** while still contributing
its full cost, and Potential Profit rendered as `0 − cost`, negative, in debit red. A negative
`sale_price` therefore falls through to the list price, and that limb is load-bearing rather than
defensive: the host validators enforce `min:0`, but three module writers of the same column do not —
`ImportExport`'s `ProductsImportData` (`required|numeric`), `AuctionProduct`'s controller and
`DigitalProduct`'s (`required` alone). A variant instead uses
`COALESCE(variation_price, price, 0)`, because `product_variants.variation_price` really is nullable
and the fall-through really works there: a stored `0` is a price of 0. One spelling, two column
definitions; a repair that "corrected" both would break the working half.

**TENANCY IS THIS FIGURE'S OWN JOB — NO SCOPE WILL DO IT.** §11 rule 2 in its sharpest form.
`Product` carries `StoreScope` **and is absent from `config/tenancy.php`'s `scoped_models`** (11
models, and neither product table is among them), so `StoreScope::isActiveFor()` short-circuits and
the scope adds **no predicate for any principal**, platform operator included;
`getGlobalScopes()` answering `[StoreScope]` is the wrong question to ask. `ProductVariant` carries
no scope at all, and `null_tenant => 'open'` adds nothing for an unresolved tenant either. A
forgotten predicate here would not error and would not return nothing — it would report the **whole
platform's capital under one merchant's heading**. So the predicate is carried explicitly: one
`whereIn` on `products.store_id` in the simple branch, and in the variant branch three constraints,
all kept — `whereIn` on `products.store_id`, `whereIn` on `product_variants.store_id`, and a
`whereColumn` requiring the two to **agree**. Those two store columns are independent and nothing in
the schema forces them to match, so a join written from `product_id` alone values another tenant's
variant row into this merchant's capital. The scope is built from the authenticated principal and
never from request input, and `MetricScope` cannot be built empty — `whereIn('store_id', [])`
compiles to `0 = 1` and would be indistinguishable from a store holding no stock.

**`cost_price` CANNOT SAY "UNKNOWN", SO THE FIGURE SAYS IT INSTEAD.** `products.cost_price` is
`decimal(15,2) NOT NULL DEFAULT 0.00` — read from a restored production copy on 2026-10-24
(`docs/GATE-F-VERIFIED-SCHEMA.md`; 45 rows, 36 of them `0.00`) and re-measured on MariaDB 10.11.
"This item cost nothing" and "nobody entered a cost" are therefore the **same stored value**, and
the figure is not corrected, because the data to correct it with is absent.
`MetricCaveat::COST_UNKNOWN` is attached **conditionally** — only when at least one *valued* product
reads 0, which is §8's own rule for the same caveat on the same column's order-time snapshot. It is
self-adjusting: it falls silent as merchants fill cost in, and `notes()['uncosted_products']` and
`notes()['uncosted_retail']` carry the count and the exact retail amount resting on it, so a surface
can quantify the gap instead of printing a fixed sentence. A product valued at zero cost contributes
its **whole** retail value to potential profit with nothing subtracted. Making the column nullable to
separate the two states is a change to a live money column and remains the owner's call.

**TWO LIMITS OF THAT CAVEAT, stated because neither is visible from the key, and because a definition
that omits its own limits is what this document exists to prevent.**

- **Its message is written for §8 and not for this section.** `COST_UNKNOWN`'s sentence is *"Cost
  price was not recorded for some **orders**, so margin is overstated for those **rows**"* — the
  right machine key for this condition and the wrong noun for this surface, which counts
  **products** and knows nothing about orders. `MetricCaveat` belongs to §8 and is not re-worded
  from here. `/finance` renders its own already translated sentence from `uncostedProducts()` and
  `uncostedRetail()`, so no merchant is shown the order-flavoured wording; a future consumer that
  prints `caveatMessages()` raw would be.

  **That substitution is now DECLARED rather than left to the view** (GAP-152).
  `StoreFinanceController` builds a `CaveatedFigure::forFigures()` from this class's own `caveats()`
  and names that sentence as the answer to `COST_UNKNOWN`; the carrier refuses an empty answer, so a
  surface can replace the wording and cannot drop the caveat. The SET form is used because one
  caveat list qualifies seven figures — a per-tile subset would be the view choosing what to
  disclose — and it is also what carried this section's OTHER caveat onto a screen for the first
  time: `MONEY_FLOAT_PRECISION` was attached here, translated, and rendered nowhere, because the
  controller passed the seven numbers to the view and left the list behind.
- **A deliberate zero is disclosed as unknown.** A genuinely free item, entered as `cost_price = 0`
  on purpose, is counted in `uncosted_products` and its retail value in `uncosted_retail`, because
  the column cannot tell a deliberate zero from an unentered one. The disclosure therefore errs
  towards reporting the gap as larger than it is — the right direction for a figure a merchant may
  act on, but an overstatement, not a measurement. It is a limit rather than a defect: resolving it
  needs the nullable column above. (The mirror case exists on the selling side and is equally
  unresolvable: `sale_price = 0` means both "free" and "never set", so a genuinely free product is
  valued at its list price here.)

**PRECISION: ONE OF THESE FOUR MONEY FIGURES IS EXACT AND THREE ARE NOT.** Measured with
`SHOW CREATE TABLE` against MariaDB 10.11 — **not** read off the migrations, because Laravel's
`float()` emits a MySQL `double` and a caveat has already been attached and withdrawn in this
repository on the strength of a migration's wording:

| column | declared | **measured** on MariaDB 10.11 |
|---|---|---|
| `products.cost_price` | `decimal('cost_price', 15, 2)->default(0)` | `decimal(15,2) NOT NULL DEFAULT 0.00` — **exact** |
| `products.price` | `float('price')->default(0)` | `double NOT NULL DEFAULT 0` |
| `products.sale_price` | `float('sale_price')->default(0)` | `double NOT NULL DEFAULT 0` |
| `product_variants.price` | `double('price', 10, 2)` | `double NOT NULL` — the precision arguments are **dropped** |
| `product_variants.variation_price` | `double('variation_price', 10, 2)->nullable()` | `double DEFAULT NULL` |

The consequence is observable rather than theoretical: on that server, the same
`SUM(column * stock)` over three units of `2500000.49` returns `'7500001.47'` off the decimal column
and `7500001.470000001` off the double. So `cost` is summed from an exact column and carries **no**
precision caveat, while `retail_value`, `potential_profit` and `uncosted_retail` rest on `double`
columns and do. The caveat is `MetricCaveat::MONEY_FLOAT_PRECISION` — the **plural** form, for the
reason that constant exists: a row carrying four money figures cannot be qualified by a sentence
beginning *"This figure"*. `notes()['float_precision_figures']` and `notes()['exact_figures']` name
which are which, so the plural caveat is not the last word. Attaching it to `cost` as well would be
false, and a caveat that is on everything distinguishes nothing. (MySQL also returns `SUM()` over a
`DECIMAL` as a **string**, visible above; the metric normalises both engines' return types in one
place, so every money figure reaches a view as a float and every counter as an int.)

**CURRENCY IS NOT RECORDED, AND NOTHING IS CONVERTED.** Neither `products` nor `product_variants` has
a currency column — measured, not assumed — so there is no per-currency bucket to build and no rate
to apply. The figures are denominated in whatever currency the merchant typed their prices in, which
is the store's own setting, and the surface prints them under that heading. §11 rule 3 forbids
conversion and nothing here converts; `notes()['currency_recorded']` is `false` rather than a guess,
because a figure that silently adopts a unit it was never measured in is the defect that rule exists
to prevent. On a cross-store (operator) scope this matters more, not less: the totals are added
across stores that may price in different currencies, and nothing in these two tables can detect it.

**Potential profit is `retail_value − cost`, and it is not margin.** It subtracts no shipping, no
tax, no payment fee and no discount the merchant has yet to give, and for any product whose cost
reads 0 it counts the whole retail value as profit — which is what `COST_UNKNOWN` is attached for.
Cost and retail are each rounded to the cent first and the difference is taken from the **rounded**
pair, which is where the implementation it replaced rounded.

**Verification test.** `StoreInventoryValuationMetricTest` (10 tests) — the fixture proved to
exercise both branches and both stores before anything is asserted of it; the one premise it rests on
(`product_variants.stock` is `NOT NULL` as declared, so the null-stock case is a stored `0` and the
null limb is unreachable through this schema) measured rather than assumed; all seven figures equal
to the values the inline loop produced, measured before the extraction, and their **types** asserted
separately from their values; no part of a foreign catalogue valued into this merchant's figures; a
variant row of store B hung off store A's product excluded; the cost gap disclosed only when there is
one and silent when there is not; the precision caveat naming the `double` figures and not the
`decimal` one; a `cost_price` edit reaching the figure on the **next** load rather than being served
from the model cache; profit rounded after the subtraction; and an empty catalogue reading `0` and
`0.00` of the right type rather than the `NULL` a `SUM` over no rows returns.

**Verified against a real server as well**, because the precision claim above is a claim about MySQL
column types and the suite runs on SQLite:
`tests/Support/Security/bin/verify-store-inventory-valuation-on-mysql.php` — **19 checks**, re-run on
MariaDB 10.11.14 for this section and all 19 passed, over tables built from the measured types
above: every figure agreeing with the SQLite suite to the cent, `MONEY_FLOAT_PRECISION` present and
the singular `FLOAT_PRECISION` absent, the two-store operator scope excluding the cross-paired
variant row, and `0.30 − 0.10` giving `0.20`.

**Not built, and not inferred:** a historical or point-in-time valuation, stock ageing, dead-stock
and turnover ratios, a reorder point, and any inventory-valuation convention (FIFO, LIFO, weighted
average). The first group needs a stock history no table in this schema keeps, and would be an
invented number if derived from `updated_at`; the last is an accounting choice this document does not
hold, and §11's rule applies — the quantities are supplied and the choice is left to whoever is
entitled to make it.

## 17. Loyalty points: what the programme awarded, and what moved

**Computed by.** `App\Support\Metrics\LoyaltyPointActivity`.

**Why this section exists.** `P05-11` recorded the loyalty requirement's remaining gap in one line:
*"no loyalty **metric** and no **merchant-facing loyalty surface** exists."* The capability does
exist and had already been measured — the vendored `packages/workdo/RewardClubPoint` earns and
redeems points, `AddRewardClubPointLis` is its only writer, and the first-party movement log
(`loyalty_point_transactions`, written only by `App\Support\Loyalty\LoyaltyLedger`) shipped in an
earlier slice. What was missing was a defined figure over that log and a place a merchant could read
it. This is the definition; `MerchantAnalyticsFigures::loyalty()` is the panel.

**Definition.** Over a stated period, what the store's loyalty point log recorded: how many
movements, how many customers' balances moved, **how many points were awarded by movements that
award and nothing else**, the net change across every movement, how many times a balance was taken
down by an order, how many balances changed with no recorded cause, and **how many points were taken
back because an order was undone** (§17.4). Seven figures from one record, never collapsed into one —
§3's rule, for §3's reason: loyalty has two opposite sides and a single number hides whichever one a
merchant needs.

**This read "six figures" until 2026-12-06**, when `MKT-006`'s reversal gave the log a fourth class
of movement. The count is stated here and in the table below only, and `LoyaltyPointFigures`'
constructor arity is what a reader should check against: a figure count repeated in prose is the
duplicated-figure hazard `CLAUDE.md` records, and this document already carries one instance of it.

**Source.** `loyalty_point_transactions` alone, dated by `created_at`, scoped by an explicit
`store_id`. Nothing is joined to `orders`, to `customers` or to the vendored `reward_club_points`.

| figure | from |
|---|---|
| `movements` | `COUNT(*)` |
| `customers` | `COUNT(DISTINCT customer_id)` |
| `points_awarded` | `SUM(points_delta)` over `kind = 'earn' AND redemption_claimed = 0` |
| `net_movement` | `SUM(points_delta)` over every row |
| `spend_movements` | `COUNT(*)` over `kind = 'redeem'` |
| `unexplained_movements` | `COUNT(*)` over `kind = 'adjust'` |
| `movements_with_a_redemption_claim` | `COUNT(*)` over `redemption_claimed = 1` — the exclusion above, reported |
| `reversal_movements` | `COUNT(*)` over `kind = 'reverse'` — §17.4 |
| `points_taken_back` | `−SUM(points_delta)` over `kind = 'reverse'` — negated, so the figure is a positive quantity and the sign is in the label |

### 17.1 What is NOT derivable, and is therefore not reported

**Gross points redeemed is not derivable from this record.** It is reported as not derivable rather
than inferred, and `notes()['points_redeemed_not_derivable']` says so unconditionally — it is a
structural property of the record, not a per-run accident.

The reason is in the vendored writer. On the redemption branch `AddRewardClubPointLis` sets
`$totalClubPoint = $orderClubPoint`: it **replaces** the balance with that order's fresh award rather
than debiting the spend. So one `Customer::save()` carries a redemption *and* an award, and
`App\Observers\CustomerLoyaltyPointObserver` — which can see only the before and after it was handed
— observes their **net**. That observer's own docblock states the two shapes: a customer at 500 who
redeems and earns 10 is logged as `redeem −490`; one at 5 who does the same is logged as `earn +5`,
with `redemption_claimed` true beside it.

Splitting such a row into two would mean re-deriving the module's own arithmetic from the store's
settings — *"a second copy of a decision the host already makes elsewhere"*, which the project skill
forbids and which drifts the first time upstream changes a rounding. §13 and `P05-13` are the
precedent for the alternative: campaign revenue was recorded as **blocked on the schema** rather than
built, specifically so that nobody joined on a guess.

Two consequences, both stated on the surface:

- `points_awarded` **excludes** every movement carrying a redemption claim, because such a movement's
  `points_delta` names neither quantity. The excluded movements are reported **by count**, and
  `MetricCaveat::LOYALTY_REDEMPTION_NOT_SEPARABLE` carries the reason onto the screen and into the
  export.
- `spend_movements` counts **movements**, not points. It is keyed on the observed `kind` and not on
  `redemption_claimed`, because the migration's own docblock insists the two are different
  statements — the flag is what the *request* claimed, and `GAP-214` records the gateway-return
  handlers as not covered — so an observed fall in a balance is the honest basis for "points were
  spent" even though the amount is not.

**No money figure is offered, and none is derivable here either.** The vendored module converts a
balance into a discount at `reward_point_price / reward_points`, read from the store's settings at
the moment of the checkout, and nothing records the result against the movement. The money a point
was worth is therefore a property of the order and not of the point, and multiplying a historical
movement by today's rate would be an invented conversion of exactly the kind §11 rule 3 forbids for
currency. `LoyaltyPointFigures` holds no money field, which is the same statement in the type.

**Total points outstanding is not reported.** The balance lives in the vendored
`customers.total_club_point`, which this application's schema may not have at all (`GAP-191`), and
`LoyaltyReconciliation` already refuses to sum it for a stated reason: *"a single 'total points
outstanding' figure would read as authoritative while being only as good as its least-covered
contributor … and it would be wrong by exactly the drift it is meant to reveal."* `net_movement` is
**not** a substitute and must not be read as one: it is the net of the movements this log observed,
so a balance that leaves because a customer row is removed moves nothing here.

### 17.2 What the record can vouch for, and why `LedgerCoverage` is not the instrument

`loyalty_point_transactions` has exactly one migration and no backfill, and the observer writes only
while the vendored balance column exists. So there is a day before which the log holds nothing for a
store. `observedFrom()` measures it — the day of the store's earliest logged movement — and a window
reaching back past that day gets `MetricCaveat::LOYALTY_LOG_COVERAGE`, answered on the panel with the
actual date.

**`LedgerCoverage` is deliberately not used, and that is a departure from §12's shape with a reason.**
`LedgerCoverage` measures `orders` against `store_order_financials` under owner decision **D1**; it
answers "from when is this store's *financial* ledger complete" and says nothing whatever about
whether a loyalty movement was logged. A loyalty figure qualified by it would carry a true sentence
about the wrong record, which is the class of error this whole document exists to prevent. The rule
is read across rather than borrowed: D1's *principle* — show the figures only for the period the
record can vouch for, state where that period starts, and never backfill — is applied to the loyalty
log's own start.

**The boundary is the day of the first row and not the day after it**, which differs from
`LedgerCoverage` because the question differs. There, a day containing an order the ledger cannot see
is a day whose total the ledger cannot give, so the verified period starts the following midnight.
Here there is no *gap* to start after: the observer writes every movement it can see, so every
movement of the first observed day is in the log if it happened. A window starting on that day is
therefore inside the vouched period and carries no coverage caveat; a window starting before it does.
An unbounded window reaches back forever and so always carries it.

**Three exclusions, each reported by count rather than assumed away** — §12's discipline:

- `movements_with_a_redemption_claim` — an award folded with a spend; neither quantity is separable.
- `unexplained_movements` — an `adjust`: the balance moved and nothing records why, so it is not
  claimed as an award. This is the row that makes a write from outside the known paths **visible**,
  and it is the only one of the six figures that is an invitation to investigate.
- a spend that never reduced a balance leaves nothing to observe. `P05-11` measured that all eleven
  first-party reads of the balance *spend* it and **none writes it**, so a discount granted without a
  debit moves no balance and is counted nowhere here. That is `MKT-006` territory — an open owner
  decision with four remedy options in `PHASE-05-MKT-006-REWARD-REVERSAL.md` §3d, all of which change
  customer-visible balances — and it is stated rather than used to quietly narrow what
  `spend_movements` means.

**Two zeroes that are not the same zero.** A store the log has never seen has no figure at all:
`hasObserved()` is false, the panel's `rows` are empty and it prints *Not available* with the reason,
which is one of two different facts — *the programme is not installed on this store* (the vendored
balance column is absent, so no balance can move) or *the programme has never moved a balance* (the
column is there and the log is empty). A store with movements outside the chosen period is a real
quiet period and its zeros are facts. Collapsing the first into the second would be the
`(int) null === 0` hazard `LoyaltyBalance` exists to keep out, printed on a merchant screen.

### 17.3 It is not a `Metric` subclass, for §16's reason

§11 rule 1 makes every figure name the record it measures, and the three are settlement (`orders`),
entitlement (`store_order_financials`) and movement (`store_wallet_transactions`). **A loyalty point
movement is none of them.** It is a fourth record — a log of balance changes in a programme whose own
balance column is vendored — carrying no order total, no payment state and no currency column at all.
`MetricResult::make()` throws on any source but those three, so naming one would put a false
statement into the result and send a reader to reconcile this figure against a money ledger it never
came from.

What is kept is the discipline and not the inheritance, exactly as §16 keeps it for the catalogue: a
`MetricScope` the class cannot be called without, a `MetricWindow` it says what it did with,
`MetricCaveat` keys, its own `notes()`, and a `definition()` citing this section.
`notes()['source']` is `loyalty_point_log`, so a dumped figure says what it was taken from. **This is
still a metric section for census purposes** — `MetricDefinitionsAreDocumentedTest` pairs a section
with whichever class *declares* `definition()`, not with whatever extends `Metric` — so §17 needs no
entry in `PRESENTER_FIGURE_SECTIONS`.

**Tenancy.** `LoyaltyPointTransaction` is absent from `config/tenancy.php`'s `scoped_models`, so
`StoreScope::isActiveFor()` short-circuits and **no global scope adds `store_id` for any principal**,
and `null_tenant => 'open'` means an unresolved tenant adds no predicate either. `customers.id` values
are reused across tenants in a shared database, so a `customer_id`-only read is a cross-tenant read:
every query names the store in the same expression that names the table, and `MetricScope` cannot be
built empty, because `whereIn('store_id', [])` compiles to `0 = 1` and would report a confident zero.

**Verification tests.** `LoyaltyPointActivityMetricTest` (12 tests) — the premise that the log exists
and the fixture writes to it, so nothing below passes against an empty table; a pure award counted in
full; an award logged beside a redemption claim excluded, counted and caveated, with the pure award as
its control; a spend counted as a spend and never as an award; an `adjust` reported and not claimed as
an award; another tenant's movements absent under a deliberately shared `customer_id`; both window
edges as inclusive whole days with a row on each side; a window reaching back past the log's start
disclosed, with a window inside it as the control; all time always disclosed; a never-observed store
told apart from a quiet period; the figure naming its record, its date column and this section; the
absence of a `pointsRedeemed()` accessor asserted, so adding one is a red test; and an empty scope
refused. **Six mutations, each reddening only its own case.**

`LoyaltyPanelTest` (12 tests) — the panel's six quantities; the no-money-figure sentence; a folded
movement disclosed in words *and* counted in a row; another tenant absent; the two "nothing observed"
reasons told apart, with the schema's vendored column present for one and absent for the other, and a
positive control on the page; a quiet period showing zeros rather than a refusal; the coverage
sentence carrying the actual date; the panel as a real table with `<th scope="row">` on each label;
the Arabic page carrying `dir="rtl"` and the Arabic labels, asserted against the Arabic literals and
not against `__()` output; the row set reaching the file through `AnalyticsExportRows::build()` rather
than through `breakdownRows()` directly — the only thing that can see a breakdown missing from the
label list, which that class's notes record happening three times; and the route a merchant clicks,
with no bidi isolate reaching the file. **Seven mutations, each reddening only its own case**, one of
which removes the panel from the figures array and must redden all twelve.

**Not built, and not inferred:** points redeemed, the money value of any point, total points
outstanding, expiry (nothing in this codebase expires points, and inventing a policy would cost
customers their balance — `LoyaltyLedger::EXPIRE` exists so an owner-approved expiry has somewhere
honest to write), reward reversal on cancellation or refund (`MKT-006`, open), referrals (`J37`,
open), and **VIP tiers** (`GAP-191`, open — this metric reports on no tier, because the only way it
could would be to invent the thresholds, which is the policy the decision is about). Each of these is
a business choice this document does not hold, and §11's rule applies: the quantities are supplied and
the choice is left to whoever is entitled to make it.

---

### 17.4 Points taken back when an order was undone (`MKT-006`)

**Definition.** Movements in which this product took reward points off a balance because the order
that earned them was cancelled, returned, refunded or stopped being paid — the count, and the points
themselves as a positive quantity.

**Source.** `loyalty_point_transactions` where `kind = 'reverse'`, written by
`App\Support\Loyalty\RewardPointReversal` through the same chokepoint as every other movement
(`App\Observers\CustomerLoyaltyPointObserver`, so there is still exactly one writer of the log).
The amount is read from the vendored `reward_club_points.points` for that order and never recomputed:
`D-L-MKT-006-1` in that class's docblock gives the reason, and `PHASE-05-MKT-006-REWARD-REVERSAL.md`
§3c records two defects in the module's own award expression that a second copy would inherit.

**Includes.** All four causes, and the whole recorded award for each — including a refund that was
partial. A proportional rule would need the refunded share of the award basis, and `order_refunds`
carries an amount in the order's currency against an award computed from `product_price` with no
recorded link between them, so a proportion would be an invented policy rather than a measurement.
The shipped referral half of the same requirement answers `refunded` the same way.

**Excludes.** Points a shopper had already spent. The debit is **clamped at zero** (`D-L-MKT-006-2`),
so no balance is driven negative, and what could not be taken back is written to `audit_logs` as
`loyalty.points.shortfall` with its awarded, recovered and forgiven figures. **That shortfall is not
part of this figure**: `points_taken_back` is what really left a balance, so a merchant adding it to
`points_awarded` gets the truth. The forgiven remainder is a separate quantity with its own record,
and it is deliberately not on the panel yet — `GAP`-style follow-up, stated here rather than left to
be discovered as an absence.

**Why a seventh figure and not a relabelling.** `spend_movements` is `kind = 'redeem'` and
`unexplained_movements` is `kind = 'adjust'`. A reversal is a negative movement attributed to an
order, which is exactly what the observer labels `redeem` from the delta alone — so the first working
version of the reversal raised a merchant's *"Times points were spent"* count every time an order was
cancelled. A fifth ledger kind (`LoyaltyLedger::REVERSE`) separates them, and the seventh figure is
what keeps the classifications adding up: without it a cancelled order would move `movements` and
`net_movement` while none of the classified counts changed, which is the `ANA-007` shape — a figure a
merchant can watch move with nothing on the screen that says why.

**Verification test.** `RewardPointReversalTest::test_a_reversal_is_reported_as_a_reversal_and_not_as_a_spend`
drives the whole path and asserts all four classifications at once;
`::test_a_kind_hint_that_disagrees_with_the_movement_is_discarded` holds the invariant that the kind
still comes from the observed sign. `tests/Support/bin/mutate-mkt006-reward-point-reversal.py` is 14
mutations, **all caught**, three of them on this figure.

## 18. Popular Plan — the operator's most-purchased subscription plan

**Computed by.** `App\Support\Operator\OperatorPlanRankings::popularPlan()` — a presenter figure,
not a `Metric` subclass, declared as such in
`MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS` and reached as
`OperatorPlanRankings::popularPlan()`.

**Definition.** The NAME of the plan with the most purchases on the platform, all time. One of the
six cards on the operator dashboard (`resources/views/superadmin/dashboard.blade.php`), reached
through `Plan::most_purchese_plan()`.

**Source.** `plan_orders`, grouped by `plan_id`. **Platform revenue, not merchant revenue** — these
are SaaS subscription purchases and §11 rule 1's three records do not apply to them: `plan_orders`
carries no order, no entitlement row and no wallet movement. `store_order_financials.order_id` is a
foreign key to the CUSTOMER `orders` table, so a `plan_orders` row can never have a ledger row.

**Includes.** Every `plan_orders` row **regardless of `payment_status`** — `pending`, `failed`,
`rejected` and the two misspellings `fail` / `pandding` are all counted alongside `success`,
`succeeded` and `Approved`.

**Excludes.** Cancelled purchases — **and nothing is excluded on that ground today, measured.**
`plan_orders` carries no lifecycle column (no `delivered_status`, no `status`, no `cancelled_at`:
three migrations touch the table and that is the whole schema), and none of the eight
`payment_status` spellings `PlanOrderSettledStatusCensusTest` classifies means cancelled. The two
candidate counterparts were both rejected by name: `payment_status` is the payer's settlement, the
dimension `F257` ruled irrelevant; and `is_refund` (`PlanController::refund`) is the counterpart of
a RETURN, which `F257` kept on purpose. So the exclusion is declared and has nothing to exclude.

**Tie-break.** `MIN(plan_orders.id)` — the plan whose earliest purchase came first. A ranking with
no stable tie-break flaps between two values on identical data.

**The approved rule, and the one it replaced.** Owner decision **`J48`, 2026-11-29 — "Approve
Mirror F257"**: *"Exclude cancelled orders while retaining valid orders regardless of payment status.
Apply the equivalent documented eligibility rule to Popular Plan purchases without inventing
subscription states."* `GAP-231` (`8cb288150`, 2026-11-26) had narrowed this card to **settled**
purchases on engineering's reading of an argument, with no approved text defining the metric. That
is strictly broader than `F257`'s single approved exclusion, and it is overruled. The full
escalation, both rules' measured numbers and the four precedents are in
`docs/development/phase-6/PHASE-06-POPULAR-COUPON-METRIC-RECONCILIATION.md`.

**Disclosed on the screen**, per §11 rule 5, in both languages: *"Total Plan Orders, Popular Plan
and Popular Coupon count every purchase attempt, whatever its payment status. Cancelled purchases
are excluded, and a subscription purchase has no cancelled state, so none is excluded today."*

**Two things it does NOT state, both pre-existing and neither decided by `J48`.** It carries **no
period** — it is all-time, while every other figure this product ships states its window — and it
does not filter `plans.is_disable` (added 2024-03-13, `default(1)`), so a disabled plan can still be
the `Popular Plan`. The same is true of `plan_coupons.is_active` for §18. Both are recorded in
`PHASE-06-DASHBOARD-CARD-LABELS.md` and both remain open owner questions.

**Verification tests.** `OperatorRankingsMirrorF257Test`
(`tests/Feature/Saas/OperatorRankingsMirrorF257Test.php`) — the rule itself, including the premise
case that reddens the day a cancellation state is added.
`OperatorDashboardCardLabelsTest` (`tests/Feature/Platform/OperatorDashboardCardLabelsTest.php`) —
the label, the tie-break, and that the aggregation stays in the database rather than counting rows
in PHP.

---

## 19. Popular Coupon — the operator's most-redeemed plan coupon

**Computed by.** `App\Support\Operator\OperatorPlanRankings::popularCoupon()` — a presenter figure,
not a `Metric` subclass, declared as such in
`MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS` and reached as
`OperatorPlanRankings::popularCoupon()`.

**Definition.** The NAME of the plan coupon with the most redemptions against an existing
subscription purchase, all time. The card beside §18 on the operator dashboard.

**Source.** `plan_user_coupons`, grouped by `coupon_id`, each row tested for a matching
`plan_orders.order_id`. Platform-level, like §18, and for the same reason. **These are SaaS plan
coupons, not the shopper coupons of §9** — a different table (`plan_user_coupons`, not
`order_coupon_details` / `user_coupons`), a different payer and a different phase.

**Includes.** Every redemption whose `order` names a `plan_orders` row that exists, **regardless of
that order's `payment_status`** — `J48`, exactly as §18.

**Excludes.** (a) Cancelled purchases — declared, and with nothing to exclude, for the reason §18
gives in full. (b) **Redemptions that name no existing subscription order, and these ARE excluded**:
`plan_user_coupons.order` is a `string` matched against `plan_orders.order_id` with no foreign key,
so a redemption can name an order that does not exist. Such a row is not an unpaid purchase — it is
not a purchase — and it cannot be ranked against the ones that are.

**THE ORPHAN EXCLUSION IS DISCLOSED AS A FIGURE, NOT AS A CAVEAT.** `J48`'s third sentence is
*"Disclose excluded orphan records clearly rather than silently dropping them."*
`OperatorPlanRankings::orphanedRedemptionCount()` is the exact complement of the inclusion predicate
— the same `EXISTS` negated, so the disclosed number and the exclusion it describes cannot drift
apart — and the dashboard prints it in both languages beside the cards: *"Redemptions excluded from
Popular Coupon because they name no existing subscription order: :count"*. It is printed **even when
it is zero**, because a line that disappears cannot be told from one nobody built. This is §11
rule 5 taken literally: the gap is displayed, as a count, rather than described.

Why it needed ruling on at all: on the `J48` fixture one coupon held **seven** orphan rows, was
ranked **second on the platform** under the unfiltered count, and then vanished entirely under
`GAP-231`'s settled rule with **nothing on the screen telling that exclusion from "unpaid"** — a
second and larger exclusion than the one the screen described.

**Tie-break.** The lower `coupon_id`, which is what the original per-coupon `foreach` with `>` did.
A coupon nobody has redeemed is absent from the ranking rather than present at zero.

**One name still carries two meanings, and it is smaller than it was.** `PlanCoupon::used_coupon()`
is the exhaustion limit every payment path enforces — `hasMany(PlanUserCoupon::class)->count()`,
every row, from about 120 call sites — and `/plan-coupon/{id}` lists every redemption unfiltered.
Under `GAP-231` a coupon could be **exhausted at 12 of 12** and ranked **third on 3** by this card.
Under `J48` the two agree except for orphan rows, and that remaining difference is the number the
screen now prints.

**Verification tests.** `OperatorRankingsMirrorF257Test`
(`tests/Feature/Saas/OperatorRankingsMirrorF257Test.php`) — the rule, the orphan exclusion, the
orphan count in English and Arabic, and the whole ranking's order on the `J48` fixture rather than
only its leader.
`OperatorDashboardDisclosureNamesItsCardsTest`
(`tests/Unit/Localisation/OperatorDashboardDisclosureNamesItsCardsTest.php`) — that both disclosure
sentences name the cards they are about, in both catalogues, and that the orphan line keeps its
`:count` placeholder in both.
`PlanCouponRankingFreshnessTest` (`tests/Feature/Platform/PlanCouponRankingFreshnessTest.php`) —
that the figure follows a new redemption rather than serving a cached aggregate keyed under the
wrong model.


---

## 20. MRR — monthly recurring revenue the platform has contracted

**Computed by.** `App\Services\SaasRevenueFigures::forPlatform()` — a presenter figure, not a
`Metric` subclass, declared as such in
`MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS` and reached as
`SaasRevenueFigures::forPlatform()`, whose `recurring.mrr` key carries the figure, its period, its
definition hint and its source sentence.

**Why it is here at all, and why it took until 2026-11-30.** `SAAS-007` is
«فصل إيرادات المنصة MRR/ARR عن GMV ومبيعات التجار» — *separate platform revenue (MRR/ARR) from GMV
and merchant sales*. This document defined **§1 GMV**, the merchant side of that very separation,
and carried **no section for MRR or ARR**, while the two sibling operator presenter figures (§18,
§19) each had one on the same ground. So the money figures at the centre of the requirement were the
most conspicuous undocumented figures on the operator surface, and `ANA-008` — *document metric
definitions and their sources* — was open against them by omission rather than by argument.

**THE OTHER SIDE OF §1, AND THE POINT OF SAYING SO HERE.** §1 GMV is **merchant** money: what
shoppers pay stores. This is **platform** money: what merchants pay Store Syria. They are different
payers, different records and different currencies, and the requirement is that they never be
confused. A separation stated from one side only is not stated — which is exactly how it was found
wrong on the screens, where `platform_revenue.blade.php` named the analytics screen and
`platform/analytics.blade.php` said nothing back. The same applies to a definitions document, so §1
points here and this points at §1.

**Definition.** The monthly value of the merchant subscriptions that are **live today**. A monthly
plan contributes its whole price; a yearly plan contributes a twelfth of it; `Unlimited`, free and
unreadable durations contribute nothing and are counted in their own named rows instead.

**Source.** `plans.price` and `plans.duration`, joined to the merchant's own subscription record —
`users.plan_id`, and `users.plan_expire_date` for whether it is live. Platform revenue, not merchant
revenue: §11 rule 1's three money records do not apply, because none of them is read here.

**Includes.** Every merchant (`users.type = 'admin'`) whose `plan_expire_date` is today or later and
whose plan duration is `Month` or `Year` at a non-zero price. **A subscription expiring today is
live today**, on both sides of the boundary — the figure and
`App\Support\Saas\SubscriptionLifecycle` place a given row on the same side, which is asserted
rather than assumed.

**Excludes, each in its own counted and labelled row rather than silently.** Trials; `Unlimited` and
other non-recurring durations; free plans; subscriptions with no expiry recorded; a `plan_id` that
matches no plan; a `plans.duration` spelling the product does not recognise; lapsed subscriptions
past the grace period; and lapsed subscriptions **inside** it. The screen prints the reason beside
each count, so an owner can see what a different rule would move instead of having to trust a `SUM`.

**It reads no payment record, and the screen says so.** A merchant whose plan runs to next year and
who has never settled an invoice contributes their whole monthly price. That is the standard reading
of MRR and is not being changed here; what is collected is a different figure on the same screen,
read from `plan_orders`, documented below in this section's **Collected, not contracted** note.

**Collected, not contracted.** The plan-receipts figures on the same screen read `plan_orders` —
settled gateway payments, grouped by `price_currency`, over all time and over a 30-day window — and
are never added to MRR or to each other. `store_order_financials.order_id` is a foreign key to the
customer `orders` table, so a `plan_orders` row can never carry a merchant ledger row: the two kinds
of money cannot meet even by accident at this level.

**No currency of its own, and that is a schema fact.** `plans.price` has no currency column, so
these figures are denominated in the platform's own currency setting and the screen prints which.
The receipts rows, which do carry a currency per payment, are **never summed across currencies**:
converting them would need the rate on each payment's own date, which this schema does not record.

**No float-precision caveat, and its absence is deliberate and measured.** `plan_orders.price` is
declared `$table->float('price')`, which is `MetricCaveat::FLOAT_PRECISION`'s stated basis — so the
caveat was attached, and then removed, because the engine refused the premise: Laravel 11's `float()`
emits a MySQL **`double`**, and `2500000.49` round-trips exactly on MariaDB 10.11. Attaching it would
have printed a fabricated limitation on a money screen. `PlatformRevenueFiguresTest` pins the
**absence**, so a later sweep that adds caveats by column name re-measures first.

**Open owner question, printed on the screen beside the row it concerns.** Does a subscription
**inside** the grace period count toward MRR? `J27` set a 14-day grace period, and
`LapsedSubscriptionSellingGuard` lets those merchants keep selling — so the platform is still
serving them and they may yet pay. Engineering has taken the conservative half: it is **not**
revenue, it is counted in its own named row, and the question is stated rather than answered.
Whether it should be is a commercial rule, not a definition.

**Verification tests.** `PlatformRevenueFiguresTest`
(`tests/Feature/Saas/PlatformRevenueFiguresTest.php`) — the figure, every bucket, the window
boundaries and the caveat's measured absence.
`PlatformRevenueScreenTest` (`tests/Feature/Saas/PlatformRevenueScreenTest.php`) — the gate, the
rendered figures, and that a merchant's own sale does not appear here.
`PlatformRevenueSeparationIsTwoSidedTest`
(`tests/Feature/Saas/PlatformRevenueSeparationIsTwoSidedTest.php`) — both directions of the
separation, in both languages.
`PlatformRevenueFiguresStateTheirSourceTest`
(`tests/Feature/Saas/PlatformRevenueFiguresStateTheirSourceTest.php`) — that every figure states its
source, that the source names records, and that this document and the screen name the **same**
records.
`SubscriptionRenewalTest` (`tests/Feature/Saas/SubscriptionRenewalTest.php`) — that the figure and
the selling door agree on the grace boundary.
Beyond the suite, and necessarily so: `verify-saas-revenue-on-mysql.php` and
`verify-saas-subscription-buckets-on-mysql.php` (`tests/Support/Security/bin/`) measure the two
`selectRaw` statements on a real MariaDB, where SQLite's type affinity cannot see the VARCHAR expiry
comparisons, the aliased `GROUP BY` under `ONLY_FULL_GROUP_BY`, or that `users.plan_id` is itself a
VARCHAR on a fresh migration run.

---

## 21. ARR — annual recurring revenue, a restatement of §20

**Computed by.** `App\Services\SaasRevenueFigures::forPlatform()` — a presenter figure, declared in
`MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS` and reached as
`SaasRevenueFigures::forPlatform()`, whose `recurring.arr` key carries it.

**Definition.** §20's monthly figure multiplied by twelve. It is a **restatement of the same
subscriptions over a year and not a forecast**: it assumes nothing about renewals, upgrades or churn,
and it adds no information the monthly figure did not already carry. It exists because the recovered
requirement names both abbreviations.

**Source.** §20's figure, and therefore §20's records — `plans.price`, `plans.duration`,
`users.plan_id`, `users.plan_expire_date`. **Nothing further is read**, `plan_orders` included, so
every inclusion, exclusion and caveat in §20 applies here unchanged.

**Derived from the UNROUNDED monthly value, which is a correction and not an implementation detail.**
An independent financial review found ARR being computed from the **rounded** MRR, which loses money
visibly: one yearly plan priced 100 gives a monthly 8.33 and an ARR of 99.96 against a true annual
100.00. **No test could see it** — every yearly price in the fixtures was 1200 or 600, both exactly
divisible by twelve, so the two derivations agreed on every case the suite drove. The producer now
keeps `mrr` for display and `mrr_exact` for arithmetic, and the case that pins it prices a plan at
100 for precisely this reason.

**The same separation as §20.** This is platform money. The merchant-side annual figure is §1 GMV
over a year, which is a different measure of a different payer's money, and the two are never added.

**Verification tests.** As §20, and specifically `PlatformRevenueFiguresTest`
(`tests/Feature/Saas/PlatformRevenueFiguresTest.php`) for the unrounded derivation, and
`PlatformRevenueFiguresStateTheirSourceTest`
(`tests/Feature/Saas/PlatformRevenueFiguresStateTheirSourceTest.php`) for the source statement and
its agreement with this section.
## 22. Orders placed

**Computed by.** `App\Support\Metrics\MerchantAnalyticsFigures::countOrders()` — a presenter figure,
not a `Metric` subclass, declared as such in
`MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS` and reached as
`MerchantAnalyticsFigures::countOrders()`.

**Why this section exists.** `P05-03`(c) recorded that the figures a merchant actually reads on
`/analytics` had no definition in this document at all, while the eleven metric-layer figures did —
so the definitions were verified against classes and never against the screen. This and §23–§27 are
the six it named.

**Definition.** How many order rows this store has in the period. A **count**, not money.

**Source.** `orders`, dated by `orders.order_date`, with an explicit `store_id` predicate.
`Order` carries **no** global scope (CLAUDE.md §1), so that predicate is the whole tenant control.

**Inclusion.** Every order, **whatever its payment status** and whatever created it — the storefront,
the point of sale, and an order a merchant typed in by hand. Orders later cancelled or refunded are
included, because the question is how many orders were placed.

**Exclusion.** Nothing. There is no payment, status or channel filter, which is stated on the tile
in those words rather than left for a reader to assume otherwise.

**Known limits.** It carries **no** `MetricCaveat`, and that is measured rather than lenient: it is
a count off no money column, so none of the vocabulary's keys describes a limit of it. It is **not**
the denominator of a sales figure and must not be divided into one: §2's collected payments are
dated by `paid_at` and this is dated by `order_date`, so the two cover different order sets.

**Verification test.** `MerchantAnalyticsFiguresTest` — `MerchantAnalyticsFiguresTest::test_orders_and_visits_are_counted_only_for_this_store`
and `::test_rows_outside_the_window_are_not_counted` — the store predicate and the window;
`AnalyticsComparisonTest` — `AnalyticsComparisonTest::test_another_stores_orders_do_not_reach_this_stores_baseline` — the same
for the comparison's baseline, which is computed from this figure.

---

## 23. Page views

**Computed by.** `App\Support\Metrics\MerchantAnalyticsFigures::countVisits()` — a presenter figure,
declared as such in `MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS` and reached as
`MerchantAnalyticsFigures::countVisits()`.

**Definition.** Requests to this store's themed storefront, **counted once per request**.

**Source.** `shetabit_visits` (NOT a table called `visits`), dated by `created_at`, with an explicit
`store_id` predicate; the table is outside `config/tenancy.php`'s `scoped_models`, so no global scope
adds one for anybody, operator included. One row is written per themed storefront request by
`ActiveTheme`.

**Inclusion.** Every such request, including repeat views by one visitor and automated traffic —
search-engine crawlers, link previews, monitors. The tile says so in those words.

**Exclusion.** No bot filter, no de-duplication, no sessionisation. **It is not a count of people
and not a count of sessions**, and §13 records the consequence for conversion.

**Known limits, and the one that is quantified on screen.** `shetabit_visits.store_id` was NULL on
every row until the attribution fix of 2026-11-20 and **nothing is backfilled**, so this store's
history begins at its first attributed row. `VisitCoverage::forStore()` measures that date per store
and `VisitCoverage::partialPeriodNote()` prints it whenever the chosen window reaches back past it —
by measurement, never by a hardcoded cut-over date. (Both were private helpers of
`MerchantAnalyticsFigures` named `visitCoverageStart` and `visitCoverageNote` until `ANA-004`(f)
moved them whole into an object, the way the money tiles' coverage already was; neither name exists
on that class any more, and the measurement, the boundaries and the sentence are unchanged.) A comparison against an earlier window that **straddles** that
date is withheld entirely rather than shown, because its figure would be a real non-zero number
counted over only part of the window and the delta would read as a trend that did not happen.

**Verification test.** `VisitCoverageStartTest` — the coverage note, the silent cases, and the
withheld baseline; `StorefrontVisitAttributionTest` — that a storefront request really writes an
attributed row; `MerchantAnalyticsFiguresTest` — `MerchantAnalyticsFiguresTest::test_every_visit_derived_figure_says_it_counts_requests_not_people`
— that the meaning travels with every figure derived from it.

---

## 24. Buyers, new and returning

**Computed by.** `App\Support\Metrics\MerchantAnalyticsFigures::customers()` — a presenter figure,
declared as such in `MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS` and reached as
`MerchantAnalyticsFigures::customers()`.

**Definition.** The distinct customers who ordered in the period, split by whether they had ordered
from **this store** before the period began. A person is counted **once** however many orders they
placed.

**Source.** `orders`, dated by `order_date`, store-scoped explicitly. "Returning" is a second read of
`orders` for the same customer ids with `order_date < from`, so the whole of the store's history
before the window is consulted — not only the preceding window.

**Inclusion.** Orders with `customer_id > 0`.

**Exclusion, reported as a count rather than assumed away.** An order with no customer attached
cannot be attributed to a person, so it is in **neither** the new nor the returning figure, and the
tile states **how many** such orders there were. `orders.customer_id` is `INTEGER DEFAULT 0`, so
"nobody attached" and "customer zero" are one value and both are excluded — the §15 rule, applied
here for the same reason. When that count is above zero the figure attaches
`MetricCaveat::UNIDENTIFIED_CUSTOMERS_EXCLUDED` and states it in the quantified form the vocabulary's
generic sentence cannot carry.

**Known limits.** It is a **count of people, not of money**: a buyer whose only order was cancelled
or never paid is a buyer here. It says nothing about what anyone is worth — that is §15, and the two
must not be read as a pair.

**Verification test.** `MerchantAnalyticsFiguresTest` — `MerchantAnalyticsFiguresTest::test_a_buyer_who_ordered_before_the_window_is_returning`
and `::test_orders_with_no_customer_are_counted_in_neither_and_stated`.

---

## 25. Devices

**Computed by.** `App\Support\Metrics\MerchantAnalyticsFigures::devices()` — a presenter figure,
declared as such in `MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS` and reached as
`MerchantAnalyticsFigures::devices()`.

**Definition.** The page views of §23, grouped by the device the visitor's browser reported.

**Source.** `shetabit_visits.device`, grouped in SQL and **folded in PHP**, windowed and store-scoped
by the same explicit predicate as §23.

**Inclusion.** Every visit §23 counts, so the rows sum to the page-views tile — not to a count of
people, and not to orders.

**Exclusion.** None. A visit whose device could not be determined is shown as **`Device not
recorded`** rather than guessed or dropped.

**Known limits, and the one that surprises every reader.** The detector's vocabulary is measured
closed at 148 rule keys, so no crafted User-Agent can inject a label — but it **names handsets and
Macs and does not identify a Windows, Linux or ChromeOS computer at all**, so ordinary desktop
visits land in the not-recorded bucket. That bucket is therefore usually large *because of the
detector*, not because anything failed, and the hint says so. The empty buckets are folded in PHP
because SQL `GROUP BY` treats NULL and the empty string as two groups, which would otherwise print
one absence as two devices with neither count being the real one.

**Verification test.** `VisitBreakdownTest` — `VisitBreakdownTest::test_an_unrecorded_device_is_named_an_absence_and_not_a_device`,
`::test_the_device_breakdown_is_windowed_and_store_scoped`,
`::test_the_device_hint_explains_why_the_unrecorded_bucket_is_large`, and
`tests/Support/Security/bin/verify-analytics-breakdowns-on-mysql.php` for the grouping under
`ONLY_FULL_GROUP_BY` on the production engine.

---

## 26. Referring pages

**Computed by.** `App\Support\Metrics\MerchantAnalyticsFigures::channels()` — a presenter figure,
declared as such in `MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS` and reached as
`MerchantAnalyticsFigures::channels()`.

**Definition.** The page views of §23, grouped by the **host** the referring URL named.

**Source.** `shetabit_visits.referer`, grouped on distinct URLs in SQL and folded to hosts in PHP
(SQLite has no URL functions), windowed and store-scoped explicitly. `SanitisedVisitor::redact()`
keeps scheme, host and path and strips sensitive query-parameter values, so the host survives and any
capability token in the referring URL does not.

**Inclusion.** Every visit §23 counts.

**Exclusion, and the naming decision inside it.** A missing referer is **`No referring page
recorded`**, deliberately **not "Direct"**: a privacy setting, an in-app webview, an HTTPS-to-HTTP
hop and a bookmark all strip the header, so calling it direct would invent a traffic source. An
unparseable referer is `Referring page could not be read` rather than printed as a host.

**What it deliberately does not claim.** **No host is classified** into search, social or paid. Such
a classification needs a curated list, a list goes stale, and a visit filed under the wrong channel
is worse than one filed under its own domain name. "Channel" has four unrelated meanings in this
repository, so this breakdown is labelled *Referring pages* and never *channel*; the sales-channel
sense is §27.

**Known limits.** The read is bounded at `MAX_REFERER_ROWS` (500) distinct referring URLs, read as
MAX + 1 so "exactly full" is distinguishable from "more than fits". When the bound is reached the
hint **says so and states how many visits are missing from the rows**, so this column and the
page-views tile cannot disagree by an unstated amount. The bound limits PHP and not the database:
`LIMIT` applies after grouping, `shetabit_visits` is indexed on `store_id` alone, and a composite
`(store_id, created_at)` index is a persistent migration and therefore the owner's decision.

**Verification test.** `VisitBreakdownTest` — `VisitBreakdownTest::test_referers_are_folded_by_host`,
`::test_a_missing_referer_is_not_called_direct`, `::test_an_unparseable_referer_is_not_printed_as_a_host`,
`::test_no_host_is_filed_under_a_marketing_channel`, `::test_the_remainder_is_stated_when_the_referer_read_is_capped`,
`::test_exactly_the_bound_is_not_reported_as_truncated`.

---

## 27. Orders by channel

**Computed by.** `App\Support\Metrics\MerchantAnalyticsFigures::sources()` — a presenter figure,
declared as such in `MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS` and reached as
`MerchantAnalyticsFigures::sources()`.

**Definition.** The orders of §22, grouped by the path that created each one.

**Source.** `orders.order_source` — `string(20)`, nullable, composite index `(store_id,
order_source)`, vocabulary exactly `pos|manual|storefront` — grouped in SQL, windowed by
`order_date` and store-scoped explicitly. It is **recorded by the writer when the order is created
and never inferred afterwards**.

**Inclusion.** Every order §22 counts, so the rows sum to the orders tile.

**Exclusion.** None. An order placed before the column was written keeps its own row, named
`Source not recorded (placed before this was tracked)`; a value the vocabulary does not know is shown
**with its stored spelling** rather than left out of the count, and the hint says that happened.

**Known limits, and one that was a live defect.** These are **ORDERS, not visits**: nothing in this
product links a page view to an order, so these counts **cannot** be divided by §25 or §26 to produce
a rate per channel, and the hint says so because the layout invites exactly that arithmetic. The
buckets are folded on case as well as on space, which is not tidiness: measured on MariaDB 10.11
with `ONLY_FULL_GROUP_BY`, `GROUP BY order_source` is case-**insensitive**, so three orders spelled
`POS`, `pos`, `pos` are ONE group represented by whichever row the engine reached first — and the
whole group was relabelled "POS (not a source this version knows)" with a **correct count**, which is
what made it hard to see. SQLite's BINARY collation makes that two groups and hid it entirely. The
display is not folded, only the lookup, so `TikTok` still reads `TikTok`.

**Verification test.** `OrdersByChannelTest` (8 cases — the grouping, the ordering, the absence row,
the unknown value, the store predicate, the window, and the hint's own sentence),
`OrderSourceBreakdownFoldsSpellingsTest`, and
`tests/Support/Security/bin/verify-analytics-breakdowns-on-mysql.php` for the case-folding on the
production engine.

## 28. Top Category and Top Brand, by order value

**Computed by.** `App\Support\TopSellersByRevenue::compute()` — a presenter figure, declared as
such in `MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS`, and reached as
`TopSellersByRevenue::compute()` with `$dimension` set to `CATEGORY` or `BRAND`. One method and one
section for both cards: they differ in the dimension column and in nothing else — same window, same
store predicates, same per-line revenue rule, same currency rule, same caveat sentence.

> **Written from the shipped code on 2026-12-01, not ahead of it.** These two cards have been on
> the merchant dashboard since before Phase 05 and had **zero** mentions in this document —
> measured, `grep -ci "Top Category"` and `"Top Brand"` each answering 0. `P05-03`(c) named them;
> that row's own next action then said clause (c) was discharged, and `P05-04`'s gap said these
> figures had no definition. The matrix recorded the pair as an unresolved cross-row contradiction
> rather than resolving it, which is how a contradiction becomes a silent disposition. This section
> is the half of it that is documentation. It specifies what is there and decides nothing new.
>
> **`J81` IS DECIDED AS OF 2026-12-06, AND THE PARAGRAPH THAT STOOD HERE IS KEPT BELOW BECAUSE IT
> IS THE MEASUREMENT THE DECISION WAS MADE FROM.** It read: *"THE OWNER HAS NOT RULED ON THIS
> RANKING... The ranking counts **every** order line in the window whatever its payment or
> cancellation state — measured with comments stripped by PHP's own tokenizer:
> `revenueByProduct()` carries **0** occurrences of `payment_status`, `order_status`,
> `delivered_status` or `status`. That is **broader than `J48`**, the only ranking rule the owner
> has approved... Narrowing the figure here would be engineering inventing a rule by extending a
> decision to a figure it does not name."*
>
> **THE DECISION, and the ground it rests on.** `J48` ("Approve Mirror `F257`") approves
> *"exclude cancelled orders while retaining valid orders regardless of payment status"*. Applying
> it here is **not** extending a decision to a figure it does not name in the sense that paragraph
> was guarding against — the thing it refused to invent was a **payment** predicate, and this is
> not one. Payment status remains irrelevant to the ranking, which is the explicit second half of
> `J48`. What changes is the cancellation exclusion, plus `DATA-007`'s population, whose own
> contract already says it is applied by *"every figure that reports what a store SOLD"* and which
> this method had simply been missed by. Decided under the standing authority over reporting
> definitions, on three grounds in the tie-break order: a merchant's ranking of what sold must not
> be led by goods that were ordered and cancelled (merchant interest); the operator's equivalent
> two cards already exclude exactly that, and one product must not hold two answers to "what is a
> top seller" (consistency and financial correctness); and a reissue counted twice inflates a
> ranking every time an address is corrected.
>
> **WHAT A MERCHANT SEES.** Three of the four changes make figures SMALLER, so the card now
> discloses its own population — see *The caveat* below. A figure that falls with no explanation
> costs confidence in the new number and the old one alike.

**Definition.** For one store and one window, the revenue of every order **line** summed per
product, re-attributed to that product's category (or brand), ranked descending on the store's own
currency. It is an **order-demand** ranking, not a settled-money one.

**Source.** `orders.product_json` — the per-line record the order detail page, the invoice and the
replacement engine all read — joined in PHP to `products.category_id` / `products.brand_id`, and
labelled from `categories` / `product_brands`. `orders.currency_code` denominates each line.

| | what it reads | predicate |
|---|---|---|
| revenue | `orders.product_json`, line by line | `orders.store_id` = this store, explicitly |
| attribution | `products.category_id` / `products.brand_id` | `products.store_id` = this store, explicitly |
| label | `categories.name` / `product_brands.name` | `store_id` = this store, explicitly |

**Three store predicates, none of them inherited.** `Product` and `Category` register a
`StoreScope` and are **absent** from `config/tenancy.php`'s `scoped_models`, so the scope adds no
predicate for any principal (CLAUDE.md §1). A `whereIn('id', …)` alone would read every tenant's
catalogue — the S19 shape — so each predicate is written. A dimension row belonging to another
store, or deleted, is **dropped** rather than rendered nameless.

**A line's revenue, and why the reader is defensive.** The line's own stated total wins when
present and numeric — `final_price`, then `total_orignal_price` — because that is what the line
says it was sold for. Otherwise quantity × unit price, quantity reading `qty` then `quantity` and
unit price reading `price` then `orignal_price`. The platform's writers do not agree on these key
names — both `qty` and `quantity` are written by dozens of files in `app/` and in the vendored
modules — so a reader that knows one spelling returns zero revenue for part of the platform's
orders, silently. `TopSellersByRevenue`'s own docblock carries that census; the counts are not
restated here, because a figure duplicated in two places drifts in one of them.

**Inclusion.** Every order of the store whose `created_at` falls in the half-open window
`[from, to)` that is **not cancelled** and **is a new sale**, **whatever its payment or refund
state**. Every readable line of each such order that names a product of this store with a positive
amount.

**The row predicate, in full, and what each half is for.**

| predicate | spelling | rule it implements |
|---|---|---|
| not cancelled | `(orders.delivered_status IS NULL OR orders.delivered_status != 2)` | `J48` / `F257`. Identical to `GrossMerchandiseValue(includeCancelled: false)`, spelt with the NULL limb because a bare `!= 2` is NULL — not true — for a row with no state and would drop it |
| a new sale | `Order::onlyNewSales()` — `replaced_order_id IS NULL` and `order_source IS NULL OR NOT IN (NON_SALE_SOURCES)` | `DATA-007`. A reissue copies every economic value from the order it replaces, so the pair is one sale in two rows; imported history is not a new sale |
| payment | **none, deliberately** | `J48`'s second half. An **unpaid** order still counts. Owner Option A makes this permanent rather than merely unapproved: `orders.payment_status` is the customer's settlement record and a cancellation does not rewrite it, so no predicate on `orders` could turn this into collected money |
| returns (state 3) | **none, deliberately** | `F257` and `J48` name cancelled orders and nothing else. Widening here would invent the next decision; `HomeController`'s order-value tile keeps returns for the same reason |

**The NULL limb cannot be driven by a test, and that is recorded rather than dressed up.**
`2024_01_23_061635_create_orders_table` declares `integer('delivered_status')->default(0)` — NOT
NULL with a default — so a null row cannot be constructed and the limb is defensive consistency
with the metric layer. What IS driven is that the DEFAULT state (`0`, pending) is counted: an
exclusion keyed on the wrong comparison would empty both cards for most real stores.

**Exclusion.** Cancelled orders, replacement orders and imported historical orders, per the table
above. Order-level money: **shipping, tax and coupon discounts belong to no category** and
are not attributed, so the rows do **not** sum to `SUM(orders.final_price)` and are not meant to. A
line naming another store's product, an unparseable `product_json`, a line with no numeric
`product_id` or a non-positive amount, and a dimension whose label this store does not own.

**The window is `orders.created_at`, and that is the one deliberate outlier.** Every other panel on
this dashboard and every report windows on `orders.order_date`. All 19 sites in this repository
that create an `orders` row set both columns in the same statement block to the same instant and
nothing updates `order_date` afterwards, so for every row the application has written the two
windows select the same orders. They differ only for a row imported outside the application:
`order_date` is nullable, `created_at` is not, so **this card counts a row with no `order_date` and
every other panel silently drops it**. Swapping would buy agreement by losing data, so the
divergence is recorded rather than "fixed". The null-dropping on the other ~20 predicates is still
open and is not this section's.

**Currencies are never added together.** Revenue is bucketed per normalised currency code
(`CurrencySymbol::code()`, `''` for anything that is not three letters — the storefront API has
been measured writing a *symbol* into that column). The headline figure is the store's configured
code, or, when the store configured none, the **busiest** bucket — in which case the view must
label with the code rather than the store's symbol, because `defult_currancy_symbol` is a different
settings row from `defult_currancy` and the two can disagree about the unit on one line. The
unrecorded bucket folds into the headline **and says so**. Other currencies are listed, `ksort`ed,
and never added in. A row that earned nothing in the headline currency carries `total_sale = null`,
never `0.00`, and is listed **after** the ranked rows rather than ranked at zero or dropped.

**Known limits.** Ranking across currencies is not attempted: there is no approved conversion
basis, so a store that changed currency sees the affected rows' headline **withheld** with the
other currency's money in the caveat beside it — worse-looking than the single confident number
that preceded it, and correct. The cards are **not** limited to a top *N* by the computation; the
view renders every row it is given. The figure is not rescaled: the `/100` the old cross-join shape
needed is gone.

**The caveat is built with the row, not in the view.** Every row carries
`ReportFigureNote::orderValue()` — *"The total value of items ordered. This is not payments
received, and not profit."* — which is §11's single source for that sentence, so the card, the
report screens and the exports cannot drift apart. Since `J81` it carries a second sentence,
*"Cancelled orders, replacement orders and imported history are left out of this ranking. Unpaid
orders are still counted."* The last clause is not padding: "cancelled orders are out" invites a
reader to assume payment was filtered too, and it was not. Both cards are headed `By order value`, in both
languages; a card headed *"By Sales"* would claim money received, and that heading is what a
merchant reads first.

**Verification test.** `TopSellersRevenueAccuracyTest` (30 cases — among them the four that
drive `J81`'s population one claim at a time, because three of them move the figure in the same
direction and a single total could be satisfied by the wrong one:
`::test_a_cancelled_order_is_out_of_the_ranking_and_an_unpaid_one_is_not`,
`::test_a_reissue_is_not_counted_twice_and_the_order_it_replaced_is_kept`,
`::test_an_imported_historical_order_is_not_in_the_ranking` and
`::test_a_pending_order_is_counted_and_the_schema_cannot_hold_a_null_state`;
`::test_every_row_states_that_this_is_order_value_and_not_money_received`;
`::test_the_two_cards_are_labelled_order_value_and_not_sales` in both languages;
`::test_a_row_with_no_order_date_is_still_counted_by_this_card` with
`::test_every_order_writer_records_an_order_date` as its premise; the one-, two-, three- and
four-line exactness cases; `::test_two_currencies_are_never_added_together`; and
`::test_both_store_predicates_are_present_because_neither_alone_is_detectable`).
`DashboardFigureHonestyTest` for the rendered card — the figure printed as real money with no
divisor, and a withheld total rendering as unavailable with its caveat **visible**.
`CategoryBrandReportCurrencyTest` covers the sibling report surfaces, which read
`App\Support\Reports\DimensionPeriodRevenue` and window on `order_date`; they are a different
surface and not this section.

## 29. The sales report's six figures — order value, net order value, shipping, coupon value, orders and items

**Computed by.** `App\Http\Controllers\ReportController::order_reports_chart()` — i.e.
`ReportController::order_reports_chart()` — and its twin `ReportController::order_reports_chart_data()` — a presenter figure, declared as such in
`MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS`. One section for both handlers:
they differ in which chart bodies they render and in nothing that this section states — same five
period arms, same store predicate, same `Order::newSales()` population, same currency rule, same
cancellation basis, same caveat sentences. Both render `resources/views/reports/_sales_stats.blade.php`,
which is why there is one card to define and not two.

> **Written from the shipped code on 2026-12-06 (`P05-05`), and it decides nothing the owner has
> not already settled.** These six figures have been on `reports/order_report` and
> `reports/bar_chart_order_report` since before Phase 05 and had **zero** mentions in this
> document. They could not be driven from the suite until 2026-12-01 — the handlers held 43
> MySQL-only projections and answered HTTP 500 under SQLite — so what they actually computed had
> never been read back from a running request. `PHASE-05-P5-3-SURFACE-DELTA-RECORD.md` §6.1 records
> that premise going stale, and what the driving then found.

**Definition.** For one store and one window, over the orders `Order::newSales()` admits:

| Figure | What it is |
|---|---|
| `Order value, including shipping and tax` | the sum of `orders.final_price` — what customers were asked to pay, after coupons |
| `Order value` | the same sum less `orders.delivery_price` and `orders.tax_price` |
| `Shipping charged` | the sum of `orders.delivery_price` |
| `Coupon value applied` | the server-calculated applied discount, summed over the same orders — `COALESCE(order_coupon_details.applied_discount_amount, order_coupon_details.coupon_discount_amount)` per order, the same basis as §9 — already deducted from order value. *(Superseded 2026-12-14 by `P04-P2-03`: "the sum of `orders.coupon_price`, already deducted from order value"; see §9.3.)* |
| `Orders` | how many orders — **a count, in no currency** |
| `Items ordered` | the units named by `orders.product_json`, `qty` or `quantity` — **a count** |

`Payments received` also sits on this card and is **not** this section's: it reads the entitlement
ledger through `FinanceLedgerFigures`, dated by the day the money arrived, and deliberately
disagrees with the two order-value figures above. §2 defines it.

**Window.** `orders.order_date`, by the arm the merchant chose — `last-month` and `this-month` are
whole calendar months from `CalendarPeriod`, `seven-day` is the seven calendar days ending today,
`year` is the current calendar year, and a custom `Date` is the range as given. The month is read in
PHP by `ReportController::monthOf()`, not by a SQL `MONTH()`, which is what makes all five arms
engine-portable and drivable at all.

**Inclusion.** Four predicates, and all four are decisions already on the record:

| Population | In the figure? | Why |
|---|---|---|
| unpaid orders | **yes** | `J48`'s explicit second half: valid orders count regardless of payment status. `payment_status` occurs **zero** times in the whole controller |
| orders cancelled after they were placed | **yes, and the card says so** | see *Cancellation* below |
| a reissue (`orders.replaced_order_id`) | no | `DATA-007` — the pair is one sale twice |
| an imported history (`orders.order_source`) | no | `DATA-007` — not a sale this store received |

**Currency — the store's own, the rest named and never added.** Each money figure is accumulated
only from orders whose `CurrencySymbol::code(orders.currency_code)` is the store's configured code,
read with an explicit tenant predicate by `OrderCurrencyStamp::configuredCodeFor()`. An order that
recorded **no** currency — the column is nullable and `P5-R14` measured two storefront-API writers
putting a *symbol* there, which `D-N34` leaves untouched — is folded in and its amount disclosed.
Money in any other currency is **listed with its code and never added**: there is no approved
conversion basis in this product. `App\Support\Reports\ReportCurrencyNarrowing` carries the rule and
builds the sentences from `DimensionPeriodRevenue`'s own four translation keys, so these screens say
what Top Category, Top Brand and the three by-dimension reports say, in the same words.

**The two COUNTS are not narrowed, and that is the part most easily got wrong.** A count of orders
or of units ordered is denominated in nothing, so `Orders`, `Items ordered` and both per-bucket
count series hold **every** order in the window whatever currency it was taken in. Narrowing them
would under-report how much the store sold — a worse defect than the one the currency rule fixes,
and one no money assertion can detect.

**The averages divide by the orders the total is denominated in.** `AverageGrossSales` and
`AverageNetSales` are order-value per order: in the four collection arms the average is taken over
the per-order amounts held in the bucket's own array, which contains only the accepted orders, so
numerator and denominator move together; in `seven-day` it is explicit
(`$denominatedOrdersForDate`). A USD total over a count that includes EUR orders is a per-order
figure for neither currency.

**Cancellation — the basis is disclosed, the sum is not narrowed.** `delivered_status` occurs
**three** times in the whole controller, all three inside `::showOrderStatusReport()`, so no money
figure here carries the `F257`/`J48` exclusion: a cancelled order's `final_price` is in all four.
`ReportFigureNote::ordersPlaced()` had declared that basis for the `Orders` tile since `ANA-007`(h)
and the four money tiles beside it had not — the same defect that row fixed for the count, one tile
to the left. The decision is to state it, by one sentence from
`ReportFigureNote::cancellationsIncluded()`, on three grounds in the tie-break order: narrowing the
money would make it disagree with the count beside it on a card a merchant reconciles, which is the
`GAP-223`(a) shape introduced on purpose; this report's declared basis is what was **ordered** in
the window, and the merchant dashboard's `GrossMerchandiseValue(includeCancelled: false)` is a
different figure allowed to disagree as long as both say which they are; and a cancelled order was
really placed, once, so it is not the double-counting `DATA-007` removes.

**Caveats.** Every money figure carries `MetricCaveat::FLOAT_PRECISION` — the accumulation is
repeated float addition over `float` columns — plus its own definition and the cancellation
sentence, all from `ReportFigureNote`, which is §11's single source. The downloaded files carry the
same sentences from the same methods: the shared ones (`MONEY_FLOAT_PRECISION`, the cancellation
basis) once for the row rather than per column, because one claim about six columns repeated six
times reads as six claims.

**Verification tests.** `OrderReportChartsCurrencyTest` (9 cases — the four money series, the four
rendered tile values, the counts in the JSON and on screen, all five period arms of both handlers,
the seven-day average's denominator, the disclosure, the single-currency store's silence about
currencies it has never traded in, and an order with no currency recorded; 8 of 8 mutants caught).
`ReportMoneyDisclosesCancellationsTest` for the cancellation basis in both directions — the sentence
present in both languages and in both exports, **and the cancelled order still in the figure**,
because a reader of the first alone cannot tell a disclosure from a fix.
`ChartReportsSuiteReachabilityTest` for engine portability,
`OrderReportChartsCoverOneOrderSetTest` for `DATA-007`, `SevenDaySeriesLengthTest` for the axis
lengths, and `SalesExportCarriesEverySentenceOnItsScreenTest` for the screen-to-file invariant.
