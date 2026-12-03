# GAP-143 — orders already written at the inflated total

**A READ-ONLY IMPACT ASSESSMENT, AND A SEPARATELY AUTHORIZABLE REMEDIATION PROPOSAL.**
Nothing in this document has been executed against any production data, and nothing in the
repository can execute it.

Date: 2026-12-03 · Lane: `m1-tax` · Branch: `claude/w10-m1-tax`
Authority: `docs/development/OWNER-RULINGS-2026-12-03.md` §1, the historical-orders boundary:

> *"Do not rewrite historical financial records, captured amounts, VAT disclosures or refunds
> automatically. Prepare a read-only impact assessment and a separately authorized remediation
> proposal. No retrospective refunds or production data changes are authorized."*

This document has two parts and they are deliberately separate. **Part A** is the assessment: what
the instrument is, what it can state, and what it refuses to state. **Part B** is the proposal: what
a remediation would do if the owner authorised one, with the decisions it needs listed as questions
rather than answered. Part B is not a plan of record and no work has started on it.

---

## Part A — the assessment

### A.1 What the instrument is

`App\Services\HistoricalTaxOverchargeReport`.

It issues `select` statements through `DB::table('orders')` and returns arrays. **It contains no
write of any kind** — no `update`, `insert`, `delete`, `upsert`, `increment`, `decrement`, `save()`
or `delete()`; it dispatches no event, queues no job, sends no mail and contacts no gateway.
`HistoricalTaxOverchargeReportTest` asserts that twice over: by a comment-stripped source census of
the class, and behaviourally, by counting the connection's write statements across a full run and
requiring zero.

It reads raw rather than through Eloquent for a second reason: `Order` is `Cachable`, so an Eloquent
read would warm a cache a later request in the same process serves, and `CLAUDE.md` records three
measured false readings from exactly that.

### A.2 The identity it states, and why it is an identity

The pre-correction derivation added the band a second time **and nothing else**:

```
stored    final_price = gross_goods + delivery + tax_added
corrected final_price = gross_goods + delivery          (the band is INSIDE gross_goods)
=>  excess = tax_added = the value already stored in `orders.tax_price`
```

Measured on all three shipped configurations of the reference fixture, 2 x 100.00 of goods at a 10%
band:

| writer | product_price | tax_price | delivery | final_price | corrected | excess |
|---|---|---|---|---|---|---|
| web checkout, exclusive pricing, 25.00 carriage | 220.00 | 22.00 | 25.00 | **267.00** | 245.00 | 22.00 |
| web checkout, inclusive pricing, 25.00 carriage | 200.00 | 18.18 | 25.00 | **243.18** | 225.00 | 18.18 |
| the merchant's till (`GAP-1398`), no carriage | 220.00 | 22.00 | 0.00 | **242.00** | 220.00 | 22.00 |

So for a clean row **the excess is the figure the row already carries**, and the report does not have
to re-price a historical basket to state it.

**THAT MATTERS BECAUSE A HISTORICAL BASKET CANNOT BE RE-PRICED.** The product's price, its tax class,
the band's rate, the merchant's jurisdiction restriction and the `tax_options` pair may all have
changed since the order was written, and `Product::ProductPrice()` answers for **today**. A report
that re-derived a 2026-06 order's tax from today's tables would be fiction wearing a decimal point.

### A.3 The rows where the identity does not hold are FLAGGED, never estimated

Owner ruling §1 Q2 is explicit: *"Do not assume existing historical rows already follow this
representation."* They do not. Every row gets exactly one disposition, and **`excess` is reported
only for the first**; every other disposition carries `excess => null` and contributes nothing to any
total.

| disposition | meaning | why no figure is stated |
|---|---|---|
| `excess_is_recorded_tax` | the row reconciles, `tax_price > 0`, no discount, no return | the figure IS stated: `tax_price` |
| `no_tax_recorded` | `tax_price` is 0 or null | nothing was added, so nothing was overcharged. **The overwhelming majority**: every store with no `tax_methods` row |
| `guest_inclusive_already_correct` | `is_guest = 1` and the store prices inclusively | `Cart::cart_list_cookie()` carried `($is_inclusive_tax ? 0 : …)`, so the GUEST reader already charged correctly under inclusive pricing while the signed-in reader did not (`GAP-1392`). The excess is **0** for this population and quoting `tax_price` would be a false claim of an overcharge |
| `discount_present` | a coupon figure is recorded | the allocation changes the taxable base, so the excess is *bounded by* `tax_price` and not equal to it |
| `return_present` | `return_price` is non-zero | part of the order has already been refunded, so what the shopper paid is not `final_price` |
| `does_not_reconcile` | the components do not add up to the total | they therefore cannot state anything about it. **`GAP-1394` and `GAP-1395` are the two known causes** — a reward redemption and a partial-payment deposit, neither recorded in any component |

### A.4 What has and has not been run

**RUN:** the class against fixture data in the test suite, on SQLite `:memory:`.

**NOT RUN, AND NOT RUNNABLE FROM HERE:** against any production or restored copy. There is no
production database in this container and incident #120 forbids bringing a dump into it
(`CLAUDE.md` §2; `docs/security/P01-SECURITY-WORK-QUEUE.md`). **So this document states NO
population figures — no order count, no money total, no store count.** Any number of that kind in a
later document is either the owner's own run of this class or it is invented; there is no third
possibility, and the distinction should be demanded.

### A.5 The one input a human must confirm per store

`storePricesInclusively()` reads **today's** `tax_options` rows. Nothing records the setting per
order, so a merchant who switched `price_type`/`shop_price` after an order was written is assessed
under the setting they hold now.

The report cannot know otherwise, and the alternative — omitting the distinction — would merge the
already-correct guest population into the overcharged one. **Before any remediation, the merchant's
tax configuration history has to be confirmed per store by a human.** It is the only input in this
assessment that the data cannot supply.

---

## Part B — the remediation proposal (NOT AUTHORIZED, NOT STARTED)

Presented so a decision can be made on it. **No part of it is implemented and no code in this
repository performs any of it.**

### B.1 What a remediation would have to decide, as questions

Each of these is the owner's. Engineering recommends nothing on any of them, for the reason the
ruling itself gives: each changes money that has already moved.

1. **Is the overcharge refundable at all, or is it a disclosed correction going forward?**
   An order was captured at the stored total. The shopper agreed to that total at the time and the
   gateway captured it. Whether a merchant owes the difference is a commercial and legal question in
   the merchant's own jurisdiction, not a property of the data.
2. **Who bears it — the platform or the merchant?** The defect is the platform's; the money went to
   the merchant.
3. **Net of what?** A card refund costs a gateway fee, and some providers do not return the original
   fee. A refund of 22.00 can cost the merchant more than 22.00.
4. **What happens to the VAT already disclosed?** The stored `tax_price` was reported as tax. A
   refund changes a filed VAT position in whichever jurisdictions the merchants operate in. This is
   the reason the ruling names "VAT disclosures" separately from "captured amounts".
5. **What is the cut-off?** Every store, or only those above a threshold; all time, or a bounded
   window.
6. **The flagged populations** — `discount_present`, `return_present`, `does_not_reconcile` — need
   individual review by someone with the authority to decide. How many is not knowable from here
   (A.4), and whichever answer the owner's own run gives, these rows cannot be batched.

### B.2 The shape a remediation would take, if authorised

Stated so the owner can judge the cost, not as a commitment.

* **Step 1 — measure, on a restored copy, not production.** Run `forStore()` across every store and
  export the per-order dispositions. Read-only by construction. **This is the only step that could
  be authorised on its own**, and it is the one worth doing first whatever is decided about the
  rest: it turns every figure above into a measured one.
* **Step 2 — a human disposition per flagged row.** Not automatable; see B.1(6).
* **Step 3 — the correction mechanism.** The existing refund rails (`OrderRefund`, and the gateway
  refund paths `J39`/`J40` cover) are the only mechanism that records a refund where the merchant's
  reports and the Flutter admin app can see it. **A direct `UPDATE` of `orders.final_price` or
  `orders.tax_price` is not a remediation and must not be proposed**: it would rewrite a captured
  amount so that the ledger disagrees with the provider, which is the exact harm the ruling's first
  clause names.
* **Step 4 — the VAT position.** Out of engineering's scope entirely. Named here so it is not
  forgotten between steps 3 and 5.
* **Step 5 — notification.** Whether shoppers are told, and in what words, is the owner's.

### B.3 What is already true and bounds the exposure downward

Not an argument for doing nothing — a statement of who is **not** affected, each measured:

* **A store with no `tax_methods` row has no exposure at all.** The band is 0, the identity gives 0,
  and the disposition is `no_tax_recorded`. This is every store that never configured tax.
* **A guest order on an inclusive-pricing store has no exposure** (`GAP-1392`): that reader already
  carried the inclusive exemption.
* **A basket with no coupon and no reward is the clean case**, and it is the one the identity states
  exactly — so the population that needs human review is strictly the discounted, returned and
  non-reconciling rows.
* **Forward exposure is closed.** The web checkout, the storefront API, all twenty-odd online
  gateways (`GAP-1397`) and the merchant's till (`GAP-1398`) now charge the band once, each asserted
  against the others for the same basket.

---

## Cross-references

| | |
|---|---|
| the defect, the correction and the owner's figures | `PHASE-04-GAP-143-TAX-DOUBLE-APPLICATION.md` |
| register rows | `docs/development/MASTER-PLAN-GAP-REGISTER.md` — `GAP-143`, `GAP-346`, `GAP-1390`…`GAP-1398` |
| the ruling | `docs/development/OWNER-RULINGS-2026-12-03.md` §1, §2 |
| the instrument | `app/Services/HistoricalTaxOverchargeReport.php`, `tests/Feature/Commerce/HistoricalTaxOverchargeReportTest.php` |
| the two unrecorded reductions that make rows unreconcilable | `GAP-1394` (reward), `GAP-1395` (partial payment) |
