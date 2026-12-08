# `GAP-143` (a) / `S21.4` — the tax band is applied twice to what the shopper is charged

**Status: verified independently, correction PREPARED and NOT LANDED. The owner has three
questions to answer, and engineering must not answer them.**

Measured 2026-12-02 on branch `claude/w8-taxdouble` at integration tip `79c331138`, driven end to
end through the shipped storefront checkout on SQLite. Every figure in this document was executed;
none is expected or inferred. The evidence is
`tests/Feature/Commerce/TaxBandDoubleApplicationMeasurementTest` (12 cases, 141 assertions) and
`tests/Unit/Commerce/SingleTaxApplicationTest` (9 cases).

---

## 1. What is charged today, measured

Fixture: a zone on the shopper's country and state, one method in it at **25.00**, a **10%** band
naming that country/state/city, the shopper's own default address, **2 × 100.00** of goods. Driven
through `get-shipping-data` → `shipping-method` → `get-tax-data` → `process-order` with
`payment_type=cod`, then the `orders` row read **raw through `DB::table()`** (`Order` is `Cachable`
and an Eloquent read can serve a mutated in-memory instance).

| | `product_price` | `tax_price` | `delivery_price` | `coupon_price` | `final_price` | reconciles |
|---|---|---|---|---|---|---|
| web COD, in the band's jurisdiction | 220.00 | 22.00 | 25.00 | 0.00 | **267.00** | **yes** |
| web COD, 3 × 50.00 @ 20% + 15.00 | 180.00 | 36.00 | 15.00 | 0.00 | **231.00** | **yes** |
| web COD, **inclusive** pricing | 200.00 | 18.18 | 25.00 | 0.00 | **243.18** | **yes** |
| web COD, shopper **outside** the band | 220.00 | 0.00 | 25.00 | 0.00 | **245.00** | yes |
| `whatsapp` relay, in the jurisdiction | 242.00 | 22.00 | 25.00 | 0.00 | **245.00** | **no** |
| API `place_order`, shipping **off** | 242.00 | 0.00 | 0.00 | 0.00 | **220.00** | no |
| API `place_order`, shipping **on** | — | — | — | — | **HTTP 500** | — |

The register's claim is **confirmed exactly**: 220.00 / 22.00 / 25.00 / **267.00**, with
`OrderTotalReconciler::reconcile()` answering `matches: true`.

### The mechanism, measured upstream of every writer

`api/{slug}/cart-list` on the same basket:

| posted | `original_price` | `total_final_price` | `tax_price` | `total_sub_price` |
|---|---|---|---|---|
| no jurisdiction | 200.00 | **220.00** | 0.00 | 220.00 |
| the jurisdiction | 200.00 | **220.00** | **22.00** | **242.00** |

`Product::ProductPrice()` adds the band to reach 220.00 — the first row is the control: the subtotal
is already 220.00 while `tax_price` is 0.00, so the 220.00 cannot be read as "goods plus the tax the
next column reports". `ApiController::cart_list()` then hands **that tax-inclusive line price** to
`Cart::getProductTaxAmount()` and adds the answer. **The defect is one argument.**

The second application **compounds**, which the 10% fixture hides and the 20% one separates: the
excess is `G·r·(1+r)`, so 22.00 rather than 20.00 on 200.00 of goods, and **36.00** rather than
30.00 on 150.00. 3 × 50.00 at 20% stores 180.00 / 36.00 / 15.00 / 231.00 where 195.00 is owed.

---

## 2. The correct total, and the authority for it

**245.00** for the measured fixture: the merchant's 10% band applied **once** to the 200.00 of goods
they typed, plus 25.00 of carriage. **225.00** under inclusive pricing. Three independent grounds,
in increasing order of force:

1. **The merchant's own configuration.** The tax options form offers *"No, I will enter prices
   exclusive of tax"* against *"Yes, I will enter prices inclusive of tax"*. Exclusive means the
   typed 100.00 is net and the band is added **once**. `price_type` and `shop_price` are tested as a
   **pair** at ten sites in `app/`, and `TaxOptionController::taxSettings()` forces them to agree,
   so a store with neither row set — which is every store, since nothing seeds `tax_options` — is
   **exclusive**.
2. **No merchant control taxes carriage.** `Cart::getProductTaxAmount()` is never called with a
   figure that includes shipping, on any path; there is no setting for it. So "goods only" is what
   the product offers, and taxing carriage would be a new feature rather than this correction.
3. **The shipped product itself answers 245.00, twice, on the same basket.** This is the decisive
   ground, because it is not arithmetic written by engineering:
   - **`PaymentController::whatsapp()` charges 245.00.** It computes
     `$final_price = $cartlist['final_price'] - $cartlist['tax_price']` from a cart read taken
     before any jurisdiction is known, where `tax_price` is 0.00, so the expression reduces to the
     tax-inclusive 220.00; `+ delivery_price` gives 245.00. Its stored components do **not**
     reconcile (expected 289.00 against a charged 245.00).
   - **The COD writer charges 245.00 for a shopper outside the band.** Same writer, same cart, one
     address field changed: `getProductTaxAmount()` filters by jurisdiction and adds nothing, while
     `ProductPrice()` has already embedded the band.

   **So two shipped checkouts in the same store charge different amounts for the same basket —
   267.00 and 245.00 — and the one whose row does not add up is the one charging correctly.**

### And the fix was executed, not promised

The two-line change in §6 was applied to the shipped cart, the suite re-driven, and the tree
restored — verified by checksum both ways, and reproducible:
**`tests/Support/Security/bin/verify-gap143-patch-charges-once.py`**. It lives there rather than in
the suite because it edits application code on a money path while the suite runs, which is what
`CLAUDE.md` §3 says about evidence that cannot be a test. Measured through the real COD checkout
with the patch applied:

| fixture | before | after | owed |
|---|---|---|---|
| 2 × 100.00 @ 10% + 25.00 | 267.00 | **245.00** | 245.00 |
| 3 × 50.00 @ 20% + 15.00 | 231.00 | **195.00** | 195.00 |
| inclusive, 2 × 100.00 @ 10% + 25.00 | 243.18 | **225.00** | 225.00 |

---

## 3. The second finding: inclusive pricing overcharges too, by a different mechanism

**Not recorded in the gap register's `GAP-143` row.** With the inclusive pair set, the merchant has
said the typed price already contains tax. `ProductPrice()` correctly adds nothing and answers
100.00 per unit. The cart then **extracts** the contained share — `200.00 × 10 / 110 = 18.18`,
which is the right figure to *disclose* — and **adds it to the charge anyway**: 200.00 + 18.18 +
25.00 = **243.18** where 225.00 is owed.

A different mechanism from the exclusive case — extraction and re-addition rather than compounding —
with the same direction and the same cause: a tax figure added to a base that already contains it.

The **guest** cart does not have this half: `Cart::cart_list_cookie()` carries
`($is_inclusive_tax ? 0 : $tax_price)`. `ApiController::cart_list()`, the signed-in cart, has no
such exemption. So a shopper who signs in is charged 18.18 more than the same shopper who does not.

**A third, smaller divergence on the same checkout:** `shipping-method` reports the inclusive 18.18
while `get-tax-data` reports an exclusive **20.00** on the same basket, because `Tax::TaxCount()` is
reached on a branch the cart does not share. One checkout, two answers about one store's tax.

---

## 4. Blast radius, measured

### 4.1 The writers

**80 assignments to a model's `final_price` across `app/` and `packages/workdo/`, in 26 distinct
right-hand sides** (tokenizer-stripped, so prose cannot inflate it). They do not disagree about the
tax: **every one of them reads the cart**, and the cart is where the double count is. Grouped by the
base each takes:

| base | sites | handlers | shape |
|---|---|---|---|
| `$total_sub_price` (+ `$delivery_price`) | 7 | `PaymentService::getProductStatus` — the web **COD / bank-transfer** writer | **overcharges**, components add up |
| `$final_sub_total_price` = `$cartlist['total_sub_price']` | 17 + 6 + 7 | `PaymentController::getProductStatus` and the nine gateway returns (`PayU`, `NMI`, `CinetPay`, `Easebuzz`, `Khalti`, `AuthorizeNet`, `PaiementPro`) | **overcharges** by the same figure |
| `$final_price + $tax_price − $coupon_price`, `$final_price` from `total_final_price` | 14 + 8 + 2 | the same handlers' shipping-**off** arms | **overcharges** by the tax **and undercharges by the carriage** |
| `$final_price + $delivery_price`, `$final_price` = `final_price − tax_price` | 4 | `PaymentController::whatsapp` (the whatsapp/telegram relay) | **charges correctly**, components do **not** add up |
| `$data['shipping_total_price'] (± $tax_price)` | 4 | `Api\ApiController::place_order` | **HTTP 500** — see §4.2 |
| `$order_array['final_price']` | 1 | `Api\ApiController::ordersave` | not driven here |
| recomputations of an existing order | 5 | `Order::performProductReturn`, `OrderRefundController::{CancelRefundStatus,RefundAmonut}`, `StoreCurrencyConversionService::convertStoreCurrentValues` | inherit whatever the order was written with |
| display formatting only | 2 | `Api\DashboardController` | no charge |
| the till | 1 | `PosController::store` | a separate derivation, not measured here |

**So the answer to "is it specific to the web writer or general" is: GENERAL, and it is general
because it is ONE defect in ONE place.** The correction is in the cart, not in twenty writers — which
is why the fix is two lines rather than twenty, and why the register's worry (*"a fix that corrects
one writer and leaves others is a worse state than one that corrects none"*) does not arise for the
charge. It **does** arise for the stored components: see §5.

### 4.2 `ApiController::place_order` cannot complete a shipping-on order at all

`docs/development/phase-4/findings/order-write.md` recorded this as an unmeasured lead. **Measured
now.** `$data['shipping_total_price']` comes from `CartController::get_shipping_method()` through
`currency_format_with_sym()`, so it is a formatted string — `'$267.00'`, for which `is_numeric` is
false and `(float)` is `0.0`. On PHP 8.3 the branch at the signed-in arm raises
**`TypeError: Unsupported operand types: string + string`** — HTTP 500, no `orders` row.

**The lead's harmful reading is refuted.** It said the throw happens *"after the stock has been
taken"*. It does, and `restoreStockDecrements()` fires: `stock_movements` gains an `order_place`
row **and** an `order_cancel` row, and `products.product_stock` is unchanged (500 → 500). The
liveness control is the same fixture with the plan's `shipping_method` off: HTTP 200, an order row,
stock 500 → 498. **So this is a dead endpoint, not a half-written state.** It is a separate finding
from the overcharge and should get its own row; it is **not** fixed here either, because repairing
it would make the API write its first-ever shipping-on order at whatever total the branch then
computes, which is a charge decision.

The true guest arm of that branch could **not** be reached from here: a merchant's Sanctum token on
`place-order` answered **HTTP 401**, so the `custom.auth` guest-branch route `CLAUDE.md` records was
not available on this endpoint. Recorded as not reached, not as unreachable.

### 4.3 A third finding: the band has no jurisdiction filter

`ProductPrice()` walks `Tax::tax_methods()` with **no** country/state/city predicate;
`getProductTaxAmount()` filters by all four branches. So:

- the band is embedded in the price for **every** shopper, including those the merchant excluded;
- the out-of-jurisdiction order records `tax_price` **0.00** while the 20.00 band sits inside
  `product_price` 220.00 — **the merchant's VAT record says no tax was collected on an order whose
  price contains the band.**

A tax-record defect in the **opposite** direction from the overcharge, on the same two methods.

---

## 5. What is prepared, and how it is kept inert

### What was built

| | |
|---|---|
| `app/Support/Commerce/SingleTaxApplication.php` | the corrected derivation. Pure, no writes, no side effects |
| `config/commerce.php` | three flags, all shipping **off**, reading **no `env()`** |
| `tests/Feature/Commerce/TaxBandDoubleApplicationMeasurementTest.php` | the measurements above, pinned |
| `tests/Unit/Commerce/SingleTaxApplicationTest.php` | the derivation, the conventions' trade-off, and the **inertness census** |

**How inertness is kept, and why this shape rather than the alternatives.** The brief offered a
config flag that ships off *or* a failing-by-design pinned test plus a patch. Neither alone is
honest here, so this is both, with the emphasis chosen deliberately:

- **The corrected derivation is committed and is executed by tests**, so the owner is shown a
  measured answer rather than a promise. A patch file nobody runs rots; this one is exercised on
  every CI run, in both tax configurations, and a mutation that breaks it is caught (8 of 8 below).
- **It is wired into nothing, and that is asserted rather than claimed.** *(Superseded 2026-12-03,
  see SS12: Q1 was approved, the derivation IS now wired in, and the census was renamed
  `test_only_the_declared_callers_read_the_derivation` -- it enumerates the permitted callers
  instead of asserting there are none. The paragraph is kept because the census's SHAPE, described
  below, is the part worth copying.)*
  `SingleTaxApplicationTest::test_only_the_declared_callers_read_the_derivation`
  enumerates the **safe** set — the only file under `app/` permitted to name the class is the class
  itself — so an unthought-of spelling (an alias, a container binding, a string handed to `app()`)
  is a finding by default. Comments are stripped with the tokenizer, and the census's own premise
  case proves it can see a real call **and** that prose naming the class does not register.
- **The flags read no `env()`**, pinned by a test. An environment variable is exactly how a material
  change to prices lands without a decision: a deployer would move what every taxed order is charged
  with no diff and no review. Flipping these requires an edit to a committed file.
- **Not one charged figure moves today.** The two pins in §7 assert the 267.00 and the 243.18 as they
  stand, so a change that altered a charge would redden them.

### The derivation, and the one property that makes the duplication safe

It computes no price. It asks `ProductPrice()` — the shipped engine — for the line figure, inverts
that engine's own expression to recover the base, and then **re-applies the band and demands the
engine's figure back**. On disagreement it answers `self_check => false` and explains nothing rather
than asserting a breakdown that would be a lie. That is the discipline
`App\Services\Commerce\PriceExplanation` already uses here, and it is why this class cannot drift
when `J18` or a flash-sale rule changes the engine. The jurisdiction's own rate is likewise
**recovered by probing the shipped filter** rather than by re-implementing its four branches.

**One caveat the correction cannot remove, measured:** with `round_tax = 1` the engine answers
`round($price + $tax)` — a whole unit — so the base the inversion recovers is the base *consistent
with the charge*, not necessarily the price the merchant typed. On a typed 33.33 at 10% the engine
returns **37.00** and the recovered base is **33.64**. `net_goods` must not be reported to a merchant
as "what you typed".

---

## 6. The prepared patch — NOT APPLIED

Two lines of behaviour, plus the pin inversions. Written out rather than applied because it changes
what every taxed order is charged.

```diff
--- a/app/Http/Controllers/Api/ApiController.php
+++ b/app/Http/Controllers/Api/ApiController.php
@@ (ApiController::cart_list, the $final_total block)
         if ($coupon_price == '') {
-            $final_total = $cart_final_price + $shipping_price + $tax_price;
+            /*
+             * GAP-143 (a) / S21.4, landed under owner decision <ID>. `$cart_final_price` is the
+             * sum of `Product::ProductPrice()`, which has ALREADY applied the merchant's band, so
+             * adding `$tax_price` -- which is that same band taken AGAIN on this tax-inclusive
+             * figure -- charged it twice. `$tax_price` stays in the payload as the DISCLOSED tax.
+             */
+            $final_total = $cart_final_price + $shipping_price;
         } else {
 
-            $final_total = $cart_final_price - $coupon_price + $shipping_price + $tax_price;
+            $final_total = $cart_final_price - $coupon_price + $shipping_price;
         }
--- a/app/Models/Cart.php
+++ b/app/Models/Cart.php
@@ (Cart::cart_list_cookie, the $final_total block)
-        // For inclusive tax, don't add tax to total but keep tax_price for display
         if ($coupon_price == '') {
-            $final_total = $cart_final_price - $coupon_price + $shipping_price + ($is_inclusive_tax ? 0 : $tax_price);
+            // GAP-143 (a): the band is never added, inclusive or exclusive -- ProductPrice()
+            // already applied it. The `$is_inclusive_tax` exemption becomes unconditional.
+            $final_total = $cart_final_price - $coupon_price + $shipping_price;
         } else {
-            $final_total = ($cart_final_price - $coupon_price) + $shipping_price + ($is_inclusive_tax ? 0 : $tax_price);
+            $final_total = ($cart_final_price - $coupon_price) + $shipping_price;
         }
```

**What the measurement showed this patch does NOT do, and must be landed with.** Applied alone it
turned `Gap143ShippingTaxOrderTotalsTest::test_the_stored_order_totals_reconcile_with_shipping_and_tax_present`
— **`GAP-143`'s own acceptance clause** — **RED**, because the row stops adding up: the tax is now
inside `product_price` and `tax_price` is a disclosure beside it. So landing the charge correction
**requires** a decision on §8 Q2 and the matching change to `OrderTotalReconciler`'s component map
or to `product_price`'s meaning. The charge fix is two lines; the record fix is not.

---

## 7. The pins to invert, with the old text verbatim

Both pins record **what is**, not what should be, and both say so in their own failure messages. The
moment the owner rules, they are inverted **in the same change as the patch** — not relaxed, not
deleted.

### 7.1 `Gap143ShippingTaxOrderTotalsTest::test_the_charged_total_applies_the_band_once_per_the_owner_ruling`

**RENAMED 2026-12-03 WHEN THE RULING LANDED** -- it was
`test_the_charged_total_applies_the_band_twice_which_is_an_owner_decision`, and this section is the
record of a test written to be inverted by its own fix. Everything below is its PRE-RULING state.

Its assertion before the correction, verbatim:

```php
        $this->assertEqualsWithDelta($charged, (float) $order->final_price, 0.0001, sprintf(
            'THE CHARGED TOTAL IS NO LONGER THE DOUBLE-BANDED %s. It is %s. If it is now %s, the '
            . 'single-band total, then work-queue item S21.4 has been fixed on the WEB writer: '
            . 'invert this case, and say which owner decision authorised it. If it is some third '
            . 'figure, something else moved and this is the place to find out what.',
            number_format($charged, 2), var_export($order->final_price, true),
            number_format($correct, 2)
        ));
```

It fired exactly as written when the patch was applied: *"THE CHARGED TOTAL IS NO LONGER THE
DOUBLE-BANDED 267.00. It is 245.0."* The inversion replaces `$charged` with `$correct`, renames the
case to `test_the_charged_total_applies_the_band_once`, and cites the decision id in the docblock
where the *"NOT FIXED HERE"* paragraph stands.

### 7.2 The exact set that goes red, measured

Applying the patch and re-driving both files: **10 failed, 18 passed**. Every one of the ten is a
pin on a figure this correction moves — none is a collateral break:

| file | case | from → to |
|---|---|---|
| `TaxBandDoubleApplicationMeasurementTest` | `test_the_cart_subtotal_is_already_tax_inclusive_before_any_tax_is_added` | `total_sub_price` 242.00 → 220.00 |
| | `test_the_stored_cod_charge_applies_the_band_twice` | 267.00 → **245.00** |
| | `test_the_second_application_compounds_on_the_tax_inclusive_base` | 231.00 → **195.00** |
| | `test_inclusive_pricing_adds_the_contained_tax_on_top_as_well` | 243.18 → **225.00** |
| | `test_the_api_writer_throws_on_a_shipping_on_order_and_leaves_no_state` | the operand `'$267.00'` → `'$245.00'` |
| | `test_premise_the_api_writer_works_with_shipping_off` | `product_price` 242.00 → 220.00 |
| | `test_the_prepared_correction_answers_the_single_application_total` | its model of the **defect** no longer matches the cart |
| | `test_the_prepared_correction_answers_the_inclusive_total` | the same, inclusive |
| `Gap143ShippingTaxOrderTotalsTest` | `test_the_charged_total_applies_the_band_twice_which_is_an_owner_decision` | 267.00 → **245.00** |
| | `test_the_stored_order_totals_reconcile_with_shipping_and_tax_present` | **the acceptance clause stops reconciling** |

Three cases **passed under the patch and must keep passing**, which is the non-regression half:
`test_a_shopper_outside_the_band_is_charged_the_corrected_total` (already 245.00),
`test_the_relay_checkout_charges_the_corrected_total_and_does_not_reconcile` (already 245.00) and
`test_the_two_readings_diverge_only_outside_the_bands_jurisdiction`.

### 7.3 Mutation evidence for the prepared work

8 mutations, applied one at a time, each verified **applied and restored by checksum**, the harness
failing loudly when a search string did not occur exactly once. **8 caught, 0 survived** —
**`tests/Support/Security/bin/mutate-single-tax-application.py`**: the jurisdiction tax taken on
the gross line; the
inclusive pair read as one half; the two readings made identical; an unexplainable basket answering
a figure; the inclusive share computed exclusively; `enabled` switched on; the out-of-jurisdiction
reading switched on; and a real `app/` file calling the prepared derivation.

---

## 8. The owner's questions — engineering must not answer these

**Q1 — Authorise the charge correction?** 267.00 → 245.00 on the measured fixture; 243.18 → 225.00
under inclusive pricing. The direction is unambiguous: the band is applied twice and the product
itself computes 245.00 on two other paths. *What is being authorised is a reduction in what every
taxed order is charged.*

**Q2 — What do `orders.product_price` and `orders.tax_price` mean?** Both conventions produce the
**same charge** and different records, and this one cannot be deferred because the charge fix alone
breaks `GAP-143`'s acceptance clause (§6).

| | `gross_base` (prepared default) | `net_base` |
|---|---|---|
| `product_price` | 220.00, the figure the storefront already prints | 200.00, the net goods |
| `tax_price` | 20.00, a **disclosure** of tax inside `product_price` | 20.00, **additive** |
| components sum to `final_price` | **no** | **yes** |
| `OrderTotalReconciler` | its component map must learn about disclosures | unchanged |
| `ProductPrice()` | **untouched** | must stop embedding the band |
| displayed prices move | **no** | **yes — 37 call sites, most of them display** |

Measured both ways against the shipped reconciler in
`SingleTaxApplicationTest::test_only_the_net_convention_reconciles_against_the_shipped_reconciler`.

**Q3 — Does a merchant's jurisdiction restriction apply to the PRICE or only to the ADDITION?** The
only place the two readings of the merchant's configuration disagree. **They agree at 245.00 for a
shopper inside the jurisdiction, so Q1 does not depend on this** — asserted in
`TaxBandDoubleApplicationMeasurementTest::test_the_two_readings_diverge_only_outside_the_bands_jurisdiction`.

- *the band is part of the price for everyone* → the out-of-jurisdiction shopper pays **245.00**,
  and the VAT record showing 0.00 tax on a price containing the band (§4.3) is the thing to fix.
- *the band applies only where the merchant said* → that shopper pays **225.00**, and the
  out-of-jurisdiction orders already written were overcharged by the embedded band.

**Q4 — Three further findings, each needing its own row rather than absorption into this one:** the
dead shipping-on API writer (§4.2); the signed-in/guest inclusive asymmetry and the
`shipping-method` / `get-tax-data` disagreement (§3); and the missing jurisdiction filter on the
embedded band (§4.3).

---

## 9. Orders already written at the inflated total

**Stated, not recommended. No production access, no migration, no backfill, and none is proposed.**
This is the owner's question and it needs asking rather than answering.

**What is true of those rows today.** They hold a `final_price` that includes the band twice; they
`reconcile` against their own components, so no existing control flags them; `orders.tax_price`
holds the second application (22.00 on the measured fixture), which is the figure a VAT return would
be built from and is **not** the tax the merchant configured (20.00). For COD the inflated amount is
cash a driver collected. For a card order it is an amount actually captured at a gateway. Whether
any merchant has been affected, and by how much, is **unknown here**: incident #120 forbids bringing
a production copy into this environment, so no figure about live data appears in this document.

**The options, with their costs.**

1. **Leave them.** The ledger stays internally consistent and the overcharge stays in the
   historical record. Cheapest, changes no financial record, and means refund entitlement is never
   established. A shopper who recomputes their own receipt can show it is wrong.
2. **Annotate without recomputing.** Record alongside each affected order what the single-band total
   would have been, leaving `final_price` as the amount genuinely charged. Preserves the truth that
   *this* is what was collected, surfaces the difference for whatever the owner decides next, and
   makes no financial restatement. Needs a decision about where such an annotation lives and who
   can see it.
3. **Recompute the stored figures.** Would make every affected row disagree with the amount actually
   captured or collected, which is a false statement in a financial record unless a refund
   accompanies it. Not a data operation on its own.
4. **Refund the difference.** The only option that makes the shopper whole. It is a payments
   operation per order against a live gateway or in cash, needs the affected set established from
   production, and is squarely a `D-29.4`-class authorisation.

**What engineering can say about sequencing:** whichever of 2–4 the owner chooses, it needs the
affected set defined first, and that definition depends on Q2 and Q3 — the per-order excess is
`G·r·(1+r)` under one reading of Q3 and something else under the other. So **Q2 and Q3 are
upstream of any historical-order work**, and landing the charge correction does not block it.

---

## 10. What this document deliberately does not do

- It does not edit `MASTER-PLAN-GAP-REGISTER.md`, `OWNER-DECISION-PACKAGE.md` or the work queue.
  Several Governance tests stand over those files and the cross-links belong in one change by
  whoever runs them; this document is self-contained so that change is a pointer, not a rewrite.
- It does not advance `GAP-143` / `P04-P8-02` to VERIFIED COMPLETE. The integrator's reason for
  holding it stands and is strengthened: the derivation the acceptance clause exercises overcharges,
  and it now also overcharges under inclusive pricing.
- It quotes no figure it did not execute, and every figure is **re-runnable** rather than a log that
  has since been cleared: the measurements are the two test files, and the two harnesses in
  `tests/Support/Security/bin/` state their own preconditions, restore the tree by checksum and
  abort rather than leave it edited. Their output lands in `storage/logs/`, which is not committed,
  so the scripts are the evidence and the logs are its last run.

---

## 11. What was run, and seven pre-existing failures found on the way

Executed on `claude/w8-taxdouble` at integration tip `79c331138`, one `php artisan test` process at a
time in this worktree, every long run redirected to a file rather than piped through `tail`.

| run | result |
|---|---|
| `tests/Feature/Commerce/TaxBandDoubleApplicationMeasurementTest` | **12 passed, 141 assertions** |
| `tests/Unit/Commerce/SingleTaxApplicationTest` | **9 passed** |
| `tests/Feature/Commerce` + `tests/Unit/Commerce` (227 files) | 2829 passed, **2 failed** — both pre-existing |
| `tests/Unit/Governance` + `tests/Unit/Tenancy` | **163 passed** |
| `--testsuite=Contract` + `tests/Feature/Tenancy` | **503 passed** |
| `--testsuite=Unit` (the blocking gate) | 8812 passed, 1 skipped, **5 failed** — all pre-existing |
| `tests/Support/Security/bin/mutate-single-tax-application.py` | **8 caught, 0 survived** |
| `tests/Support/Security/bin/verify-gap143-patch-charges-once.py` | 18 passed, 10 failed — the expected set in §7.2 |

Both harnesses were re-run from their committed path after being moved there, each restoring the
tree by checksum; `git status` was empty afterwards.

**A real MySQL is NOT available in this container** — re-measured rather than assumed, as `CLAUDE.md`
§3 requires, and in both directions: no `mysqld`, `mariadbd`, `mysql`, `mysqladmin` or `mariadb` on
`PATH` or in `/usr/sbin`; no `/var/lib/mysql`, `/etc/mysql` or `/run/mysqld`; `service mariadb start`
answers *"mariadb: unrecognized service"*; and `apt-cache policy mariadb-server` returns nothing, so
the package is not in the index. Only the client extensions (`pdo_mysql`, `mysqli`, `mysqlnd`) are
present. **So every figure here is SQLite, and `P04-P8-01` still applies — but none of these findings
rests on decimal behaviour.** The overcharge is an explicit second multiplication in the source, the
excesses are whole currency units (22.00, 36.00, 18.18), and `orders.{product_price,tax_price,final_price}`
are `$table->float()`, which `CLAUDE.md` records as emitting a MySQL `double` that round-trips
`2500000.49` exactly. Attributing any of this to float precision would be the error a caveat was
attached and withdrawn for.

**Seven failures are PRE-EXISTING on `79c331138` and none is this work's.** Proved rather than
asserted: the five added files were moved out of the tree so that `git status` was empty, and each
failure reproduced identically on the pristine tip. **This work adds zero new failures.** The seven,
for whoever owns them — none is mentioned in `.github/known-test-outcomes.json`, which declares **0**
accepted Feature failures:

- `Feature\Commerce\PreOrderAndBackorderStayIndependentTest::test_the_oversell_deciders_name_no_pre_order_signal`
  — its own PREMISE assertion fails, and the claim it guards is still true. `mustNotOversell` has
  been refactored to a one-line delegation, `return ! BackorderPolicy::permitsOversell($model);`, so
  the method's own source no longer contains `stock_order_status` — the decision moved into
  `BackorderPolicy`, where the case already checks it separately. A census keyed on a spelling that
  moved one call deeper, which is `CLAUDE.md` §7's failure mode and not a product defect.
- `Feature\Commerce\RefundSettlementColumnWriteGateTest::test_the_audit_row_records_the_column_that_was_written_and_not_the_box_that_was_ticked`
  — a settled refund amount reads 240.0 where the case expects 300.0.
- `Unit\Database\GateFCoverageLedgerTest::test_no_test_creates_or_branches_on_a_gate_f_money_table`
- `Unit\Localisation\StorefrontMessagesAreDeclaredTest::test_every_storefront_message_is_declared_in_both_language_files`
- `Unit\Merchant\ArabicUiCoverageTest::test_every_phase_02_surface_string_has_an_arabic_translation`
- `Unit\Metrics\ProductLineKeySpellingCensusTest::test_each_quoting_docblock_states_the_census_it_was_measured_from`
- `Unit\Security\UnescapedOutputCensusTest::test_the_totals_this_file_states_are_the_measured_ones`

The last four are the duplicated-figure class `CLAUDE.md` §3 describes: censuses whose stated totals
have drifted from what they now measure. They are reported here because a lane that runs the blocking
Unit gate and sees five reds needs to know they are not its own.

---

## 12. 2026-12-03 — THE RULING LANDED, AND WHAT THIS DOCUMENT NOW SAYS THAT IS STALE

Added by lane `m1-tax` on the day the correction was applied. **Sections 1–11 above are preserved
verbatim** — they are the pre-ruling record and the evidence the owner decided on — but several of
their statements are now either historical or were wrong when written. Each is named here rather
than edited in place, because a reader who checks a claim against today's code and finds it false
should be able to see which of us was wrong and when.

### 12.1 The correction is APPLIED. §5, §6 and §7's framing is historical

Owner ruling `docs/development/OWNER-RULINGS-2026-12-03.md` §1: **Q1 APPROVED**, Q2 `net_base`
APPROVED, Q3's unknown isolated as configuration, Q4 approved for independent findings.

So §5's *"how it is kept inert"*, §6's *"the prepared patch — NOT APPLIED"* and §7's *"the pins to
invert"* describe a state that no longer exists. `config/commerce.php` now holds **one** key — the
Q3 isolated decision — and the two flags §5 describes (`enabled`, `convention`) are **gone**: the
revert check this project requires showed nothing read either of them, and neither could honestly be
made live (Q1 authorises no "off" state, and `gross_base` cannot satisfy Q2's reconciliation clause
by construction).

### 12.2 §7.2's expected-red list was SHORT BY THREE, and that is the useful part of this note

It says *"10 failed, 18 passed"*. Applying the correction reddened **thirteen** pins, not ten. The
three it missed are in files §7 does not mention at all:

| file | case |
|---|---|
| `OrderTotalCouponTest` | `test_known_bad_a_taxed_order_stores_components_that_do_not_add_up` |
| `CartTaxJurisdictionTest` | its premise, which pinned the OLD call shape |
| `TaxBandDoubleApplicationMeasurementTest` | two further cases keyed on `shipped_charge` (see 12.3) |

**The lesson is the one `CLAUDE.md` §3 records:** an expected-red list assembled by running the two
files the author was working in is a dangerous-spellings list wearing a safe-set costume. The safe
set is *"every test that asserts a figure this correction moves"*, and it is only findable by running
the suite, not by reasoning about which files are relevant.

### 12.3 A KEY NAME BECAME A FALSE CLAIM THE MOMENT THE CORRECTION LANDED

`SingleTaxApplication::forBasket()` returned `shipped_charge` / `shipped_charge_guest`, meaning
*"what the shipped cart charges"*. While the correction was unlanded that was the same figure as
*"what it charged before the correction"*. Landing Q1 separated them, and two measurement cases that
read `shipped_charge` to mean the live charge then compared **267.00 against a correctly charged
245.00** and failed against correct code.

Renamed to `pre_correction_charge` / `pre_correction_charge_guest`. `charge` is now the only key that
answers what a shopper pays. **A name that encodes a temporal claim goes stale exactly when the thing
it describes changes**, which is the same hazard as a line-number citation and is worth the rename.

### 12.4 §2's third ground MISATTRIBUTES AN EXPRESSION, and the expression is dead anyway

§2 ground 3 says:

> *"`PaymentController::whatsapp()` charges 245.00. It computes
> `$final_price = $cartlist['final_price'] - $cartlist['tax_price']` …"*

**Both halves are wrong, and the conclusion is still right.** Measured 2026-12-03:

* that expression is in **`getWhatsappUrl()`** (`POST /{slug}/get-massage`), not in `whatsapp()`;
* and it is a **dead local** — assigned and never read again in that method, confirmed by scanning
  the whole method body. The same expression occurs in `ApiController::confirm_order()`,
  `ApiController::ordersave()` and two arms of `PaymentController`, and is dead in all four.

So `whatsapp()`'s 245.00 is real and was measured, but it does not come from that expression.
**Four dead assignments were read as a mechanism**, which is why the fifth statement of this section
is the general one: an expression that is never read explains nothing, and a document that cites one
sends the next reader to the wrong place to verify a correct claim.

### 12.5 `whatsapp()` IS THE ONE WRITER WHERE THE EVENT ANCHOR DOES NOT WORK

Not in this document before, and it cost a measured false reading inside the correction itself.
Twelve of the fourteen order writers dispatch `AddAdditionalFields` **before** `$order->save()`, so
anchoring the canonical `product_price` assignment on that event works. **`whatsapp()` dispatches it
AFTER the save**, so the assignment landed on a model that had already been persisted and the row did
not reconcile — silently, because the event still fired and the code still ran.

The canonical assignment is now anchored on `OrderTotalReconciler::warnIfInconsistent()`, which is
before the save in every writer that has one. **Cite a position by the statement that must follow it,
not by a landmark that happens to be nearby in most copies.**

### 12.6 THREE FURTHER CHECKOUT PATHS CARRIED THE SAME DEFECT AND ARE NOT IN §4's BLAST RADIUS

§4.1 maps the order **writers**. Q1 is scoped to *"every affected checkout path"*, and two of those
are not writers at all:

| path | row | what it charged | now |
|---|---|---|---|
| every online payment gateway — `prepareFinalRequestData()`'s `cartlist_final_price`, read by ~20 arms of `PaymentService` as the amount to charge | `GAP-1397` | 267.00, then 265.00 after this correction landed, against a stored 245.00 | 245.00, asserted equal to the COD row |
| the merchant's own till — `ProductController::addToCart()` ×3 and `PosController::store()` | `GAP-1398` | 242.00 on 2 x 100.00 at 10%, in a row that **reconciled** | 220.00 / 20.00 / 200.00, reconciling |
| `getProductActualPrice()` in `app/Helper/helper.php` is the till's price feeder and is `ProductPrice()`, which is why the till was affected | — | — | unchanged; the till no longer re-derives from it |

**`GAP-1397` is the serious one**, and it is this lane's own miss: for the window between the two
commits the card was charged 265.00 while the ledger recorded 245.00, which is worse than both being
wrong together. It was found by re-running §4's census **as an inverted safe-set census** — *every
assignment to anything named `final_price` anywhere in `app/`*, comment-stripped — which is **450
assignments, 6 mentioning a tax term**: these two defects and the four dead locals of 12.4.

### 12.7 What is now measured, in one table

All executed on 2026-12-03 unless marked. 2 x 100.00 of goods at a 10% band; 25.00 of carriage where
the path has any.

| path | charge | `product_price` | `tax_price` | reconciles |
|---|---|---|---|---|
| web COD, exclusive pricing | **245.00** | 200.00 | 20.00 | yes |
| web COD, inclusive pricing | **225.00** | 181.82 | 18.18 | yes |
| web COD, shopper outside the band | 245.00 | 245.00 | 0.00 | yes |
| online gateway (payfast form), exclusive | **245.00** | — | — | equal to the COD row |
| online gateway, inclusive | **225.00** | — | — | equal to the COD row |
| online gateway, 50.00 flat coupon | **195.00** | — | — | equal to the COD row |
| the relay checkout (`whatsapp`, `POST /{slug}/whatsapp`) | 245.00 | 200.00 | 20.00 | yes |
| `api/{slug}/place-order`, shipping on | 245.00 | 200.00 | 20.00 | yes (was **HTTP 500** — `GAP-1390`) |
| the merchant's till | **220.00** | 200.00 | 20.00 | yes |
| the till, inclusive | **200.00** | 181.82 | 18.18 | yes |

### 12.8 A CLAIM IN 12.7'S OWN FIRST DRAFT WAS STALE, AND IT IS THE SECOND TIME THE SAME TABLE DID IT

The relay row above read `product_price` 220.00, `tax_price` 22.00 and *"`GAP-1394` arm"* when this
section was first written, copied from §4's pre-correction measurement. **Measured 2026-12-03 by
`SameBasketSameResultTest`: it is 200.00 / 20.00 and it reconciles**, identical to the web COD writer
on every component. The relay's cart read goes through the corrected readers, so the jurisdiction
reaches it after all.

The first version of that test asserted the divergence as a *"known divergence, pinned so it cannot
change silently"* — and failed, against correct code. **A pinned "known divergence" that does not
exist is a worse artefact than a missing assertion**, because it tells the next reader not to bother
looking. This is the same hazard as 12.3's key name and 12.4's dead expression: a statement that was
true before the correction, carried forward into a document written after it.

### 12.9 A 500 ON A REACHABLE PAYMENT TYPE, FOUND BY DRIVING THE WRONG DOOR (`GAP-1399`)

`POST /{slug}/process-order` with `payment_type=whatsapp` reaches
`PaymentService::processWhatsapp()`, which renders `payment/whatsapp.blade.php` and raises
*Undefined array key "wts_number"* — **HTTP 500** — for any store with no WhatsApp number
configured. Measured with `withoutExceptionHandling()`. **PRE-EXISTING and nothing to do with this
correction**; recorded as `GAP-1399`, record only.

The relay the storefront actually posts to is its own route, `POST /{slug}/whatsapp`, gated on the
`is_whatsapp_enabled` setting. The two are different handlers and only one of them writes an order.

### 12.10 THE ASSERTION THAT PROVED THE CORRECTION WAS A TAUTOLOGY, AND ONLY THE MUTATION RUN SAID SO

`SingleTaxApplicationLandedChargeTest` discharges the four citations `app/` makes to it. Its second
case — *"the excess really was removed rather than merely relabelled"* — first read:

```php
$excess = $line['pre_correction_charge'] - $line['charge'];
$this->assertSame($preCorrectionTotal - $excess, $landed);
```

Substitute the definitions: `(pre_correction + ship) - (pre_correction - charge) == charge + ship`.
**It is true for every charge**, including the defect. Restoring the double application inside
`lineComponents()` moved the landed charge to 265.00 and the case **PASSED, 13 assertions** —
reported `SURVIVED` by `tests/Support/bin/mutate.py` while four sibling mutations were caught.

The rewrite measures the second application from the figures that do *not* move with the charge
(`pre_correction_charge - gross`, which comes from `Cart::getProductTaxAmount()` and the gross
alone), asserts invariant 1 as an inequality (`charge <= gross` — *"never engine figure + tax"*), and
only then asserts the landed charge is the pre-correction total minus the **whole** second
application. All five mutations are now caught.

**THE GENERAL LESSON, WHICH IS WHY IT IS RECORDED HERE AND NOT ONLY IN THE TEST:** an assertion
whose expected value is built from the same measured quantities as its actual value can be an
identity, and reading it does not reveal that — substituting the definitions does, and the mutation
run does it for you. This was a money assertion on the path the owner's Q1 figures name.

### 12.11 THE WRITERS THAT DO NOT USE THE HELPER, AND WHY NO NEW ROW WAS RAISED FOR THEM

Censusing the WRITERS of `orders.product_price` — not its readers, which is the census that
mattered — gives **13 call sites going through `OrderPriceComponents::productPriceFor()` across 11
files** (`Api\ApiController` and `PaymentController` twice each; `PosController`, `PaymentService`,
`AuthorizeNetPaymnetController`, `CinetPayController`, `EasebuzzController`,
`KhaltiPaymnetController`, `NMIPayController`, `PaiementProPaymentController` and
`PayUPaymentController` once each), and **four writers that do not**.

**THIS PARAGRAPH SAID 26 UNTIL 2026-12-03, AND THE FIGURE WAS A COMMENT-READING GREP** — the trap
`CLAUDE.md` §3 records eight instances of, landing in the same section as §12.10's tautology, and
both are the same failure: a measurement that was not measuring what it said.
`grep -ro 'productPriceFor(' app` answers **29**; the same count with comments stripped by
`token_get_all()` answers **14**, which is 13 calls plus the one declaration. **So 15 of the 29 are
docblock prose about the helper, most of it written by this slice.** The figure now carries its
definition, like every other number here: occurrences of `OrderPriceComponents::productPriceFor(`
or `self::productPriceFor(` in `*.php` under `app/`, comments stripped. `packages/workdo/` holds
zero, as it must.

**OF THE FOUR NON-HELPER WRITERS, ONLY THE TWO REFUND DOORS NEED A CHANGE:**

* `OrderRefundController::CancelRefundStatus()` and `::RefundAmonut()` RECOMPUTE the column from
  `product_json`'s line `final_price` values. These are the two the rest of this section is about.
* `OrderController::store()` (the merchant-admin manual order) and
  `Api\DashboardController::createOrderViaApi()` (the admin app's order form) **need none, and the
  reason is measured rather than assumed:** both build the column as `$item['price'] * $qty` from
  the merchant's own typed unit price, so `Product::ProductPrice()` is never reached and no band is
  ever embedded; `tax_price` is separately posted and validated; and `OrderController` already
  reconciles the posted total against those components through `OrderTotalReconciler`. The column is
  therefore ALREADY the ruled net merchandise value on both, and routing them through the helper
  would recover the same number out of the reconciler's own identity. A manual order performs no tax
  derivation — the merchant states the tax — so Q1's *"every affected checkout path"* does not reach
  it. **Stated because the absence of a change is the claim that needs evidence**, and a reader
  counting order writers will find these two.

Two further non-helper writes are not new-order writers at all, and are listed so the census is
closed rather than sampled: `OrderReplacement` copies the ORIGINAL order's stored value onto the
replacement — a historical figure, which §1 Q2 forbids reinterpreting — and
`StoreCurrencyConversionService` re-expresses a stored row in another currency, preserving whatever
representation that row holds.

The refund doors' line values are **gross** — the band is inside them, unchanged by this correction, which moved what
is CHARGED and what the order COLUMNS mean and not the per-line payload the storefront prints. So
the recomputation writes a gross sum into the column owner ruling §1 Q2 defines as *"net merchandise
value before separately recorded tax"*, and then adds `orders.tax_price` to rebuild the total: on
the reference order the kept unit's band is counted twice.

**NO NEW REGISTER ROW WAS RAISED, AND THAT IS THE DISCIPLINED ANSWER RATHER THAN THE LAZY ONE.**
That handler is already carried by `J400`
(`docs/development/phase-4/PHASE-04-J400-SETTLED-RECOMPUTE-DOOR-DIVERGENCE.md`), an extension of the
open `GAP-1106`, which pins BOTH return doors and states that changing what a settled refund writes
to `orders.final_price` is reserved to the owner because it is recorded revenue. A second row for
the same handler would put one decision in two places and leave two pins to invert when the owner
rules — the duplicated-figure hazard in the shape of a register row. Owner ruling §1 Q4 forbids
absorbing *unrelated* defects into one row; it does not ask for one defect to be split across two.

**WHAT WAS ADDED IS THE PART `J400` DOES NOT STATE**, in
`tests/Feature/Commerce/RefundRecomputationRepresentationTest`: `J400` measures the two doors'
FIGURES, and this measures the REPRESENTATION plus the fact that **`OrderTotalReconciler` answers
CLEAN** on the recomputed row. The handler builds `final_price` from the four components it is about
to store, so the identity holds whatever the components mean — the instrument a reviewer reaches for
is blind to it, and nothing else in the suite would notice. The remedy is an owner decision either
way: reducing `tax_price` contradicts `P1-INV-15` (C) and moves a refund ceiling, and leaving it
charges the whole original tax on half the goods, which is a VAT question (§1 Q3, *"Do not invent
statutory tax obligations"*).

### 12.12 Three rows this correction does NOT close, named so they are not read as closed

`GAP-1393` (a display-only third derivation with no jurisdiction filter), `GAP-1394` (a reward
redemption recorded in no component) and `GAP-1395` (a partial-payment deposit written into
`final_price`). Each is an owner question or an API-visible change; none is inferred here. The
historical assessment is `PHASE-04-GAP-143-HISTORICAL-IMPACT.md`.
### 12.13 A RATCHET KEYED ON A KEY *NAME* IS INVISIBLE TO A PER-FILE IMPACT CHECK — ONE WENT RED

**Measured 2026-12-03, after the four commits above were written.**
`Tests\Unit\Metrics\ProductLineKeySpellingCensusTest` asserts the six figures that
`App\Support\TopSellersByRevenue`'s docblock and `TopSellersRevenueAccuracyTest`'s docblock both
state: every place a quoted literal equal to `product_id`, `price`, `final_price`, `variant_id`,
`quantity` or `qty` is followed by `=>` anywhere under `app/` and `packages/workdo/`, tokenised.

This correction hands every cart, till and API reader a LINE DESCRIPTOR —
`['product_id' => …, 'variant_id' => …, 'qty' => …]` — instead of re-deriving the band from a
tax-inclusive figure, which added **29 such sites**: `product_id` 163 → 171, `variant_id` 63 → 73,
`qty` 35 → 45, and one `final_price` in the read-only report, 59 → 60. `price` and `quantity` held.
Per file: `ProductController` 9, `PosController` 6, `Api\ApiController` 5, `Cart` 5,
`SingleTaxApplication` 3, `HistoricalTaxOverchargeReport` 1. Both docblocks are corrected, with the
attribution in `TopSellersByRevenue`'s own.

**WHY THIS MATTERS BEYOND THE EDIT: the usual impact check cannot see it.** The way a lane finds
which ratchets its change moved is to ask which tests name the FILES it touched. This census names
no file in this diff — its key is a KEY NAME, so it is reddened by any writer anywhere that spells
one of six strings. It was found only by classifying all eight failures of the full
`--testsuite=Unit` run one at a time, instead of trusting the cheaper check that *"none of the
failing tests' files are in my diff"*, which was true and useless.

**AND THE SAME TEST WAS ALREADY RED BEFORE THIS BRANCH, which is why that check fails in the other
direction too.** §11 above lists it among the seven pre-existing failures on `79c331138`, and that
was accurate: at this branch's merge base `37bd9ac2c` the census measures `final_price` = 59 against
a stated 57. So the FIRST failing key differs by tree — `final_price` at the merge base,
`product_id` at this head — and a lane reading §11 would correctly conclude the red was not its own
while half of it had just become its own. `claude/wizardly-turing-yx6ndm` has since corrected that
one copy to 59, so an integrator resolving the conflict on that line reads **60** as the base's 59
plus this slice's single new site, and takes 171 / 73 / 45 as final; the other three base figures
did not move.

**The measurement used the census's own definition**, re-implemented from its `census()` and run
over a `git archive` of the merge base and of this head, per file — not by counting the diff's `+`
lines. A diff count cannot tell a moved line from a new one, and `TopSellersByRevenue`'s own
docblock already records a grep over-counting by 3 against this same census on 2026-12-02.
### 12.14 TWO TESTS THIS LANE DID NOT TOUCH WENT RED, AND BOTH WERE RIGHT (`GAP-1401`)

**The sweep of `tests/Feature/{Security,Commerce,Tenancy}` and `tests/Unit/Tenancy` answered 4
failed / 1 skipped / 11,641 passed (104,209 assertions) in 2,693.89s. Three of the four were this
lane's, none of them in a file this lane had edited**, which is the argument for running a wide
sweep rather than a per-slice set.

**(a) `GAP-1401` — A RECORDED DISCOUNT THE SERVER DID NOT SUBTRACT WAS BEING ADDED BACK INTO THE
MERCHANDISE.** `ResidualSafetyCorrectionsTest::test_an_accepted_coupon_cannot_zero_the_order_total`
and `::test_the_confirmation_preview_agrees_with_what_order_save_records` both read
`orders.product_price` as *"the basket total this order was built from"* — which it WAS before §1 Q2
made it net merchandise — and both read **107.00** on a 100.00 basket. Measured through
`order-save`: `final_price` 100.00, `coupon_price` 7.00, `product_price` 107.00. `ordersave()`
accepts `apply_coupon()`'s answer when it is positive and not larger than the basket; for the one
coupon type that path accepts, the answer comes back UNDISCOUNTED, so the basket loses nothing and
the handler's own `$ssCouponChargedDiscount` is correctly 0.0 — while `orders.coupon_price` keeps the
coupon's configured number by an earlier package's deliberate choice. The writer now hands the helper
*the discount the basket really lost*. **The row then does not reconcile, and that is the point:**
writing 107.00 balances the identity and silences the only instrument that would ever name the lying
component. Both halves pinned by `RecordedCouponDoesNotInflateMerchandiseTest` (3 of 3 mutations
caught, one of them proving the fix is not merely *"pass zero"*), and the two Residual cases went
green **without being edited**, which is how one can tell whose defect it was.

> **2026-12-06 — THE NON-RECONCILING ROW IS GONE, BY THE OTHER ANSWER.** Owner decision `P4-F118`
> made `fixed product discount` apply to the products it names, and the coupon in that fixture names
> its only product, so the discount is now really given: re-measured on the same route and basket,
> `final_price` **93.00**, `coupon_price` **7.00**, `product_price` **100.00**, and
> `100 + 0 + 0 - 7 = 93` reconciles. A coupon whose scope refuses the basket records **0.00** rather
> than its configured number, so the shape this paragraph describes is no longer producible through
> `ordersave()` at all. The claim above about `product_price` is unchanged and is still what the test
> asserts; the reconciliation assertion is inverted, with the old one quoted verbatim in the test's
> class docblock, and a third case added for the refused scope. The reasoning for having preferred a
> visible disagreement to a balanced-away one still governs any future row of that shape.

**(b) THE STRIPE PAYMENT SHEET'S PREMISE WAS A DESCRIPTION OF THE DEFECT, and its own message said
what to do.** `PaymentSheetAmountAuthorityTest` asserted `total_sub_price == 121.00` with the note
*"If the platform has been fixed, this test should be re-derived rather than adjusted."* It has been:
that key now reads 110.00, **so the two cart keys agree for a carriage-free basket and writing
110.00 in place of 121.00 would have left a test that cannot tell the two keys apart at all.** The
distinguishing power was restored from the property that is still true and is the handler's own
stated reason for its choice — `total_sub_price` is settable by the payer through
`shipping_final_price` (measured: 500 → 610.00, −999 → −889.00) and `total_final_price` is not — so
the re-derived case now POSTS that key to the payment sheet and asserts the amount stays 11000. Two
mutations caught, including switching the handler to the key the payer can move, which the old
premise could no longer catch. The handler's five-figure measured table is annotated rather than
deleted, because it is why the key was chosen; three of its five figures are pre-correction and now
say so.

**(c) `PlanActivationRailguardTest`'s premise failure is NOT this lane's** — zero lines of this diff
name `assignPlan`, `plan_expire_date` or `RenewalAnchor`, it reproduces in isolation at the merge
base, and the integrated tree has since fixed it (`J28`).
