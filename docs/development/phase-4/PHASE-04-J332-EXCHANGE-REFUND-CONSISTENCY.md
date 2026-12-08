# `J332` — exchange and refund entitlement consistency, and the `J371` confirmation

**Owner ruling, 2026-12-03, option B approved. Implemented 2026-12-05 on `claude/m-b-entitle`.**
Requirement id `J332`; the ambiguity clause is discharged by implementing `J371`.

> Preserve the owner's previous ruling requiring consistent shipping-refund policy across equivalent
> refund and exchange entitlements. Use the merchant's actual approved and disclosed shipping-refund
> policy, subject to applicable customer rights. Keep these components separate: Original merchandise
> credit. Original shipping refund entitlement. Replacement merchandise price. Replacement shipping
> charge. Do not automatically grant or withhold the original delivery charge merely because the
> operation is called an exchange. Do not count the original delivery charge twice. Implement both
> doors using the same approved entitlement calculation. Where a merchant's existing shipping
> preference is ambiguous, require the previously authorized `J371` confirmation. No retrospective
> financial adjustments. Independent financial review required.

---

## 1. What was wrong, measured rather than reasoned

The canonical `J41` fixture — goods 200.00 + 50.00, delivery **20.00**, tax 10.00, `final_price`
280.00, `store_order_financials.paid_amount` 280.00 — driven at the parent commit on a store whose
disclosed policy refunds shipping, with **every line returned** so that the two doors are settling
the same obligation:

| | |
|---|---|
| refund door, `refundEntitlementLimit()` | limit **280.00** = goods 250.00 + shipping **20.00** + tax 10.00 |
| exchange door, line A then line B | credits 200.00 + 50.00 = **250.00** |

So **the 20.00 delivery charge the refund door grants was granted by the exchange door nowhere**, on
an identical obligation. That is the gap the ruling names, and the divergence is structural rather
than accidental: `OrderExchange::lineOnlyView()` hands the engine a view in which only ONE line is
flagged, so the engine correctly reads a PARTIAL return and correctly withholds the shipping —
and nothing then asked the whole-order question the refund door asks.

**AND THE OPPOSITE DIRECTION WAS REACHABLE ON THE OTHER RETURN DOOR, which is why the ruling says
"grant OR withhold".** Where every line came back through the refund-REQUEST door its `qty` is 0, so
the narrowed view satisfies the engine's `everyLineEmpty` test and reads as a WHOLE-ORDER return —
the per-line credit then picked up the delivery charge **once per exchange**, i.e. twice on a
two-line order. Measured: the line-value ceiling clamped it away (200.00 and 50.00 stored), so the
double was **latent rather than paid** — but it was being prevented by a bound whose own docblock
calls itself defence in depth, on a figure that should never have contained a delivery charge.

Same order, same obligation, same disclosed policy, and the answer followed **which return door the
merchant happened to use**.

---

## 2. What was built

### One entitlement calculation, and no second engine

`RefundIntegrityService::refundEntitlementLimit()` remains the only entitlement calculation. The
exchange's original-shipping component **is that method's own `shipping` figure for the whole
original order** — the same arm, the same single read of `order_refund_settings.shiping_deduct`, the
same whole-order-return predicate, the same `paid_amount` bound. `OrderExchange` performs no shipping
arithmetic: it decides only WHICH exchange on an order carries the component.

`J332ExchangeEntitlementConsistencyTest::test_the_exchange_service_derives_no_shipping_figure_of_its_own`
asserts that `app/Services/OrderExchange.php` contains neither `delivery_price` nor `tax_price`, so a
second answer to *"what shipping may this customer have back"* cannot be grown there quietly.

The platform still reads the shipping toggle at **exactly one door** —
`RefundPolicyEnforcementTest::test_the_shipping_deduction_toggle_is_read_at_exactly_one_door` is
unchanged and still green, with the same two files in its set.

### The four components, each its own stored value

| component | column | source |
|---|---|---|
| original merchandise credit | `order_exchanges.original_refundable` | the engine's `goods` for the narrowed per-line view, bounded by its own paid ceiling, the order's remaining entitlement and the line's recorded value |
| original shipping refund entitlement | `order_exchanges.original_shipping_refundable` (new) | the engine's `shipping` for the WHOLE order, granted to at most one exchange per order |
| replacement merchandise price | `order_exchanges.replacement_price` | the merchant's explicit quote, unchanged |
| replacement shipping charge | `order_exchanges.replacement_shipping_charge` (new) | the merchant's explicit quote; absent means 0.00, unusable is a refusal |

`difference` now nets **all four** — `(replacement price + replacement carriage) − (merchandise
credit + original shipping entitlement)` — and keeps its sign convention. For a row carrying neither
new component, which is every partially returned order and every store whose disclosed policy
deducts shipping, it is `quoted − credit` exactly as before, so nothing that was already recordable
changes shape.

Two further columns carry provenance rather than money: `original_shipping_source` (why this row's
shipping component is what it is) and `shipping_policy_confirmed` (`J371`, below).

### "Do not count the original delivery charge twice" — two independent controls

1. **At most one exchange on an order carries it.** The answer comes from
   `creditAlreadyCommitted()`'s own read of this order's exchange rows, inside the transaction and
   under its `lockForUpdate()`, so the two figures cannot come from two snapshots of one set and two
   concurrent creates serialise. The second exchange records `SHIPPING_ALREADY_GRANTED`.
2. **The order's own remaining entitlement**, which contains the delivery charge exactly once. A
   component that would push the total past it is **withheld** (`SHIPPING_NO_HEADROOM`) rather than
   apportioned: a share of a delivery charge in a money column would be the guess this class refuses
   to make about every other figure.

Both were proved necessary by mutation — see §4.

### `J371`: an ambiguous preference is not guessed at

`J371`, 2026-12-03: *"Require merchants to confirm their actual shipping-refund policy once. Correct
the misleading labels in Arabic and English. Do not assume old stored settings necessarily represent
the merchant's intention. Preserve historical refunds; do not retroactively alter completed
settlements."*

**What was already there, and what was not.** The label half was done by `GAP-1114` (the switch read
*"Shipment amount deduct during"* in both languages on a setting the code reads as *"shipping MAY be
refunded"*; it now reads *"Refund the shipping amount"*). The **confirmation** was only ever
*specified* — option 3 of `GAP-1118` / `PHASE-04-REFUND-RAILS-OWNER-QUESTIONS.md` — and nothing in
`app/`, `resources/` or `database/` implemented it. It is implemented here as specified.

* `RefundPolicy::SHIPPING_POLICY_CONFIRMED` (`'shipping_policy_confirmed'`) is a second stored name
  in `order_refund_settings`. **No migration**: the table exists, and
  `OrderRefundController::updateStatus()` already writes one row per posted name and deletes none,
  so that writer needed no change at all.
* `RefundPolicy::shippingRefundDisclosure()` answers `DISCLOSURE_CONFIRMED` or
  `DISCLOSURE_AWAITING_CONFIRMATION`. **Ambiguous covers both populations** — a store that never
  opened the Refund tab has disclosed nothing, and a store that saved it before `GAP-1114` may have
  saved the opposite of what it meant.
* **It moves no money, deliberately.** `RefundPolicy::allows()` is untouched, so the ceiling is
  exactly what shipped: an explicit 1 grants the recorded shipping and everything else withholds it.
  Narrowing a ceiling a merchant already had because a confirmation is outstanding would be the
  retrospective financial change `J371` and `J332` both forbid in terms. The confirmation decides
  whether the merchant is **asked**.
* It is **non-blocking**, the posture `J40`'s optional inspection policy takes: a merchant who
  ignores the prompt keeps the behaviour they have and is asked again next time.

Surfaced in three places, all reading the entitlement's own `shipping_policy_disclosure` key or the
stored row, never asking the policy a second time: the Refund settings tab (the confirmation
itself), the refund-details screen, and the merchant's Exchanges card.

### No retrospective financial adjustment

Nothing stored is revisited. The migration is additive, its `down()` is a documented no-op, and a row
written before this change keeps its `original_refundable` and `difference` byte for byte while
reading 0.00 for the two new money columns — which is the honest reading of it: whatever it credited,
it credited in one figure, and `creditAlreadyCommitted()` still counts that figure in full against
the order's entitlement. Two cases drive it, one comparing a whole row raw before and after a second
exchange on the same order.

---

## 3. The one sub-choice deliberately left where it was: the recorded TAX

The same measurement that found the 20.00 gap found a 10.00 one beside it: on a whole-order return
the refund door also grants the order's recorded tax, and the exchange door grants none of it. **It
is left exactly as it shipped, and that is a decision rather than an oversight.**

* The ruling **enumerates** the components to keep separate and the tax is not one of them. Adding a
  fifth component would be engineering deciding a money question the owner did not put in front of
  itself.
* The direction that changes nothing is to leave it. Granting it costs the merchant money nobody
  ruled on; withholding it is what the product already does, so no customer is worse off than before
  this change and no completed settlement is touched.
* `RefundIntegrityService::settlementAmount()`'s tax completion is driven by `charge_shape` and
  `taxable_base`, and the exchange door passes neither (`'tax' => 0.0, 'charge_shape' => ''`),
  unchanged. So the behaviour is identical to the parent commit by construction, not by coincidence.

**For the owner, in one sentence:** should an exchange against a whole-order return also credit the
order's recorded tax, as a cash refund of the same obligation does? Measured gap on the suite's
fixture: **10.00 per order**. Nothing is blocked by it; `J332`'s own four components are complete
without it.

---

## 4. Verification — focused, with the real numbers

Executed in `/home/user/wt/b-entitle` on SQLite `:memory:` (`phpunit.xml`), one `php artisan test`
process at a time.

```
php artisan test tests/Feature/Commerce/J332ExchangeEntitlementConsistencyTest.php \
  tests/Feature/Commerce/J41OrderExchangeTest.php \
  tests/Feature/Commerce/J41ExchangeFinancialReviewTest.php \
  tests/Feature/Commerce/J41OrderExchangeDoorTest.php \
  tests/Feature/Commerce/ShopperSeesTheirExchangeTest.php \
  tests/Feature/Commerce/ExchangeViaLinkedOrderReachabilityTest.php \
  tests/Feature/Commerce/RefundExchangeGuardReadsTheRefundTest.php \
  tests/Feature/Commerce/RefundPolicyEnforcementTest.php \
  tests/Feature/Commerce/RefundShippingEntitlementPolicyTest.php \
  tests/Feature/Commerce/ShippingRefundPolicyTest.php \
  tests/Unit/Ui/SettingsPanelContractTest.php
→ Tests: 235 passed (3275 assertions)
```

```
php artisan test tests/Feature/Commerce/RefundCapBasisTest.php \
  tests/Feature/Commerce/RefundTaxEntitlementTest.php \
  tests/Feature/Commerce/RefundSettlementCarriesTheTaxTest.php \
  tests/Feature/Commerce/RefundCumulativeCapTest.php \
  tests/Feature/Commerce/ReturnFlagWholeOrderEntitlementTest.php \
  tests/Feature/Commerce/RefundReconstructionConsistencyTest.php \
  tests/Feature/Commerce/RefundIntegrityTest.php  (with the two policy files above)
→ Tests: 188 passed (7708 assertions)
```

### The reverts, each confirmed red

This project's rule is that a passing test proves nothing until the fix is removed and it fails
again. Three mutations, each applied to the shipped code and then restored:

| mutation | result |
|---|---|
| the exchange door grants no original shipping entitlement (the parent commit's behaviour) | **3 red.** *"Failed asserting that 0.0 is identical to 20.0"* — the measured gap, named by the case that exists for it |
| the once-per-order control removed (`SHIPPING_ALREADY_GRANTED` unreachable) | **1 red** — and it was the *headroom* bound that stopped the second grant, which is the evidence that the two controls are independent rather than one written twice |
| both double-count controls removed | **2 red.** *"the original delivery charge was granted on 2 of this order's exchanges"*, and *"Failed asserting that 290.0 is equal to 280.005 or is less than 280.005"* — 290.00 credited against a 280.00 entitlement |
| `shippingRefundDisclosure()` returns `CONFIRMED` unconditionally | **2 red** — *"silence is not a disclosure"*, and the stored row reporting a confirmed preference it does not have |

---

## 5. Census deltas — reported, NOT edited

Four census COUNTS move. They are left alone deliberately: other lanes move the same figures on the
same day, so the integrator re-measures on the merged tree.

| census | says | measured on this branch | cause |
|---|---|---|---|
| `Feature\Security\SecurityLogInventoryTest` — the `warning` heading | 390 | 391 | one new `warning` line, `app/Services/RefundPolicy.php` :: *A store shipping-refund policy confirmation could not be read; the policy is treated as unconfirmed*. Its inventory ROW is added; only the heading figure is untouched |
| `Feature\Tenancy\ServiceLayerRawQueryInventoryTest` | 153 | 154 | the same method's one indexed, store-scoped read of `order_refund_settings` |
| `Feature\Tenancy\RawQueryTenancyInventoryTest` — `app` total | 361 | 362 | the same statement |
| `Feature\Tenancy\RawQueryTenancyInventoryTest` — per table, `order_refund_settings` | `[1, 0]` | `[2, 0]` | the same statement. **The second figure is the one to read: `unscoped` stays 0**, so the change adds no store-less reach |

`Feature\Tenancy\BuilderRawQueryVisibilityTest`'s premise case reproduces the same `app` total and
moves with it.

**One census was already red at this branch's base and is not this change's**:
`Unit\Security\UnescapedOutputCensusTest` measures **1,405** Blade files against a docblock saying
`1,404`. This change adds no Blade file — it edits four that already existed — and the base commit is
the integration of lane S's storefront views.

---

## 6. Gate

**`J332`'s own last sentence is *"Independent financial review required"* and it has NOT been held.**
Nothing here may be released on the strength of this document. What a reviewer should drive first:
the two double-count controls against each other (§4's second mutation is the interesting one — one
control masked the other), the legacy-row case, and the tax question in §3.
