# `INV-006` clauses (i) and (iii) — the promised pre-order date, wired end to end

**Requirement:** «الطلب المسبق الاختياري والصريح.» — *optional and explicit pre-order*,
`docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md:270`, §04-B.

**Lane:** wave-4 PREORDER, 2026-12-12, under the owner's 2026-12-12 delegated authority for routine
product/engineering decisions. **No price and no permission changed.** No vendored (`packages/workdo/`)
file edited. No production migration run. Incident #120 untouched.

---

## 1. What clauses (i) and (iii) actually were

The INV-006 row's restated gap (2026-12-06) left three residuals. This slice closes the two that
are engineering:

- **(i) the PreOrder-module WIRING.** The promised restock date was already STORED per store+product
  by `App\Services\Commerce\BackorderPromises` (a per-store `settings` JSON document) and shown on
  the merchant's own inventory screen. But the one class that **decides** a line is a backorder —
  `App\Support\Commerce\SaleAvailability`, the host's pre-order/backorder availability flow — did
  **not carry the date**. So every surface that wanted to tell a shopper or a packer *when* would
  have had to query `BackorderPromises` separately, which is a second place that could (a) show a
  date on a line the shop will **not** backorder, (b) show a lapsed date, or (c) resolve it from the
  wrong store. The wiring makes the decider carry the date, consistently, from storage through to
  the order record.

  > `J58` (2026-12-02) is observed, not re-opened: pre-order (the vendored module's store-level
  > tables) and ordinary backorder (the host `stock_order_status` column) stay **independent
  > explicit permissions**. This slice touches neither permission. The date is **information about a
  > sale the merchant has already permitted, never a permission** — it is surfaced only on a
  > `BACKORDER` result and changes no `state`, no `sellable` flag and no figure. A date that could
  > permit a sale would be a second oversell vocabulary, which `J74` and `ARCH-002` rule out.

- **(iii) legacy / no-date rows.** A product with no stored promise, and an order placed before this
  feature, must render cleanly: **NULL promised date = simply no date, never an error, and never a
  claim about a date nobody recorded.** This is a read-time default, satisfied by construction (see
  §3).

Clause (ii) — *showing the date to the shopper* in the storefront views — is deliberately **not**
built here: it shipped on another branch, and the storefront's four copies of
`front_end/layouts/app.blade.php` are Phase 03's tree. The wiring in this slice is exactly what lets
that display, and any other surface, read the date from one consistent place.

---

## 2. The approach, and why

The decider is `SaleAvailability`, and it is **I/O-free by design** (except `storeCountsStock()`), so
callers hand it values they resolved. The slice follows the `bindingHeld` precedent already in that
class: a **caller-supplied** `?string $promisedDate` parameter, `null` by default, so every existing
call site is byte-identical and a catalogue listing adds **no query per row**.

End-to-end path, each step additive and each already a precedent on this exact path:

```
BackorderPromises::promises($storeId)         one settings read per basket (not per row)
   │                                           keyed by product id, future-only (drops lapsed)
   ▼
SaleAvailability::forRow(..., $promisedDate)  carries it ONLY on a BACKORDER result ('promised' key)
   │
   ▼
Cart::cart_list_cookie()  /  Api\ApiController::cart_list()
   │   write SaleAvailability::PROMISED_KEY ('availability_promised') onto the line,
   │   set-only-when-present  (the BundleOrderLine::KEY / availability discipline)
   ▼
orders.product_json                            place_order() copies the product_list verbatim,
   │                                           so the date is frozen AT THE SALE on the order line
   ▼
Order::order_detail()                          preserves PROMISED_KEY through the fixed-key rebuild
   │
   ▼
order/view.blade.php · order/partials/packing-slip.blade.php · PackingSlip::forLines()
       the merchant and the packer read SaleAvailability::lineBackorderPromise($line)
```

Why carry it onto the order line rather than re-query at display time: the promise shown on an order
must be **what was committed to at purchase**, not today's value, which may have moved. This is the
same reason `availability` is stored on the line rather than recomputed, and it is also why **no
production backfill is appropriate** (§4).

New symbols, all host-side and additive:

- `App\Services\Commerce\BackorderPromises::canonicalDate(mixed): ?string` — the one strict `Y-m-d`
  parser, exposed so `SaleAvailability` does not grow a second copy of it (shape only; keeps a past
  date, because the order record shows a promise that may since have arrived).
- `App\Support\Commerce\SaleAvailability::PROMISED_KEY`, `::forRow(..., $promisedDate)`,
  `::forCartLine(..., $promisedDate)`, `::lineBackorderPromise($line)`, `::promisedArrivalNote($date)`.
- One translatable string in both language files: `"Expected to arrive around :date."` /
  «من المتوقع وصوله حوالي :date.».

---

## 3. How clause (iii) is satisfied — NULL is never an error

- `BackorderPromises::promises()` already drops a lapsed or malformed entry on read, and
  `promisedDateFor()` answers null for an absent one. No cron, no sweep.
- `SaleAvailability` surfaces a date **only** on a `BACKORDER` result and **only** after
  `canonicalDate()` accepts it, so a null, `''`, `'soon'`, `'2026-02-31'` or an in-stock line all
  resolve to no date.
- The cart readers write the key **only when it is non-null**, so an ordinary line and a pre-feature
  basket are byte-identical and no order line carries a null promise.
- `lineBackorderPromise()` answers null for a legacy line (no key), a non-backorder line, and a
  malformed stored value — all three "the record does not say".
- The views print the promise line only when `!== null`, so a legacy order and an undated backorder
  render exactly as before.

Measured by `Inv006PromisedDateReachesTheOrderRecordTest::test_an_undated_backorder_line_is_marked_but_shows_no_date_and_does_not_error`
and `::test_a_legacy_line_with_no_keys_shows_no_promise_and_does_not_error`.

---

## 4. Does anything genuinely need a PRODUCTION BACKFILL? No — and here is why.

Decision (recorded under delegated authority): **no production backfill is needed or appropriate,
and none was written** (not even an inert dev/test one).

- The promised date is **not a column of NULLs**. It lives in a per-store `settings` JSON document
  keyed by product id. A product with no promise simply has no entry — which is the correct state,
  handled at read time (§3). There is nothing to fill.
- Inventing dates for legacy backorder-permitted products would be **fabricating merchant
  commitments** — a material change to merchant-facing data, reserved to the owner by CLAUDE.md §2,
  and nobody can invent the "right" date.
- For **historical order lines** (orders placed before this slice, whose backorder lines carry no
  `availability_promised`): attaching today's store promise would **misrepresent history**, exactly
  the reason `Order::order_detail()` leaves a legacy `availability` key absent and the views read a
  missing key as "the record does not say". The promise belongs to the sale, and the sale did not
  record one.

So the read-time default is the complete and correct handling; a backfill would be both unnecessary
and wrong. If the owner later decides legacy backorder products should carry a default promise, that
is a live-data business decision for them, and it would be a one-off settings write per store, not a
schema migration.

---

## 5. Tests and the bite-test

| test | what it pins |
|---|---|
| `Tests\Unit\Commerce\SaleAvailabilityPromisedDateTest` (15 cases) | the date rides only on a BACKORDER result; null/malformed = no date; the order-line reader; the sentence; `canonicalDate()` |
| `Tests\Feature\Commerce\CartTellsTheShopperAboutStockTest` (+4 cases) | both cart arms (guest and signed-in) carry the key; no-promise = no key; an in-stock line never carries one |
| `Tests\Feature\Commerce\Inv006PromisedDateReachesTheOrderRecordTest` (6 cases) | a real checkout records the date in `product_json`; the merchant order screen and the packing slip show it on the dated line only; legacy/undated render clean; bilingual |
| `Tests\Feature\Commerce\PackingSlipTest` | the line-shape ratchet was updated to admit `promised` (a date, not money — the no-money loop still runs) |

**Bite-test (the project's stricter TDD — revert the fix, confirm red, restore), both confirmed:**

- Dropping the promised carry in `SaleAvailability`'s `BACKORDER` branch →
  `SaleAvailabilityPromisedDateTest::test_a_backorder_line_carries_the_future_promised_date` and the
  two cart-arm cases go red.
- Removing `PROMISED_KEY` from `Order::order_detail()`'s preserved-key list → the order-screen,
  packing-slip and bilingual cases of `Inv006PromisedDateReachesTheOrderRecordTest` go red while the
  `product_json` case stays green (the key reaches the record regardless; only the display depends on
  preservation).

**Regression run (targeted; full suite deferred):** Contract 138 passed; `tests/Unit/Ui` 2573
passed; the SaleAvailability consumers and backorder family (`ShopperIsToldWhatTheyAreBuyingTest`,
`StockHoldBindsTheSaleTest`, `BackorderPolicyScreenTest`, `BackorderChoiceIsExplicitTest`,
`ComplementaryProductsInTheBasketTest`, `ShopperBundleSelectorTest`, `StorefrontDynamicFacetsTest`,
`BundleAndComplementPurchaseJourneyTest`, `InventoryQuantitySourceAndWarehouseTest`) 150 passed;
packing/order-detail/personalised-journey 64 passed; the line-keyed inventories
(`ResidualTenancyExposureTest`, `EloquentScopeBypassInventoryTest`, `SecurityLogInventoryTest`) and
localisation parity 64 passed.

---

## 6. Tenant/authorization review

Performed against `.claude/agents/tenant-authz-reviewer.md`'s eight-shape checklist (the named
read-only reviewer subagent could not be spawned from this lane; the checklist was applied directly
with the tenancy skill loaded). Clean:

- The store id handed to `BackorderPromises::promises()` is the **already-resolved** store on each
  cart arm (`$store->id`), never request input — not shape 2.
- `BackorderPromises` names `store_id` explicitly and `Setting` is not in `scoped_models`, so the
  read does not lean on the global scope — not shape 3.
- A cart line may carry a **foreign** product id (S19), but the store's promise map is keyed only by
  product ids the merchant was allowed to promise (`rememberPromise()` refuses a foreign product),
  and product ids are globally unique, so a foreign id simply misses the map — **no cross-tenant
  disclosure**.
- No guard-class fallback, no permission/role write, no credential write, no new order read-by-id,
  no route change, no new 401. The added API key is additive and optional, on backorder lines only.

## 7. Disposition

| | |
|---|---|
| (i) wiring — decider carries the date, end to end to the order record | **complete** |
| (iii) legacy / no-date read-time default | **complete** |
| (ii) shopper-facing date in storefront views | **not here** — another branch; this slice is what it reads |
| production backfill | **not needed and not appropriate** (§4); any owner default is a live-data decision |
| human acceptance | **absent** |

No per-phase verified figure moves: INV-006 stays `PARTIALLY IMPLEMENTED` (clause (ii) elsewhere,
human acceptance absent), so `CLAUDE.md` §4's asserted counts are untouched.
